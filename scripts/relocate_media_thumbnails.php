<?php

/**
 * @file
 * Relocates existing media thumbnails to the configured thumbnail storage.
 *
 * Old imports wrote thumbnails next to the source file:
 *   albumav://AlbumsAV/Puyolles/x/thumbnails/thumbnail-123-video.mp4.png
 * They must follow the "Thumbnail storage" setting instead. In local mode:
 *   private://albumav_thumbnails/video/AlbumsAV/Puyolles/x/thumb-123.png
 * In S3 mode:
 *   albumav://thumbnails/video/AlbumsAV/Puyolles/x/thumb-123.png.
 *
 * Usage (from the Drupal root):
 *   drush php:script web/modules/custom/media_album_s3/scripts/\
 *     relocate_media_thumbnails.php
 *   drush php:script web/modules/custom/media_album_s3/scripts/\
 *     relocate_media_thumbnails.php -- --apply
 *   drush php:script web/modules/custom/media_album_s3/scripts/\
 *     relocate_media_thumbnails.php -- --apply --limit=10
 *   drush php:script web/modules/custom/media_album_s3/scripts/\
 *     relocate_media_thumbnails.php -- --cleanup-orphans
 *   drush php:script web/modules/custom/media_album_s3/scripts/\
 *     relocate_media_thumbnails.php -- --apply --cleanup-orphans
 *
 * Without --apply the script only lists what it would move (dry run).
 * The thumbnail content is copied through a local temporary file, the file
 * entity URI is updated, then the old object is deleted.
 *
 * --cleanup-orphans also removes old file entities left under
 * albumav://.../thumbnails/ that are no longer referenced by any media
 * thumbnail and have no file_usage entry.
 */

use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;

if (PHP_SAPI !== 'cli') {
  exit("CLI only.\n");
}

if (!\Drupal::hasService('media_album_s3.thumbnail_storage')) {
  exit("The media_album_s3.thumbnail_storage service is not available.\n");
}

$args = $_SERVER['argv'] ?? [];
$apply = in_array('--apply', $args, TRUE);
$cleanup_orphans = in_array('--cleanup-orphans', $args, TRUE);
$limit = 0;
foreach ($args as $arg) {
  if (str_starts_with($arg, '--limit=')) {
    $limit = max(0, (int) substr($arg, 8));
  }
}

$thumbnail_storage = \Drupal::service('media_album_s3.thumbnail_storage');
$entity_type_manager = \Drupal::entityTypeManager();
$file_system = \Drupal::service('file_system');
$media_storage = $entity_type_manager->getStorage('media');
$file_storage = $entity_type_manager->getStorage('file');

$mids = $media_storage->getQuery()
  ->accessCheck(FALSE)
  ->exists('thumbnail')
  ->sort('mid')
  ->execute();
if ($limit > 0) {
  $mids = array_slice($mids, 0, $limit);
}

$mode = $thumbnail_storage->getMode();
echo ($apply ? 'APPLY' : 'DRY RUN') . " - thumbnail storage: $mode - " . count($mids) . " media to inspect\n";

$moved = 0;
$skipped = 0;
$failed = 0;

