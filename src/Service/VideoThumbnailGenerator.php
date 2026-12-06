<?php

namespace Drupal\media_album_s3\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\file\Entity\File;
use FFMpeg\Coordinate\TimeCode;
use FFMpeg\Exception\ExecutableNotFoundException;
use FFMpeg\FFMpeg;
use Psr\Log\LoggerInterface;

/**
 * Generates video thumbnails using FFMpeg and stores them according to the configured thumbnail storage (local vs S3).
 */
class VideoThumbnailGenerator {

  /**
   * The thumbnail storage resolver.
   *
   * @var \Drupal\media_album_s3\Service\ThumbnailStorage
   */
  protected $thumbnailStorage;

  /**
   * The file system.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The FFMpeg configuration.
   *
   * @var array
   */
  protected $ffmpegConfig;

  /**
   * Constructs a VideoThumbnailGenerator object.
   */
  public function __construct(ThumbnailStorage $thumbnail_storage, FileSystemInterface $file_system, LoggerInterface $logger, ConfigFactoryInterface $config_factory) {
    $this->thumbnailStorage = $thumbnail_storage;
    $this->fileSystem = $file_system;
    $this->logger = $logger;
    $config = $config_factory->get('media_thumbnails_video.settings');
    $this->ffmpegConfig = [
      'timeout' => $config->get('timeout'),
      'ffmpeg.threads' => $config->get('threads'),
      'temporary_directory' => $this->fileSystem->getTempDirectory(),
    ];
    if ($ffmpeg = $config->get('ffmpeg')) {
      $this->ffmpegConfig['ffmpeg.binaries'] = $ffmpeg;
    }
    if ($ffprobe = $config->get('ffprobe')) {
      $this->ffmpegConfig['ffprobe.binaries'] = $ffprobe;
    }
  }

  /**
   * Generates a video thumbnail for the given source URI.
   *
   * @param string $source_uri
   *   The URI of the video file (e.g. albumav://.../video.mp4).
   * @param int|null $album_id
   *   Optional album ID to determine storage mode. If omitted, it will be
   *   resolved from the source URI.
   * @param int $time_offset
   *   Time offset in seconds to extract the frame (default 1).
   * @param int|null $width
   *   Optional width to scale the thumbnail to.
   *
   * @return \Drupal\file\FileInterface|null
   *   The created file entity, or NULL on failure.
   */
  public function generateThumbnail(string $source_uri, ?int $album_id = NULL, int $time_offset = 1, ?int $width = NULL): ?File {
    if (StreamWrapperManager::getScheme($source_uri) !== 'albumav') {
      $this->logger->warning('Video thumbnail generation only supports albumav:// scheme, got @scheme', [
        '@scheme' => StreamWrapperManager::getScheme($source_uri),
      ]);
      return NULL;
    }

    // Determine destination URI.
    $destination_uri = $this->thumbnailStorage->getVideoThumbnailUri($source_uri, $album_id);

    // Check if thumbnail already exists.
    if (file_exists($destination_uri)) {
      // Return existing file entity if it exists, or create one.
      $existing_file = \Drupal::entityTypeManager()->getStorage('file')->loadByProperties(['uri' => $destination_uri]);
      if (!empty($existing_file)) {
        return reset($existing_file);
      }
      // Create file entity for existing file.
      $file = File::create([
        'uri' => $destination_uri,
        'status' => 1,
      ]);
      $file->save();
      return $file;
    }

    // Prepare destination directory.
    $directory = $this->fileSystem->dirname($destination_uri);
    if (!file_exists($directory)) {
      if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY)) {
        $this->logger->error('Failed to prepare video thumbnail directory @dir', ['@dir' => $directory]);
        return NULL;
      }
    }
    elseif (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::MODIFY_PERMISSIONS)) {
      // Directory exists but may need permission adjustments.
      // Log warning but continue - directory may already be writable.
      $this->logger->warning('Could not adjust permissions for video thumbnail directory @dir', ['@dir' => $directory]);
    }

    // Copy source video to a local temporary file for FFMpeg.
    $local_source = $this->generateTempFilename('video_src_', '.mp4');
    $source_stream = fopen($source_uri, 'rb');
    if (!$source_stream) {
      $this->logger->error('Failed to open video source stream @path', ['@path' => $source_uri]);
      @unlink($local_source);
      return NULL;
    }
    $dest_stream = fopen($local_source, 'wb');
    if (!$dest_stream) {
      $this->logger->error('Failed to create local temp file @path', ['@path' => $local_source]);
      fclose($source_stream);
      @unlink($local_source);
      return NULL;
    }
    $copied = stream_copy_to_stream($source_stream, $dest_stream);
    fclose($source_stream);
    fclose($dest_stream);
    if ($copied === 0) {
      $this->logger->error('Failed to copy video source to local temp file');
      @unlink($local_source);
      return NULL;
    }

    try {
      $ffmpeg = FFMpeg::create($this->ffmpegConfig);
    }
    catch (ExecutableNotFoundException $e) {
      $this->logger->error('FFMpeg executable not found: @message', ['@message' => $e->getMessage()]);
      @unlink($local_source);
      return NULL;
    }

    try {
      $video = $ffmpeg->open($local_source);
      $frame = $video->frame(TimeCode::fromSeconds($time_offset));

      // Save frame to a temporary file.
      $temp_file = $this->generateTempFilename('video_thumb_', '.png');
      $frame->save($temp_file);

      // Scale if width specified.
      if ($width) {
        $image = imagecreatefrompng($temp_file);
        if ($image) {
          $scaled = imagescale($image, $width);
          if ($scaled) {
            imagepng($scaled, $temp_file);
            imagedestroy($scaled);
          }
          imagedestroy($image);
        }
      }

      // Move temporary file to destination.
      if (!$this->fileSystem->move($temp_file, $destination_uri, FileSystemInterface::EXISTS_REPLACE)) {
        $this->logger->error('Failed to move video thumbnail from @src to @dst', [
          '@src' => $temp_file,
          '@dst' => $destination_uri,
        ]);
        // Clean up temp file if it still exists.
        if (file_exists($temp_file)) {
          @unlink($temp_file);
        }
        @unlink($local_source);
        return NULL;
      }

      // Clean up local source copy.
      @unlink($local_source);

      // Create managed file entity.
      $file = File::create([
        'uri' => $destination_uri,
        'status' => 1,
      ]);
      $file->save();

      $this->logger->notice('Generated video thumbnail for @source at @destination', [
        '@source' => $source_uri,
        '@destination' => $destination_uri,
      ]);

      return $file;
    }
    catch (\Throwable $e) {
      $this->logger->error('Error generating video thumbnail for @source: @message', [
        '@source' => $source_uri,
        '@message' => $e->getMessage(),
      ]);
      @unlink($local_source);
      return NULL;
    }
  }

  /**
   * Generates a temporary filename without triggering PHP notices.
   */
  protected function generateTempFilename(string $prefix, string $suffix): string {
    $temp_dir = $this->fileSystem->getTempDirectory();
    $filename = $prefix . bin2hex(random_bytes(8)) . $suffix;
    return $temp_dir . '/' . $filename;
  }

}
