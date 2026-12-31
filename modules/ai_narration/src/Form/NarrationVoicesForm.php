<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Form;

use Drupal\ai_narration\Service\NarrationGenerator;
use Drupal\ai_narration\Service\NarrationPricing;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\user\UserDataInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class NarrationVoicesForm extends FormBase {
  public function __construct(private readonly NarrationGenerator $generator, private readonly FileUrlGeneratorInterface $urls) {}
  public static function create(ContainerInterface $c): static { return new static($c->get('ai_narration.generator'), $c->get('file_url_generator')); }
  public function getFormId(): string { return 'ai_narration_voices'; }
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache']['contexts'][] = 'user';
    $settings = $this->config('ai_narration.settings');
    $player_mode = (string) ($settings->get('player_mode') ?: 'native');
    $display_style = (string) ($settings->get('player_display_style') ?: 'waveform');
    $form['#attached']['library'][] = 'ai_narration/enhanced_player';
    $form['#attached']['drupalSettings']['aiNarration'] = [
      'playerModeDefault' => $player_mode,
      'playerAccentColour' => $settings->get('player_accent_colour') ?: '#24c7b9',
      'playerColourMode' => $settings->get('player_colour_mode') ?: 'default',
      'playerWaveformColour' => $settings->get('player_waveform_colour') ?: '#74fff0',
      'playerUnplayedWaveformColour' => $settings->get('player_unplayed_waveform_colour') ?: '#4c898a',
      'playerSpeedControlColour' => $settings->get('player_speed_control_colour') ?: '#e9fffc',
      'playerControlBackgroundColour' => $settings->get('player_control_background_colour') ?: '#0c2527',
      'playerBackgroundColour' => $settings->get('player_background_colour') ?: '#102b2d',
      'playerTextColour' => $settings->get('player_text_colour') ?: '#e9fffc',
      'playerHeight' => $settings->get('player_height') ?: '4rem',
      'playerDisplayStyle' => $display_style,
    ];
    $form['#cache']['tags'] = $settings->getCacheTags();
    $form['text'] = ['#type' => 'textarea', '#title' => $this->t('Example text'), '#default_value' => $form_state->getValue('text') ?: 'This is a narration voice example.', '#required' => TRUE, '#rows' => 3];
    $provider_options = $this->providerOptions();
    $form['provider'] = [
      '#type' => 'select',
      '#title' => $this->t('Provider'),
      '#options' => $provider_options,
      '#empty_option' => $this->t('All providers'),
      '#default_value' => $form_state->getValue('provider') ?? '',
      '#ajax' => [
        'callback' => '::refreshProviderRows',
        'wrapper' => 'ai-narration-voices-table',
        'event' => 'change',
      ],
    ];
    $form['actions']['generate'] = ['#type' => 'submit', '#value' => $this->t('Generate examples'), '#button_type' => 'primary'];
    $form['voices'] = ['#type' => 'table', '#attributes' => ['id' => 'ai-narration-voices-table'], '#header' => [$this->t('Provider / model'), $this->t('Model ID'), $this->t('Voice name'), $this->t('Voice ID'), $this->t('Perceived voice'), $this->t('Estimated cost'), $this->t('Speech preview'), $this->t('Action')], '#empty' => $this->t('No authenticated provider voices are available.'), '#caption' => $this->t('Each preview speaks the voice name, provider/model, and cautious perceived-voice guess before the sample text. Model and voice IDs show the values sent to the provider. Guesses describe perceived sound and may be wrong.')];
    $saved_examples = $this->savedExamples();
    foreach ($this->filteredVoiceModels((string) ($form_state->getValue('provider') ?? '')) as $model => $label) foreach ($this->generator()->getVoiceOptions($model) as $voice => $voice_label) {
      $url = ($form_state->get('examples') ?? [])[$model . '::' . $voice] ?? $saved_examples[$model . '::' . $voice] ?? NULL;
      $source_key = $model . '::' . $voice;
      $key = md5($source_key);
      $error = ($form_state->get('example_errors') ?? [])[$source_key] ?? NULL;
      $example = $url ? [
        '#type' => 'container',
        '#attributes' => ['class' => ['ai-narration-result']],
        'audio' => ['#type' => 'html_tag', '#tag' => 'audio', '#attributes' => ['controls' => TRUE, 'preload' => 'metadata', 'src' => $url]],
      ] : ($error ? ['#plain_text' => $error] : ['#markup' => $this->t('Not generated')]);
      $previewText = $this->previewText((string) ($form_state->getValue('text') ?: 'This is a narration voice example.'), $model, $label, $voice_label, $this->voicePresentationGuess($model, $voice));
      $model_id = explode('__', $model, 2)[1] ?? $model;
      $form['voices'][$key] = ['provider' => ['#plain_text' => $label], 'model_id' => ['#plain_text' => $model_id], 'voice' => ['#plain_text' => $voice_label], 'voice_id' => ['#plain_text' => $voice], 'perceived_voice' => ['#plain_text' => $this->voicePresentationGuess($model, $voice)], 'cost' => ['#plain_text' => $this->estimateCost($model, mb_strlen($previewText))], 'example' => $example, 'action' => ['#type' => 'submit', '#name' => 'generate_' . $key, '#value' => $this->t('Generate preview'), '#submit' => ['::generateExample'], '#limit_validation_errors' => [['text'], ['provider']], '#model_option' => $model, '#voice_option' => $voice, '#voice_label' => $voice_label, '#model_label' => $label, '#ajax' => ['callback' => '::ajaxGenerateExample', 'wrapper' => 'ai-narration-voices-table', 'progress' => ['type' => 'throbber', 'message' => $this->t('Generating speech preview…')]]]];
    }
    return $form;
  }
  /** Refreshes the voice rows after changing the provider filter. */
  public function refreshProviderRows(array &$form, FormStateInterface $form_state): array {
    return $form['voices'];
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $examples = $this->savedExamples();
    foreach ($this->filteredVoiceModels((string) ($form_state->getValue('provider') ?? '')) as $model => $label) foreach ($this->generator->getVoiceOptions($model) as $voice => $voice_label) {
      try { $file = $this->generator()->generate($this->previewText((string) $form_state->getValue('text'), $model, $label, $voice_label, $this->voicePresentationGuess($model, $voice)), $model, $voice); $examples[$model . '::' . $voice] = $this->urlGenerator()->generateAbsoluteString($file->getFileUri()); } catch (\Throwable $e) { $this->messenger()->addWarning($this->t('Could not generate @voice.', ['@voice' => $voice_label])); }
    }
    $this->userData()->set('ai_narration', $this->currentUser()->id(), 'voice_examples', $examples);
    $form_state->set('examples', $examples)->setRebuild();
  }
  public function generateExample(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    try {
      $file = $this->generator()->generate($this->previewText((string) $form_state->getValue('text'), $trigger['#model_option'], $trigger['#model_label'], $trigger['#voice_label'], $this->voicePresentationGuess($trigger['#model_option'], $trigger['#voice_option'])), $trigger['#model_option'], $trigger['#voice_option']);
      $examples = $form_state->get('examples') ?? $this->savedExamples();
      $examples[$trigger['#model_option'] . '::' . $trigger['#voice_option']] = $this->urlGenerator()->generateAbsoluteString($file->getFileUri());
      $this->userData()->set('ai_narration', $this->currentUser()->id(), 'voice_examples', $examples);
      $errors = $form_state->get('example_errors') ?? [];
      unset($errors[$trigger['#model_option'] . '::' . $trigger['#voice_option']]);
      $form_state->set('example_errors', $errors);
      $form_state->set('examples', $examples)->setRebuild();
    }
    catch (\Throwable $e) {
      $errors = $form_state->get('example_errors') ?? [];
      $errors[$trigger['#model_option'] . '::' . $trigger['#voice_option']] = $e->getMessage();
      $form_state->set('example_errors', $errors)->setRebuild();
    }
  }
  public function ajaxGenerateExample(array &$form, FormStateInterface $form_state): array { return $form['voices']; }
  private function estimateCost(string $model, int $characters): string {
    $json = (string) ($this->config('ai_narration.settings')->get('pricing_data_json') ?: json_encode(NarrationPricing::defaultData()));
    try {
      $estimate = NarrationPricing::estimate($model, $characters, NarrationPricing::decode($json));
    }
    catch (\InvalidArgumentException) {
      return (string) $this->t('Pricing data unavailable');
    }
    if (!$estimate) {
      return (string) $this->t('Unavailable');
    }
    $prefix = $estimate['approximate'] ? '~' : '';
    return $prefix . '$' . number_format((float) $estimate['amount'], 6, '.', '') . ' USD / ' . number_format($characters) . ' chars';
  }

  /** Adds audible voice and provider context before the supplied sample. */
  private function previewText(string $text, string $model_option, string $model, string $voice, string $presentation): string {
    $intro = sprintf('Voice name: %s. Provider and model: %s. Perceived voice: %s. Sample text follows. ', $voice, $model, $presentation);
    $limit = $this->generator()->getInputCharacterLimit($model_option);
    $sample = trim($text);
    if ($limit !== NULL) {
      $sample = mb_substr($sample, 0, max(0, $limit - mb_strlen($intro)));
    }
    return $intro . $sample;
  }

  /** Provides a cautious perceived voice-presentation guess for known voices. */
  private function voicePresentationGuess(string $model, string $voice): string {
    $provider = explode('__', $model, 2)[0] ?? '';
    $voice_id = strtolower(trim(explode('::', $voice, 2)[0]));
    $feminine = [
      'openai' => ['ballad', 'coral', 'nova', 'sage', 'shimmer'],
      'openai_realtime' => ['ballad', 'coral', 'sage', 'shimmer'],
      'gemini' => ['aoede', 'kore', 'leda', 'zephyr'],
      'grok' => ['ara', 'eve'],
    ];
    $masculine = [
      'openai' => ['ash', 'echo', 'fable', 'onyx'],
      'openai_realtime' => ['ash', 'echo'],
      'gemini' => ['charon', 'fenrir', 'orus', 'puck'],
      'grok' => ['leo', 'rex', 'sal'],
    ];
    if (in_array($voice_id, $feminine[$provider] ?? [], TRUE)) {
      return (string) $this->t('Likely feminine-sounding');
    }
    if (in_array($voice_id, $masculine[$provider] ?? [], TRUE)) {
      return (string) $this->t('Likely masculine-sounding');
    }
    return (string) $this->t('Unknown or androgynous; voice names are not reliable evidence');
  }
  /** Returns the preferred current model for each provider; Grok models are voices. */
  private function voiceModels(): array {
    $models = $this->generator()->getModelOptions();
    $preferred = [];
    foreach ($models as $id => $label) {
      $provider = explode('__', $id, 2)[0] ?? '';
      if ($provider === 'grok') { $preferred[$id] = $id; continue; }
      if (!isset($preferred[$provider])) $preferred[$provider] = $id;
      if (($provider === 'openai' && str_contains($id, 'gpt-4o-mini-tts')) || ($provider === 'gemini' && str_contains($id, '2.5'))) $preferred[$provider] = $id;
    }
    $ids = array_values($preferred);
    return array_intersect_key($models, array_flip($ids));
  }

  /** Returns model rows restricted to the selected provider, if any. */
  private function filteredVoiceModels(string $provider): array {
    $models = $this->voiceModels();
    if ($provider === '') {
      return $models;
    }
    return array_filter($models, static fn(string $id): bool => explode('__', $id, 2)[0] === $provider, ARRAY_FILTER_USE_KEY);
  }

  /** Builds the provider selector options from available preview models. */
  private function providerOptions(): array {
    $options = [];
    foreach ($this->voiceModels() as $id => $label) {
      $provider = explode('__', $id, 2)[0];
      $provider_label = explode(' - ', $label, 2)[0] ?: ucfirst($provider);
      $options[$provider] = $provider_label;
    }
    return $options;
  }
  private function generator(): NarrationGenerator { return \Drupal::service('ai_narration.generator'); }
  private function urlGenerator(): FileUrlGeneratorInterface { return \Drupal::service('file_url_generator'); }
  private function userData(): UserDataInterface { return \Drupal::service('user.data'); }

  /** Loads this user's previously generated speech-preview URLs. */
  private function savedExamples(): array {
    $examples = $this->userData()->get('ai_narration', $this->currentUser()->id(), 'voice_examples');
    return is_array($examples) ? $examples : [];
  }
}
