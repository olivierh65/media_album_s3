<?php

namespace Drupal\media_album_s3\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\media_album_s3\Service\ThumbnailStorage;

/**
 * Configure Media Album S3 settings.
 */
class MediaAlbumS3SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['media_album_s3.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_album_s3_settings';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('media_album_s3.settings');

    $form['thumbnail_storage'] = [
      '#type' => 'radios',
      '#title' => $this->t('Thumbnail storage'),
      '#options' => [
        ThumbnailStorage::MODE_LOCAL => $this->t('Local private files'),
        ThumbnailStorage::MODE_S3 => $this->t('S3 albumav'),
      ],
      '#default_value' => $config->get('thumbnail_storage') ?? ThumbnailStorage::MODE_LOCAL,
      '#required' => TRUE,
      '#description' => $this->t('Local stores generated thumbnails in private://albumav_thumbnails. S3 stores them in albumav://thumbnails. Source files on albumav:// are always served through Drupal; no direct S3 URL is exposed.'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config('media_album_s3.settings')
      ->set('thumbnail_storage', $form_state->getValue('thumbnail_storage'))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
