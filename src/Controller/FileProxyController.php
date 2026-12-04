<?php

namespace Drupal\media_album_s3\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\media_album_s3\Access\AlbumMediaAccess;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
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

  public function __construct(EntityTypeManagerInterface $entity_type_manager, AlbumMediaAccess $album_access) {
    $this->entityTypeManager = $entity_type_manager;
    $this->albumAccess = $album_access;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('media_album_s3.album_access')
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
      $this->getLogger('media_album_s3')->notice('file_proxy access: fid @fid introuvable (uid @uid).', [
        '@fid' => $fid,
        '@uid' => $account->id(),
      ]);
      return AccessResult::forbidden('Fichier inconnu.')->addCacheTags(['file_list']);
    }
    $result = $this->albumAccess->fileAccess($file, $account);
    $this->getLogger('media_album_s3')->notice('file_proxy access: fid @fid uri @uri uid @uid allowed @allowed.', [
      '@fid' => $fid,
      '@uri' => $file->getFileUri(),
      '@uid' => $account->id(),
      '@allowed' => $result->isAllowed() ? 'yes' : ($result->isForbidden() ? 'no' : 'neutral'),
    ]);
    return $result;
  }

  /**
   * Sert le fichier S3 comme le ferait private:// en natif.
   *
   * Utilise BinaryFileResponse (comme FileDownloadController::download) :
   * le support du streaming vidéo (Range/206, Content-Length, ETag) est
   * géré par Symfony au lieu d'un streaming manuel. Les viewers (fancybox,
   * light-table) reçoivent alors exactement les mêmes en-têtes que pour
   * private:// ou public://.
   *
   * @param int $fid
   *   ID du fichier.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Requête (pour l'en-tête Range, traité par BinaryFileResponse).
   */
  public function serve($fid, Request $request) {
    $logger = $this->getLogger('media_album_s3');
    $logger->notice('file_proxy serve: fid @fid method @method range @range uid @uid.', [
      '@fid' => $fid,
      '@method' => $request->getMethod(),
      '@range' => $request->headers->get('Range') ?? '-',
      '@uid' => $this->currentUser()->id(),
    ]);

    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file) {
      $logger->warning('file_proxy serve: fid @fid introuvable -> 404.', ['@fid' => $fid]);
      throw new NotFoundHttpException();
    }

    // Défense en profondeur (la route a déjà fait le _custom_access).
    if (!$this->albumAccess->canAccessFile($file, $this->currentUser())) {
      $logger->warning('file_proxy serve: acces refuse fid @fid uid @uid -> 403.', [
        '@fid' => $fid,
        '@uid' => $this->currentUser()->id(),
      ]);
      throw new AccessDeniedHttpException();
    }

    $uri = $file->getFileUri();
    if (StreamWrapperManager::getScheme($uri) !== AlbumMediaAccess::SCHEME) {
      $logger->warning('file_proxy serve: scheme inattendu @uri (fid @fid) -> 403.', [
        '@uri' => $uri,
        '@fid' => $fid,
      ]);
      throw new AccessDeniedHttpException('Scheme non sécurisé.');
    }

    $mime = $file->getMimeType() ?: 'application/octet-stream';
    $filename = $file->getFilename() ?: basename($uri);
    $size = (int) $file->getSize();

    // Diagnostic stream : BinaryFileResponse a besoin d'un stream
    // seekable pour le 206. Sur un wrapper S3 distant, is_file/filesize
    // et fseek peuvent mentir ou échouer silencieusement.
    $is_file = is_file($uri);
    $real_size = FALSE;
    $seekable = 'unknown';
    try {
      $stat_size = @filesize($uri);
      $real_size = $stat_size === FALSE ? 'false' : (int) $stat_size;
    }
    catch (\Throwable $e) {
      $real_size = 'exception:' . $e->getMessage();
    }
    try {
      $handle = @fopen($uri, 'rb');
      if ($handle) {
        $meta = stream_get_meta_data($handle);
        $seekable = !empty($meta['seekable']) ? 'yes' : 'no';
        fclose($handle);
      }
      else {
        $seekable = 'fopen-failed';
      }
    }
    catch (\Throwable $e) {
      $seekable = 'exception:' . $e->getMessage();
    }
    $logger->notice('file_proxy serve: fid @fid uri @uri mime @mime size @size is_file @isfile real_size @real seekable @seek.', [
      '@fid' => $fid,
      '@uri' => $uri,
      '@mime' => $mime,
      '@size' => $size,
      '@isfile' => $is_file ? 'yes' : 'no',
      '@real' => is_scalar($real_size) ? (string) $real_size : gettype($real_size),
      '@seek' => $seekable,
    ]);

    // Sonde : lit le stream comme le fera l'envoi, pour vérifier que les
    // lectures à offset (Range) fonctionnent vraiment sur ce wrapper.
    $probe = 'unread';
    try {
      $handle = @fopen($uri, 'rb');
      if ($handle) {
        $range_header = $request->headers->get('Range') ?? '';
        $offset = 0;
        if (preg_match('/bytes\s*=\s*(\d+)-/', $range_header, $m)) {
          $offset = (int) $m[1];
        }
        $seek_ok = (@fseek($handle, $offset) === 0) ? 'yes' : 'no';
        $chunk = @fread($handle, 32);
        $probe = 'seek=' . $seek_ok . ' bytes=' . (is_string($chunk) ? strlen($chunk) : 'false');
        fclose($handle);
      }
      else {
        $probe = 'fopen-failed';
      }
    }
    catch (\Throwable $e) {
      $probe = 'exception:' . substr($e->getMessage(), 0, 120);
    }
    $logger->notice('file_proxy serve: fid @fid probe @probe.', [
      '@fid' => $fid,
      '@probe' => $probe,
    ]);

    // Comme FileDownloadController : BinaryFileResponse gère Range/206,
    // Content-Length et le streaming. $public = FALSE pour préserver nos
    // en-têtes (fichiers sécurisés : pas de cache partagé).
    $response = new BinaryFileResponse($uri, 200, [
      'Content-Type' => $mime,
      'Accept-Ranges' => 'bytes',
      'Cache-Control' => 'private, max-age=0, must-revalidate',
      'X-Robots-Tag' => 'noindex, nofollow',
    ], FALSE);
    $response->setContentDisposition(
      ResponseHeaderBag::DISPOSITION_INLINE,
      $filename,
      preg_replace('/[^\x20-\x7E]/', '_', $filename)
    );

    // Diagnostic temporaire : calcule la réponse comme le fera l'envoi
    // (prepare() traite le Range) et journalise statut + en-têtes réels.
    $response->prepare($request);
    $logger->notice('file_proxy serve: fid @fid response status @status length @len range @cr type @ct.', [
      '@fid' => $fid,
      '@status' => $response->getStatusCode(),
      '@len' => $response->headers->get('Content-Length') ?? '-',
      '@cr' => $response->headers->get('Content-Range') ?? '-',
      '@ct' => $response->headers->get('Content-Type') ?? '-',
    ]);

    return $response;
  }

}
