<?php

namespace Drupal\media_album_s3\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\media_album_s3\StreamWrapper\AlbumsStream;

/**
 * Génère des URLs S3 présignées (GET) pour les objets albumav://.
 *
 * Après contrôle d'accès Drupal, le proxy redirige (302) vers l'URL
 * présignée : le navigateur stream DIRECTEMENT depuis S3 (Range natif,
 * débit S3, pas de re-stream PHP). TTL court (5 min par défaut).
 *
 * IMPORTANT (cache) : une URL présignée contient une signature qui change
 * à chaque génération (X-Amz-Date, X-Amz-Expires, X-Amz-Signature). Le
 * navigateur indexe son cache sur l'URL complète : deux ouvertures
 * successives = deux URLs différentes = re-téléchargement complet.
 * Pour corriger : réutiliser la même URL présignée tant qu'elle est valide
 * (cache statique par URI + TTL), au lieu d'en signer une neuve à chaque
 * requête. Les lectures successives SANS fermer utilisent le buffer mémoire
 * du player (pas de requête), d'où l'impression que "le cache marche" —
 * c'est le player, pas le cache HTTP.
 */
class PresignedUrlGenerator {

  /**
   * URLs présignées déjà générées pendant cette requête + leur expiration.
   *
   * @var array<string, array{url: string, expires: int}>
   */
  protected static array $urlCache = [];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Vérifie (une fois par requête) que le host S3 est joignable.
   *
   * Si le stockage S3 est sur un réseau interne (host:port non exposé aux
   * postes clients), les URLs présignées sont inutilisables : le navigateur
   * reçoit "connexion refusée". Dans ce cas le proxy retombe sur le
   * re-stream PHP (plus lent mais fonctionnel partout).
   */
  public function isReachable(): bool {
    static $reachable = NULL;
    if ($reachable !== NULL) {
      return $reachable;
    }
    $reachable = FALSE;
    try {
      $config = $this->configFactory->get('s3fs.settings')->get() ?: [];
      /** @var \Drupal\s3fs\S3fsService $s3fs */
      $s3fs = \Drupal::service('s3fs');
      $client = $s3fs->getAmazonS3Client($config);
      $endpoint = (string) $client->getEndpoint();
      if ($endpoint === '') {
        return $reachable;
      }
      $parts = parse_url($endpoint);
      $host = $parts['host'] ?? '';
      $port = $parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80);
      if ($host === '') {
        return $reachable;
      }
      $fp = @fsockopen($host, (int) $port, $errno, $errstr, 3);
      if ($fp) {
        fclose($fp);
        $reachable = TRUE;
      }
    }
    catch (\Throwable) {
    }
    return $reachable;
  }

  /**
   * Construit une URL présignée pour un URI albumav://.
   *
   * @param string $uri
   *   URI albumav:// de l'objet.
   * @param int $ttl
   *   Durée de validité en secondes (défaut 300).
   * @param string|null $filename
   *   Nom de fichier pour Content-Disposition (inline).
   *
   * @return string|null
   *   URL présignée, ou NULL si indisponible.
   */
  public function presign(string $uri, int $ttl = 300, ?string $filename = NULL): ?string {
    if (StreamWrapperManager::getScheme($uri) !== AlbumsStream::SCHEME) {
      return NULL;
    }
    $ttl = max(60, $ttl);
    // Réutilise l'URL déjà signée si elle reste valide (marge 30 s) :
    // même URL = le navigateur peut servir son cache HTTP au lieu de
    // re-télécharger à chaque réouverture de l'album.
    $cache_key = $uri . '|' . ($filename ?? '');
    $now = time();
    if (isset(self::$urlCache[$cache_key]) && self::$urlCache[$cache_key]['expires'] > $now + 30) {
      return self::$urlCache[$cache_key]['url'];
    }
    try {
      $config = $this->configFactory->get('s3fs.settings')->get() ?: [];
      /** @var \Drupal\s3fs\S3fsService $s3fs */
      $s3fs = \Drupal::service('s3fs');
      $client = $s3fs->getAmazonS3Client($config);
      $bucket = $config['bucket'] ?? '';
      if (!$bucket) {
        return NULL;
      }
      $key = $this->uriToKey($uri, $config);
      if ($key === NULL) {
        return NULL;
      }
      $args = ['Bucket' => $bucket, 'Key' => $key];
      if ($filename !== NULL && $filename !== '') {
        $safe = preg_replace('/[^\x20-\x7E]/', '_', $filename);
        $args['ResponseContentDisposition'] = 'inline; filename="' . $safe . '"';
      }
      $command = $client->getCommand('GetObject', $args);
      $request = $client->createPresignedRequest($command, '+' . max(60, $ttl) . ' seconds');
      $url = (string) $request->getUri();
      self::$urlCache[$cache_key] = ['url' => $url, 'expires' => $now + $ttl];
      return $url;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Lit un intervalle d'octets d'un objet albumav:// (Range S3 direct).
   *
   * UNE seule requête GetObject avec Range: bytes=start-end — pas de
   * ChunkedReader 128 Mo, pas de téléchargement complet. Utilisé par le
   * proxy (route sample) et par les traitements serveur (rescan, ffprobe).
   *
   * @return string|false
   *   Les données, ou FALSE en cas d'échec.
   */
  public function readRange(string $uri, int $start, int $end): string|false {
    $log = \Drupal::hasService('media_album_av_common.album_logger')
      ? \Drupal::service('media_album_av_common.album_logger')
      : NULL;
    $debug = static function (string $msg, array $ctx = []) use ($log): void {
      if ($log) {
        $log->debug('media_album_s3', $msg, $ctx);
      }
      else {
        \Drupal::logger('media_album_s3')->debug($msg, $ctx);
      }
    };
    $warn = static function (string $msg, array $ctx = []) use ($log): void {
      if ($log) {
        $log->warning('media_album_s3', $msg, $ctx);
      }
      else {
        \Drupal::logger('media_album_s3')->warning($msg, $ctx);
      }
    };
    if (StreamWrapperManager::getScheme($uri) !== AlbumsStream::SCHEME) {
      $warn('READRANGE wrong scheme @uri', ['@uri' => $uri]);
      return FALSE;
    }
    if ($start < 0 || $end < $start) {
      $warn('READRANGE invalid @s-@e', ['@s' => $start, '@e' => $end]);
      return FALSE;
    }
    $debug('READRANGE request @uri bytes=@s-@e', ['@uri' => $uri, '@s' => $start, '@e' => $end]);
    $t_r0 = microtime(TRUE);
    try {
      $config = $this->configFactory->get('s3fs.settings')->get() ?: [];
      /** @var \Drupal\s3fs\S3fsService $s3fs */
      $s3fs = \Drupal::service('s3fs');
      $t_client = microtime(TRUE);
      $client = $s3fs->getAmazonS3Client($config);
      $debug('READRANGE_TIMING @uri etape=get_client dt=@dt ms', [
        '@uri' => $uri,
        '@dt' => number_format(($t_client - $t_r0) * 1000, 2),
      ]);
      $bucket = $config['bucket'] ?? '';
      if (!$bucket) {
        return FALSE;
      }
      $key = $this->uriToKey($uri, $config);
      if ($key === NULL) {
        return FALSE;
      }
      $t_get = microtime(TRUE);
      $result = $client->getObject([
        'Bucket' => $bucket,
        'Key' => $key,
        'Range' => 'bytes=' . $start . '-' . $end,
      ]);
      $debug('READRANGE_TIMING @uri etape=getobject dt=@dt ms key=@k', [
        '@uri' => $uri,
        '@dt' => number_format((microtime(TRUE) - $t_get) * 1000, 2),
        '@k' => $key,
      ]);
      $body = (string) $result->get('Body');
      $t_body = microtime(TRUE);
      $debug('READRANGE sent Range=bytes=@s-@e key=@k returned=@n bytes', [
        '@s' => $start,
        '@e' => $end,
        '@k' => $key,
        '@n' => strlen($body),
      ]);
      $debug('READRANGE_TIMING @uri etape=lire_body_total dt=@dt ms', [
        '@uri' => $uri,
        '@dt' => number_format(($t_body - $t_r0) * 1000, 2),
      ]);
      return $body !== '' ? $body : FALSE;
    }
    catch (\Throwable $e) {
      $warn('READRANGE failed @uri : @m', ['@uri' => $uri, '@m' => $e->getMessage()]);
      return FALSE;
    }
  }

  /**
   * Lit un intervalle d'octets d'un objet albumav:// par chunks (stream).
   *
   * Le corps de la réponse S3 est lu par morceaux de 64 Ko et yielded au
   * fur et à mesure, afin d'envoyer le premier octet au client sans attendre
   * le téléchargement complet du range. Utile pour les petits Ranges (< 8 Mo)
   * servis par le proxy : le TTFB est fortement réduit car PHP ne bloque pas
   * sur la lecture intégrale du body S3.
   *
   * @return \Generator<string>|false
   *   Un générateur de chunks, ou FALSE en cas d'échec avant le premier yield.
   */
  public function readRangeStream(string $uri, int $start, int $end) {
    $log = \Drupal::hasService('media_album_av_common.album_logger')
      ? \Drupal::service('media_album_av_common.album_logger')
      : NULL;
    $debug = static function (string $msg, array $ctx = []) use ($log): void {
      if ($log) {
        $log->debug('media_album_s3', $msg, $ctx);
      }
      else {
        \Drupal::logger('media_album_s3')->debug($msg, $ctx);
      }
    };
    $warn = static function (string $msg, array $ctx = []) use ($log): void {
      if ($log) {
        $log->warning('media_album_s3', $msg, $ctx);
      }
      else {
        \Drupal::logger('media_album_s3')->warning($msg, $ctx);
      }
    };
    if (StreamWrapperManager::getScheme($uri) !== AlbumsStream::SCHEME) {
      $warn('READRANGESTREAM wrong scheme @uri', ['@uri' => $uri]);
      return FALSE;
    }
    if ($start < 0 || $end < $start) {
      $warn('READRANGESTREAM invalid @s-@e', ['@s' => $start, '@e' => $end]);
      return FALSE;
    }
    $debug('READRANGESTREAM request @uri bytes=@s-@e', ['@uri' => $uri, '@s' => $start, '@e' => $end]);
    try {
      $config = $this->configFactory->get('s3fs.settings')->get() ?: [];
      /** @var \Drupal\s3fs\S3fsService $s3fs */
      $s3fs = \Drupal::service('s3fs');
      $client = $s3fs->getAmazonS3Client($config);
      $bucket = $config['bucket'] ?? '';
      if (!$bucket) {
        return FALSE;
      }
      $key = $this->uriToKey($uri, $config);
      if ($key === NULL) {
        return FALSE;
      }
      $result = $client->getObject([
        'Bucket' => $bucket,
        'Key' => $key,
        'Range' => 'bytes=' . $start . '-' . $end,
      ]);
      $body = $result->get('Body');
      $chunk_size = 64 * 1024;
      while (!$body->eof()) {
        yield $body->read($chunk_size);
      }
      $debug('READRANGESTREAM done @uri bytes=@s-@e key=@k', [
        '@uri' => $uri,
        '@s' => $start,
        '@e' => $end,
        '@k' => $key,
      ]);
    }
    catch (\Throwable $e) {
      $warn('READRANGESTREAM failed @uri : @m', ['@uri' => $uri, '@m' => $e->getMessage()]);
      return FALSE;
    }
  }

  /**
   * Convertit un URI albumav:// en clé S3 (même logique que le wrapper).
   */
  protected function uriToKey(string $uri, array $config): ?string {
    $target = StreamWrapperManager::getTarget($uri);
    if ($target === FALSE || $target === '') {
      return NULL;
    }
    $target = trim((string) $target, '/');
    // Préfixe key_prefix (settings.php), cf. AlbumsStream::convertUriToKeyedPath.
    $prefix = trim((string) Settings::get('media_album_s3.key_prefix', ''), '/');
    if ($prefix !== '') {
      $target = $prefix . '/' . $target;
    }
    $root = trim($config['root_folder'] ?? '', '/');
    if ($root !== '' && $root !== '/') {
      $target = $root . '/' . $target;
    }
    return $target;
  }

}
