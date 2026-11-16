<?php

namespace Drupal\media_album_s3\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\image\ImageStyleInterface;

/**
 * Resolves where album image and video thumbnails are stored.
 */
class ThumbnailStorage {

  /**
   * Local storage mode.
   */
  const MODE_LOCAL = 'local';

  /**
   * S3 storage mode.
   */
  const MODE_S3 = 's3';

  /**
   * Local directory used for all generated thumbnails.
   */
  const LOCAL_THUMBNAIL_DIRECTORY = 'albumav_thumbnails';

  /**
   * S3 prefix used for generated thumbnails.
   */
  const S3_THUMBNAIL_DIRECTORY = 'thumbnails';

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Constructs a ThumbnailStorage object.
   */
  public function __construct(ConfigFactoryInterface $config_factory) {
    $this->configFactory = $config_factory;
  }

  /**
   * Returns the configured storage mode.
   */
  public function getMode(): string {
    $mode = $this->configFactory
      ->get('media_album_s3.settings')
      ->get('thumbnail_storage');

    return in_array($mode, [self::MODE_LOCAL, self::MODE_S3], TRUE)
      ? $mode
      : self::MODE_LOCAL;
  }

  /**
   * Checks whether thumbnails are stored locally.
   */
  public function isLocal(): bool {
    return $this->getMode() === self::MODE_LOCAL;
  }

  /**
   * Checks whether thumbnails are stored on S3.
   */
  public function isS3(): bool {
    return $this->getMode() === self::MODE_S3;
  }

  /**
   * Builds the storage URI for an image style derivative.
   *
   * Core always builds an albumav:// derivative URI because AlbumsStream is
   * writable. In local mode we relocate only derivatives whose source is
   * albumav://; private:// sources keep the core private derivative path.
   */
  public function getDerivativeUri(ImageStyleInterface $style, string $source_uri): string {
    $core_uri = $style->buildUri($source_uri);

    if (!$this->isLocal()) {
      return $core_uri;
    }

    if (StreamWrapperManager::getScheme($source_uri) !== 'albumav') {
      return $core_uri;
    }

    $target = StreamWrapperManager::getTarget($core_uri);
    if ($target === FALSE || $target === '') {
      return $core_uri;
    }

    return 'private://' . self::LOCAL_THUMBNAIL_DIRECTORY . '/' . $target;
  }

  /**
   * Builds the storage URI for a generated video thumbnail.
   *
   * The source directory tree is preserved, like image derivatives:
   * albumav://2026-11/VIDEO.mp4 gives
   * private://albumav_thumbnails/video/albumav/2026-11/VIDEO-<hash>.png
   * in local mode, or albumav://thumbnails/video/albumav/2026-11/... in S3.
   */
  public function getVideoThumbnailUri(string $source_uri): string {
    $target = (string) StreamWrapperManager::getTarget($source_uri);
    $directory = trim((string) pathinfo($target, PATHINFO_DIRNAME), '/');
    $directory = ($directory === '' || $directory === '.') ? '' : $directory . '/';
    $filename = $this->buildVideoThumbnailFilename($source_uri);

    if ($this->isLocal()) {
      return 'private://' . self::LOCAL_THUMBNAIL_DIRECTORY . '/video/' . $directory . $filename;
    }

    return 'albumav://' . self::S3_THUMBNAIL_DIRECTORY . '/video/' . $directory . $filename;
  }

  /**
   * Returns the local directory for a style.
   */
  public function getLocalStyleDirectory(ImageStyleInterface $style): string {
    return 'private://' . self::LOCAL_THUMBNAIL_DIRECTORY . '/styles/' . $style->id();
  }

  /**
   * Returns the local root thumbnail directory.
   */
  public function getLocalRootDirectory(): string {
    return 'private://' . self::LOCAL_THUMBNAIL_DIRECTORY;
  }

  /**
   * Builds a stable, filesystem-safe video thumbnail filename.
   */
  protected function buildVideoThumbnailFilename(string $source_uri): string {
    $target = (string) StreamWrapperManager::getTarget($source_uri);
    $basename = pathinfo($target, PATHINFO_FILENAME);
    $basename = preg_replace('/[^A-Za-z0-9._-]+/', '_', $basename) ?: 'video';
    $hash = substr(hash('sha256', $source_uri), 0, 16);

    return $basename . '-' . $hash . '.png';
  }

}
