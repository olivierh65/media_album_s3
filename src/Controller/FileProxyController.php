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
      return AccessResult::forbidden('Fichier inconnu.')->addCacheTags(['file_list']);
    }
    return $this->albumAccess->fileAccess($file, $account);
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

    return $response;
  }

}
