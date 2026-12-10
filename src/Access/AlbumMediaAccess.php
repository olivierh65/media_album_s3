<?php

namespace Drupal\media_album_s3\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\file\FileInterface;
use Drupal\media_album_s3\Service\ThumbnailStorage;

/**
 * Vérifie l'accès à un fichier albumav:// via le média puis le node.
 *
 * Règle : accès accordé si l'utilisateur peut voir AU MOINS un média
 * référençant le fichier, OU AU MOINS un node référençant un de ces médias.
 * Les checks utilisent les handlers d'accès Drupal natifs (donc publié /
 * non publié, permissions par bundle, node grants, etc.).
 */
class AlbumMediaAccess {

  /**
   * Scheme géré par ce module.
   */
  const SCHEME = 'albumav';

  /**
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $fieldManager;

  /**
   * The thumbnail storage resolver (generated-thumbnail resolution).
   *
   * @var \Drupal\media_album_s3\Service\ThumbnailStorage|null
   */
  protected $thumbnailStorage;

  public function __construct(EntityTypeManagerInterface $entity_type_manager, EntityFieldManagerInterface $field_manager, ?ThumbnailStorage $thumbnail_storage = NULL) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fieldManager = $field_manager;
    $this->thumbnailStorage = $thumbnail_storage;
  }

  /**
   * Contrôle d'accès combinable (route _custom_access).
   *
   * @param \Drupal\file\FileInterface $file
   *   Fichier demandé.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Utilisateur à tester.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Allowed si média ou node contenant visible, sinon forbidden.
   *   Les dépendances de cache (file, médias, nodes) sont attachées pour
   *   invalider le résultat à la publication / modification.
   */
  public function fileAccess(FileInterface $file, AccountInterface $account): AccessResultInterface {
    return $this->doFileAccess($file, $account, TRUE, FALSE);
  }

  /**
   * Contrôle d'accès pour une vignette locale stockée en private://.
   *
   * Le fichier vignette est référencé par le champ "thumbnail" du média.
   * On applique les mêmes règles média/node, mais sans imposer le schéma
   * albumav:// et en ne considérant que les références "thumbnail".
   */
  public function thumbnailFileAccess(FileInterface $file, AccountInterface $account): AccessResultInterface {
    return $this->doFileAccess($file, $account, FALSE, TRUE);
  }

  /**
   * Contrôle d'accès pour un fichier source local private:// (original).
   *
   * Contrairement à fileAccess(), aucun schéma imposé, et on considère
   * les médias référençant le fichier comme SOURCE (pas seulement comme
   * vignette). Sert au grant hook_file_download des originaux privés
   * (vidéos/images private:// servies via /system/files/…), qui sinon
   * répondent 403 même à un utilisateur autorisé sur l'album.
   */
  public function sourceFileAccess(FileInterface $file, AccountInterface $account): AccessResultInterface {
    return $this->doFileAccess($file, $account, FALSE, FALSE);
  }

  /**
   * Access verdict for a generated video thumbnail identified by URI only.
   *
   * Generated thumbnails may have no file entity (or an entity under the
   * other scheme's URI), so the file_download hook — which only gets the
   * requested URI — resolves the producing medias from the URI alone and
   * then applies the usual media/node rules (unless link-blocked).
   */
  public function generatedThumbnailAccess(string $uri, AccountInterface $account): AccessResultInterface {
    $media_list = $this->findMediaByGeneratedThumbnailUri($uri);
    if ($media_list === []) {
      return AccessResult::neutral()->cachePerUser();
    }
    if ($account->hasPermission('bypass albumav secure access')) {
      $result = AccessResult::allowed()->cachePerPermissions();
      foreach ($media_list as $media) {
        $result->addCacheableDependency($media);
      }
      return $result;
    }
    foreach ($media_list as $media) {
      $access = $media->access('view', $account, TRUE);
      if ($access->isAllowed()) {
        return AccessResult::allowed()
          ->addCacheableDependency($media)
          ->cachePerUser();
      }
    }
    foreach ($media_list as $media) {
      if ($this->isBlockedByAlbumLink((int) $media->id(), $account)) {
        continue;
      }
      foreach ($this->findReferencingNodes((int) $media->id()) as $node) {
        $access = $node->access('view', $account, TRUE);
        if ($access->isAllowed()) {
          return AccessResult::allowed()
            ->addCacheableDependency($media)
            ->addCacheableDependency($node)
            ->cachePerUser();
        }
      }
    }
    $result = AccessResult::forbidden('Aucun média ou album visible pour cette vignette.')
      ->cachePerUser();
    foreach ($media_list as $media) {
      $result->addCacheableDependency($media);
    }
    return $result;
  }

  /**
   * Shared file access logic.
   *
   * @param \Drupal\file\FileInterface $file
   *   Fichier demandé.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Utilisateur à tester.
   * @param bool $enforce_albumav_scheme
   *   TRUE pour n'autoriser que albumav:// (proxy source).
   *   FALSE pour les vignettes locales private://.
   * @param bool $thumbnail_only
   *   TRUE pour ne chercher que les médias dont le champ thumbnail pointe
   *   vers ce fichier (évite d'élargir l'accès aux fichiers sources privés).
   */
  protected function doFileAccess(FileInterface $file, AccountInterface $account, bool $enforce_albumav_scheme, bool $thumbnail_only): AccessResultInterface {
    if ($enforce_albumav_scheme) {
      // Garde-fou : ce proxy ne sert QUE albumav:// (pas de fuite private://).
      $scheme = StreamWrapperManager::getScheme($file->getFileUri());
      if ($scheme !== static::SCHEME) {
        return AccessResult::forbidden('Scheme non géré par le proxy albumav.')
          ->addCacheableDependency($file);
      }
    }

    $bypass = $account->hasPermission('bypass albumav secure access');
    // Le bypass administrateur ne doit pas ouvrir n'importe quel private://
    // via le hook_file_download des vignettes. Pour une vignette, il faut
    // d'abord prouver qu'elle est référencée par un champ thumbnail.
    if ($bypass && !$thumbnail_only) {
      return AccessResult::allowed()->addCacheableDependency($file)->cachePerPermissions();
    }

    $media_list = $thumbnail_only
      ? $this->findReferencingMediaThumbnails((int) $file->id())
      : $this->findReferencingMedia((int) $file->id());

    // Generated video thumbnails (private://albumav_thumbnails/video/...
    // or albumav://thumbnails/video/...) are file entities created by the
    // thumbnail generator/plugin but are NOT referenced by any media
    // "thumbnail" field: album rendering computes their URI from the
    // source video (see ProcessAlbumTrait), and the media thumbnail field
    // keeps the core placeholder. Without this fallback every derivative
    // of such a thumbnail is denied (403 from the image style delivery
    // controller). Resolve the source video by recomputing its
    // deterministic thumbnail URI, then apply the usual media/node rules
    // to the medias referencing that source.
    if ($thumbnail_only && empty($media_list)) {
      $media_list = $this->findMediaByGeneratedThumbnail($file);
    }

    if ($bypass && $media_list) {
      $result = AccessResult::allowed()
        ->addCacheableDependency($file)
        ->cachePerPermissions();
      foreach ($media_list as $media) {
        $result->addCacheableDependency($media);
      }
      return $result;
    }

    // 1) Droit direct sur le média (gère publié, bundle, "view media", etc.).
    foreach ($media_list as $media) {
      $access = $media->access('view', $account, TRUE);
      if ($access->isAllowed()) {
        return AccessResult::allowed()
          ->addCacheableDependency($file)
          ->addCacheableDependency($media)
          ->cachePerUser();
      }
    }

    // 1b) Règles par lien album->média (field_media_album_av_media) :
    // si le média est rattaché à un album avec des restrictions
    // (rôles ou in_album_gallery=0) et que l'utilisateur ne les satisfait
    // pas pour CET album, on ne l'autorise pas via cet album. On continue
    // à chercher : le fichier peut être visible via un autre album.
    $link_blocked_mids = [];
    foreach ($media_list as $media) {
      if ($this->isBlockedByAlbumLink((int) $media->id(), $account)) {
        $link_blocked_mids[(int) $media->id()] = TRUE;
      }
    }

    // 2) Droit sur le node contenant le média (album media_album_av ou autre).
    foreach ($media_list as $media) {
      if (isset($link_blocked_mids[(int) $media->id()])) {
        continue;
      }
      foreach ($this->findReferencingNodes((int) $media->id()) as $node) {
        $access = $node->access('view', $account, TRUE);
        if ($access->isAllowed()) {
          return AccessResult::allowed()
            ->addCacheableDependency($file)
            ->addCacheableDependency($media)
            ->addCacheableDependency($node)
            ->cachePerUser();
        }
      }
    }

    // Refusé : on attache quand même les entités trouvées pour que le
    // cache se réinvalide si un média/node devient visible.
    $result = AccessResult::forbidden('Aucun média ou album visible pour ce fichier.')
      ->addCacheableDependency($file)
      ->cachePerUser();
    foreach ($media_list as $media) {
      $result->addCacheableDependency($media);
      foreach ($this->findReferencingNodes((int) $media->id()) as $node) {
        $result->addCacheableDependency($node);
      }
    }
    return $result;
  }

  /**
   * Version booléenne (usage contrôleur, tests).
   */
  public function canAccessFile(FileInterface $file, AccountInterface $account): bool {
    return $this->fileAccess($file, $account)->isAllowed();
  }

  /**
   * Vérifie si TOUS les liens album->média bloquent cet utilisateur.
   *
   * Retourne TRUE si le média est rattaché à au moins un album via
   * field_media_album_av_media ET qu'aucun de ces liens n'autorise
   * l'utilisateur (rôles non matchés ou in_album_gallery = 0).
   * Si le média n'est dans aucun album, retourne FALSE (pas de blocage
   * par lien : les autres règles s'appliquent).
   */
  protected function isBlockedByAlbumLink(int $mid, AccountInterface $account): bool {
    try {
      $nids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', 'media_album_av')
        ->condition('field_media_album_av_media.target_id', $mid)
        ->execute();
    }
    catch (\Throwable $e) {
      return FALSE;
    }
    if (empty($nids)) {
      return FALSE;
    }
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($nids);
    foreach ($nodes as $node) {
      if (!$node->hasField('field_media_album_av_media')) {
        continue;
      }
      foreach ($node->get('field_media_album_av_media') as $item) {
        if ((int) ($item->target_id ?? 0) !== $mid) {
          continue;
        }
        // Flag galerie du lien : 0 = caché dans cet album.
        if (method_exists($item, 'isInAlbumGallery') && !$item->isInAlbumGallery()) {
          continue;
        }
        // Rôles du lien : vide = public dans cet album.
        if (method_exists($item, 'access')) {
          if ($item->access($account)) {
            return FALSE;
          }
          continue;
        }
        // Item legacy sans méthode d'accès : pas de restriction.
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Médias dont le champ fichier source pointe vers $fid.
   *
   * Découverte dynamique : tous les champs fichier/image des médias
   * (field_media_album_av_photo, field_media_album_av_video, etc.).
   *
   * @param int $fid
   *
   * @return \Drupal\media\MediaInterface[]
   */
  public function findReferencingMedia(int $fid): array {
    $found = [];
    foreach ($this->getMediaFileFields() as $field_name) {
      try {
        $mids = $this->entityTypeManager->getStorage('media')->getQuery()
          ->accessCheck(FALSE)
          ->condition($field_name . '.target_id', $fid)
          ->range(0, 50)
          ->execute();
      }
      catch (\Throwable $e) {
        continue;
      }
      if (empty($mids)) {
        continue;
      }
      foreach ($this->entityTypeManager->getStorage('media')->loadMultiple($mids) as $media) {
        $found[$media->id()] = $media;
      }
    }
    return array_values($found);
  }

  /**
   * Médias dont le champ "thumbnail" pointe vers $fid.
   *
   * Utilisé pour les vignettes locales : on ne veut pas autoriser un fichier
   * source private:// simplement parce qu'il est référencé par un média.
   *
   * @param int $fid
   *   ID du fichier vignette.
   *
   * @return \Drupal\media\MediaInterface[]
   *   Médias dont le thumbnail est ce fichier.
   */
  public function findReferencingMediaThumbnails(int $fid): array {
    try {
      $mids = $this->entityTypeManager->getStorage('media')->getQuery()
        ->accessCheck(FALSE)
        ->condition('thumbnail.target_id', $fid)
        ->range(0, 50)
        ->execute();
    }
    catch (\Throwable $e) {
      return [];
    }

    return $mids
      ? array_values($this->entityTypeManager->getStorage('media')->loadMultiple($mids))
      : [];
  }

  /**
   * Médias producteurs d'une vignette vidéo générée orpheline de champ.
   *
   * Les vignettes vidéo générées (fid créé par VideoThumbnailGenerator ou
   * par le plugin AlbumVideoThumbnail) ne sont référencées par aucun champ
   * "thumbnail" : le rendu recalcule leur URI depuis la vidéo source
   * (arborescence préservée, nom = basename assaini + '-' + sha256(uri
   * source)[0:16] + '.png'). On retrouve donc la source en listant les
   * fichiers du même dossier et en comparant l'URI calculée à celle du
   * fichier demandé, puis on applique les règles habituelles sur les
   * médias référençant cette source.
   *
   * @param \Drupal\file\FileInterface $file
   *   Fichier vignette demandé.
   *
   * @return \Drupal\media\MediaInterface[]
   *   Médias référençant la vidéo source de cette vignette.
   */
  protected function findMediaByGeneratedThumbnail(FileInterface $file): array {
    return $this->findMediaByGeneratedThumbnailUri($file->getFileUri());
  }

  /**
   * Same resolution as findMediaByGeneratedThumbnail(), starting from a URI.
   *
   * Used when no file entity exists for the requested thumbnail (local
   * private:// generation may not create one, or it lives under the
   * other scheme's URI). Candidate comparison is scheme-insensitive:
   * the computed thumbnail URI uses the album's configured storage
   * (albumav://thumbnails/… vs private://albumav_thumbnails/…) while the
   * requested URI may be the other variant.
   *
   * @param string $uri
   *   Requested generated thumbnail URI.
   *
   * @return \Drupal\media\MediaInterface[]
   *   Medias referencing a source file that produces this thumbnail.
   */
  protected function findMediaByGeneratedThumbnailUri(string $uri): array {
    if ($this->thumbnailStorage === NULL) {
      return [];
    }

    $scheme = StreamWrapperManager::getScheme($uri);
    if (!in_array($scheme, ['private', 'albumav'], TRUE)) {
      return [];
    }

    $parts = explode('/', trim((string) StreamWrapperManager::getTarget($uri), '/'));
    // Expected shape: {albumav_thumbnails|thumbnails}/video/{dir}/{file}.
    if (!in_array($parts[0] ?? '', ['albumav_thumbnails', 'thumbnails'], TRUE)
      || ($parts[1] ?? '') !== 'video') {
      return [];
    }

    $relative = implode('/', array_slice($parts, 2));
    $directory = trim((string) pathinfo($relative, PATHINFO_DIRNAME), '/');
    $directory = ($directory === '' || $directory === '.') ? '' : $directory . '/';

    $found = [];
    foreach (['albumav', 'private'] as $source_scheme) {
      try {
        $fids = $this->entityTypeManager->getStorage('file')->getQuery()
          ->accessCheck(FALSE)
          ->condition('uri', $source_scheme . '://' . $directory, 'STARTS_WITH')
          ->range(0, 200)
          ->execute();
      }
      catch (\Throwable $e) {
        continue;
      }
      if (empty($fids)) {
        continue;
      }
      foreach ($this->entityTypeManager->getStorage('file')->loadMultiple($fids) as $candidate) {
        try {
          $computed_uri = $this->thumbnailStorage->getVideoThumbnailUri($candidate->getFileUri());
        }
        catch (\Throwable $e) {
          continue;
        }
        // Scheme- and directory-insensitive comparison: local
        // (private://albumav_thumbnails/…) and S3
        // (albumav://thumbnails/…) variants share the same sub-path,
        // while the computed URI follows the album's configured storage
        // and the requested one may be the other variant.
        $normalize = static function (string $u): string {
          $target = trim((string) StreamWrapperManager::getTarget($u), '/');
          foreach (['albumav_thumbnails/', 'thumbnails/'] as $prefix) {
            if (str_starts_with($target, $prefix)) {
              return substr($target, strlen($prefix));
            }
          }
          return $target;
        };
        if ($computed_uri !== $uri && $normalize($computed_uri) !== $normalize($uri)) {
          continue;
        }
        foreach ($this->findReferencingMedia((int) $candidate->id()) as $media) {
          $found[$media->id()] = $media;
        }
      }
    }

    return array_values($found);
  }

  /**
   * Nodes référençant le média $mid (entity_reference -> media).
   *
   * Découverte dynamique : tous les champs node entity_reference vers
   * media (field_media_album_av_media en premier).
   *
   * @param int $mid
   *
   * @return \Drupal\node\NodeInterface[]
   */
  public function findReferencingNodes(int $mid): array {
    $found = [];
    foreach ($this->getNodeMediaFields() as $field_name) {
      try {
        $nids = $this->entityTypeManager->getStorage('node')->getQuery()
          ->accessCheck(FALSE)
          ->condition($field_name . '.target_id', $mid)
          ->range(0, 50)
          ->execute();
      }
      catch (\Throwable $e) {
        continue;
      }
      if (empty($nids)) {
        continue;
      }
      foreach ($this->entityTypeManager->getStorage('node')->loadMultiple($nids) as $node) {
        $found[$node->id()] = $node;
      }
    }
    return array_values($found);
  }

  /**
   * Noms des champs fichier/image portés par les médias.
   *
   * @return string[]
   */
  protected function getMediaFileFields(): array {
    static $cache = NULL;
    if ($cache !== NULL) {
      return $cache;
    }
    $cache = [];
    try {
      $map = $this->fieldManager->getFieldMapByFieldType('file');
      foreach ($map['media'] ?? [] as $field_name => $info) {
        $cache[] = $field_name;
      }
      $map = $this->fieldManager->getFieldMapByFieldType('image');
      foreach ($map['media'] ?? [] as $field_name => $info) {
        $cache[] = $field_name;
      }
      // video_file / etc. si présents comme types de champ.
      foreach (['video_file', 'file_default'] as $extra_type) {
        try {
          $map = $this->fieldManager->getFieldMapByFieldType($extra_type);
          foreach ($map['media'] ?? [] as $field_name => $info) {
            $cache[] = $field_name;
          }
        }
        catch (\Throwable $e) {
        }
      }
    }
    catch (\Throwable $e) {
    }
    $cache = array_values(array_unique($cache));
    // Champ album connu en premier (perf : cas courant d'abord).
    usort($cache, function ($a, $b) {
      $order = [
        'field_media_album_av_photo' => 0,
        'field_media_album_av_video' => 1,
      ];
      return ($order[$a] ?? 99) <=> ($order[$b] ?? 99);
    });
    return $cache;
  }

  /**
   * Noms des champs node référençant des médias.
   *
   * @return string[]
   */
  protected function getNodeMediaFields(): array {
    static $cache = NULL;
    if ($cache !== NULL) {
      return $cache;
    }
    $cache = [];
    try {
      $map = $this->fieldManager->getFieldMapByFieldType('entity_reference');
      foreach ($map['node'] ?? [] as $field_name => $info) {
        $cache[] = $field_name;
      }
      // Notre type custom étend entity_reference mais a son propre
      // field type id : il n'apparaît pas dans la map 'entity_reference'.
      $map = $this->fieldManager->getFieldMapByFieldType('media_album_media_reference');
      foreach ($map['node'] ?? [] as $field_name => $info) {
        $cache[] = $field_name;
      }
    }
    catch (\Throwable $e) {
    }
    // Filtre : ne garde que ceux visant les médias (vérifié par bundle).
    $filtered = [];
    foreach ($cache as $field_name) {
      if ($this->isNodeMediaReference($field_name)) {
        $filtered[] = $field_name;
      }
    }
    $cache = $filtered;
    // Champ album connu en premier.
    usort($cache, function ($a, $b) {
      if ($a === 'field_media_album_av_media') {
        return -1;
      }
      if ($b === 'field_media_album_av_media') {
        return 1;
      }
      return strcmp($a, $b);
    });
    return $cache;
  }

  /**
   * Le champ node $field_name cible-t-il les médias ?
   */
  protected function isNodeMediaReference(string $field_name): bool {
    try {
      $storages = $this->fieldManager->getFieldStorageDefinitions('node');
      if (!isset($storages[$field_name])) {
        return FALSE;
      }
      $settings = $storages[$field_name]->getSettings();
      if (($settings['target_type'] ?? '') !== 'media') {
        return FALSE;
      }
      return TRUE;
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

}
