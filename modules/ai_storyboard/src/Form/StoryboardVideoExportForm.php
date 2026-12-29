<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Form;

use Drupal\ai_storyboard\Controller\StoryboardExportController;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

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
    $has_subtitle_source = trim((string) $ai_storyboard->get('script')->value) !== '' || $this->hasShotDialogue($ai_storyboard);
    $shot_duration = $this->estimateShotDuration($ai_storyboard);
    $audio_duration = $has_audio ? $this->estimateAudioDuration($ai_storyboard) : NULL;
    $shot_label = $this->t('Use shot durations — estimated @duration', ['@duration' => $this->formatDuration($shot_duration)]);
    $audio_label = $this->t('Match selected Audio media — estimated @duration', ['@duration' => $this->formatDuration($audio_duration ?? 0)]);
    $form['storyboard_id'] = ['#type' => 'value', '#value' => $ai_storyboard->id()];
    $form['settings'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('MP4 export settings'),
      '#tree' => TRUE,
    ];
    $duration_options = [
      'visual' => $shot_label,
      'specific' => $this->t('Specific length'),
    ];
    if ($audio_duration !== NULL) {
      $duration_options = [
        'visual' => $shot_label,
        'audio' => $audio_label,
        'specific' => $this->t('Specific length'),
      ];
    }
    $form['settings']['duration'] = [
      '#type' => 'radios',
      '#title' => $this->t('Video duration'),
      '#options' => $duration_options,
      '#default_value' => $audio_duration !== NULL ? 'audio' : 'visual',
      '#description' => !$has_audio
        ? $this->t('No Audio media is selected. Choose saved shot durations or retime the shots to a specific length.')
        : ($audio_duration !== NULL
          ? $this->t('Shot time is estimated from saved shot lengths. Audio-duration and specific-length modes retime the shots to match their target.')
          : $this->t('Shot time is estimated from saved shot lengths. The selected Audio media duration could not be measured, so audio-duration mode is unavailable. Specific-length mode remains available.')),
    ];
    $form['settings']['specific_duration'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Specific length'),
      '#default_value' => $this->formatMinutesSeconds($shot_duration),
      '#placeholder' => '07:30',
      '#size' => 8,
      '#maxlength' => 7,
      '#attributes' => ['pattern' => '[0-9]{1,4}:[0-5][0-9]', 'inputmode' => 'numeric'],
      '#description' => $this->t('Enter minutes:seconds, for example 07:30.'),
      '#states' => [
        'visible' => [':input[name="settings[duration]"]' => ['value' => 'specific']],
      ],
    ];
    $form['settings']['shot_transition'] = [
      '#type' => 'select',
      '#title' => $this->t('Shot transitions'),
      '#options' => \Drupal\ai_storyboard\Entity\Storyboard::SHOT_TRANSITIONS,
      '#default_value' => $ai_storyboard->get('shot_transition')->value ?: 'none',
      '#description' => $this->t('Applied between shots in this MP4 render. Transitions last one second and are shortened automatically for shorter shots. Hard cut preserves direct cuts.'),
    ];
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
      '#default_value' => $has_subtitle_source,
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

  /** Checks whether the script or any shot can generate subtitle cues. */
  private function hasShotDialogue(object $storyboard): bool {
    $storage = \Drupal::entityTypeManager()->getStorage('ai_storyboard_shot');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('storyboard_id', $storyboard->id())
      ->execute();
    foreach ($storage->loadMultiple($ids) as $shot) {
      if (trim((string) $shot->get('dialogue')->value) !== '') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /** Estimates the timeline by summing saved shot durations. */
  private function estimateShotDuration(object $storyboard): float {
    $storage = \Drupal::entityTypeManager()->getStorage('ai_storyboard_shot');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('storyboard_id', $storyboard->id())
      ->execute();
    $total = 0.0;
    foreach ($storage->loadMultiple($ids) as $shot) {
      $total += max(0.1, (float) $shot->get('duration')->value);
    }
    return $total;
  }

  /** Measures the selected Audio media duration with FFprobe. */
  private function estimateAudioDuration(object $storyboard): ?float {
    $media = $storyboard->get('audio_media')->entity;
    if (!$media) {
      return NULL;
    }
    $source_field = (string) ($media->getSource()->getConfiguration()['source_field'] ?? '');
    if ($source_field === '' || !$media->hasField($source_field)) {
      return NULL;
    }
    $file = $media->get($source_field)->entity;
    if (!$file) {
      return NULL;
    }
    $path = \Drupal::service('file_system')->realpath($file->getFileUri());
    if ($path === FALSE || !is_file($path) || (new ExecutableFinder())->find('ffprobe') === NULL) {
      return NULL;
    }
    try {
      $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $path]);
      $probe->setTimeout(30);
      $probe->run();
      $duration = (float) trim($probe->getOutput());
      return $probe->isSuccessful() && $duration > 0 ? $duration : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /** Formats an estimated duration for display. */
  private function formatDuration(float $seconds): string {
    $seconds = max(0, (int) round($seconds));
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
  }

  /** Formats a duration as minutes and seconds for the specific-length field. */
  private function formatMinutesSeconds(float $seconds): string {
    $seconds = max(0, (int) round($seconds));
    return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
  }

  /** {@inheritdoc} */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    if ($form_state->getValue(['settings', 'duration']) !== 'specific') {
      return;
    }
    $value = trim((string) $form_state->getValue(['settings', 'specific_duration']));
    if (!preg_match('/^(\d{1,4}):([0-5]\d)$/D', $value, $matches)) {
      $form_state->setErrorByName('settings][specific_duration', $this->t('Enter the specific length as minutes:seconds, for example 07:30.'));
      return;
    }
    $seconds = ((int) $matches[1] * 60) + (int) $matches[2];
    if ($seconds < 1) {
      $form_state->setErrorByName('settings][specific_duration', $this->t('The specific length must be at least 00:01.'));
      return;
    }
    $form_state->set('specific_duration_seconds', $seconds);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->getValue('storyboard_id');
    $duration = (string) $form_state->getValue(['settings', 'duration']);
    if ($duration === 'specific') {
      $duration = 'specific:' . (int) $form_state->get('specific_duration_seconds');
    }
    $include_audio = (bool) $form_state->getValue(['settings', 'include_audio']);
    $include_subtitles = (bool) $form_state->getValue(['settings', 'include_subtitles']);
    $transition = (string) $form_state->getValue(['settings', 'shot_transition']);
    if (!array_key_exists($transition, \Drupal\ai_storyboard\Entity\Storyboard::SHOT_TRANSITIONS)) {
      $transition = 'none';
    }
    $token = bin2hex(random_bytes(16));
    batch_set([
      'title' => $this->t('Rendering storyboard MP4'),
      'operations' => [[StoryboardExportController::class . '::renderStep', [$id, $token, $duration, $include_audio, $include_subtitles, $transition]]],
      'finished' => [StoryboardExportController::class, 'renderFinished'],
    ]);
    $redirect = Url::fromRoute('entity.ai_storyboard.canonical', ['ai_storyboard' => $id]);
    $redirect->setOption('query', ['skip_model_discovery' => 1]);
    $form_state->setResponse(batch_process($redirect));
  }

}
