<?php

namespace Drupal\media_album_s3\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\media_album_s3\Access\AlbumMediaAccess;
use Drupal\media_album_s3\Service\PresignedUrlGenerator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Proxy sécurisé des fichiers albumav:// stockés sur S3.
 *
 * L'accès est vérifié sur le média (field_media_album_av_photo /
 * field_media_album_av_video -> file) PUIS sur le node contenant le média
 * (field_media_album_av_media -> media). Voir AlbumMediaAccess.
 */
class FileProxyController extends ControllerBase {

  /**
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * @var \Drupal\media_album_s3\Access\AlbumMediaAccess
   */
  protected $albumAccess;

  /**
   * @var \Drupal\media_album_s3\Service\PresignedUrlGenerator
   */
  protected $presignedUrlGenerator;

  public function __construct(EntityTypeManagerInterface $entity_type_manager, AlbumMediaAccess $album_access, PresignedUrlGenerator $presigned_url_generator) {
    $this->entityTypeManager = $entity_type_manager;
    $this->albumAccess = $album_access;
    $this->presignedUrlGenerator = $presigned_url_generator;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('media_album_s3.album_access'),
      $container->get('media_album_s3.presigned_url_generator')
    );
  }

  /**
   * Contrôle d'accès de la route (requirements _custom_access).
   *
   * @param int $fid
   *   ID du fichier.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Utilisateur courant (injecté par le routeur).
   */
  public function access($fid, AccountInterface $account): AccessResultInterface {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file) {
      // Fichier inconnu : 404 côté serve(), ici neutre pour laisser passer
      // vers le 404 (évite de cacher un 403 sur un fid inexistant).
      return AccessResult::forbidden('Fichier inconnu.')->addCacheTags(['file_list']);
    }
    return $this->albumAccess->fileAccess($file, $account);
  }

  /**
   * Sert le fichier S3 comme le ferait private:// en natif.
   *
   * ARCHITECTURE (analyse fine) :
   * - Le wrapper s3fs (Aws\S3\StreamWrapper) ouvre TOUJOURS un range de
   *   128 Mo côté S3 (ChunkedReader.openRange), quel que soit le fread()
   *   demandé. fclose() ne coupe pas la requête HTTP sous-jacente.
   * - Le stockage ht2-storage (rclone) répond au Range demandé, mais le
   *   wrapper PHP consomme le flux par chunks de 1 Mo jusqu'à $length.
   * - Pour un fichier de 107 Mo < 128 Mo : UN SEUL GET S3 suffit, le wrapper
   *   lit tout même si on ne veut que 8 Mo. D'où "fichier entier lu".
   * - Le "connection reset by peer" vient du fclose() brutal pendant que S3
   *   envoie encore → S3 coupe, le wrapper rouvre → boucle.
   *
   * SOLUTION côté proxy (profite à TOUS les appels) :
   * 1. sample() : requête S3 DIRECTE avec Range explicite (pas de wrapper),
   *    UNE seule requête, exactement N octets. Utilisé par rescan/ffprobe.
   * 2. serve() : pour les petits Ranges (< 64 Mo), requête S3 directe aussi
   *    (pas de wrapper, pas de 128 Mo). Pour les gros Ranges (streaming
   *    vidéo), StreamedResponse via wrapper (le 128 Mo est alors pertinent).
   * 3. HEAD : pas de corps, juste les métadonnées (taille, type).
   *
   * @param int $fid
   *   ID du fichier.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Requête (pour l'en-tête Range, traité par BinaryFileResponse).
   */
  public function serve($fid, Request $request) {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file) {
      throw new NotFoundHttpException();
    }

    // Défense en profondeur (la route a déjà fait le _custom_access).
    if (!$this->albumAccess->canAccessFile($file, $this->currentUser())) {
      throw new AccessDeniedHttpException();
    }

    $uri = $file->getFileUri();
    if (StreamWrapperManager::getScheme($uri) !== AlbumMediaAccess::SCHEME) {
      throw new AccessDeniedHttpException('Scheme non sécurisé.');
    }

    $mime = $file->getMimeType() ?: 'application/octet-stream';
    $filename = $file->getFilename() ?: basename($uri);

    $album_log = \Drupal::hasService('media_album_av_common.album_logger')
      ? \Drupal::service('media_album_av_common.album_logger')
      : NULL;
    $proxy_debug = function (string $msg, array $ctx = []) use ($album_log): void {
      if ($album_log) {
        $album_log->debug('media_album_s3', $msg, $ctx);
      }
      else {
        \Drupal::logger('media_album_s3')->debug($msg, $ctx);
      }
    };
    $proxy_warn = function (string $msg, array $ctx = []) use ($album_log): void {
      if ($album_log) {
        $album_log->warning('media_album_s3', $msg, $ctx);
      }
      else {
        \Drupal::logger('media_album_s3')->warning($msg, $ctx);
      }
    };

    // Chronométrage détaillé pour diagnostiquer les lenteurs (2s/chunk).
    $t_proxy = microtime(TRUE);
    $proxy_debug('PROXY_TIMING fid=@fid etape=debut t=@t0', [
      '@fid' => $fid,
      '@t0' => number_format($t_proxy, 6),
    ]);

    // Le proxy sert TOUJOURS les données côté serveur (requête S3 directe
    // via readRange() pour les petits Ranges, ou StreamedResponse via le
    // wrapper albumav:// pour les gros Ranges / streaming vidéo). Plus de
    // redirection 302 vers une URL S3 présignée : le bucket privé n'est pas
    // accessible depuis les postes clients, seul le serveur peut joindre S3.
    // Les en-têtes Range/206 sont respectés ci-dessous pour le seek/seek-bar
    // du lecteur vidéo.

    // Cache navigateur : les fichiers sont immuables (fid stable, contenu
    // remplacé seulement par remux/ré-encodage qui change la taille). On
    // autorise le cache privé avec ETag + Last-Modified pour que le
    // navigateur rejoue la vidéo depuis son cache au lieu de re-télécharger.
    //
    // NOTE : BinaryFileResponse ne sait PAS lire albumav:// (wrapper S3 :
    // fopen() retourne false -> feof(false)). On sert donc le flux via
    // StreamedResponse en lisant l'URI stockée en base (albumav://) par
    // morceaux, avec support Range/206 manuel.
    $is_video = str_starts_with($mime, 'video/');
    $size = (int) $file->getSize();
    $etag = md5($fid . '-' . $size . '-' . $file->getChangedTime());
    $last_modified = \DateTime::createFromImmutable($file->getChangedTime() ? (new \DateTimeImmutable())->setTimestamp($file->getChangedTime()) : new \DateTimeImmutable());

    // Cache navigateur renforcé : les fichiers sont immuables (fid stable,
    // contenu remplacé seulement par remux/ré-encodage qui change la taille
    // et donc l'ETag). Cache privé long (1 an) avec re-validation via
    // ETag/Last-Modified (304).
    $cache_control = 'private, max-age=31536000, must-revalidate';

    // Requête conditionnelle : 304 si le navigateur a déjà la version.
    $if_none_match = trim($request->headers->get('If-None-Match', ''));
    if ($if_none_match !== '' && trim($if_none_match, '"') === $etag) {
      $not_modified = new Response('', 304, [
        'ETag' => '"' . $etag . '"',
        'Cache-Control' => $cache_control,
      ]);
      $not_modified->setLastModified($last_modified);
      return $not_modified;
    }

    // If-Range : le navigateur ne veut le range que si le document n'a pas
    // changé depuis sa mise en cache (comparaison par ETag ou par
    // Last-Modified). Sinon on renvoie le document entier (200) et on
    // ignore le Range.
    $if_range = trim($request->headers->get('If-Range', ''));
    $if_range_match = FALSE;
    if ($if_range !== '') {
      if ($if_range[0] === '"') {
        // Comparaison ETag (avec ou sans guillemets autour).
        $if_range_etag = trim($if_range, '"');
        $if_range_match = ($if_range_etag === $etag);
      }
      else {
        // Comparaison date Last-Modified (RFC 7231).
        $if_range_date = \DateTime::createFromFormat(\DateTime::RFC7231, $if_range);
        if ($if_range_date !== FALSE) {
          $if_range_match = ($if_range_date->getTimestamp() === $last_modified->getTimestamp());
        }
      }
    }

    // Parse Range: bytes=start-end (un seul intervalle supporté).
    $range_start = 0;
    $range_end = $size - 1;
    $is_partial = FALSE;
    $range_header = $request->headers->get('Range', '');
    $proxy_debug('PROXY serve fid=@fid uri=@uri size=@size range_header="@rh" if_range="@ir"', [
      '@fid' => $fid,
      '@uri' => $uri,
      '@size' => $size,
      '@rh' => $range_header,
      '@ir' => $if_range,
    ]);
    if ($size > 0 && preg_match('/bytes=(\d*)-(\d*)/', $range_header, $m)) {
      if ($if_range !== '' && !$if_range_match) {
        // Document modifié depuis la version en cache : ignorer le Range,
        // servir le document entier (200).
        $is_partial = FALSE;
        $range_start = 0;
        $range_end = $size - 1;
        $range_header = '';
      }
      else {
        $is_partial = TRUE;
        if ($m[1] !== '') {
          $range_start = (int) $m[1];
        }
        if ($m[2] !== '') {
          $range_end = (int) $m[2];
        }
        // Suffixe : bytes=-N (N derniers octets).
        if ($m[1] === '' && $m[2] !== '') {
          $range_start = max(0, $size - (int) $m[2]);
          $range_end = $size - 1;
        }
        $range_start = max(0, min($range_start, $size - 1));
        $range_end = max($range_start, min($range_end, $size - 1));
      }
    }
    $length = $size > 0 ? ($range_end - $range_start + 1) : 0;
    $proxy_debug('PROXY computed fid=@fid start=@s end=@e length=@l partial=@p', [
      '@fid' => $fid,
      '@s' => $range_start,
      '@e' => $range_end,
      '@l' => $length,
      '@p' => $is_partial ? 'yes' : 'no',
    ]);
    $proxy_debug('PROXY_TIMING fid=@fid etape=apres_calcul_range dt=@dt ms', [
      '@fid' => $fid,
      '@dt' => number_format((microtime(TRUE) - $t_proxy) * 1000, 2),
    ]);

    $safe_filename = preg_replace('/[^\x20-\x7E]/', '_', $filename);
    $headers = [
      'Content-Type' => $mime,
      'Accept-Ranges' => 'bytes',
      'Cache-Control' => $cache_control,
      'X-Robots-Tag' => 'noindex, nofollow',
      'ETag' => '"' . $etag . '"',
      'Last-Modified' => $last_modified->format(\DateTime::RFC7231),
      'Content-Length' => (string) $length,
      'Content-Disposition' => ResponseHeaderBag::DISPOSITION_INLINE . '; filename="' . $safe_filename . '"',
    ];
    if ($is_partial) {
      $headers['Content-Range'] = 'bytes ' . $range_start . '-' . $range_end . '/' . $size;
    }

    // Petits Ranges (< 8 Mo) : requête S3 DIRECTE avec Range explicite.
    // Évite le ChunkedReader 128 Mo du wrapper (qui télécharge le fichier
    // entier même pour 8 Mo demandés). Le navigateur/player reçoit exactement
    // $length octets, en UNE requête. Profite à tous : rescan, ffprobe,
    // posters, débuts de lecture.
    //
    // Le seuil est volontairement bas (8 Mo) : au-delà, le streaming
    // S3 par chunks (voir readRangeStream()) envoie le premier octet
    // au navigateur sans attendre le téléchargement complet du range.
    // Gros Ranges (streaming vidéo) : StreamedResponse via wrapper (le
    // range 128 Mo est alors adapté au streaming continu).
    $direct_threshold = 8 * 1024 * 1024;
    if ($length > 0 && $length <= $direct_threshold) {
      $proxy_debug('PROXY direct S3 fid=@fid range=bytes=@s-@e', [
        '@fid' => $fid,
        '@s' => $range_start,
        '@e' => $range_end,
      ]);
      $t_s3 = microtime(TRUE);
      $stream = $this->presignedUrlGenerator->readRangeStream($uri, $range_start, $range_end);
      $proxy_debug('PROXY_TIMING fid=@fid etape=readRangeStream_s3 dt=@dt ms', [
        '@fid' => $fid,
        '@dt' => number_format((microtime(TRUE) - $t_s3) * 1000, 2),
      ]);
      if ($stream !== FALSE) {
        $response = new StreamedResponse(function () use ($stream, $fid, $proxy_debug, $t_s3, $t_proxy, $is_partial, $headers) {
          $total = 0;
          foreach ($stream as $chunk) {
            echo $chunk;
            flush();
            $total += strlen($chunk);
          }
          $proxy_debug('PROXY direct OK fid=@fid streamed=@n bytes (attendus @l)', [
            '@fid' => $fid,
            '@n' => $total,
            '@l' => $length,
          ]);
          $proxy_debug('PROXY_TIMING fid=@fid etape=retour_reponse dt=@dt ms', [
            '@fid' => $fid,
            '@dt' => number_format((microtime(TRUE) - $t_proxy) * 1000, 2),
          ]);
        }, $is_partial ? 206 : 200, $headers);
        $response->setLastModified($last_modified);
        return $response;
      }
      $proxy_warn('PROXY direct FAILED fid=@fid, fallback wrapper', ['@fid' => $fid]);
      // Fallback : StreamedResponse via wrapper ci-dessous.
    }

    $response = new StreamedResponse(function () use ($uri, $range_start, $length, $fid, $proxy_debug, $t_proxy) {
      // Lecture homogène via le stream wrapper (tous schemes) : le wrapper
      // S3 (ChunkedReader) gère le Range côté S3, PHP ne fait que relayer.
      // Limite stricte à $length pour ne jamais télécharger au-delà du
      // Range demandé.
      $t_wrap = microtime(TRUE);
      $proxy_debug('PROXY wrapper fid=@fid start=@s length=@l t_debut=@t dt=@dt ms', [
        '@fid' => $fid,
        '@s' => $range_start,
        '@l' => $length,
        '@t' => number_format($t_wrap, 6),
        '@dt' => number_format(($t_wrap - $t_proxy) * 1000, 2),
      ]);
      $fh = @fopen($uri, 'rb');
      $t_fopen = microtime(TRUE);
      $proxy_debug('PROXY_TIMING fid=@fid etape=fopen dt=@dt ms', [
        '@fid' => $fid,
        '@dt' => number_format(($t_fopen - $t_wrap) * 1000, 2),
      ]);
      if (!$fh) {
        return;
      }
      if ($range_start > 0 && fseek($fh, $range_start) !== 0) {
        fclose($fh);
        return;
      }
      $remaining = $length;
      $chunk = 8192 * 128;
      $t_loop = microtime(TRUE);
      while ($remaining > 0 && !feof($fh)) {
        $data = fread($fh, (int) min($chunk, $remaining));
        if ($data === FALSE || $data === '') {
          break;
        }
        echo $data;
        flush();
        $remaining -= strlen($data);
      }
      $t_end = microtime(TRUE);
      $proxy_debug('PROXY_TIMING fid=@fid etape=boucle_fread dt=@dt ms remaining=@r', [
        '@fid' => $fid,
        '@dt' => number_format(($t_end - $t_loop) * 1000, 2),
        '@r' => $remaining,
      ]);
      $proxy_debug('PROXY_TIMING fid=@fid etape=fin_wrapper dt=@dt ms', [
        '@fid' => $fid,
        '@dt' => number_format(($t_end - $t_proxy) * 1000, 2),
      ]);
      fclose($fh);
    }, $is_partial ? 206 : 200, $headers);
    $response->setLastModified($last_modified);

    return $response;
  }

  /**
   * Sert les $max_bytes premiers octets d'un fichier (échantillon).
   *
   * Route : GET /media/secure/{fid}/sample/{max_bytes} (même contrôle
   * d'accès que serve()). Le proxy lit le flux via le wrapper et s'arrête
   * strictement à $max_bytes : UNE seule requête S3 avec Range explicite,
   * pas de range de 128 Mo du ChunkedReader. Tous les appelants (rescan,
   * diagnostic, thumbnails) passent par ici → correction globale.
   *
   * @param int $fid
   *   ID du fichier.
   * @param int $max_bytes
   *   Nombre max d'octets (plafonné à 64 Mo).
   */
  public function sample($fid, $max_bytes, Request $request) {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file) {
      throw new NotFoundHttpException();
    }
    if (!$this->albumAccess->canAccessFile($file, $this->currentUser())) {
      throw new AccessDeniedHttpException();
    }
    $uri = $file->getFileUri();
    if (StreamWrapperManager::getScheme($uri) !== AlbumMediaAccess::SCHEME) {
      throw new AccessDeniedHttpException('Scheme non sécurisé.');
    }
    $max_bytes = max(1, min((int) $max_bytes, 64 * 1024 * 1024));
    $mime = $file->getMimeType() ?: 'application/octet-stream';
    $proxy_debug('PROXY sample fid=@fid max=@m', ['@fid' => $fid, '@m' => $max_bytes]);

    // Lecture directe S3 avec Range explicite bytes=0-(N-1) : une seule
    // requête, pas de ChunkedReader 128 Mo.
    $data = $this->presignedUrlGenerator->readRange($uri, 0, $max_bytes - 1);
    if ($data === FALSE) {
      throw new NotFoundHttpException('Échantillon illisible.');
    }
    $proxy_debug('PROXY sample OK fid=@fid returned=@n bytes', ['@fid' => $fid, '@n' => strlen($data)]);
    return new Response($data, 200, [
      'Content-Type' => $mime,
      'Content-Length' => (string) strlen($data),
      'Accept-Ranges' => 'bytes',
      'Cache-Control' => 'private, max-age=3600, must-revalidate',
      'X-Robots-Tag' => 'noindex, nofollow',
    ]);
  }

}
