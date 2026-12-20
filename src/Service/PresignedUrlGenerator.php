<?php

namespace Drupal\media_album_s3\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\media_album_s3\StreamWrapper\AlbumsStream;

/**
 * Lectures S3 directes (GetObject avec Range explicite) pour les objets
 * albumav://.
 *
 * Le bucket S3 privé n'est accessible que depuis le serveur : le proxy
 * Drupal récupère TOUJOURS les données côté serveur (jamais de redirect
 * 302 vers une URL présignée exposée au navigateur) et les renvoie en
 * respectant les en-têtes Range/206.
 */
class PresignedUrlGenerator {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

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
   * ATTENTION : une fonction contenant "yield" retourne TOUJOURS un objet
   * Generator (truthy), même si un "return FALSE" est exécuté avant le
   * premier yield. La validation est donc faite de façon EAGER (avant de
   * créer le générateur) pour que FALSE soit réellement retourné en cas
   * d'échec, et le getObject est exécuté immédiatement avec '@http.stream'.
   *
   * @return \Generator<string>|false
   *   Un générateur de chunks, ou FALSE en cas d'échec (validation, config,
   *   clé ou getObject).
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
      // Exécution EAGER du getObject (avant de créer le générateur) avec
      // streaming HTTP activé : le body n'est PAS bufférisé en mémoire par
      // le SDK, il est lu par chunks de 64 Ko lors de l'itération.
      $result = $client->getObject([
        'Bucket' => $bucket,
        'Key' => $key,
        'Range' => 'bytes=' . $start . '-' . $end,
        '@http' => ['stream' => TRUE],
      ]);
      $body = $result->get('Body');
      $chunk_size = 64 * 1024;
      // Retourne un générateur qui lit le body déjà ouvert. Les erreurs
      // de lecture pendant l'itération sont loggées et interrompent le flux
      // (le contrôleur entoure le foreach d'un try/catch).
      return (function () use ($body, $chunk_size, $debug, $warn, $uri, $start, $end, $key) {
        try {
          while (!$body->eof()) {
            $chunk = $body->read($chunk_size);
            if ($chunk === '') {
              break;
            }
            yield $chunk;
          }
          $debug('READRANGESTREAM done @uri bytes=@s-@e key=@k', [
            '@uri' => $uri,
            '@s' => $start,
            '@e' => $end,
            '@k' => $key,
          ]);
        }
        catch (\Throwable $e) {
          $warn('READRANGESTREAM failed pendant lecture @uri : @m', ['@uri' => $uri, '@m' => $e->getMessage()]);
        }
      })();
    }
    catch (\Throwable $e) {
      $warn('READRANGESTREAM failed @uri : @m', ['@uri' => $uri, '@m' => $e->getMessage()]);
      return FALSE;
    }
  }

  /**
   * Télécharge un objet albumav:// complet vers un fichier local.
   *
   * Stream S3 direct (GetObject sans Range, body lu par chunks) : contourne
   * le cache de métadonnées s3fs, qui peut ignorer un objet présent dans le
   * bucket, et ne charge jamais le fichier entier en mémoire. Utilisé par
   * les traitements différés quand la copie via le wrapper échoue.
   *
   * @return bool
   *   TRUE quand le fichier local a été écrit complètement.
   */
  public function downloadToFile(string $uri, string $dest_path): bool {
    if (StreamWrapperManager::getScheme($uri) !== AlbumsStream::SCHEME) {
      return FALSE;
    }
    $out = NULL;
    $success = FALSE;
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
        '@http' => ['stream' => TRUE],
      ]);
      $body = $result->get('Body');
      $out = @fopen($dest_path, 'wb');
      if (!$out) {
        return FALSE;
      }
      while (!$body->eof()) {
        $chunk = $body->read(1024 * 1024);
        if ($chunk === '') {
          break;
        }
        $offset = 0;
        $length = strlen($chunk);
        while ($offset < $length) {
          $written = fwrite($out, substr($chunk, $offset));
          if ($written === FALSE || $written === 0) {
            return FALSE;
          }
          $offset += $written;
        }
      }
      $success = TRUE;
      return TRUE;
    }
    catch (\Throwable $e) {
      \Drupal::logger('media_album_s3')->warning('downloadToFile failed for @uri: @m', [
        '@uri' => $uri,
        '@m' => $e->getMessage(),
      ]);
      return FALSE;
    }
    finally {
      if (is_resource($out)) {
        fclose($out);
      }
      if (!$success) {
        @unlink($dest_path);
      }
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