foreach ($mids as $mid) {
  $media = $media_storage->load($mid);
  if (!$media || $media->get('thumbnail')->isEmpty()) {
    continue;
  }

  $source_config = $media->getSource()->getConfiguration();
  $source_field = $source_config['source_field'] ?? NULL;
  if (!$source_field || !$media->hasField($source_field) || $media->get($source_field)->isEmpty()) {
    $skipped++;
    continue;
  }

  $source_file = $media->get($source_field)->entity;
  $thumbnail = $media->get('thumbnail')->entity;
  if (!$source_file instanceof FileInterface || !$thumbnail instanceof FileInterface) {
    $skipped++;
    continue;
  }

  // For images the thumbnail often is the source file itself: already handled
  // by the source storage, nothing to relocate.
  if ($source_file->id() === $thumbnail->id()) {
    $skipped++;
    continue;
  }

  $old_uri = $thumbnail->getFileUri();
  $kind = (str_contains($media->bundle(), 'video') || str_starts_with((string) $source_file->getMimeType(), 'video/'))
    ? 'video'
    : 'image';
  $new_uri = $thumbnail_storage->getThumbnailFileUri($source_file->getFileUri(), basename($old_uri), $kind);

  if ($new_uri === $old_uri) {
    $skipped++;
    continue;
  }

  echo ($apply ? 'MOVE ' : 'DRY  ') . "media $mid: $old_uri\n     -> $new_uri\n";

  if (!$apply) {
    $moved++;
    continue;
  }

  if (!file_exists($old_uri)) {
    echo "     ERROR: source file does not exist.\n";
    $failed++;
    continue;
  }

  $temp_uri = NULL;
  try {
    $directory = $file_system->dirname($new_uri);
    $file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $temp_uri = $file_system->tempnam('temporary://', 'albumav_thumb_');
    if (!$temp_uri) {
      throw new \RuntimeException('Could not create a temporary file.');
    }

    $source_handle = @fopen($old_uri, 'rb');
    $temp_handle = @fopen($temp_uri, 'wb');
    if (!$source_handle || !$temp_handle) {
      if ($source_handle) {
        fclose($source_handle);
      }
      if ($temp_handle) {
        fclose($temp_handle);
      }
      throw new \RuntimeException('Could not open source or temporary file.');
    }

    $copied = stream_copy_to_stream($source_handle, $temp_handle);
    fclose($source_handle);
    fclose($temp_handle);
    if ($copied === FALSE) {
      throw new \RuntimeException('Could not copy thumbnail content.');
    }

    $destination_uri = $file_system->getDestinationFilename($new_uri, FileExists::Replace);
    $file_system->move($temp_uri, $destination_uri, FileExists::Replace);
    $temp_uri = NULL;

    if (!file_exists($destination_uri)) {
      throw new \RuntimeException('Destination file is missing after move: ' . $destination_uri);
    }

    $thumbnail->setFileUri($destination_uri);
    $thumbnail->save();

    if (file_exists($old_uri)) {
      $file_system->delete($old_uri);
    }

    $moved++;
  }
  catch (\Throwable $e) {
    $failed++;
    echo '     ERROR: ' . $e->getMessage() . "\n";
  }
  finally {
    if ($temp_uri !== NULL && file_exists($temp_uri)) {
      @$file_system->delete($temp_uri);
    }
  }
}

echo "\n" . ($apply ? 'Moved' : 'Would move') . ": $moved. Already correct/skipped: $skipped. Failed: $failed.\n";

if ($cleanup_orphans) {
  $database = \Drupal::database();
  $orphans = $database->query(
    "SELECT f.fid, f.uri
     FROM {file_managed} f
     LEFT JOIN {media_field_data} m ON m.thumbnail__target_id = f.fid
     LEFT JOIN {media_field_revision} r ON r.thumbnail__target_id = f.fid
     LEFT JOIN {file_usage} u ON u.fid = f.fid
     WHERE f.uri LIKE :p
       AND m.thumbnail__target_id IS NULL
       AND r.thumbnail__target_id IS NULL
     GROUP BY f.fid, f.uri
     HAVING COUNT(u.fid) = 0
     ORDER BY f.fid",
    [':p' => 'albumav://%/thumbnails/%']
  );

  $deleted = 0;
  $orphan_failed = 0;
  foreach ($orphans as $row) {
    echo ($apply ? 'DELETE ' : 'ORPHAN ') . 'fid ' . $row->fid . ': ' . $row->uri . "\n";
    if (!$apply) {
      $deleted++;
      continue;
    }
    try {
      $file = $file_storage->load($row->fid);
      if (!$file instanceof FileInterface) {
        $orphan_failed++;
        continue;
      }
      if (file_exists($row->uri)) {
        $file_system->delete($row->uri);
      }
      $file->delete();
      $deleted++;
    }
    catch (\Throwable $e) {
      $orphan_failed++;
      echo '     ERROR: ' . $e->getMessage() . "\n";
    }
  }
  echo ($apply ? 'Deleted' : 'Would delete') . " orphan thumbnail(s): $deleted. Failed: $orphan_failed.\n";
}

if (!$apply) {
  echo "Re-run with --apply to perform the migration.\n";
}
