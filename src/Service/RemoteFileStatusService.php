<?php

namespace Drupal\media_album_s3\Service;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\s3fs\S3fsServiceInterface;
use Drupal\s3fs\StreamWrapper\S3fsStream;
use Psr\Log\LoggerInterface;

/**
 * Reports the authoritative status of local and S3-backed files.
 *
 * The file_exists() function cannot be trusted for S3-backed schemes
 * (albumav://, public:// or private:// when served by s3fs): the stream
 * wrapper answers from the s3fs metadata cache (s3fs_file table), which
 * is never refreshed for objects uploaded directly to the bucket. Such
 * objects are then reported as missing even though they exist, and
 * objects deleted from the bucket keep being reported as present.
 *
 * This service verifies S3 objects against a real bucket listing
 * (ListObjectsV2); getFileStatus() uses a single HeadObject instead when
 * only one exact file key is in question (duplicate checks). Listings are
 * memoised per directory prefix for the current request, so checking
 * hundreds of files only costs a few API calls. A failed listing is retried a few times for that prefix, then
 * reported as "unknown" (exists = NULL) instead of "missing": callers must
 * never take a destructive decision (deleting a media entity, aborting an
 * export...) on an unknown status.
 */
class RemoteFileStatusService {

  /**
   * Number of listing attempts per prefix before giving up.
   */
  const MAX_LISTING_ATTEMPTS = 3;

  /**
   * Schemes handled by root-level local wrappers when not S3-backed.
   *
   * StreamWrapperManager::getScheme() returns FALSE for plain local paths.
   *
   * @var array<int, string|false|null>
   */
  const LOCAL_SCHEMES = [FALSE, NULL, 'public', 'private', 'temporary', 'file'];

  /**
   * The stream wrapper manager.
   */
  protected StreamWrapperManagerInterface $streamWrapperManager;

  /**
   * The config factory.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The S3fs service.
   */
  protected S3fsServiceInterface $s3fsService;

  /**
   * The logger.
   */
  protected LoggerInterface $logger;

  /**
   * Per-request S3 directory listings, keyed by S3 prefix.
   *
   * Each listing maps object keys to their size in bytes.
   *
   * @var array<string, array<string, int>>
   */
  protected array $s3Listings = [];

  /**
   * Prefixes whose listing failed during this request, keyed by prefix.
   *
   * Remembered so a bucket outage does not trigger a fresh round of
   * retries for every file of the directory; invalidate() clears this.
   *
   * @var array<string, bool>
   */
  protected array $failedPrefixes = [];

  /**
   * Lazily initialised S3 client.
   *
   * @var \Aws\S3\S3Client|null
   */
  protected $s3Client = NULL;

  /**
   * Constructs a RemoteFileStatusService object.
   */
  public function __construct(StreamWrapperManagerInterface $stream_wrapper_manager, ConfigFactoryInterface $config_factory, S3fsServiceInterface $s3fs_service, LoggerInterface $logger) {
    $this->streamWrapperManager = $stream_wrapper_manager;
    $this->configFactory = $config_factory;
    $this->s3fsService = $s3fs_service;
    $this->logger = $logger;
  }

