<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Form;

use Drupal\ai_storyboard\Controller\StoryboardExportController;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/** Provides settings for rendering a storyboard MP4. */
final class StoryboardVideoExportForm extends FormBase {

  public function getFormId(): string {
    return 'ai_storyboard_video_export_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?object $ai_storyboard = NULL): array {
    if (!$ai_storyboard) {
      throw new \InvalidArgumentException('A storyboard is required for video export.');
    }
    $has_audio = $ai_storyboard->hasField('audio_media') && (bool) $ai_storyboard->get('audio_media')->entity;
    $has_script = trim((string) $ai_storyboard->get('script')->value) !== '';
    $form['storyboard_id'] = ['#type' => 'value', '#value' => $ai_storyboard->id()];
    $form['settings'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('MP4 export settings'),
    ];
    $form['settings']['duration'] = [
      '#type' => 'radios',
      '#title' => $this->t('Video duration'),
      '#options' => [
        'visual' => $this->t('Use shot durations'),
        'audio' => $this->t('Match the selected Audio media duration'),
      ],
      '#default_value' => 'visual',
      '#description' => $has_audio
        ? $this->t('Audio-duration mode retimes the shots to match the selected Audio media.')
        : $this->t('No Audio media is selected, so only shot durations are available.'),
    ];
    if (!$has_audio) {
      $form['settings']['duration']['#options'] = ['visual' => $this->t('Use shot durations')];
    }
    $form['settings']['include_audio'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Mix in the selected Audio media'),
      '#default_value' => $has_audio,
      '#disabled' => !$has_audio,
      '#description' => $this->t('Adds the project Audio media to the rendered video soundtrack. Audio already present in generated clips is retained.'),
    ];
    $form['settings']['include_subtitles'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include generated subtitles as a soft subtitle track'),
      '#default_value' => $has_script,
      '#description' => $this->t('Uses the saved Script to generate a selectable subtitle track. It will not be burned into the picture.'),
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Render MP4'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('entity.ai_storyboard.canonical', ['ai_storyboard' => $ai_storyboard->id()]),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->getValue('storyboard_id');
    $duration = (string) $form_state->getValue(['settings', 'duration']);
    $include_audio = (bool) $form_state->getValue(['settings', 'include_audio']);
    $include_subtitles = (bool) $form_state->getValue(['settings', 'include_subtitles']);
    $token = bin2hex(random_bytes(16));
    batch_set([
      'title' => $this->t('Rendering storyboard MP4'),
      'operations' => [[StoryboardExportController::class . '::renderStep', [$id, $token, $duration, $include_audio, $include_subtitles]]],
      'finished' => [StoryboardExportController::class, 'renderFinished'],
    ]);
    $redirect = Url::fromRoute('entity.ai_storyboard.canonical', ['ai_storyboard' => $id]);
    $redirect->setOption('query', ['skip_model_discovery' => 1]);
    $form_state->setResponse(batch_process($redirect));
  }

}
