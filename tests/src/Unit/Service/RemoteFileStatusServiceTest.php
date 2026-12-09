<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_s3\Unit\Service;

use Aws\S3\S3Client;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\media_album_s3\Service\RemoteFileStatusService;
use Drupal\s3fs\S3fsServiceInterface;
use Drupal\s3fs\StreamWrapper\S3fsStream;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the RemoteFileStatusService.
 *
 * @group media_album_s3
 * @coversDefaultClass \Drupal\media_album_s3\Service\RemoteFileStatusService
 */
class RemoteFileStatusServiceTest extends UnitTestCase {

  /**
   * The stream wrapper manager mock.
   *
   * @var \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $streamWrapperManager;

  /**
   * The S3fs service mock.
   *
   * @var \Drupal\s3fs\S3fsServiceInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $s3fsService;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->streamWrapperManager = $this->createMock(StreamWrapperManagerInterface::class);
    $this->s3fsService = $this->createMock(S3fsServiceInterface::class);

    $config = $this->createMock(Config::class);
    $values = [
      'bucket' => 'test-bucket',
      'region' => 'ht2-storage',
      'hostname' => '',
      'use_customhost' => FALSE,
      'use_https' => TRUE,
      'use_path_style_endpoint' => FALSE,
      'disable_cert_verify' => FALSE,
      'public_folder' => 'public',
      'private_folder' => 'private',
      'root_folder' => '',
    ];
    $config->method('get')->willReturnCallback(static fn ($key) => $values[$key] ?? NULL);

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($config);

    $this->buildService($config_factory);
  }

  /**
   * Builds the service under test with the given config factory.
   */
  protected function buildService(ConfigFactoryInterface $config_factory): RemoteFileStatusService {
    return new RemoteFileStatusService(
      $this->streamWrapperManager,
      $config_factory,
      $this->s3fsService,
      $this->createMock(LoggerInterface::class),
    );
  }

  /**
   * Configures the wrapper manager to resolve albumav:// to an S3 wrapper.
   */
  protected function useS3Wrapper(): void {
    $wrapper = $this->createMock(S3fsStream::class);
    $this->streamWrapperManager->method('getViaUri')->willReturnCallback(
      static fn ($uri) => str_starts_with((string) $uri, 'albumav://') ? $wrapper : NULL,
    );
  }

  /**
   * Builds a mocked S3 client whose listObjectsV2 runs the given callback.
   */
  protected function buildS3Client(callable $list_callback): S3Client {
    $client = $this->getMockBuilder(S3Client::class)
      ->disableOriginalConstructor()
      ->addMethods(['listObjectsV2'])
      ->getMock();
    $client->method('listObjectsV2')->willReturnCallback($list_callback);
    $this->s3fsService->method('getAmazonS3Client')->willReturn($client);
    return $client;
  }

  /**
   * Tests a local file is reported present with its real size.
   *
   * @covers ::getStatus
   * @covers ::exists
   * @covers ::isKnownMissing
   */
  public function testLocalFileStatus(): void {
    $path = tempnam(sys_get_temp_dir(), 'remote_status_');
    file_put_contents($path, 'hello');
    try {
      $service = $this->buildService($this->createMock(ConfigFactoryInterface::class));
      $status = $service->getStatus($path);
      $this->assertTrue($status['known']);
      $this->assertTrue($status['exists']);
      $this->assertSame(5, $status['size']);
      $this->assertFalse($status['is_directory']);
      $this->assertTrue($service->exists($path));
      $this->assertFalse($service->isKnownMissing($path));
    }
    finally {
      if (str_starts_with($path, sys_get_temp_dir())) {
        unlink($path);
      }
    }
  }

  /**
   * Tests a missing local file is authoritatively absent.
   *
   * @covers ::getStatus
   * @covers ::isKnownMissing
   */
  public function testLocalMissingFile(): void {
    $service = $this->buildService($this->createMock(ConfigFactoryInterface::class));
    $status = $service->getStatus('/tmp/remote_status_definitely_missing_xyz');
    $this->assertTrue($status['known']);
    $this->assertFalse($status['exists']);
    $this->assertSame(0, $status['size']);
    $this->assertTrue($service->isKnownMissing('/tmp/remote_status_definitely_missing_xyz'));
  }

  /**
   * Tests a local directory is reported as an existing directory.
   *
   * @covers ::getStatus
   */
  public function testLocalDirectory(): void {
    $dir = sys_get_temp_dir() . '/remote_status_dir_' . bin2hex(random_bytes(4));
    mkdir($dir);
    try {
      $service = $this->buildService($this->createMock(ConfigFactoryInterface::class));
      $status = $service->getStatus($dir);
      $this->assertTrue($status['exists']);
      $this->assertTrue($status['is_directory']);
    }
    finally {
      rmdir($dir);
    }
  }

  /**
   * Tests an unresolved remote scheme stays unknown, never "missing".
   *
   * @covers ::getStatus
   * @covers ::exists
   * @covers ::isKnownMissing
   */
  public function testUnknownForUnresolvedRemoteScheme(): void {
    $this->streamWrapperManager->method('getViaUri')->willReturn(NULL);
    $service = $this->buildService($this->createMock(ConfigFactoryInterface::class));
    $status = $service->getStatus('albumav://Albums/video.mp4');
    $this->assertFalse($status['known']);
    $this->assertNull($status['exists']);
    $this->assertFalse($service->exists('albumav://Albums/video.mp4'));
    $this->assertFalse($service->isKnownMissing('albumav://Albums/video.mp4'));
  }

