<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Form;

use Drupal\ai_narration\Service\NarrationGenerator;
use Drupal\ai_narration\Service\NarrationPricing;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * Configures the default narration voice.
 */
final class NarrationSettingsForm extends ConfigFormBase {

  /** Resolves the service lazily so it also works on AJAX form rebuilds. */
  private function generator(): NarrationGenerator {
    return \Drupal::service('ai_narration.generator');
  }

  public function getFormId(): string {
    return 'ai_narration_settings';
  }

  protected function getEditableConfigNames(): array {
    return ['ai_narration.settings'];
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = $this->generator()->getModelOptions();
    $setting = function (string $name, mixed $fallback) use ($form_state): mixed {
      $value = $form_state->getValue($name);
      if ($value === NULL) {
        $value = $this->config('ai_narration.settings')->get($name);
      }
      return $value === NULL || $value === '' ? $fallback : $value;
    };
    $preview_ajax = [
      'callback' => '::refreshPlayerPreview',
      'wrapper' => 'ai-narration-player-settings-preview',
      'event' => 'change',
    ];
    $display_style = (string) ($form_state->getValue('player_display_style') ?? $this->config('ai_narration.settings')->get('player_display_style') ?: 'waveform');
    $player_mode = (string) ($form_state->getValue('player_mode') ?? $this->config('ai_narration.settings')->get('player_mode') ?: 'native');
    $colour_mode = (string) $setting('player_colour_mode', 'default');
    $accent_colour = (string) $setting('player_accent_colour', '#24c7b9');
    $waveform_colour = (string) $setting('player_waveform_colour', '#74fff0');
    $unplayed_waveform_colour = (string) $setting('player_unplayed_waveform_colour', '#4c898a');
    $speed_control_colour = (string) $setting('player_speed_control_colour', '#e9fffc');
    $control_background_colour = (string) $setting('player_control_background_colour', '#0c2527');
    $background_colour = (string) $setting('player_background_colour', '#102b2d');
    $text_colour = (string) $setting('player_text_colour', '#e9fffc');
    $player_height = (string) $setting('player_height', '4rem');
    $form['skip_openai_moderation'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Skip the OpenAI moderation pre-check for narration'),
      '#description' => $this->t('Applies to all OpenAI narration on this site. Provider-side safeguards still apply. With pre-checks enabled, flagged text may be rechecked in short passages to help locate the issue.'),
      '#default_value' => (bool) $setting('skip_openai_moderation', FALSE),
    ];
    $form['default_model'] = [
      '#type' => 'select',
      '#title' => $this->t('Default voice'),
      '#options' => $options,
      '#empty_option' => $this->t('- No default -'),
      '#default_value' => $this->config('ai_narration.settings')->get('default_model'),
      '#description' => $this->t('This only chooses the preselected voice; users may choose any usable provider voice.'),
    ];
    $form['player_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Default audio player'),
      '#options' => [
        'native' => $this->t('Native browser player'),
        'enhanced' => $this->t('Enhanced narration player'),
      ],
      '#default_value' => $this->config('ai_narration.settings')->get('player_mode') ?: 'native',
      '#description' => $this->t('Users can override this choice on narration screens.'),
      '#ajax' => $preview_ajax,
    ];
    $form['player_colour_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Enhanced player colours'),
      '#options' => [
        'default' => $this->t('Default colours'),
        'custom' => $this->t('Custom colours'),
      ],
      '#default_value' => $colour_mode,
      '#ajax' => $preview_ajax,
    ];
    $custom_state = [':input[name="player_colour_mode"]' => ['value' => 'custom']];
    $form['player_accent_colour'] = [
      '#type' => 'color',
      '#title' => $this->t('Accent colour'),
      '#default_value' => $accent_colour,
      '#description' => $this->t('Used for the player border, play control, speed control, and segment markers.'),
      '#states' => ['visible' => $custom_state],
      '#ajax' => $preview_ajax,
    ];
    $form['player_waveform_colour'] = [
      '#type' => 'color',
      '#title' => $this->t('Played waveform colour'),
      '#default_value' => $waveform_colour,
      '#states' => ['visible' => $custom_state],
      '#ajax' => $preview_ajax,
    ];
    $form['player_unplayed_waveform_colour'] = [
      '#type' => 'color',
      '#title' => $this->t('Unplayed waveform/bars colour'),
      '#default_value' => $unplayed_waveform_colour,
      '#states' => ['visible' => $custom_state],
      '#ajax' => $preview_ajax,
    ];
    $form['player_speed_control_colour'] = [
      '#type' => 'color',
      '#title' => $this->t('Control text colour'),
      '#default_value' => $speed_control_colour,
      '#description' => $this->t('Used for the speed selector border and value text.'),
      '#states' => ['visible' => $custom_state],
      '#ajax' => $preview_ajax,
    ];
    $form['player_control_background_colour'] = [
      '#type' => 'color',
      '#title' => $this->t('Control background colour'),
      '#default_value' => $control_background_colour,
      '#description' => $this->t('Used for the speed selector background.'),
      '#states' => ['visible' => $custom_state],
      '#ajax' => $preview_ajax,
    ];
    $form['player_background_colour'] = [
      '#type' => 'color',
      '#title' => $this->t('Player background colour'),
      '#default_value' => $background_colour,
      '#states' => ['visible' => $custom_state],
      '#ajax' => $preview_ajax,
    ];
    $form['player_text_colour'] = [
      '#type' => 'color',
      '#title' => $this->t('Player text colour'),
      '#default_value' => $text_colour,
      '#states' => ['visible' => $custom_state],
      '#ajax' => $preview_ajax,
    ];
    $form['player_height'] = [
      '#type' => 'select',
      '#title' => $this->t('Enhanced player height'),
      '#options' => [
        '4.5rem' => $this->t('4.5 rem'),
        '4rem' => $this->t('4 rem'),
        '3.5rem' => $this->t('3.5 rem'),
        '3rem' => $this->t('3 rem'),
        '2.5rem' => $this->t('2.5 rem'),
        '2rem' => $this->t('2 rem'),
        '1.5rem' => $this->t('1.5 rem'),
      ],
      '#default_value' => $player_height,
      '#ajax' => $preview_ajax,
    ];
    $form['player_display_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Enhanced player display'),
      '#options' => [
        'waveform' => $this->t('Waveform'),
        'bars' => $this->t('Bars'),
      ],
      '#default_value' => $display_style,
      '#description' => $this->t('Actual waveform uses the audio file’s amplitude data. Generic bars are a lightweight equalizer-style display.'),
      '#ajax' => $preview_ajax,
    ];
    $pricingData = $this->config('ai_narration.settings')->get('pricing_data_json')
      ?: json_encode(NarrationPricing::defaultData(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $pricingDataValue = (string) ($form_state->getValue('pricing_data_json') ?? $pricingData);
    try {
      $pricingRates = NarrationPricing::decode($pricingDataValue)['rates'];
    }
    catch (\InvalidArgumentException) {
      $pricingRates = [];
    }
    $form['narration_pricing'] = [
      '#type' => 'details',
      '#title' => $this->t('Narration Pricing'),
      '#open' => FALSE,
      '#weight' => 14,
    ];
    $form['narration_pricing']['pricing_data_guide'] = [
      '#type' => 'details',
      '#title' => $this->t('How narration pricing estimates work'),
      '#open' => TRUE,
      'summary' => [
        '#markup' => '<p>' . $this->t('Narration Voices estimates each preview from its full submitted text, including the spoken voice and model introduction.') . '</p>'
        . '<p>' . $this->t('Character-priced models use the character count multiplied by the configured USD rate per million characters. Token-priced models add text-token and generated-audio token estimates.') . '</p>'
        . '<p>' . $this->t('Gemini and OpenAI token estimates assume 900 input characters per minute of speech and 25 audio tokens per second. They are marked approximate. Rates are list prices and exclude plan credits, free allowances, discounts, taxes, and account-specific terms. Unmatched models show Unavailable.') . '</p>',
      ],
      'rate_table' => [
        '#type' => 'table',
        '#header' => [$this->t('Provider'), $this->t('Model match'), $this->t('Configured pricing'), $this->t('Source')],
        '#rows' => $this->pricingRateRows($pricingRates),
        '#empty' => $this->t('Pricing data is invalid. Use Update Pricing Data to load the bundled rate table, or correct the JSON below.'),
      ],
    ];
    $form['narration_pricing']['pricing_data_json'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Narration pricing data (JSON)'),
      '#default_value' => $pricingDataValue,
      '#rows' => 20,
      '#description' => $this->t('Editable provider list prices used on the Narration Voices page. Update Pricing Data loads the bundled rate table. It does not query live provider pricing APIs. Save changes before downloading the cost data.'),
    ];
    $form['narration_pricing']['update_pricing_data'] = [
      '#type' => 'submit',
      '#value' => $this->t('Update Pricing Data'),
      '#submit' => ['::updatePricingData'],
      '#limit_validation_errors' => [],
    ];
    $form['narration_pricing']['download_pricing_data'] = [
      '#type' => 'link',
      '#title' => $this->t('Download current cost data (JSON)'),
      '#url' => Url::fromUri('internal:/admin/config/ai/narration/pricing-data'),
      '#attributes' => ['class' => ['button']],
    ];
    $module_path = \Drupal::service('extension.list.module')->getPath('ai_narration');
    $test_audio_url = Url::fromUri('base:' . $module_path . '/css/ui-test-file.mp3')->toString();
    $form['player_preview'] = [
      '#type' => 'container',
      '#title' => $this->t('Player preview'),
      '#attributes' => ['id' => 'ai-narration-player-settings-preview', 'class' => ['ai-narration-result']],
      'audio_test' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['ai-narration-result']],
        'audio' => [
          '#type' => 'html_tag',
          '#tag' => 'audio',
          '#attributes' => [
            'controls' => TRUE,
            'preload' => 'metadata',
            'src' => $test_audio_url,
            'data-ai-narration-display-style' => $display_style,
            'data-ai-narration-player-colour-mode' => $colour_mode,
            'data-ai-narration-player-accent-colour' => $accent_colour,
            'data-ai-narration-player-waveform-colour' => $waveform_colour,
            'data-ai-narration-player-unplayed-waveform-colour' => $unplayed_waveform_colour,
            'data-ai-narration-player-speed-control-colour' => $speed_control_colour,
            'data-ai-narration-player-control-background-colour' => $control_background_colour,
            'data-ai-narration-player-background-colour' => $background_colour,
            'data-ai-narration-player-text-colour' => $text_colour,
            'data-ai-narration-player-height' => $player_height,
            'data-ai-narration-preview-position' => '0.45',
          ],
        ],
      ],
      '#weight' => 13,
    ];
    $player_settings = [
      'playerModeDefault' => $player_mode,
      'playerAccentColour' => $accent_colour,
      'playerColourMode' => $colour_mode,
      'playerWaveformColour' => $waveform_colour,
      'playerUnplayedWaveformColour' => $unplayed_waveform_colour,
      'playerSpeedControlColour' => $speed_control_colour,
      'playerControlBackgroundColour' => $control_background_colour,
      'playerBackgroundColour' => $background_colour,
      'playerTextColour' => $text_colour,
      'playerHeight' => $player_height,
      'playerDisplayStyle' => $display_style,
    ];
    $form['player_preview']['#attached'] = [
      'library' => ['ai_narration/enhanced_player'],
      'drupalSettings' => ['aiNarration' => $player_settings],
    ];
    return parent::buildForm($form, $form_state);
  }

  /** Refreshes the real player preview for the selected display style. */
  public function refreshPlayerPreview(array &$form, FormStateInterface $form_state): array {
    return $form['player_preview'];
  }

  /** Reloads the bundled, maintained pricing table in the settings form. */
  public function updatePricingData(array &$form, FormStateInterface $form_state): void {
    $form_state->setValue('pricing_data_json', json_encode(
      NarrationPricing::defaultData(),
      JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ));
    $form_state->setRebuild();
    $this->messenger()->addStatus($this->t('Bundled pricing data loaded. Save the settings to apply it.'));
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    try {
      NarrationPricing::decode((string) $form_state->getValue('pricing_data_json'));
    }
    catch (\InvalidArgumentException $exception) {
      $form_state->setErrorByName('pricing_data_json', $exception->getMessage());
    }
    parent::validateForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('ai_narration.settings')
      ->set('default_model', (string) $form_state->getValue('default_model'))
      ->set('skip_openai_moderation', (bool) $form_state->getValue('skip_openai_moderation'))
      ->set('player_mode', (string) $form_state->getValue('player_mode'))
      ->set('player_accent_colour', (string) $form_state->getValue('player_accent_colour'))
      ->set('player_colour_mode', (string) $form_state->getValue('player_colour_mode'))
      ->set('player_waveform_colour', (string) $form_state->getValue('player_waveform_colour'))
      ->set('player_unplayed_waveform_colour', (string) $form_state->getValue('player_unplayed_waveform_colour'))
      ->set('player_speed_control_colour', (string) $form_state->getValue('player_speed_control_colour'))
      ->set('player_control_background_colour', (string) $form_state->getValue('player_control_background_colour'))
      ->set('player_background_colour', (string) $form_state->getValue('player_background_colour'))
      ->set('player_text_colour', (string) $form_state->getValue('player_text_colour'))
      ->set('player_height', (string) $form_state->getValue('player_height'))
      ->set('player_display_style', (string) $form_state->getValue('player_display_style'))
      ->set('pricing_data_json', json_encode(NarrationPricing::decode((string) $form_state->getValue('pricing_data_json')), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
      ->save();
    parent::submitForm($form, $form_state);
  }

  /** Builds rows describing the rates currently being edited. */
  private function pricingRateRows(array $rates): array {
    $rows = [];
    foreach ($rates as $rate) {
      $pricing = $rate['unit'] === 'characters'
        ? $this->t('$@rate per 1 million characters', ['@rate' => number_format((float) $rate['usd_per_million'], 2)])
        : $this->t('$@input per 1 million text tokens + $@audio per 1 million audio tokens. Duration is estimated.', [
          '@input' => number_format((float) $rate['input_usd_per_million_tokens'], 2),
          '@audio' => number_format((float) $rate['audio_usd_per_million_tokens'], 2),
        ]);
      $source = !empty($rate['source_url'])
        ? [
          '#type' => 'link',
          '#title' => $this->t('Provider pricing'),
          '#url' => Url::fromUri((string) $rate['source_url']),
        ]
        : ['#plain_text' => $this->t('Not provided')];
      $rows[] = [
        ['data' => ['#plain_text' => (string) $rate['provider']]],
        ['data' => ['#plain_text' => (string) $rate['model_contains']]],
        ['data' => ['#plain_text' => (string) $pricing]],
        ['data' => $source],
      ];
    }
    return $rows;
  }

}
