<?php

namespace Drupal\media_album_s3\Plugin\MediaThumbnail;

use Drupal\Core\Config\ConfigFactory;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\file\Entity\File;
use Drupal\media_album_s3\Service\ThumbnailStorage;
use Drupal\media_thumbnails\Plugin\MediaThumbnailBase;
use FFMpeg\Coordinate\TimeCode;
use FFMpeg\Exception\ExecutableNotFoundException;
use FFMpeg\FFMpeg;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Generates video thumbnails for both local and albumav sources.
 *
 * @MediaThumbnail(
 *   id = "media_album_s3_video_thumbnail",
 *   label = @Translation("Album S3 video thumbnail"),
 *   mime = {
 *     "video/mp4",
 *     "video/quicktime",
 *     "video/x-msvideo",
 *     "video/webm",
 *   }
 * )
 */
class AlbumVideoThumbnail extends MediaThumbnailBase {

  use \Drupal\Core\StringTranslation\StringTranslationTrait;

  /**
   * The thumbnail storage service.
   *
   * @var \Drupal\media_album_s3\Service\ThumbnailStorage
   */
  protected $thumbnailStorage;

  /**
   * Constructs an AlbumVideoThumbnail object.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, ConfigFactory $config, FileSystemInterface $file_system, LoggerInterface $logger, TranslationInterface $string_translation, ThumbnailStorage $thumbnail_storage) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $config, $file_system, $logger);
    $this->stringTranslation = $string_translation;
    $this->thumbnailStorage = $thumbnail_storage;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): MediaThumbnailBase {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('config.factory'),
      $container->get('file_system'),
      $container->get('logger.media_thumbnails'),
      $container->get('string_translation'),
      $container->get('media_album_s3.thumbnail_storage')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function createThumbnail($sourceUri) {
    $config = $this->config->get('media_thumbnails_video.settings');
    $temporary_paths = [];

    try {
      $video_path = $this->prepareVideoFile($sourceUri, $temporary_paths);
      if ($video_path === NULL) {
        return NULL;
      }

      $thumbnail_path = $video_path . '.png';
      $temporary_paths[] = $thumbnail_path;

      $configuration = [
        'timeout' => $config->get('timeout'),
        'ffmpeg.threads' => $config->get('threads'),
        'temporary_directory' => $this->fileSystem->getTempDirectory(),
      ];

      if ($ffmpeg_binary = $config->get('ffmpeg')) {
        $configuration['ffmpeg.binaries'] = $ffmpeg_binary;
      }

      if ($ffprobe_binary = $config->get('ffprobe')) {
        $configuration['ffprobe.binaries'] = $ffprobe_binary;
      }

      $ffmpeg = FFMpeg::create($configuration);
      $video = $ffmpeg->open($video_path);
      $video->frame(TimeCode::fromSeconds(1))->save($thumbnail_path);

      $width = (int) ($this->configuration['width'] ?? 0);
      if ($width > 0) {
        $this->resizeThumbnail($thumbnail_path, $width);
      }

      $destination_uri = $this->thumbnailStorage->getVideoThumbnailUri($sourceUri);
      $directory = $this->fileSystem->dirname($destination_uri);
      if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
        $this->logger->warning($this->t('Could not prepare thumbnail directory @directory.', ['@directory' => $directory]));
        return NULL;
      }

      $size = @filesize($thumbnail_path) ?: 0;
      $this->fileSystem->move($thumbnail_path, $destination_uri, FileExists::Replace);

      $file = File::create([
        'uri' => $destination_uri,
        'status' => 1,
        'filemime' => 'image/png',
      ]);
      // 'size' is not a File field: record it through setSize(). Without
      // this, core preSave() alone fills it via filesize($uri), which
      // fails on S3-backed destinations and leaves the size NULL.
      if ($size > 0) {
        $file->setSize((int) $size);
      }

      try {
        $file->save();
        return $file;
      }
      catch (EntityStorageException $e) {
        $this->logger->warning($this->t('Could not create thumbnail file entity: @message.', ['@message' => $e->getMessage()]));
        return NULL;
      }
    }
    catch (ExecutableNotFoundException $e) {
      $this->logger->warning($e->getMessage());
      return NULL;
    }
    catch (\Exception $e) {
      $this->logger->warning($e->getMessage());
      return NULL;
    }
    finally {
      foreach (array_unique($temporary_paths) as $path) {
        if (is_file($path)) {
          @unlink($path);
        }
      }
    }
  }

  /**
   * Returns a local path for the source video, downloading it if necessary.
   *
   * @param string $source_uri
   *   The source video URI.
   * @param array $temporary_paths
   *   Temporary paths to clean up.
   *
   * @return string|null
   *   A local path, or NULL on failure.
   */
  protected function prepareVideoFile(string $source_uri, array &$temporary_paths): ?string {
    $local_path = $this->fileSystem->realpath($source_uri);
    if ($local_path && file_exists($local_path)) {
      return $local_path;
    }

    $temp_dir = $this->fileSystem->getTempDirectory();
    $temp_file = tempnam($temp_dir, 'albumav_video_');
    if ($temp_file === FALSE) {
      return NULL;
    }

    $target = (string) StreamWrapperManager::getTarget($source_uri);
    $extension = pathinfo($target, PATHINFO_EXTENSION) ?: 'mp4';
    $extension = preg_replace('/[^A-Za-z0-9]/', '', $extension) ?: 'mp4';
    $video_path = $temp_file . '.' . $extension;
    if (!@rename($temp_file, $video_path)) {
      @unlink($temp_file);
      return NULL;
    }
      $temporary_paths[] = $video_path;

      // Copy with chunked reads and retries for large files via rclone proxy.
      // stream_copy_to_stream() can timeout on large files (500MB+ WhatsApp videos).
      $chunk_size = 8192;
      $max_retries = 3;
      $retry_count = 0;
      $total_copied = 0;
      $source_size = (int) @filesize($source_uri);

      while ($retry_count < $max_retries) {
        $source_handle = @fopen($source_uri, 'rb');
        if (!$source_handle) {
          $retry_count++;
          if ($retry_count >= $max_retries) {
        return NULL;
          }
          sleep(1);
          continue;
        }

        $destination_handle = @fopen($video_path, 'wb');
        if (!$destination_handle) {
          fclose($source_handle);
          return NULL;
        }

        // Seek to resume from last position on retry.
        if ($total_copied > 0) {
          if (fseek($source_handle, $total_copied) !== 0 || fseek($destination_handle, $total_copied) !== 0) {
            fclose($source_handle);
            fclose($destination_handle);
            return NULL;
          }
        }

        $success = TRUE;
        while (!feof($source_handle)) {
          $chunk = fread($source_handle, $chunk_size);
          if ($chunk === FALSE) {
            $success = FALSE;
            break;
          }
          if ($chunk === '') {
            break;
          }
          if (fwrite($destination_handle, $chunk) === FALSE) {
            $success = FALSE;
            break;
          }
          $total_copied += strlen($chunk);
        }

        fclose($source_handle);
        fclose($destination_handle);

        if ($success && ($source_size === 0 || $total_copied >= $source_size)) {
          return $video_path;
        }

        $retry_count++;
        if ($retry_count < $max_retries) {
          sleep(2);
        }
      }

      // Copy failed after all retries.
      @unlink($video_path);
      return NULL;
  }

  /**
   * Resizes a PNG thumbnail to the configured width.
   */
  protected function resizeThumbnail(string $thumbnail_path, int $width): void {
    $image = @imagecreatefrompng($thumbnail_path);
    if (!$image) {
      return;
    }

    $scaled = imagescale($image, $width);
    if ($scaled) {
      imagepng($scaled, $thumbnail_path);
      imagedestroy($scaled);
    }
    imagedestroy($image);
  }

}
