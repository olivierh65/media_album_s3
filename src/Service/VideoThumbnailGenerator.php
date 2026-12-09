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
   * The authoritative remote file status service.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected $remoteFileStatus;

  /**
   * Constructs a VideoThumbnailGenerator object.
   */
  public function __construct(ThumbnailStorage $thumbnail_storage, FileSystemInterface $file_system, LoggerInterface $logger, ConfigFactoryInterface $config_factory, ?RemoteFileStatusService $remote_file_status = NULL) {
    $this->thumbnailStorage = $thumbnail_storage;
    $this->fileSystem = $file_system;
    $this->logger = $logger;
    $this->remoteFileStatus = $remote_file_status;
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

    // Check if thumbnail already exists. file_exists() is unreliable for
    // S3-backed destinations (s3fs metadata cache); an unknown status
    // counts as "not there" and simply triggers a regeneration.
    if ($this->remoteFileStatus !== NULL
      ? $this->remoteFileStatus->exists($destination_uri)
      : file_exists($destination_uri)) {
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
      // Authoritative size from the bucket listing: core preSave() would
      // rely on filesize($uri), unreliable on S3-backed schemes.
      $known_size = $this->remoteFileStatus?->getStatus($destination_uri)['size'] ?? NULL;
      if ($known_size !== NULL && $known_size > 0) {
        $file->setSize((int) $known_size);
      }
      $file->save();
      return $file;
    }

    // Prepare destination directory.
    $directory = $this->fileSystem->dirname($destination_uri);
    $directory_missing = $this->remoteFileStatus !== NULL
      ? $this->remoteFileStatus->isKnownMissing($directory)
      : !file_exists($directory);
    if ($directory_missing) {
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
    // Use chunked reads with retries for large files via rclone proxy.
    $local_source = $this->generateTempFilename('video_src_', '.mp4');
    $chunk_size = 8192;
    $max_retries = 3;
    $retry_count = 0;
    $total_copied = 0;
    $source_size = (int) @filesize($source_uri);
    if ($this->remoteFileStatus !== NULL) {
      // The wrapper size comes from the s3fs cache; prefer the size from
      // the real bucket listing when it is known.
      $source_status = $this->remoteFileStatus->getStatus($source_uri);
      if ($source_status['known'] && $source_status['size'] > 0) {
        $source_size = $source_status['size'];
      }
    }

    $copy_success = FALSE;
    while ($retry_count < $max_retries && !$copy_success) {
      $source_stream = @fopen($source_uri, 'rb');
      if (!$source_stream) {
        $retry_count++;
        if ($retry_count >= $max_retries) {
          $this->logger->error('Failed to open video source stream @path after @retries retries', [
            '@path' => $source_uri,
            '@retries' => $max_retries,
          ]);
          @unlink($local_source);
          return NULL;
        }
        sleep(1);
        continue;
      }
      $dest_stream = @fopen($local_source, $total_copied > 0 ? 'ab' : 'wb');
      if (!$dest_stream) {
        fclose($source_stream);
        $this->logger->error('Failed to create local temp file @path', ['@path' => $local_source]);
        @unlink($local_source);
        return NULL;
      }

      // Seek to resume from last position on retry.
      if ($total_copied > 0) {
        if (fseek($source_stream, $total_copied) !== 0) {
          fclose($source_stream);
          fclose($dest_stream);
          $this->logger->error('Failed to seek video source to offset @offset', ['@offset' => $total_copied]);
          @unlink($local_source);
          return NULL;
        }
      }

      $success = TRUE;
      while (!feof($source_stream)) {
        $chunk = fread($source_stream, $chunk_size);
        if ($chunk === FALSE) {
          $success = FALSE;
          break;
        }
        if ($chunk === '') {
          break;
        }
        if (fwrite($dest_stream, $chunk) === FALSE) {
          $success = FALSE;
          break;
        }
        $total_copied += strlen($chunk);
      }

      fclose($source_stream);
      fclose($dest_stream);

      if ($success && ($source_size === 0 || $total_copied >= $source_size)) {
        $copy_success = TRUE;
      }
      elseif ($retry_count < $max_retries - 1) {
        $retry_count++;
        sleep(2);
      }
    }

    if (!$copy_success) {
      $this->logger->error('Failed to copy video source to local temp file after @retries retries. Copied: @copied / @size bytes', [
        '@retries' => $max_retries,
        '@copied' => $total_copied,
        '@size' => $source_size,
      ]);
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

      // Capture the generated size before the move: afterwards only the
      // (possibly S3-backed) destination remains, whose filesize() core
      // preSave() cannot be trusted to read back.
      $thumbnail_size = @filesize($temp_file);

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

      // The thumbnail was just written: drop any memoised listing so later
      // existence checks in this request see the new object instead of a
      // stale "missing" (or the pre-regeneration state).
      $this->remoteFileStatus?->invalidate($destination_uri);

      // Clean up local source copy.
      @unlink($local_source);

      // Create managed file entity.
      $file = File::create([
        'uri' => $destination_uri,
        'status' => 1,
      ]);
      if ($thumbnail_size !== FALSE && $thumbnail_size > 0) {
        $file->setSize((int) $thumbnail_size);
      }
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
