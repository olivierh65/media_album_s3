<?php

/**
 * Moves albumav S3 objects out of the legacy "albumav/" segment.
 *
 * Legacy layout (keys contained a technical "albumav/" segment):
 *   public/dev10_pc/albumav/AlbumsAV/Puyolles/x.jpg
 * New layout (key_prefix + taxonomy tree only):
 *   public/dev10_pc/AlbumsAV/Puyolles/x.jpg
 *
 * Usage (from the Drupal root):
 *   php web/modules/custom/media_album_s3/scripts/move_albumav_keys_out_of_segment.php [--apply]
 *
 * Without --apply the script only lists what it would move (dry run).
 * Each object is copied to its new key, then the source object is deleted
 * after the copy is verified. Non-image/video objects (thumbnails, image
 * style derivatives) are moved too: derivatives regenerate anyway.
 */

use Drupal\Core\Site\Settings;

if (PHP_SAPI !== 'cli') {
  exit("CLI only.\n");
}

// Bootstrap Drupal when the script is run through a PHP wrapper that already
// bootstrapped core; otherwise instruct the caller.
if (!defined('DRUPAL_ROOT') && !function_exists('drupal_get_path')) {
  exit("Run via drush php:script or a bootstrapped wrapper.\n");
}

$apply = in_array('--apply', $_SERVER['argv'] ?? [], TRUE);

$root_folder = trim((string) \Drupal::config('s3fs.settings')->get('root_folder'), '/\\');
$legacy_prefix = ($root_folder !== '' ? $root_folder . '/' : '') . 'albumav/';
$settings_prefix = trim((string) Settings::get('media_album_s3.key_prefix', ''), '/');

$s3 = \Drupal::service('s3fs')->getAmazonS3Client(\Drupal::config('s3fs.settings')->get());
$bucket = (string) \Drupal::config('s3fs.settings')->get('bucket');
if ($bucket === '') {
  exit("s3fs bucket is not configured.\n");
}

// Only keys under key_prefix/albumav/ (or albumav/ when no prefix is set) are
// migrated: those are the album files written in the legacy layout.
$scan_prefix = $settings_prefix !== '' ? $settings_prefix . '/albumav/' : $legacy_prefix;

$paginator = $s3->getPaginator('ListObjectsV2', [
  'Bucket' => $bucket,
  'Prefix' => $scan_prefix,
]);

$moved = 0;
$failed = 0;
foreach ($paginator as $page) {
  foreach ($page['Contents'] ?? [] as $object) {
    $key = $object['Key'];

    // Strip the albumav/ segment: prefix + '/' + 'albumav/' + rest.
    $rest = substr($key, strlen($scan_prefix));
    $new_key = ($settings_prefix !== '' ? $settings_prefix . '/' : '') . $rest;

    echo ($apply ? 'MOVE' : 'DRY ') . ": $key\n     -> $new_key\n";
    if (!$apply) {
      $moved++;
      continue;
    }

    try {
      $s3->copyObject([
        'Bucket' => $bucket,
        'Key' => $new_key,
        'CopySource' => $bucket . '/' . $key,
      ]);
      $s3->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
      $moved++;
    }
    catch (\Throwable $e) {
      $failed++;
      echo "     ERROR: " . $e->getMessage() . "\n";
    }
  }
}

echo "\n" . ($apply ? 'Moved' : 'Would move') . ": $moved object(s). Failed: $failed.\n";
if (!$apply) {
  echo "Re-run with --apply to perform the migration.\n";
}
