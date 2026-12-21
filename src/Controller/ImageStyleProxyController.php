<?php

namespace Drupal\media_album_s3\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\media_album_s3\Access\AlbumMediaAccess;
use Drupal\media_album_s3\Service\DerivativeGenerator;
use Drupal\media_album_s3\Service\RemoteFileStatusService;
use Drupal\media_album_s3\Service\ThumbnailStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
   * The derivative generator.
   *
   * @var \Drupal\media_album_s3\Service\DerivativeGenerator
   */
  protected $derivativeGenerator;

  /**
   * The MIME type guesser.
   *
   * @var \Symfony\Component\Mime\MimeTypeGuesserInterface
   */
  protected $mimeTypeGuesser;

  /**
   * The authoritative remote file status service.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected $remoteFileStatus;

  /**
   * Constructs an ImageStyleProxyController object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, AlbumMediaAccess $album_access, ThumbnailStorage $thumbnail_storage, FileSystemInterface $file_system, LockBackendInterface $lock, MimeTypeGuesserInterface $mime_type_guesser, DerivativeGenerator $derivative_generator, ?RemoteFileStatusService $remote_file_status = NULL) {
    $this->entityTypeManager = $entity_type_manager;
    $this->albumAccess = $album_access;
    $this->thumbnailStorage = $thumbnail_storage;
    $this->fileSystem = $file_system;
    $this->lock = $lock;
    $this->mimeTypeGuesser = $mime_type_guesser;
    $this->derivativeGenerator = $derivative_generator;
    $this->remoteFileStatus = $remote_file_status;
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
      $container->get('file.mime_type.guesser'),
      $container->get('media_album_s3.derivative_generator'),
      $container->has('media_album_s3.remote_file_status') ? $container->get('media_album_s3.remote_file_status') : NULL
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
    if (!$this->derivativeExists($derivative_uri)) {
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
      if ($this->derivativeExists($derivative_uri)) {
        return;
      }

      if (!$this->derivativeGenerator->generate($style, $source_uri, $derivative_uri)) {
        throw new HttpException(500, 'Impossible de générer la vignette.');
      }

      $this->derivativeGenerator->waitForFile($derivative_uri);
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Builds the streamed response for a derivative.
   */
  protected function buildResponse(string $uri, Request $request): Response {
    $size = @filesize($uri);
    if ($this->remoteFileStatus !== NULL) {
      // Prefer the size from the real bucket listing over the s3fs cache.
      $status = $this->remoteFileStatus->getStatus($uri);
      if ($status['known']) {
        $size = $status['size'];
      }
    }
    $mime = $this->mimeTypeGuesser->guessMimeType($uri) ?: 'application/octet-stream';

    // A derivative is immutable for a given style and source file: a long
    // private cache with a strong validator lets the browser reuse it instead
    // of re-downloading it (and bootstrapping PHP) on every light-table
    // refresh. Revalidation (304) stays cheap once max-age has expired.
    $mtime = @filemtime($uri) ?: time();
    $etag = '"' . hash('sha256', $uri . ':' . $size . ':' . $mtime) . '"';
    $last_modified = (new \DateTimeImmutable())->setTimestamp($mtime);
    $max_age = 86400;
    $cache_control = 'private, max-age=' . $max_age . ', must-revalidate';
    // Without an Expires header, Drupal sets one in the past for responses it
    // considers uncacheable. Cache-Control wins per RFC, but keep the two
    // headers consistent.
    $expires = (new \DateTimeImmutable())->modify('+' . $max_age . ' seconds');

    $if_none_match = trim((string) $request->headers->get('If-None-Match'));
    if ($if_none_match !== '') {
      foreach (explode(',', $if_none_match) as $candidate) {
        $candidate = trim($candidate);
        if (str_starts_with($candidate, 'W/')) {
          $candidate = substr($candidate, 2);
        }
        if ($candidate === '*' || $candidate === $etag) {
          $not_modified = new Response('', 304, [
            'ETag' => $etag,
            'Cache-Control' => $cache_control,
          ]);
          $not_modified->setLastModified($last_modified);
          $not_modified->setExpires($expires);
          return $not_modified;
        }
      }
    }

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
    $response->headers->set('Cache-Control', $cache_control);
    $response->headers->set('ETag', $etag);
    $response->setLastModified($last_modified);
    $response->setExpires($expires);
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

  /**
   * Returns TRUE when the derivative is known to exist.
   *
   * The file_exists() function answers from the s3fs metadata cache for remote
   * derivatives and misses objects uploaded directly to the bucket (or
   * during an earlier request). An unknown status counts as "not there"
   * and triggers a regeneration, which is harmless.
   */
  protected function derivativeExists(string $uri): bool {
    if ($this->remoteFileStatus !== NULL) {
      return $this->remoteFileStatus->exists($uri);
    }
    return file_exists($uri);
  }

}
