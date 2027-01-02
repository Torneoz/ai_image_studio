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

  /**
   * Cache audio probe results while rendering this language selector.
   *
   * @var array<string, float|null>
   */
  private array $audioDurationCache = [];

  public function getFormId(): string {
    return 'ai_storyboard_video_export_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?object $ai_storyboard = NULL): array {
    if (!$ai_storyboard) {
      throw new \InvalidArgumentException('A storyboard is required for video export.');
    }
    $audio_sources = [];
    if ($this->audioSourcePath($ai_storyboard, 'project') !== NULL) {
      $media = $ai_storyboard->get('audio_media')->entity;
      $audio_sources['project'] = $this->t('Selected Audio media — @label', ['@label' => $media->label()]);
    }
    if ($this->audioSourcePath($ai_storyboard, 'extracted') !== NULL) {
      $audio_sources['extracted'] = $this->t('Extracted source audio');
    }
    $has_audio = $audio_sources !== [];
    $selected_audio_source = (string) ($form_state->getValue(['settings', 'audio_source']) ?: (isset($audio_sources['project']) ? 'project' : 'extracted'));
    if (!isset($audio_sources[$selected_audio_source])) {
      $selected_audio_source = (string) array_key_first($audio_sources);
    }
    $has_subtitle_source = trim((string) $ai_storyboard->get('script')->value) !== '' || $this->hasShotDialogue($ai_storyboard);
    $shot_duration = $this->estimateShotDuration($ai_storyboard);
    $audio_duration = $has_audio ? $this->estimateAudioDuration($ai_storyboard, $selected_audio_source) : NULL;
    $shot_label = $this->t('Use shot durations — estimated @duration', ['@duration' => $this->formatDuration($shot_duration)]);
    $audio_label = $this->t('Match selected Audio source duration');
    $form['storyboard_id'] = ['#type' => 'value', '#value' => $ai_storyboard->id()];
    $form['settings'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('MP4 export settings'),
      '#tree' => TRUE,
    ];
    $current_langcode = $ai_storyboard->language()->getId();
    $language_options = [];
    foreach ($ai_storyboard->getTranslationLanguages() as $langcode => $language) {
      $label = $langcode === $current_langcode
        ? $this->t('@language (current)', ['@language' => $language->getName()])
        : $language->getName();
      $audio_duration = $this->translationAudioDuration($ai_storyboard->getTranslation($langcode));
      if ($audio_duration !== NULL) {
        $label = $this->t('@language · audio @duration', [
          '@language' => $label,
          '@duration' => $this->formatAudioLength($audio_duration),
        ]);
      }
      $language_options[$langcode] = $label;
    }
    $form['settings']['languages'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Languages to render'),
      '#options' => $language_options,
      '#default_value' => [$current_langcode],
      '#description' => $this->t('Select the current language only or choose multiple translations. A separate Finished MP4 will be created for each selected language.'),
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
        ? $this->t('No Audio source is available. Choose saved shot durations or retime the shots to a specific length.')
        : ($audio_duration !== NULL
          ? $this->t('Shot time is estimated from saved shot lengths. Audio-source and specific-length modes retime the shots to match their target.')
          : $this->t('Shot time is estimated from saved shot lengths. The selected Audio source duration could not be measured, so audio-source duration mode is unavailable. Specific-length mode remains available.')),
    ];
    if ($audio_sources !== []) {
      $form['settings']['audio_source'] = [
        '#type' => 'select',
        '#title' => $this->t('Audio source'),
        '#options' => $audio_sources,
        '#default_value' => $selected_audio_source,
        '#description' => $this->t('Choose the project Audio media or extracted source audio for timing and soundtrack mixing.'),
      ];
    }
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
      '#title' => $this->t('Mix in the Audio source'),
      '#default_value' => $has_audio,
      '#disabled' => !$has_audio,
      '#description' => $this->t('Adds the selected Audio source to the rendered video soundtrack. Audio already present in generated clips is retained.'),
    ];
    $form['settings']['include_clip_audio'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include audio from video clips'),
      '#default_value' => TRUE,
      '#description' => $this->t('Keeps audio embedded in generated video clips. Uncheck to omit clip audio while retaining the selected Audio source, if enabled.'),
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

  /** Measures the selected Audio source duration with FFprobe. */
  private function estimateAudioDuration(object $storyboard, string $audioSource): ?float {
    $path = $this->audioSourcePath($storyboard, $audioSource);
    return $path === NULL ? NULL : $this->probeDuration($path);
  }

  /**
   * Measures the audio media attached to one Storyboard translation.
   */
  private function translationAudioDuration(object $storyboard): ?float {
    if (!$storyboard->hasField('audio_media')) {
      return NULL;
    }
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
    $uri = (string) $file->getFileUri();
    if (array_key_exists($uri, $this->audioDurationCache)) {
      return $this->audioDurationCache[$uri];
    }
    $path = \Drupal::service('file_system')->realpath($uri);
    if ($path === FALSE || !is_file($path)) {
      return $this->audioDurationCache[$uri] = NULL;
    }
    return $this->audioDurationCache[$uri] = $this->probeDuration($path);
  }

  /**
   * Reads a media duration with FFprobe when it is available.
   */
  private function probeDuration(string $path): ?float {
    if ((new ExecutableFinder())->find('ffprobe') === NULL) {
      return NULL;
    }
    try {
      $probe = new Process([
        'ffprobe',
        '-v',
        'error',
        '-show_entries',
        'format=duration',
        '-of',
        'default=noprint_wrappers=1:nokey=1',
        $path,
      ]);
      $probe->setTimeout(30);
      $probe->run();
      $duration = (float) trim($probe->getOutput());
      return $probe->isSuccessful() && $duration > 0 ? $duration : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /** Returns a readable local path for a project or extracted Audio source. */
  private function audioSourcePath(object $storyboard, string $audioSource): ?string {
    $file = NULL;
    if ($audioSource === 'extracted' && $storyboard->hasField('script_source_audio')) {
      $file = $storyboard->get('script_source_audio')->entity;
    }
    elseif ($audioSource === 'project' && $storyboard->hasField('audio_media')) {
      $media = $storyboard->get('audio_media')->entity;
      $source_field = $media ? (string) ($media->getSource()->getConfiguration()['source_field'] ?? '') : '';
      if ($source_field !== '' && $media->hasField($source_field)) {
        $file = $media->get($source_field)->entity;
      }
    }
    if (!$file) {
      return NULL;
    }
    $path = \Drupal::service('file_system')->realpath($file->getFileUri());
    return $path !== FALSE && is_file($path) ? $path : NULL;
  }

  /** Formats an estimated duration for display. */
  private function formatDuration(float $seconds): string {
    $seconds = max(0, (int) round($seconds));
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
  }

  /**
   * Formats audio length as minutes and seconds, or hours when needed.
   */
  private function formatAudioLength(float $seconds): string {
    $seconds = max(0, (int) round($seconds));
    return $seconds >= 3600
      ? sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
      : sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
  }

  /** Formats a duration as minutes and seconds for the specific-length field. */
  private function formatMinutesSeconds(float $seconds): string {
    $seconds = max(0, (int) round($seconds));
    return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
  }

  /** {@inheritdoc} */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $selected_languages = array_filter((array) $form_state->getValue(['settings', 'languages']));
    if ($selected_languages === []) {
      $form_state->setErrorByName('settings][languages', $this->t('Select at least one language to render.'));
    }
    $duration_mode = (string) $form_state->getValue(['settings', 'duration']);
    if ($duration_mode === 'audio') {
      $id = (int) $form_state->getValue('storyboard_id');
      $storyboard = $id ? \Drupal::entityTypeManager()->getStorage('ai_storyboard')->load($id) : NULL;
      $audio_source = (string) ($form_state->getValue(['settings', 'audio_source']) ?: 'project');
      if (!$storyboard || $this->estimateAudioDuration($storyboard, $audio_source) === NULL) {
        $form_state->setErrorByName('settings][duration', $this->t('The selected Audio source duration could not be read. Choose shot durations or a specific length.'));
      }
      return;
    }
    if ($duration_mode !== 'specific') {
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
    $include_clip_audio = (bool) $form_state->getValue(['settings', 'include_clip_audio']);
    $audio_source = (string) ($form_state->getValue(['settings', 'audio_source']) ?: 'project');
    $include_subtitles = (bool) $form_state->getValue(['settings', 'include_subtitles']);
    $transition = (string) $form_state->getValue(['settings', 'shot_transition']);
    if (!array_key_exists($transition, \Drupal\ai_storyboard\Entity\Storyboard::SHOT_TRANSITIONS)) {
      $transition = 'none';
    }
    $selected_languages = array_values(array_filter((array) $form_state->getValue(['settings', 'languages'])));
    $storyboard = \Drupal::entityTypeManager()->getStorage('ai_storyboard')->load($id);
    $available_languages = $storyboard ? array_keys($storyboard->getTranslationLanguages()) : [];
    $selected_languages = array_values(array_intersect($selected_languages, $available_languages));
    if ($selected_languages === []) {
      $this->messenger()->addError($this->t('Select at least one available Storyboard language to render.'));
      return;
    }
    $operations = [];
    foreach ($selected_languages as $langcode) {
      $token = bin2hex(random_bytes(16));
      $operations[] = [StoryboardExportController::class . '::renderStep', [$id, $token, $duration, $include_audio, $include_clip_audio, $include_subtitles, $transition, $audio_source, $langcode]];
    }
    batch_set([
      'title' => $this->t('Rendering storyboard MP4s'),
      'operations' => $operations,
      'finished' => [StoryboardExportController::class, 'renderFinished'],
    ]);
    $redirect = Url::fromRoute('entity.ai_storyboard.canonical', ['ai_storyboard' => $id]);
    $redirect->setOption('query', ['skip_model_discovery' => 1]);
    $form_state->setResponse(batch_process($redirect));
  }

}
