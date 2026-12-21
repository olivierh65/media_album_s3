<?php

namespace Drupal\media_album_s3\Service;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\image\ImageStyleInterface;

/**
 * Generates image style derivatives for album files.
 *
 * This service centralizes the generation logic shared by the secure image
 * proxy, the derivative regeneration batch and the repair form. It first
 * delegates to ImageStyle::createDerivative(), then falls back to a variant
 * that does not force chmod on the destination directory. The fallback is
 * required for the albumav:// stream wrapper and for directories writable
 * through ACLs only.
 */
class DerivativeGenerator {

  /**
   * The image factory.
   *
   * @var \Drupal\Core\Image\ImageFactory
   */
  protected ImageFactory $imageFactory;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected FileSystemInterface $fileSystem;

  /**
   * The stream wrapper manager.
   *
   * @var \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface
   */
  protected StreamWrapperManagerInterface $streamWrapperManager;

  /**
   * The logger channel factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

  /**
   * The authoritative remote file status service.
   *
   * Makes derivative existence checks reliable for S3-backed schemes,
   * where file_exists() answers from the stale s3fs metadata cache.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected ?RemoteFileStatusService $remoteFileStatus;

  /**
   * Constructs a DerivativeGenerator object.
   */
  public function __construct(ImageFactory $image_factory, FileSystemInterface $file_system, StreamWrapperManagerInterface $stream_wrapper_manager, LoggerChannelFactoryInterface $logger_factory, ?RemoteFileStatusService $remote_file_status = NULL) {
    $this->imageFactory = $image_factory;
    $this->fileSystem = $file_system;
    $this->streamWrapperManager = $stream_wrapper_manager;
    $this->loggerFactory = $logger_factory;
    $this->remoteFileStatus = $remote_file_status;
  }

  /**
   * Generates a derivative at a specific destination.
   *
   * @param \Drupal\image\ImageStyleInterface $style
   *   The image style.
   * @param string $source_uri
   *   The source image URI.
   * @param string $derivative_uri
   *   The destination URI.
   *
   * @return bool
   *   TRUE when the derivative exists after generation, FALSE otherwise.
   */
  public function generate(ImageStyleInterface $style, string $source_uri, string $derivative_uri): bool {
    if ($this->derivativeExists($derivative_uri)) {
      return TRUE;
    }

    try {
      if ($style->createDerivative($source_uri, $derivative_uri)) {
        return TRUE;
      }
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('media_album_s3')->debug(
        'ImageStyle::createDerivative() failed for @source (@derivative): @message. Falling back to generation without chmod.',
        [
          '@source' => $source_uri,
          '@derivative' => $derivative_uri,
          '@message' => $e->getMessage(),
        ]
      );
    }

    return $this->createWithoutChmod($style, $source_uri, $derivative_uri);
  }

  /**
   * Generates a derivative from a local source file.
   *
   * Same policy as generate(), but the source is a readable local path
   * (e.g. the uploaded temporary file) instead of a stream-wrapper URI:
   * the original never has to be read back from remote storage.
   *
   * @param \Drupal\image\ImageStyleInterface $style
   *   The image style.
   * @param string $local_path
   *   Local readable source file.
   * @param string $derivative_uri
   *   The destination URI.
   *
   * @return bool
   *   TRUE when the derivative exists after generation, FALSE otherwise.
   */
  public function generateFromLocal(ImageStyleInterface $style, string $local_path, string $derivative_uri): bool {
    if (!is_file($local_path) || !is_readable($local_path)) {
      return FALSE;
    }
    if ($this->derivativeExists($derivative_uri)) {
      return TRUE;
    }

    try {
      if ($style->createDerivative($local_path, $derivative_uri)) {
        return TRUE;
      }
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('media_album_s3')->debug(
        'ImageStyle::createDerivative() failed for local @source (@derivative): @message. Falling back to generation without chmod.',
        [
          '@source' => $local_path,
          '@derivative' => $derivative_uri,
          '@message' => $e->getMessage(),
        ]
      );
    }

    return $this->createWithoutChmod($style, $local_path, $derivative_uri);
  }

  /**
   * Creates a derivative without forcing chmod on the destination directory.
   *
   * Same logic as ImageStyle::createDerivative(), except the destination
   * directory is created via mkdir() without MODIFY_PERMISSIONS: when the
   * directory belongs to another user (for example a directory created via
   * CLI and writable through ACLs), the core chmod() fails and
   * createDerivative() returns FALSE even though the directory is writable.
   */
  protected function createWithoutChmod(ImageStyleInterface $style, string $source_uri, string $derivative_uri): bool {
    $image = $this->imageFactory->get($source_uri);
    if (!$image->isValid()) {
      $this->loggerFactory->get('media_album_s3')->warning(
        'Skipping derivative for unreadable source @source (@derivative). The source file may be corrupted.',
        [
          '@source' => $source_uri,
          '@derivative' => $derivative_uri,
        ]
      );
      return FALSE;
    }

    $directory = $this->fileSystem->dirname($derivative_uri);
    // is_dir() answers from the s3fs cache for remote schemes; only create
    // the directory when it is known to be missing.
    $directory_missing = $this->remoteFileStatus !== NULL
      ? $this->remoteFileStatus->isKnownMissing($directory)
      : !is_dir($directory);
    if ($directory_missing && !@$this->fileSystem->mkdir($directory, NULL, TRUE)) {
      $this->loggerFactory->get('media_album_s3')->error(
        'Unable to prepare the derivative directory @directory for @source (@derivative).',
        [
          '@directory' => $directory,
          '@source' => $source_uri,
          '@derivative' => $derivative_uri,
        ]
      );
      return FALSE;
    }

    foreach ($style->getEffects() as $effect) {
      $effect->applyEffect($image);
    }

    if (!$image->save($derivative_uri)) {
      $this->loggerFactory->get('media_album_s3')->error(
        'Failed to save the derivative @derivative for @source.',
        [
          '@derivative' => $derivative_uri,
          '@source' => $source_uri,
        ]
      );
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Waits for a generated derivative to become available.
   *
   * @param string $uri
   *   The derivative URI.
   */
  public function waitForFile(string $uri): void {
    $wrapper = $this->streamWrapperManager->getViaUri($uri);
    if ($wrapper && method_exists($wrapper, 'waitUntilFileExists')) {
      $wrapper->waitUntilFileExists($uri);
    }
    else {
      clearstatcache(TRUE, $uri);
    }
  }

  /**
   * Returns TRUE when the derivative is known to exist.
   *
   * An unknown status (S3 unreachable) counts as "not there": regenerating
   * a derivative is harmless, unlike skipping a needed generation because
   * a stale cache claimed the file was missing.
   */
  protected function derivativeExists(string $uri): bool {
    if ($this->remoteFileStatus !== NULL) {
      return $this->remoteFileStatus->exists($uri);
    }
    return file_exists($uri);
  }

}