  /**
   * Returns the authoritative status of a file URI.
   *
   * @param string $uri
   *   The file URI (stream wrapper URI or plain local path).
   *
   * @return array{exists: bool|null, size: int, is_directory: bool, known: bool}
   *   - exists: TRUE when the file (or directory) is present, FALSE when it
   *     is authoritatively absent, NULL when the status could not be
   *     determined (e.g. S3 unreachable).
   *   - size: size in bytes (0 for directories and unknown/absent files).
   *   - is_directory: TRUE when the URI denotes a directory.
   *   - known: FALSE when exists is NULL (status unknown).
   */
  public function getStatus(string $uri): array {
    $uri = trim($uri);
    if ($uri === '') {
      return $this->unknownStatus();
    }

    $wrapper = NULL;
    try {
      $wrapper = $this->streamWrapperManager->getViaUri($uri);
    }
    catch (\Throwable $e) {
      $wrapper = NULL;
    }

    if ($wrapper instanceof S3fsStream) {
      return $this->getS3Status($uri);
    }

    $scheme = StreamWrapperManager::getScheme($uri);
    if (in_array($scheme, self::LOCAL_SCHEMES, TRUE)) {
      return $this->getLocalStatus($uri);
    }

    // A non-local scheme whose wrapper is not S3-backed (or could not be
    // resolved): probe it through PHP's wrapper-aware functions, but never
    // claim "missing" on failure — the status stays unknown so destructive
    // callers remain safe.
    if ($wrapper === NULL) {
      return $this->unknownStatus();
    }
    try {
      return $this->getLocalStatus($uri);
    }
    catch (\Throwable $e) {
      return $this->unknownStatus();
    }
  }

  /**
   * Returns the status of one exact file URI, without listing its folder.
   *
   * For S3-backed files a HeadObject answers for the exact key in a single
   * cheap API call, which is enough for callers that only need to know
   * whether one candidate file is already present (duplicate checks).
   * A 404 is authoritative ("absent"); any other failure (permissions,
   * transport, unsupported operation) falls back to the listing-based
   * getStatus() so the previous behaviour is preserved.
   *
   * @param string $uri
   *   The file URI.
   *
   * @return array{exists: bool|null, size: int, is_directory: bool, known: bool}
   *   The status, in the same shape as getStatus().
   */
  public function getFileStatus(string $uri): array {
    $uri = trim($uri);
    // Directories have no exact object key: keep the listing-based logic.
    if ($uri === '' || str_ends_with($uri, '/')) {
      return $this->getStatus($uri);
    }

    try {
      $wrapper = $this->streamWrapperManager->getViaUri($uri);
    }
    catch (\Throwable $e) {
      $wrapper = NULL;
    }
    if (!$wrapper instanceof S3fsStream) {
      return $this->getStatus($uri);
    }

    $key = $this->getS3Key($uri);
    if ($key === NULL || $key === '') {
      return $this->unknownStatus();
    }

    try {
      $result = $this->getS3Client()->headObject([
        'Bucket' => $this->configFactory->get('s3fs.settings')->get('bucket'),
        'Key' => $key,
      ]);
      return [
        'exists' => TRUE,
        'size' => (int) ($result['ContentLength'] ?? 0),
        'is_directory' => FALSE,
        'known' => TRUE,
      ];
    }
    catch (\Throwable $e) {
      if ($e instanceof S3Exception && $e->getStatusCode() === 404) {
        return [
          'exists' => FALSE,
          'size' => 0,
          'is_directory' => FALSE,
          'known' => TRUE,
        ];
      }
      return $this->getS3Status($uri);
    }
  }

  /**
   * Returns TRUE only when the URI is known to exist.
   *
   * @param string $uri
   *   The file URI.
   */
  public function exists(string $uri): bool {
    return $this->getStatus($uri)['exists'] === TRUE;
  }

  /**
   * Returns TRUE only when the URI is known to be absent.
   *
   * This is the only safe predicate before deleting the entity that
   * references the file: an unknown status returns FALSE.
   *
   * @param string $uri
   *   The file URI.
   */
  public function isKnownMissing(string $uri): bool {
    return $this->getStatus($uri)['exists'] === FALSE;
  }

  /**
   * Returns TRUE when the URI is handled by an S3-backed stream wrapper.
   */
  public function isS3Uri(string $uri): bool {
    try {
      $wrapper = $this->streamWrapperManager->getViaUri($uri);
    }
    catch (\Throwable $e) {
      return FALSE;
    }
    return $wrapper instanceof S3fsStream;
  }

