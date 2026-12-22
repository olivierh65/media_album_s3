<?php

namespace Drupal\media_album_s3\StreamWrapper;

use Drupal\Core\Site\Settings;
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
   * Nom du scheme (aussi utilisé dans les URIs de styles d'image).
   *
   * Ne pas confondre avec le préfixe de clé S3 : voir keyPrefix().
   */
  const SCHEME = 'albumav';

  /**
   * Prefix used by generated thumbnails stored on S3.
   *
   * Kept in sync with DerivativePlacementService::S3_THUMBNAIL_DIRECTORY
   * (media_album_av_common): the wrapper must not depend on that module.
   */
  const THUMBNAIL_DIRECTORY = 'thumbnails';

  /**
   * Returns the S3 key prefix for this scheme.
   *
   * Configured in settings.php with $settings['media_album_s3.key_prefix'].
   * On this instance it is 'public/dev10_pc', because PlaneteHoster only
   * allows "public/" and "private/" at the bucket root:
   *   albumav://AlbumsAV/x -> public/dev10_pc/AlbumsAV/x
   * Empty by default (key then mirrors the taxonomy path under root_folder).
   * Changing it requires moving the existing objects (see
   * scripts/migrate_albumav_key_prefix.php).
   */
  protected static function keyPrefix(): string {
    $prefix = (string) Settings::get('media_album_s3.key_prefix', '');
    return trim($prefix, '/');
  }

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

      // Thumbnails stored on S3 live under the "thumbnails" prefix. Image
      // style derivatives look like:
      // [thumbnails/]styles/{style}/albumav/{source target}.
      $offset = ($parts[0] ?? '') === self::THUMBNAIL_DIRECTORY ? 1 : 0;
      if (($parts[$offset] ?? '') === 'styles' && ($parts[$offset + 2] ?? '') === self::SCHEME) {
        $style = $parts[$offset + 1] ?? '';
        if ($style === '') {
          return '';
        }

        $source_uri = self::SCHEME . '://' . implode('/', array_slice($parts, $offset + 3));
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
          // Delivery routes belong to media_album_av (album access rules):
          // only route names are referenced here, never its classes, so this
          // module stays autonomous. Url::fromRoute() throws when that module
          // is absent, and the catch below returns '' (no external URL).
          return Url::fromRoute(
            'media_album_av.style_proxy',
            ['image_style' => $style, 'fid' => $file->id()],
            ['absolute' => TRUE]
          )->toString();
        }

        return '';
      }

      $file = $this->loadFileByUri($uri);
      if ($file) {
        return Url::fromRoute(
          'media_album_av.file_proxy',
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
   * Mappe albumav://target vers s3://bucket/[root_folder/][key_prefix/]target.
   *
   * Le parent convertit via root_folder + bucket. On réécrit en
   * s3://<key_prefix>/target : la clé S3 est donc key_prefix (ex.
   * public/dev10_pc) suivi de l'arborescence de la taxonomie "directory",
   * sans segment technique supplémentaire (clé finale :
   * public/dev10_pc/AlbumsAV/...).
   *
   * SOURCE UNIQUE DE VÉRITÉ pour la clé S3 : le chemin d'upload direct
   * (S3fsFileSystemD103::putObject()) ne passe PAS par cette méthode, il
   * construit la clé depuis public_folder/private_folder et le hook
   * s3fs_upload_params_alter y ajoute le key_prefix manquant (clé finale :
   * public/dev10_pc/AlbumsAV/...). Pour que le waiter ObjectExists
   * (writeUriToCache) et les lectures de métadonnées vérifient la MÊME clé
   * que l'upload, on délègue ici à la même fonction de préfixage.
   *
   * {@inheritdoc}
   */
  protected function convertUriToKeyedPath($uri, $prepend_bucket = TRUE) {
    $scheme = StreamWrapperManager::getScheme($uri);
    if ($scheme === self::SCHEME) {
      $target = trim((string) StreamWrapperManager::getTarget($uri), '/');
      $target = _media_album_s3_prefix_albumav_key($target);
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
