<?php

namespace Drupal\media_album_s3\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\image\ImageStyleInterface;
use Drupal\media_album_s3\Access\AlbumMediaAccess;
use Drupal\media_album_s3\Service\ThumbnailStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Serves album image style derivatives through Drupal.
 */
class ImageStyleProxyController extends ControllerBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The album access service.
   *
   * @var \Drupal\media_album_s3\Access\AlbumMediaAccess
   */
  protected $albumAccess;

  /**
   * The thumbnail storage service.
   *
   * @var \Drupal\media_album_s3\Service\ThumbnailStorage
   */
  protected $thumbnailStorage;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The lock service.
   *
   * @var \Drupal\Core\Lock\LockBackendInterface
   */
  protected $lock;

  /**
   * The stream wrapper manager.
   *
   * @var \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface
   */
  protected $streamWrapperManager;

  /**
   * The MIME type guesser.
   *
   * @var \Symfony\Component\Mime\MimeTypeGuesserInterface
   */
  protected $mimeTypeGuesser;

  /**
   * The image factory.
   *
   * @var \Drupal\Core\Image\ImageFactory
   */
  protected $imageFactory;

  /**
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * Constructs an ImageStyleProxyController object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, AlbumMediaAccess $album_access, ThumbnailStorage $thumbnail_storage, FileSystemInterface $file_system, LockBackendInterface $lock, StreamWrapperManagerInterface $stream_wrapper_manager, MimeTypeGuesserInterface $mime_type_guesser, ImageFactory $image_factory, LoggerChannelFactoryInterface $logger_factory) {
    $this->entityTypeManager = $entity_type_manager;
    $this->albumAccess = $album_access;
    $this->thumbnailStorage = $thumbnail_storage;
    $this->fileSystem = $file_system;
    $this->lock = $lock;
    $this->streamWrapperManager = $stream_wrapper_manager;
    $this->mimeTypeGuesser = $mime_type_guesser;
    $this->imageFactory = $image_factory;
    $this->loggerFactory = $logger_factory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('media_album_s3.album_access'),
      $container->get('media_album_s3.thumbnail_storage'),
      $container->get('file_system'),
      $container->get('lock'),
      $container->get('stream_wrapper_manager'),
      $container->get('file.mime_type.guesser'),
      $container->get('image.factory'),
      $container->get('logger.factory')
    );
  }

  /**
   * Route access callback.
   */
  public function access($image_style, $fid, AccountInterface $account): AccessResultInterface {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file) {
      return AccessResult::forbidden('Fichier inconnu.')->addCacheTags(['file_list']);
    }

    return $this->albumAccess->fileAccess($file, $account);
  }

  /**
   * Generates and streams an image style derivative.
   */
  public function serve($image_style, $fid, Request $request) {
    /** @var \Drupal\image\ImageStyleInterface|null $style */
    $style = $this->entityTypeManager->getStorage('image_style')->load($image_style);
    if (!$style) {
      throw new NotFoundHttpException();
    }

    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file) {
      throw new NotFoundHttpException();
    }

    if (!$this->albumAccess->canAccessFile($file, $this->currentUser())) {
      throw new AccessDeniedHttpException();
    }

    $source_uri = $file->getFileUri();
    if (!$style->supportsUri($source_uri)) {
      throw new NotFoundHttpException();
    }

    $this->validateToken($style, $source_uri, $request);

    $derivative_uri = $this->thumbnailStorage->getDerivativeUri($style, $source_uri);
    if (!file_exists($derivative_uri)) {
      $this->generateDerivative($style, $source_uri, $derivative_uri);
    }

    return $this->buildResponse($derivative_uri, $request);
  }

  /**
   * Validates the image derivative token when it is enabled.
   */
  protected function validateToken(ImageStyleInterface $style, string $source_uri, Request $request): void {
    if ($this->config('image.settings')->get('suppress_itok_output')) {
      return;
    }

    $token = $request->query->get(IMAGE_DERIVATIVE_TOKEN, '');
    if (!hash_equals($style->getPathToken($source_uri), (string) $token)) {
      throw new NotFoundHttpException();
    }
  }

  /**
   * Creates the derivative if it does not exist yet.
   */
  protected function generateDerivative(ImageStyleInterface $style, string $source_uri, string $derivative_uri): void {
    $lock_name = 'media_album_s3_style:' . $style->id() . ':' . hash('sha256', $source_uri . ':' . $derivative_uri);
    if (!$this->lock->acquire($lock_name)) {
      throw new ServiceUnavailableHttpException(10, 'La vignette est en cours de génération.');
    }

    try {
      if (file_exists($derivative_uri)) {
        return;
      }

      $directory = $this->fileSystem->dirname($derivative_uri);
      if (!is_dir($directory) && !@$this->fileSystem->mkdir($directory, NULL, TRUE)) {
        $this->loggerFactory->get('media_album_s3')->error('Impossible de préparer le répertoire de vignettes @directory pour la source @source (@derivative).', [
          '@directory' => $directory,
          '@source' => $source_uri,
          '@derivative' => $derivative_uri,
        ]);
        throw new HttpException(500, 'Impossible de préparer le répertoire de vignettes : ' . $directory);
      }

      // Chemin standard du core en premier : il gère les permissions et les
      // cas limites. En cas d'échec lié au chmod sur un dossier existant
      // (ex. dossier créé en CLI, inscriptible via ACL mais chmod refusé),
      // on bascule sur la variante sans chmod.
      try {
        $created = $style->createDerivative($source_uri, $derivative_uri);
      }
      catch (\Throwable $e) {
        $created = FALSE;
        $this->loggerFactory->get('media_album_s3')->warning('Échec de ImageStyle::createDerivative() pour @source (@derivative) : @message. Bascule sur la génération sans chmod.', [
          '@source' => $source_uri,
          '@derivative' => $derivative_uri,
          '@message' => $e->getMessage(),
        ]);
      }

      if (!$created) {
        $this->loggerFactory->get('media_album_s3')->warning('ImageStyle::createDerivative() a échoué pour @source (@derivative). Bascule sur la génération sans chmod.', [
          '@source' => $source_uri,
          '@derivative' => $derivative_uri,
        ]);
        $created = $this->createDerivativeWithoutChmod($style, $source_uri, $derivative_uri);
      }

      if (!$created) {
        throw new HttpException(500, 'Impossible de générer la vignette.');
      }

      $this->waitForFile($derivative_uri);
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Creates a derivative without forcing chmod on existing directories.
   *
   * Same logic as ImageStyle::createDerivative(), except the destination
   * directory is created via mkdir() without MODIFY_PERMISSIONS: when the
   * directory belongs to another user (ex. created via CLI), the core chmod
   * fails and createDerivative() returns FALSE even though the directory is
   * writable through ACLs.
   */
  protected function createDerivativeWithoutChmod(ImageStyleInterface $style, string $source_uri, string $derivative_uri): bool {
    $image = $this->imageFactory->get($source_uri);
    if (!$image->isValid()) {
      return FALSE;
    }

    $directory = $this->fileSystem->dirname($derivative_uri);
    if (!is_dir($directory) && !@$this->fileSystem->mkdir($directory, NULL, TRUE)) {
      return FALSE;
    }

    foreach ($style->getEffects() as $effect) {
      $effect->applyEffect($image);
    }

    return (bool) $image->save($derivative_uri);
  }

  /**
   * Waits for an S3 object to become available.
   */
  protected function waitForFile(string $uri): void {
    $wrapper = $this->streamWrapperManager->getViaUri($uri);
    if ($wrapper && method_exists($wrapper, 'waitUntilFileExists')) {
      $wrapper->waitUntilFileExists($uri);
    }
    else {
      clearstatcache(TRUE, $uri);
    }
  }

  /**
   * Builds the streamed response for a derivative.
   */
  protected function buildResponse(string $uri, Request $request): StreamedResponse {
    $size = @filesize($uri);
    $mime = $this->mimeTypeGuesser->guessMimeType($uri) ?: 'application/octet-stream';

    if ($request->isMethod('HEAD')) {
      $response = new StreamedResponse(NULL, 200);
    }
    else {
      $handle = @fopen($uri, 'rb');
      if (!$handle) {
        throw new ServiceUnavailableHttpException(NULL, 'Impossible d’ouvrir la vignette.');
      }

      $response = new StreamedResponse(function () use ($handle) {
        try {
          while (!feof($handle)) {
            $chunk = fread($handle, 8192);
            if ($chunk === FALSE || $chunk === '') {
              break;
            }
            echo $chunk;
          }
        }
        finally {
          fclose($handle);
        }
      }, 200);
    }

    $response->headers->set('Content-Type', $mime);
    $response->headers->set('Cache-Control', 'private, max-age=0, must-revalidate');
    $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
    if ($size !== FALSE) {
      $response->headers->set('Content-Length', (string) $size);
    }

    $filename = $this->fileSystem->basename($uri);
    $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
      ResponseHeaderBag::DISPOSITION_INLINE,
      $filename,
      preg_replace('/[^\x20-\x7E]/', '_', $filename)
    ));

    return $response;
  }

}