  /**
   * Computes the S3 object key for a URI (mirrors S3fsStream logic).
   */
  public function getS3Key(string $uri): ?string {
    $scheme = StreamWrapperManager::getScheme($uri);
    $target = StreamWrapperManager::getTarget($uri);
    if ($target === FALSE) {
      return NULL;
    }
    $target = ltrim((string) $target, '/');
    $config = $this->configFactory->get('s3fs.settings');

    if ($scheme === 'public') {
      $target = trim((string) $config->get('public_folder'), '/') . '/' . $target;
    }
    elseif ($scheme === 'private') {
      $target = trim((string) $config->get('private_folder'), '/') . '/' . $target;
    }
    elseif ($scheme === 'albumav') {
      $prefix = trim((string) Settings::get('media_album_s3.key_prefix', ''), '/');
      if ($prefix !== '') {
        $target = $prefix . '/' . $target;
      }
    }

    $root = trim((string) $config->get('root_folder'), '/');
    if ($root !== '') {
      $target = $root . '/' . $target;
    }

    return trim($target, '/') === '' ? NULL : $target;
  }

  /**
   * Drops memoised listings so the next check hits the bucket again.
   *
   * Call this after uploading or deleting objects when a fresh status is
   * needed within the same request (batch operations, repair forms...).
   *
   * @param string|null $uri
   *   When given, only the listing of this URI's directory is dropped;
   *   otherwise every memoised listing is dropped.
   */
  public function invalidate(?string $uri = NULL): void {
    if ($uri === NULL || $uri === '') {
      $this->s3Listings = [];
      $this->failedPrefixes = [];
      return;
    }
    $key = $this->getS3Key($uri);
    if ($key === NULL || $key === '') {
      return;
    }
    $prefix = $this->listPrefixForKey($key);
    unset($this->s3Listings[$prefix], $this->failedPrefixes[$prefix]);
  }

  /**
   * Returns the unknown status array.
   *
   * @return array{exists: null, size: int, is_directory: bool, known: bool}
   *   The unknown status.
   */
  protected function unknownStatus(): array {
    return [
      'exists' => NULL,
      'size' => 0,
      'is_directory' => FALSE,
      'known' => FALSE,
    ];
  }

  /**
   * Returns the status of a local (or locally probed) URI.
   *
   * @return array{exists: bool, size: int, is_directory: bool, known: bool}
   *   The local status.
   */
  protected function getLocalStatus(string $uri): array {
    clearstatcache(TRUE, $uri);
    if (@is_dir($uri)) {
      return [
        'exists' => TRUE,
        'size' => 0,
        'is_directory' => TRUE,
        'known' => TRUE,
      ];
    }
    if (@is_file($uri)) {
      return [
        'exists' => TRUE,
        'size' => (int) @filesize($uri),
        'is_directory' => FALSE,
        'known' => TRUE,
      ];
    }
    if (@file_exists($uri)) {
      return [
        'exists' => TRUE,
        'size' => (int) @filesize($uri),
        'is_directory' => FALSE,
        'known' => TRUE,
      ];
    }
    return [
      'exists' => FALSE,
      'size' => 0,
      'is_directory' => FALSE,
      'known' => TRUE,
    ];
  }

  /**
   * Returns the status of an S3-backed URI against a real bucket listing.
   *
   * @return array{exists: bool|null, size: int, is_directory: bool, known: bool}
   *   The S3 status.
   */
  protected function getS3Status(string $uri): array {
    $key = $this->getS3Key($uri);
    if ($key === NULL || $key === '') {
      return $this->unknownStatus();
    }

    $prefix = $this->listPrefixForKey($key);
    $listing = $this->getListing($prefix);
    if ($listing === NULL) {
      return $this->unknownStatus();
    }

    if (array_key_exists($key, $listing)) {
      // A zero-size object whose key ends with '/' is the conventional
      // directory placeholder used by S3 tooling.
      $is_directory = str_ends_with($key, '/');
      return [
        'exists' => TRUE,
        'size' => $is_directory ? 0 : $listing[$key],
        'is_directory' => $is_directory,
        'known' => TRUE,
      ];
    }

    // Directory without a placeholder object: it exists when the listing
    // holds objects below it. The listing uses the parent prefix, so
    // nested keys are present here.
    $dir_prefix = rtrim($key, '/') . '/';
    foreach (array_keys($listing) as $object_key) {
      if (str_starts_with($object_key, $dir_prefix)) {
        return [
          'exists' => TRUE,
          'size' => 0,
          'is_directory' => TRUE,
          'known' => TRUE,
        ];
      }
    }

    return [
      'exists' => FALSE,
      'size' => 0,
      'is_directory' => FALSE,
      'known' => TRUE,
    ];
  }

