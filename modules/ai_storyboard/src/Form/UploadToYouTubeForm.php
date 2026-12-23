<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Form;

use Drupal\ai_storyboard\Service\YouTubeVideoUploader;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** Provides the storyboard YouTube upload form. */
final class UploadToYouTubeForm extends FormBase {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly YouTubeVideoUploader $uploader,
  ) {}

  /** {@inheritdoc} */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('ai_storyboard.youtube_uploader'),
    );
  }

  /** {@inheritdoc} */
  public function getFormId(): string {
    return 'ai_storyboard_upload_to_youtube';
  }

  /** {@inheritdoc} */
  public function buildForm(array $form, FormStateInterface $form_state, ?object $ai_storyboard = NULL): array {
    $form['storyboard_id'] = ['#type' => 'value', '#value' => $ai_storyboard?->id()];
    $latest = $ai_storyboard?->get('last_rendered_video')->entity;
    if (!$latest) {
      $form['no_video'] = ['#type' => 'item', '#markup' => $this->t('There is no saved full MP4 for this project. Generate an MP4 first.')];
      return $form;
    }
    if (!$this->uploader->isConfigured()) {
      $form['configuration'] = [
        '#type' => 'item',
        '#title' => $this->t('YouTube OAuth is not configured'),
        '#markup' => $this->t('Configure YOUTUBE_OAUTH_CLIENT_ID, YOUTUBE_OAUTH_CLIENT_SECRET, and YOUTUBE_OAUTH_REFRESH_TOKEN before uploading. These credentials need the YouTube upload permission.'),
      ];
      return $form;
    }

    $form['intro'] = [
      '#type' => 'item',
      '#markup' => $this->t('This uploads the saved MP4 @file to the authorized YouTube channel.', ['@file' => $latest->getFilename()]),
    ];
    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Video title'),
      '#default_value' => (string) $ai_storyboard->label(),
      '#maxlength' => 100,
      '#required' => TRUE,
    ];
    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#default_value' => '',
      '#maxlength' => 5000,
      '#rows' => 5,
    ];
    $form['privacy'] = [
      '#type' => 'select',
      '#title' => $this->t('Privacy'),
      '#options' => [
        'private' => $this->t('Private'),
        'unlisted' => $this->t('Unlisted'),
        'public' => $this->t('Public'),
      ],
      '#default_value' => 'private',
      '#required' => TRUE,
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Upload to YouTube'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /** {@inheritdoc} */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!in_array($form_state->getValue('privacy'), ['private', 'unlisted', 'public'], TRUE)) {
      $form_state->setErrorByName('privacy', $this->t('Choose a valid YouTube privacy setting.'));
    }
  }

  /** {@inheritdoc} */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $storyboard = $this->entityTypeManager->getStorage('ai_storyboard')->load($form_state->getValue('storyboard_id'));
    if (!$storyboard || !$storyboard->access('update')) {
      $this->messenger()->addError($this->t('You do not have permission to upload this storyboard.'));
      return;
    }
    try {
      $videoId = $this->uploader->upload(
        $storyboard,
        (string) $form_state->getValue('title'),
        (string) $form_state->getValue('description'),
        (string) $form_state->getValue('privacy'),
      );
      $url = 'https://www.youtube.com/watch?v=' . rawurlencode($videoId);
      $this->messenger()->addStatus($this->t('Upload completed. YouTube URL: @url', [
        '@url' => $url,
      ]));
      $form_state->setRedirect('entity.ai_storyboard.canonical', ['ai_storyboard' => $storyboard->id()]);
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('YouTube upload failed: @message', ['@message' => $exception->getMessage()]));
      $form_state->setRebuild();
    }
  }

}
