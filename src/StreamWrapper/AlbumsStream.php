<?php

namespace Drupal\media_album_s3\StreamWrapper;

use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\Url;
use Drupal\image\Controller\ImageStyleDownloadController;
use Drupal\s3fs\StreamWrapper\S3fsStream;

/**
 * Defines a custom S3 stream wrapper for albums AV.
 *
 * Scheme "albumav://", stockage S3 isolé sous le préfixe "albumav/".
 * Les fichiers sont TOUJOURS privés (ACL private) et servis via le proxy
 * /media/secure/{fid} qui vérifie les droits Drupal (média puis node).
 */
class AlbumsStream extends S3fsStream {

  /**
   * Préfixe S3 dédié à ce scheme (sans slashes).
   */
  const PREFIX = 'albumav';

  /**
   * External URL cache for the current request.
   *
   * @var array
   */
  protected static $externalUrlCache = [];

  /**
   * {@inheritdoc}
   */
  public static function getType() {
    return StreamWrapperInterface::NORMAL;
  }

  /**
   * {@inheritdoc}
   */
  public function getName() {
    return $this->t('Albums (S3)');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('Album AV files stored privately on S3 (served via /media/secure).');
  }

  /**
   * {@inheritdoc}
   *
   * NE JAMAIS exposer l'URL S3 directe : les objets sont privés.
   * On retourne l'URL du proxy Drupal qui contrôle les accès.
   * Si aucun fichier n'existe encore pour cette URI, chaîne vide
   * (plutôt que de fuiter une URL S3 signée ou publique).
   */
  public function getExternalUrl() {
    $uri = $this->uri;
    if (empty($uri)) {
      return '';
    }

    if (isset(self::$externalUrlCache[$uri])) {
      return self::$externalUrlCache[$uri];
    }

    $url = $this->buildExternalUrl($uri);
    // Cache only successful URLs: a file entity may be saved later in the
    // same request.
    if ($url !== '') {
      self::$externalUrlCache[$uri] = $url;
    }

    return $url;
  }

  /**
   * Builds a Drupal proxy URL for an albumav:// URI.
   */
  protected function buildExternalUrl(string $uri): string {
    try {
      $target = StreamWrapperManager::getTarget($uri);
      if ($target === FALSE || $target === '') {
        return '';
      }

      $parts = explode('/', $target);

      // Image style derivatives look like:
      // styles/{style}/albumav/{source target}.
      if (($parts[0] ?? '') === 'styles' && ($parts[2] ?? '') === self::PREFIX) {
        $style = $parts[1] ?? '';
        if ($style === '') {
          return '';
        }

        $source_uri = self::PREFIX . '://' . implode('/', array_slice($parts, 3));
        $file = $this->loadFileByUri($source_uri);

        // Image effects may add a converted extension, for example
        // image.jpg.webp. Try the original URI without that extension.
        if (!$file) {
          $converted_uri = ImageStyleDownloadController::getUriWithoutConvertedExtension($source_uri);
          if ($converted_uri !== $source_uri) {
            $file = $this->loadFileByUri($converted_uri);
          }
        }

        if ($file) {
          return Url::fromRoute(
            'media_album_s3.style_proxy',
            ['image_style' => $style, 'fid' => $file->id()],
            ['absolute' => TRUE]
          )->toString();
        }

        return '';
      }

      $file = $this->loadFileByUri($uri);
      if ($file) {
        return Url::fromRoute(
          'media_album_s3.file_proxy',
          ['fid' => $file->id()],
          ['absolute' => TRUE]
        )->toString();
      }
    }
    catch (\Throwable $e) {
      // Never leak a direct S3 URL if the proxy URL cannot be built.
    }

    return '';
  }

  /**
   * Loads a file entity by URI.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file entity, if any.
   */
  protected function loadFileByUri(string $uri) {
    $files = \Drupal::entityTypeManager()
      ->getStorage('file')
      ->loadByProperties(['uri' => $uri]);

    return $files ? reset($files) : NULL;
  }

  /**
   * Mappe albumav://target vers s3://bucket/[root_folder/]albumav/target.
   *
   * Le parent convertit via root_folder + bucket. On injecte le préfixe
   * AVANT d'appeler le parent en réécrivant en s3://albumav/target.
   *
   * {@inheritdoc}
   */
  protected function convertUriToKeyedPath($uri, $prepend_bucket = TRUE) {
    $scheme = StreamWrapperManager::getScheme($uri);
    if ($scheme === 'albumav') {
      $target = trim((string) StreamWrapperManager::getTarget($uri), '/');
      // Évite le double préfixe (rename, cache, appels répétés).
      if ($target !== '' && $target !== static::PREFIX && strpos($target, static::PREFIX . '/') !== 0) {
        $target = static::PREFIX . '/' . $target;
      }
      $uri = 's3://' . $target;
    }
    return parent::convertUriToKeyedPath($uri, $prepend_bucket);
  }

  /**
   * {@inheritdoc}
   *
   * Le parent passe les objets en 'public-read' dès que le scheme n'est
   * pas 'private' (albumav:// passait donc en public !). On force le mode
   * privé le temps de l'upload.
   */
  public function stream_flush() {
    $prev = $this->uploadAsPrivate;
    $this->uploadAsPrivate = TRUE;
    try {
      return parent::stream_flush();
    }
    finally {
      $this->uploadAsPrivate = $prev;
    }
  }

  /**
   * {@inheritdoc}
   *
   * Même forçage privé que stream_flush() : le parent met 'public-read'
   * quand le scheme de destination n'est pas 'private'.
   */
  public function rename($from_uri, $to_uri) {
    $prev = $this->uploadAsPrivate;
    $this->uploadAsPrivate = TRUE;
    try {
      return parent::rename($from_uri, $to_uri);
    }
    finally {
      $this->uploadAsPrivate = $prev;
    }
  }

}
