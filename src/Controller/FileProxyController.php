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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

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
      return AccessResult::forbidden('Fichier inconnu.')->addCacheTags(['file_list']);
    }
    return $this->albumAccess->fileAccess($file, $account);
  }

  /**
   * Sert le fichier S3 avec support du streaming vidéo (Range/206).
   *
   * @param int $fid
   *   ID du fichier.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Requête (pour l'en-tête Range).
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

    $size = (int) $file->getSize();
    if ($size <= 0) {
      try {
        $stat_size = @filesize($uri);
        if ($stat_size !== FALSE && $stat_size > 0) {
          $size = (int) $stat_size;
        }
      }
      catch (\Throwable $e) {
      }
    }
    $mime = $file->getMimeType() ?: 'application/octet-stream';
    $filename = $file->getFilename() ?: basename($uri);

    // HEAD: headers only, no body, no remote open and no range processing.
    if ($request->isMethod('HEAD')) {
      $head = new StreamedResponse(function () {
      }, 200);
      $head->headers->set('Content-Type', $mime);
      $head->headers->set('Accept-Ranges', 'bytes');
      $head->headers->set('Cache-Control', 'private, max-age=0, must-revalidate');
      if ($size > 0) {
        $head->headers->set('Content-Length', (string) $size);
      }
      return $head;
    }

    // Parse Range: bytes=start-end (un seul intervalle supporté).
    $start = 0;
    $end = $size > 0 ? $size - 1 : NULL;
    $is_partial = FALSE;
    $range_header = $request->headers->get('Range');
    if ($size > 0 && $range_header && preg_match('/bytes\s*=\s*(\d*)-(\d*)/', $range_header, $m)) {
      $req_start = $m[1] === '' ? NULL : (int) $m[1];
      $req_end = $m[2] === '' ? NULL : (int) $m[2];
      if ($req_start === NULL && $req_end !== NULL) {
        // Suffixe : N derniers octets.
        if ($req_end > 0) {
          $start = max(0, $size - $req_end);
          $end = $size - 1;
          $is_partial = TRUE;
        }
      }
      elseif ($req_start !== NULL) {
        $start = $req_start;
        $end = $req_end === NULL ? $size - 1 : min($req_end, $size - 1);
        if ($start < $size && $start <= $end) {
          $is_partial = TRUE;
        }
        else {
          // Intervalle invalide : 416.
          $resp = new StreamedResponse(function () {
          }, 416);
          $resp->headers->set('Content-Range', 'bytes */' . $size);
          $resp->headers->set('Cache-Control', 'private, max-age=0, must-revalidate');
          return $resp;
        }
      }
    }
    $length = ($size > 0 && $end !== NULL) ? ($end - $start + 1) : NULL;

    $handle = @fopen($uri, 'rb');
    if (!$handle) {
      throw new ServiceUnavailableHttpException(NULL, 'Impossible d’ouvrir le fichier distant.');
    }

    if ($is_partial) {
      @fseek($handle, $start);
    }

    $response = new StreamedResponse(function () use ($handle, $length) {
      try {
        if ($length === NULL) {
          fpassthru($handle);
        }
        else {
          $remaining = $length;
          while (!feof($handle) && $remaining > 0) {
            $chunk = fread($handle, min(8192, $remaining));
            if ($chunk === FALSE || $chunk === '') {
              break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
            if (ob_get_level() > 0) {
              @ob_flush();
            }
            flush();
          }
        }
      }
      finally {
        fclose($handle);
      }
    }, $is_partial ? 206 : 200);

    $response->headers->set('Content-Type', $mime);
    $response->headers->set('Accept-Ranges', 'bytes');
    // Fichiers sécurisés : pas de cache partagé.
    $response->headers->set('Cache-Control', 'private, max-age=0, must-revalidate');
    $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
    if ($length !== NULL) {
      $response->headers->set('Content-Length', (string) $length);
    }
    if ($is_partial) {
      $response->headers->set('Content-Range', 'bytes ' . $start . '-' . $end . '/' . $size);
    }
    $disposition = $response->headers->makeDisposition(
      ResponseHeaderBag::DISPOSITION_INLINE,
      $filename,
      preg_replace('/[^\x20-\x7E]/', '_', $filename)
    );
    $response->headers->set('Content-Disposition', $disposition);

    return $response;
  }

}