  /**
   * Returns the bucket listing for a prefix, from cache or from S3.
   *
   * @return array<string, int>|null
   *   Map of object key to size, or NULL when the listing failed after
   *   retries (status then stays unknown rather than "missing").
   */
  protected function getListing(string $prefix): ?array {
    if (array_key_exists($prefix, $this->s3Listings)) {
      return $this->s3Listings[$prefix];
    }
    if (!empty($this->failedPrefixes[$prefix])) {
      return NULL;
    }

    $last_error = NULL;
    for ($attempt = 1; $attempt <= self::MAX_LISTING_ATTEMPTS; $attempt++) {
      try {
        $listing = $this->listPrefix($prefix);
        $this->s3Listings[$prefix] = $listing;
        return $listing;
      }
      catch (\Throwable $e) {
        $last_error = $e;
        if ($attempt < self::MAX_LISTING_ATTEMPTS) {
          sleep($attempt);
        }
      }
    }

    $this->failedPrefixes[$prefix] = TRUE;
    $this->logger->warning('S3 listing failed for prefix @prefix after @attempts attempts: @message', [
      '@prefix' => $prefix,
      '@attempts' => self::MAX_LISTING_ATTEMPTS,
      '@message' => $last_error ? $last_error->getMessage() : 'unknown error',
    ]);
    return NULL;
  }

  /**
   * Lists every object under a prefix (paginated).
   *
   * @return array<string, int>
   *   Map of object key to size.
   */
  protected function listPrefix(string $prefix): array {
    $client = $this->getS3Client();
    $bucket = $this->configFactory->get('s3fs.settings')->get('bucket');
    $objects = [];
    $token = NULL;
    do {
      $args = [
        'Bucket' => $bucket,
        'Prefix' => $prefix,
        'MaxKeys' => 1000,
      ];
      if ($token) {
        $args['ContinuationToken'] = $token;
      }
      $result = $client->listObjectsV2($args);
      foreach ($result['Contents'] ?? [] as $object) {
        $objects[$object['Key']] = (int) ($object['Size'] ?? 0);
      }
      $token = !empty($result['IsTruncated']) ? ($result['NextContinuationToken'] ?? NULL) : NULL;
    } while ($token);
    return $objects;
  }

  /**
   * Builds the S3 client from the current s3fs configuration.
   */
  protected function getS3Client(): S3Client {
    if ($this->s3Client === NULL) {
      $config = $this->configFactory->get('s3fs.settings');
      $this->s3Client = $this->s3fsService->getAmazonS3Client([
        'bucket' => $config->get('bucket'),
        'region' => $config->get('region'),
        'hostname' => $config->get('hostname'),
        'use_customhost' => $config->get('use_customhost'),
        'use_https' => $config->get('use_https'),
        'use_path_style_endpoint' => $config->get('use_path_style_endpoint'),
        'disable_cert_verify' => $config->get('disable_cert_verify'),
      ]);
    }
    return $this->s3Client;
  }

  /**
   * Returns the listing prefix covering an object key: its parent folder.
   */
  protected function listPrefixForKey(string $key): string {
    $dir = dirname(rtrim($key, '/'));
    return ($dir === '.' || $dir === '/' || $dir === '') ? '' : $dir . '/';
  }

}