  /**
   * Tests an S3 object invisible to the s3fs cache is found by listing.
   *
   * @covers ::getStatus
   * @covers ::getS3Key
   */
  public function testS3FileFoundViaListing(): void {
    $this->useS3Wrapper();
    $calls = 0;
    $this->buildS3Client(static function () use (&$calls) {
      $calls++;
      return [
        'Contents' => [
          ['Key' => 'Albums/video.mp4', 'Size' => 12345],
          ['Key' => 'Albums/photo.jpg', 'Size' => 678],
        ],
        'IsTruncated' => FALSE,
      ];
    });

    $service = $this->buildService($this->configFactoryWithS3Values());
    $status = $service->getStatus('albumav://Albums/video.mp4');
    $this->assertTrue($status['known']);
    $this->assertTrue($status['exists']);
    $this->assertSame(12345, $status['size']);

    // A second file of the same directory reuses the memoised listing.
    $status2 = $service->getStatus('albumav://Albums/photo.jpg');
    $this->assertTrue($status2['exists']);
    $this->assertSame(678, $status2['size']);
    $this->assertSame(1, $calls);
  }

  /**
   * Tests an object absent from the bucket listing is known missing.
   *
   * @covers ::getStatus
   * @covers ::isKnownMissing
   */
  public function testS3FileKnownMissing(): void {
    $this->useS3Wrapper();
    $this->buildS3Client(static fn () => [
      'Contents' => [
        ['Key' => 'Albums/other.jpg', 'Size' => 10],
      ],
      'IsTruncated' => FALSE,
    ]);

    $service = $this->buildService($this->configFactoryWithS3Values());
    $status = $service->getStatus('albumav://Albums/video.mp4');
    $this->assertTrue($status['known']);
    $this->assertFalse($status['exists']);
    $this->assertTrue($service->isKnownMissing('albumav://Albums/video.mp4'));
  }

  /**
   * Tests a directory without placeholder object is detected via keys.
   *
   * @covers ::getStatus
   */
  public function testS3DirectoryViaNestedKeys(): void {
    $this->useS3Wrapper();
    $this->buildS3Client(static fn ($args) => [
      'Contents' => $args['Prefix'] === 'Albums/'
        ? [['Key' => 'Albums/2024/photo.jpg', 'Size' => 10]]
        : [],
      'IsTruncated' => FALSE,
    ]);

    $service = $this->buildService($this->configFactoryWithS3Values());
    $status = $service->getStatus('albumav://Albums/2024');
    $this->assertTrue($status['known']);
    $this->assertTrue($status['exists']);
    $this->assertTrue($status['is_directory']);
  }

  /**
   * Tests a failing bucket listing stays unknown (after retries).
   *
   * @covers ::getStatus
   * @covers ::isKnownMissing
   */
  public function testS3FailureIsUnknownNotMissing(): void {
    $this->useS3Wrapper();
    $calls = 0;
    $this->buildS3Client(static function () use (&$calls) {
      $calls++;
      throw new \RuntimeException('rclone proxy unreachable');
    });

    $service = $this->buildService($this->configFactoryWithS3Values());
    $status = $service->getStatus('albumav://Albums/video.mp4');
    $this->assertFalse($status['known']);
    $this->assertNull($status['exists']);
    $this->assertFalse($service->isKnownMissing('albumav://Albums/video.mp4'));
    // Three attempts, then the per-prefix failure is memoised: the second
    // lookup above (isKnownMissing) must not trigger new API calls.
    $this->assertSame(RemoteFileStatusService::MAX_LISTING_ATTEMPTS, $calls);
  }

  /**
   * Tests invalidate() forces a fresh listing.
   *
   * @covers ::invalidate
   */
  public function testInvalidateRefetchesListing(): void {
    $this->useS3Wrapper();
    $calls = 0;
    $this->buildS3Client(static function () use (&$calls) {
      $calls++;
      return [
        'Contents' => [['Key' => 'Albums/video.mp4', 'Size' => 1]],
        'IsTruncated' => FALSE,
      ];
    });

    $service = $this->buildService($this->configFactoryWithS3Values());
    $this->assertTrue($service->exists('albumav://Albums/video.mp4'));
    $this->assertSame(1, $calls);
    $service->invalidate('albumav://Albums/video.mp4');
    $this->assertTrue($service->exists('albumav://Albums/video.mp4'));
    $this->assertSame(2, $calls);
  }

  /**
   * Builds a config factory returning the S3 settings map.
   */
  protected function configFactoryWithS3Values(): ConfigFactoryInterface {
    $config = $this->createMock(Config::class);
    $config->method('get')->willReturnCallback(static fn ($key) => match ($key) {
      'bucket' => 'test-bucket',
      'region' => 'ht2-storage',
      'public_folder' => 'public',
      'private_folder' => 'private',
      default => '',
    });
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);
    return $factory;
  }

}
