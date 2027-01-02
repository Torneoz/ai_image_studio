<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Form;

use Drupal\ai_narration\Batch\NarrationChapterBatch;
use Drupal\ai_narration\Service\NarrationDurationInspector;
use Drupal\ai_narration\Service\NarrationGenerator;
use Drupal\ai_narration\Service\NarrationMediaPublisher;
use Drupal\ai_narration\Service\NarrationSourceLoader;
use Drupal\ai_narration\Service\NarrationTextChunker;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Uses a project selector for narration chapters.
 */
final class NarrationChapterForm extends ContentEntityForm {

  protected NarrationGenerator $generator;

  protected FileUrlGeneratorInterface $fileUrlGenerator;

  protected NarrationMediaPublisher $mediaPublisher;

  protected ?NarrationDurationInspector $durationInspector = NULL;

  protected NarrationSourceLoader $sourceLoader;

  protected NarrationTextChunker $textChunker;

  public function __construct(
    $entity_repository,
    $entity_type_bundle_info,
    $time,
    NarrationGenerator $generator,
    FileUrlGeneratorInterface $file_url_generator,
    NarrationMediaPublisher $media_publisher,
    NarrationDurationInspector $duration_inspector,
    NarrationSourceLoader $source_loader,
    NarrationTextChunker $text_chunker,
  ) {
    parent::__construct($entity_repository, $entity_type_bundle_info, $time);
    $this->generator = $generator;
    $this->fileUrlGenerator = $file_url_generator;
    $this->mediaPublisher = $media_publisher;
    $this->durationInspector = $duration_inspector;
    $this->sourceLoader = $source_loader;
    $this->textChunker = $text_chunker;
  }

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity.repository'),
      $container->get('entity_type.bundle.info'),
      $container->get('datetime.time'),
      $container->get('ai_narration.generator'),
      $container->get('file_url_generator'),
      $container->get('ai_narration.media_publisher'),
      $container->get('ai_narration.duration_inspector'),
      $container->get('ai_narration.source_loader'),
      $container->get('ai_narration.text_chunker'),
    );
  }

  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $projects = $this->entityTypeManager->getStorage('ai_narration_project')->loadMultiple();
    $options = [];
    foreach ($projects as $project) {
      $options[$project->id()] = (string) $project->label();
    }
    $element =& $form['project_id']['widget'][0]['target_id'];
    $element['#type'] = 'select';
    $element['#options'] = $options;
    $requested_project = (int) \Drupal::request()->query->get('project', 0);
    $element['#default_value'] = $this->entity->get('project_id')->target_id ?: (isset($options[$requested_project]) ? $requested_project : NULL);
    $element['#empty_option'] = $this->t('- Select a project -');
    $element['#multiple'] = FALSE;
    $element['#size'] = 1;
    $element['#description'] = $this->t('Choose the narration project whose settings this chapter will inherit.');
    if ($this->entity->isNew() && !empty($element['#default_value'])) {
      $positions = $this->entityTypeManager->getStorage('ai_narration_chapter')->getQuery()
        ->accessCheck(FALSE)
        ->condition('project_id', (int) $element['#default_value'])
        ->sort('position', 'DESC')
        ->range(0, 1)
        ->execute();
      $last = $positions ? $this->entityTypeManager->getStorage('ai_narration_chapter')->load(reset($positions)) : NULL;
      $form['position']['widget'][0]['value']['#default_value'] = $last ? (int) $last->get('position')->value + 1 : 1;
    }
    $this->buildSourceControls($form, $form_state);
    if ($loaded_text = $form_state->get('loaded_source_text')) {
      $form['text']['widget'][0]['value']['#default_value'] = $loaded_text;
    }
    $text_element =& $form['text']['widget'][0]['value'];
    $text_element['#prefix'] = '<div id="ai-narration-chapter-text-wrapper">';
    $text_element['#suffix'] = '</div>';
    $text_element['#attributes']['data-ai-narration-text'] = TRUE;
    $project_id = (int) ($form_state->getValue(['project_id', 0, 'target_id']) ?? $element['#default_value'] ?? 0);
    $project = $project_id ? ($projects[$project_id] ?? NULL) : NULL;
    $selected_model = (string) ($form_state->getValue(['job_settings', 'model']) ?? '');
    $model = $selected_model !== '' ? $selected_model : (string) ($project?->get('model')->value ?? '');
    $limit = $project
      ? $this->generator->getInputCharacterLimit($model)
      : NULL;
    $limit_label = $project === NULL
      ? $this->t('Select a project to show its model limit.')
      : ($limit === NULL
        ? $this->t('No application limit is available for this provider.')
        : $this->t('Model limit: @limit characters', ['@limit' => number_format($limit)]));
    $form['text_count'] = [
      '#type' => 'item',
      '#weight' => -6,
      '#attributes' => ['id' => 'ai-narration-text-count'],
      '#markup' => '<span data-ai-narration-character-count>' . mb_strlen((string) ($form_state->getValue(['text', 0, 'value']) ?? $text_element['#default_value'])) . '</span> ' . $this->t('characters') . ' · <span data-ai-narration-limit-label>' . $limit_label . '</span><br><span data-ai-narration-estimate></span><br><span data-ai-narration-detected-language></span>',
    ];
    $form['#attached']['library'][] = 'ai_narration/character_counter';
    $form['#attached']['drupalSettings']['aiNarration']['estimateLimit'] = $limit !== NULL ? min($limit, max(100, (int) ($project->get('max_input_characters')->value ?: $limit))) : 4096;
    $native_speed = (float) ($project?->get('speed')->value ?: 1);
    $project_render_speed = (float) ($project?->get('render_speed')->value ?: 1);
    $selected_render_speed = (float) ($form_state->getValue(['job_settings', 'render_speed']) ?? $project_render_speed);
    $form['#attached']['drupalSettings']['aiNarration']['estimateSpeed'] = $native_speed * $selected_render_speed;
    $form['#attached']['library'][] = 'ai_narration/enhanced_player';
    $site_player_mode = (string) (\Drupal::config('ai_narration.settings')->get('player_mode') ?: 'native');
    $saved_player_mode = (string) (\Drupal::service('user.data')->get('ai_narration', $this->currentUser()->id(), 'player_mode') ?? '');
    $form['player_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Audio player display'),
      '#options' => [
        '' => $this->t('Use site default (@mode)', ['@mode' => $site_player_mode === 'enhanced' ? $this->t('enhanced') : $this->t('native')]),
        'native' => $this->t('Native browser player'),
        'enhanced' => $this->t('Enhanced narration player'),
      ],
      '#default_value' => $form_state->getValue('player_mode') ?? $saved_player_mode,
      '#description' => $this->t('Your selection is remembered for future narration work.'),
      '#weight' => -5.5,
      '#attributes' => ['data-ai-narration-player-mode' => TRUE],
    ];
    $form['#attached']['drupalSettings']['aiNarration']['playerModeDefault'] = $site_player_mode;
    $form['#attached']['drupalSettings']['aiNarration']['playerAccentColour'] = (string) (\Drupal::config('ai_narration.settings')->get('player_accent_colour') ?: '#24c7b9');
    $form['#attached']['drupalSettings']['aiNarration']['playerColourMode'] = (string) (\Drupal::config('ai_narration.settings')->get('player_colour_mode') ?: 'default');
    $form['#attached']['drupalSettings']['aiNarration']['playerWaveformColour'] = (string) (\Drupal::config('ai_narration.settings')->get('player_waveform_colour') ?: '#74fff0');
    $form['#attached']['drupalSettings']['aiNarration']['playerUnplayedWaveformColour'] = (string) (\Drupal::config('ai_narration.settings')->get('player_unplayed_waveform_colour') ?: '#4c898a');
    $form['#attached']['drupalSettings']['aiNarration']['playerSpeedControlColour'] = (string) (\Drupal::config('ai_narration.settings')->get('player_speed_control_colour') ?: '#e9fffc');
    $form['#attached']['drupalSettings']['aiNarration']['playerControlBackgroundColour'] = (string) (\Drupal::config('ai_narration.settings')->get('player_control_background_colour') ?: '#0c2527');
    $form['#attached']['drupalSettings']['aiNarration']['playerBackgroundColour'] = (string) (\Drupal::config('ai_narration.settings')->get('player_background_colour') ?: '#102b2d');
    $form['#attached']['drupalSettings']['aiNarration']['playerTextColour'] = (string) (\Drupal::config('ai_narration.settings')->get('player_text_colour') ?: '#e9fffc');
    $form['#attached']['drupalSettings']['aiNarration']['playerHeight'] = (string) (\Drupal::config('ai_narration.settings')->get('player_height') ?: '4rem');
    $form['#attached']['drupalSettings']['aiNarration']['playerDisplayStyle'] = (string) (\Drupal::config('ai_narration.settings')->get('player_display_style') ?: 'waveform');
    foreach ($this->generator->getModelOptions() as $model_option => $label) {
      $form['#attached']['drupalSettings']['aiNarration']['modelCharacterLimits'][$model_option] = $this->generator->getInputCharacterLimit($model_option);
    }
    if (!$this->entity->isNew()) {
      $form['#cache']['max-age'] = 0;
      $this->buildJobSettings($form, $form_state);
      $this->buildPreviousGenerationResult($form, $form_state);
      $generation = \Drupal::keyValue('ai_narration.chapter_generation')->get((int) $this->entity->id(), []);
      $generationActive = in_array($generation['status'] ?? '', ['queued', 'processing'], TRUE);
      if ($generationActive) {
        $total = max(1, (int) ($generation['total'] ?? 1));
        $current = min($total, max(0, (int) ($generation['current'] ?? 0)));
        $activeSegment = (int) ($generation['active_part'] ?? 0);
        $segmentItems = [];
        for ($segment = 1; $segment <= $total; $segment++) {
          $status = $segment <= $current
            ? $this->t('Complete')
            : ($segment === $activeSegment ? $this->t('Generating') : $this->t('Queued'));
          $segmentItems[] = $this->t('Segment @segment — @status', ['@segment' => $segment, '@status' => $status]);
        }
        $form['generation_progress'] = [
          '#type' => 'details',
          '#title' => $this->t('Narration batch progress'),
          '#open' => TRUE,
          '#weight' => 88,
          'message' => [
            '#type' => 'item',
            '#plain_text' => (string) ($current >= $total
              ? $this->t('All segments are generated. Resume the batch to assemble the final audio.')
              : ($generation['message'] ?? $this->t('Generation is in progress.'))),
          ],
          'progress' => [
            '#type' => 'html_tag',
            '#tag' => 'progress',
            '#value' => $this->t('@current of @total segments completed', ['@current' => $current, '@total' => $total]),
            '#attributes' => [
              'value' => $current,
              'max' => $total,
              'aria-label' => $this->t('Narration segment progress'),
            ],
          ],
          'counts' => [
            '#type' => 'item',
            '#plain_text' => $this->t('@current of @total segments completed.', ['@current' => $current, '@total' => $total]),
          ],
          'segments' => [
            '#theme' => 'item_list',
            '#title' => $this->t('Segments'),
            '#items' => $segmentItems,
          ],
        ];
        $batchId = (int) ($generation['batch_id'] ?? 0);
        if ($batchId === 0) {
          $batchId = $this->findActiveChapterBatch((int) $this->entity->id()) ?? 0;
        }
        if ($batchId > 0) {
          $form['generation_progress']['resume'] = [
            '#type' => 'link',
            '#title' => $this->t('Resume batch progress'),
            '#url' => Url::fromRoute('system.batch_page.html', [], [
              'query' => ['id' => $batchId, 'op' => 'start'],
            ]),
            '#attributes' => ['class' => ['button']],
          ];
        }
        if (isset($form['job_settings'])) {
          $form['job_settings']['#disabled'] = TRUE;
        }
      }
      elseif (($generation['status'] ?? '') === 'failed') {
        $form['generation_progress'] = [
          '#type' => 'item',
          '#title' => $this->t('Last narration generation failed'),
          '#plain_text' => (string) ($generation['message'] ?? $this->t('Generation failed.')),
          '#weight' => 88,
        ];
      }
      $form['generate_narration'] = [
        '#type' => 'submit',
        '#value' => $this->t('Generate narration'),
        '#weight' => 89,
        '#submit' => ['::submitForm', '::save', '::startNarrationBatch'],
      ];
      if ($generationActive) {
        $form['generate_narration']['#access'] = FALSE;
      }
      $form['#attached']['library'][] = 'ai_narration/audio_share';
      $form['generation_feedback'] = [
        '#type' => 'container',
        '#weight' => 90,
        '#attributes' => ['id' => 'ai-narration-chapter-feedback', 'class' => ['ai-narration-result']],
      ];
      $this->buildGenerationFeedback($form['generation_feedback'], $form_state);
      if (\Drupal::moduleHandler()->moduleExists('ai_storyboard')) {
        $form['storyboard_id']['#access'] = TRUE;
      }
    }
    return $form;
  }

  /**
   * Builds the source picker without coupling a chapter to live remote content.
   */
  private function buildSourceControls(array &$form, FormStateInterface $form_state): void {
    $saved = [
      'type' => (string) ($this->entity->get('source_type')->value ?: 'local'),
      'url' => (string) $this->entity->get('source_url')->value,
      'entity_type' => (string) $this->entity->get('source_entity_type')->value,
      'entity_id' => (int) $this->entity->get('source_entity_id')->value,
      'label' => (string) $this->entity->get('source_label')->value,
      'fetched' => (int) $this->entity->get('source_fetched')->value,
    ];
    $values = $form_state->getValue('source') ?? $saved;
    $type = in_array($values['type'] ?? '', ['local', 'remote_url', 'entity'], TRUE) ? $values['type'] : 'local';
    $entity_types = ['node' => $this->t('Content item')];
    if (\Drupal::moduleHandler()->moduleExists('ai_storyboard')) {
      $entity_types['ai_storyboard_scene'] = $this->t('Storyboard scene');
    }
    $entityType = isset($entity_types[$values['entity_type'] ?? '']) ? (string) $values['entity_type'] : 'node';
    $bundles = $entityType === 'node'
      ? array_map(static fn ($type) => $type->label(), $this->entityTypeManager->getStorage('node_type')->loadMultiple())
      : [];
    $bundle = $values['bundle'] ?? '';
    $sourceEntity = !empty($values['entity_id']) ? $this->entityTypeManager->getStorage($entityType)->load((int) $values['entity_id']) : NULL;

    $form['source'] = [
      '#type' => 'details',
      '#title' => $this->t('Narration text source'),
      '#description' => $this->t('Loading a source copies it into Narration text as an editable snapshot. It is never refreshed automatically before generation.'),
      '#open' => $type !== 'local',
      '#tree' => TRUE,
      '#weight' => -7.5,
      '#attributes' => ['id' => 'ai-narration-chapter-source'],
    ];
    $form['source']['type'] = [
      '#type' => 'radios',
      '#title' => $this->t('Source'),
      '#options' => ['local' => $this->t('Local text'), 'remote_url' => $this->t('Remote URL'), 'entity' => $this->t('Local content or storyboard scene')],
      '#default_value' => $type,
      '#description' => $this->t('Local text is written directly below. A remote URL or local entity must be explicitly loaded.'),
      '#ajax' => ['callback' => '::refreshSourceControls', 'wrapper' => 'ai-narration-chapter-source', 'event' => 'change', 'progress' => ['type' => 'throbber']],
    ];
    $form['source']['url'] = [
      '#type' => 'url',
      '#title' => $this->t('Remote URL'),
      '#default_value' => $values['url'] ?? '',
      '#access' => $type === 'remote_url',
      '#description' => $this->t('A public HTTP(S) page. The readable article or main content will be copied into Narration text.'),
    ];
    $form['source']['bundle'] = [
      '#type' => 'select',
      '#title' => $this->t('Content type'),
      '#options' => $bundles,
      '#default_value' => $bundle,
      '#empty_option' => $this->t('- Any content type -'),
      '#access' => $type === 'entity' && $entityType === 'node',
      '#description' => $this->t('Limit content suggestions to a content type.'),
      '#ajax' => ['callback' => '::refreshSourceControls', 'wrapper' => 'ai-narration-chapter-source', 'event' => 'change', 'progress' => ['type' => 'throbber']],
    ];
    $form['source']['entity_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Content type'),
      '#options' => $entity_types,
      '#default_value' => $entityType,
      '#access' => $type === 'entity',
      '#ajax' => ['callback' => '::refreshSourceControls', 'wrapper' => 'ai-narration-chapter-source', 'event' => 'change', 'progress' => ['type' => 'throbber']],
    ];
    $form['source']['entity_id'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Entity'),
      '#target_type' => $entityType,
      '#selection_settings' => $entityType !== 'node' || $bundle === '' ? [] : ['target_bundles' => [$bundle]],
      '#default_value' => $sourceEntity,
      '#access' => $type === 'entity',
      '#description' => $this->t('Select the content item or Storyboard scene for this narration chapter.'),
    ];
    if ($entityType === 'ai_storyboard_scene' && !empty($values['entity_id'])) {
      $form['source']['scene_link'] = [
        '#type' => 'link',
        '#title' => $this->t('Open linked Storyboard scene'),
        '#url' => \Drupal\Core\Url::fromRoute('entity.ai_storyboard_scene.canonical', ['ai_storyboard_scene' => (int) $values['entity_id']]),
        '#access' => $type === 'entity',
      ];
    }
    if ($type !== 'local') {
      $form['source']['load'] = [
        '#type' => 'submit',
        '#value' => $this->t('Load source into narration text'),
        '#submit' => ['::loadSource'],
        '#limit_validation_errors' => [['source']],
        '#ajax' => ['callback' => '::loadSourceAjax', 'progress' => ['type' => 'throbber', 'message' => $this->t('Loading source…')]],
      ];
    }
    if ($saved['fetched']) {
      $form['source']['loaded'] = ['#markup' => $this->t('Current snapshot loaded from <strong>@source</strong> on @date. It can be edited below.', ['@source' => $saved['label'] ?: ($saved['url'] ?: $saved['type']), '@date' => \Drupal::service('date.formatter')->format($saved['fetched'], 'short')])];
    }
  }

  /** AJAX callback for the source-picker controls. */
  public function refreshSourceControls(array &$form, FormStateInterface $form_state): array {
    return $form['source'];
  }

  /** Replaces source controls and the loaded narration text. */
  public function loadSourceAjax(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    $response->addCommand(new ReplaceCommand('#ai-narration-chapter-source', $form['source']));
    $response->addCommand(new ReplaceCommand('#ai-narration-chapter-text-wrapper', $form['text']['widget'][0]['value']));
    $response->addCommand(new ReplaceCommand('#ai-narration-text-count', $form['text_count']));
    return $response;
  }

  /** Copies an explicitly selected source into the editable narration snapshot. */
  public function loadSource(array &$form, FormStateInterface $form_state): void {
    $source = $form_state->getValue('source') ?? [];
    try {
      if (($source['type'] ?? '') === 'remote_url') {
        $url = trim((string) ($source['url'] ?? ''));
        if ($url === '') {
          throw new \RuntimeException('Enter a remote URL to load.');
        }
        $loaded = $this->sourceLoader->loadUrl($url);
        $source['url'] = $url;
        $source['entity_type'] = '';
        $source['entity_id'] = 0;
      }
      elseif (($source['type'] ?? '') === 'entity') {
        $entityType = (string) ($source['entity_type'] ?? 'node');
        $allowed_types = ['node'];
        if (\Drupal::moduleHandler()->moduleExists('ai_storyboard')) {
          $allowed_types[] = 'ai_storyboard_scene';
        }
        if (!in_array($entityType, $allowed_types, TRUE)) {
          throw new \RuntimeException('Choose a content item or Storyboard scene.');
        }
        $entityId = (int) ($source['entity_id'] ?? 0);
        if ($entityType === '' || $entityId <= 0) {
          throw new \RuntimeException('Choose a local entity to load.');
        }
        $loaded = $this->sourceLoader->loadEntity($entityType, $entityId);
        $source['entity_type'] = $entityType;
        $source['url'] = '';
      }
      else {
        throw new \RuntimeException('Choose a remote URL or local entity source.');
      }
      $source['label'] = $loaded['title'];
      $source['fetched'] = $this->time->getRequestTime();
      $form_state->setValue('source', $source);
      $form_state->setValue(['text', 0, 'value'], $loaded['text']);
      $form_state->set('loaded_source_text', $loaded['text']);
      // Entity widgets retain submitted browser input during an AJAX rebuild.
      // Update that input too, so the loaded snapshot is visible immediately.
      $input = $form_state->getUserInput();
      $input['text'][0]['value'] = $loaded['text'];
      $form_state->setUserInput($input);
      $this->messenger()->addStatus($this->t('Loaded @characters characters from @source. Review and save the editable narration text.', ['@characters' => number_format(mb_strlen($loaded['text'])), '@source' => $loaded['title']]));
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('Source could not be loaded: @error', ['@error' => $exception->getMessage()]));
    }
    $form_state->setRebuild();
  }

  /** @return array<string, string> */
  private function getContentEntityTypeOptions(): array {
    $options = [];
    foreach ($this->entityTypeManager->getDefinitions() as $id => $definition) {
      if ($definition->getGroup() === 'content' && $definition->hasHandlerClass('storage')) {
        $options[$id] = (string) $definition->getLabel();
      }
    }
    asort($options, SORT_NATURAL | SORT_FLAG_CASE);
    return $options;
  }

  /** {@inheritdoc} */
  public function buildEntity(array $form, FormStateInterface $form_state) {
    $entity = parent::buildEntity($form, $form_state);
    $source = $form_state->getValue('source');
    if (is_array($source)) {
      $entity->set('source_type', $source['type'] ?? 'local');
      $entity->set('source_url', $source['type'] === 'remote_url' ? ($source['url'] ?? '') : '');
      $entity->set('source_entity_type', $source['type'] === 'entity' ? ($source['entity_type'] ?? '') : '');
      $entity->set('source_entity_id', $source['type'] === 'entity' ? (int) ($source['entity_id'] ?? 0) : 0);
      $entity->set('source_label', $source['label'] ?? '');
      $entity->set('source_fetched', (int) ($source['fetched'] ?? 0));
    }
    return $entity;
  }

  /**
   * Builds non-persistent overrides for the current generation only.
   */
  private function buildJobSettings(array &$form, FormStateInterface $form_state): void {
    $project = $this->entity->get('project_id')->entity;
    if ($project === NULL) {
      return;
    }
    $metadata = json_decode((string) $this->entity->get('generation_metadata')->value, TRUE) ?: [];
    $overrides = $metadata['parameters'] ?? [];
    $defaults = [
      'model' => (string) ($metadata['model'] ?? $project->get('model')->value),
      'voice' => (string) ($metadata['voice'] ?? $project->get('voice')->value),
      'format' => (string) ($metadata['format'] ?? $project->get('format')->value),
      'speed' => (string) ($overrides['speed'] ?? ($project->get('speed')->value ?: '1')),
      'render_speed' => (string) ($overrides['render_speed'] ?? ($project->get('render_speed')->value ?: '1')),
      'language' => (string) ($overrides['language'] ?? $project->get('language')->value),
      'text_normalization' => (bool) ($overrides['text_normalization'] ?? $project->get('text_normalization')->value),
    ];
    $settings = $form_state->getValue('job_settings') ?? [];
    $models = $this->generator->getModelOptions();
    $model = (string) ($settings['model'] ?? $defaults['model']);
    $model = isset($models[$model]) ? $model : '';
    $voices = $model === '' ? [] : $this->generator->getVoiceOptions($model);
    $formats = $model === '' ? [] : $this->generator->getFormatOptions($model);
    $provider = explode('__', $model, 2)[0] ?? '';

    $form['job_settings'] = [
      '#type' => 'details',
      '#title' => $this->t('Project Narration settings'),
      '#description' => $this->t('These values start with the parent Project defaults. Changes are used only for this generation and do not alter the Project or Chapter.'),
      '#open' => FALSE,
      '#tree' => TRUE,
      '#weight' => 80,
      '#attributes' => ['id' => 'ai-narration-chapter-job-settings'],
    ];
    $form['job_settings']['model'] = [
      '#type' => 'select',
      '#title' => $this->t('Text-to-speech model'),
      '#options' => $models,
      '#empty_option' => $this->t('- Select a model -'),
      '#default_value' => $model,
      '#description' => $this->t('Provider and model for this one generation.'),
      '#attributes' => ['data-ai-narration-model-select' => TRUE],
      '#ajax' => ['callback' => '::refreshJobSettings', 'wrapper' => 'ai-narration-chapter-job-settings', 'progress' => ['type' => 'throbber'], 'event' => 'change'],
    ];
    $form['job_settings']['voice'] = [
      '#type' => 'select',
      '#title' => $this->t('Voice'),
      '#options' => $voices,
      '#empty_option' => $this->t('- Provider default -'),
      '#default_value' => isset($voices[$settings['voice'] ?? $defaults['voice']]) ? ($settings['voice'] ?? $defaults['voice']) : '',
      '#description' => $this->t('Voice used for this one generation.'),
    ];
    $form['job_settings']['format'] = [
      '#type' => 'select',
      '#title' => $this->t('Output format'),
      '#options' => $formats,
      '#empty_option' => $this->t('- Provider default -'),
      '#default_value' => isset($formats[$settings['format'] ?? $defaults['format']]) ? ($settings['format'] ?? $defaults['format']) : '',
      '#description' => $this->t('Audio encoding for this one generation when supported by the provider.'),
    ];
    $form['job_settings']['speed'] = [
      '#type' => 'number',
      '#title' => $this->t('Speech speed'),
      '#default_value' => $settings['speed'] ?? $defaults['speed'],
      '#min' => $provider === 'openai' ? 0.25 : 0.7,
      '#max' => $provider === 'openai' ? 4 : ($provider === 'elevenlabs' ? 1.2 : 1.5),
      '#step' => 0.05,
      '#access' => in_array($provider, ['openai', 'grok', 'elevenlabs'], TRUE),
      '#description' => $this->t('Playback-speed multiplier for this one generation.'),
    ];
    $form['job_settings']['render_speed'] = [
      '#type' => 'number',
      '#title' => $this->t('Final audio speed'),
      '#default_value' => $settings['render_speed'] ?? $defaults['render_speed'],
      '#min' => 0.5,
      '#max' => 1,
      '#step' => 0.05,
      '#description' => $this->t('Adjusts the finished audio after synthesis for any model while preserving pitch. 0.80 plays at 80% speed.'),
    ];
    if ($provider === 'gemini') {
      $language_options = [
        '' => $this->t('Auto-detect from narration text'),
        'en-AU' => $this->t('English (Australia)'),
        'en-GB' => $this->t('English (United Kingdom)'),
        'en-US' => $this->t('English (United States)'),
        'de-DE' => $this->t('German (Germany)'),
        'es-ES' => $this->t('Spanish (Spain)'),
        'es-US' => $this->t('Spanish (United States)'),
        'fr-FR' => $this->t('French (France)'),
        'fr-CA' => $this->t('French (Canada)'),
        'hi-IN' => $this->t('Hindi (India)'),
        'it-IT' => $this->t('Italian (Italy)'),
        'ja-JP' => $this->t('Japanese (Japan)'),
        'ko-KR' => $this->t('Korean (Korea)'),
        'pt-BR' => $this->t('Portuguese (Brazil)'),
        'ru-RU' => $this->t('Russian (Russia)'),
      ];
      $language = (string) ($settings['language'] ?? $defaults['language']);
      $form['job_settings']['language'] = [
        '#type' => 'select',
        '#title' => $this->t('Speech language / accent'),
        '#options' => $language_options,
        '#default_value' => isset($language_options[$language]) ? $language : '',
        '#description' => $this->t('Choose a locale to guide synthesis, including Australian, British, or American English. Leave on Auto-detect for Gemini to infer the language from the narration text.'),
      ];
    }
    elseif ($provider === 'grok') {
      $language_options = [
        'auto' => $this->t('Auto-detect'),
        'en' => $this->t('English'),
        'ar-EG' => $this->t('Arabic (Egypt)'),
        'ar-SA' => $this->t('Arabic (Saudi Arabia)'),
        'ar-AE' => $this->t('Arabic (UAE)'),
        'bn' => $this->t('Bengali'),
        'zh' => $this->t('Chinese'),
        'fr' => $this->t('French'),
        'de' => $this->t('German'),
        'hi' => $this->t('Hindi'),
        'id' => $this->t('Indonesian'),
        'it' => $this->t('Italian'),
        'ja' => $this->t('Japanese'),
        'ko' => $this->t('Korean'),
        'pt-BR' => $this->t('Portuguese (Brazil)'),
        'pt-PT' => $this->t('Portuguese (Portugal)'),
        'ru' => $this->t('Russian'),
        'es-MX' => $this->t('Spanish (Mexico)'),
        'es-ES' => $this->t('Spanish (Spain)'),
        'tr' => $this->t('Turkish'),
        'vi' => $this->t('Vietnamese'),
      ];
      $language = (string) (($settings['language'] ?? $defaults['language']) ?: 'auto');
      $form['job_settings']['language'] = [
        '#type' => 'select',
        '#title' => $this->t('Language / accent'),
        '#options' => $language_options,
        '#default_value' => isset($language_options[$language]) ? $language : 'auto',
        '#description' => $this->t('Auto-detect uses the narration text. Choose a supported locale to guide the voice.'),
      ];
    }
    elseif ($provider === 'elevenlabs') {
      $form['job_settings']['language'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Language code'),
        '#default_value' => $settings['language'] ?? $defaults['language'],
        '#maxlength' => 8,
        '#description' => $this->t('Optional language code for this generation, such as en, fr, or ja. ElevenLabs accent is primarily determined by the selected voice.'),
      ];
    }
    $form['job_settings']['text_normalization'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Normalize text before speaking'),
      '#default_value' => $settings['text_normalization'] ?? $defaults['text_normalization'],
      '#access' => $provider === 'grok',
      '#description' => $this->t('Expands numbers, abbreviations, and symbols before synthesis.'),
    ];
  }

  public function refreshJobSettings(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    $response->addCommand(new ReplaceCommand('#ai-narration-chapter-job-settings', $form['job_settings']));
    $response->addCommand(new ReplaceCommand('#ai-narration-text-count', $form['text_count']));
    return $response;
  }

  /** Builds duration-based labels for an existing segmented narration. */
  private function segmentMarkers(array $files): array {
    $markers = [];
    foreach ($files as $index => $file) {
      $markers[] = [
        'duration' => $this->getDurationInspector()->getDuration($file) ?? 0.0,
        'label' => 'Part ' . ($index + 1),
      ];
    }
    return $markers;
  }

  /**
   * Shows the durable result saved by the last successful generation.
   */
  private function buildPreviousGenerationResult(array &$form, FormStateInterface $form_state): void {
    $files = [];
    foreach ($this->entity->get('audio_files')->referencedEntities() as $audio_file) {
      $files[] = $audio_file;
    }
    $file = $this->entity->get('last_generated_audio')->entity;
    $metadata = json_decode((string) $this->entity->get('generation_metadata')->value, TRUE) ?: [];
    if (!empty($metadata['file_ids'])) {
      $latest_ids = array_map('intval', $metadata['file_ids']);
      $files = array_values(array_filter($files, static fn ($audio_file) => in_array((int) $audio_file->id(), $latest_ids, TRUE)));
    }
    if ($files === [] && $file) {
      $files[] = $file;
    }
    $file ??= end($files) ?: NULL;
    if ($file === NULL && $metadata === []) {
      return;
    }
    $form['previous_generation_result'] = [
      '#type' => 'details',
      '#title' => $this->t('Previous Generation Result'),
      '#open' => FALSE,
      '#weight' => 85,
      '#attributes' => ['id' => 'ai-narration-chapter-previous-result', 'class' => ['ai-narration-result']],
    ];
    if ($files !== []) {
      $url = $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri());
      $form['previous_generation_result']['actions'] = ['#type' => 'container', '#attributes' => ['class' => ['ai-narration-result__actions']]];
      if (!empty($metadata['entire_file_id']) && ($entire = $this->entityTypeManager->getStorage('file')->load((int) $metadata['entire_file_id']))) {
        $entire_url = $this->fileUrlGenerator->generateAbsoluteString($entire->getFileUri());
        $file = $entire;
        $url = $entire_url;
        $markers = $metadata['segment_durations'] ?? $this->segmentMarkers($files);
        $form['previous_generation_result']['actions']['entire'] = ['#type' => 'container', '#attributes' => ['class' => ['ai-narration-result__segment']], 'label' => ['#markup' => '<strong>' . $this->t('Entire') . '</strong>'], 'player' => ['#type' => 'html_tag', '#tag' => 'audio', '#attributes' => ['controls' => TRUE, 'src' => $entire_url, 'data-ai-narration-segment-markers' => json_encode($markers)]], 'download' => ['#type' => 'link', '#title' => $this->t('Download entire audio'), '#url' => Url::fromUri($entire_url), '#attributes' => ['download' => TRUE, 'class' => ['button']]]];
      }
      foreach ($files as $index => $audio_file) {
        $audio_url = $this->fileUrlGenerator->generateAbsoluteString($audio_file->getFileUri());
        $form['previous_generation_result']['actions']['segment_' . $index] = ['#type' => 'container', '#attributes' => ['class' => ['ai-narration-result__segment']], 'label' => ['#markup' => '<strong>' . $this->t('Part @part', ['@part' => $index + 1]) . '</strong>'], 'player' => ['#type' => 'html_tag', '#tag' => 'audio', '#attributes' => ['controls' => TRUE, 'src' => $audio_url]], 'download' => ['#type' => 'link', '#title' => $this->t('Download part @part', ['@part' => $index + 1]), '#url' => Url::fromUri($audio_url), '#attributes' => ['download' => TRUE, 'class' => ['button']]]];
      }
      $form['previous_generation_result']['actions']['share'] = [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => $this->t('Share previous audio'),
        '#attributes' => ['type' => 'button', 'class' => ['button', 'ai-narration-share'], 'data-ai-narration-share-url' => $url, 'data-ai-narration-share-title' => $this->t('Narration: @title', ['@title' => $this->entity->label()])],
      ];
      if ($media_url = $form_state->get('previous_media_url')) {
        $form['previous_generation_result']['media_saved'] = $this->buildMediaSaveStatus($media_url);
        $form['previous_generation_result']['actions']['view_media'] = [
          '#type' => 'link',
          '#title' => $this->t('View previous audio in Media Library'),
          '#url' => Url::fromUri($media_url),
          '#attributes' => ['class' => ['button']],
        ];
      }
      else {
        $form['previous_generation_result']['actions']['save_media'] = [
          '#type' => 'submit',
          '#value' => $this->t('Save previous to Media Library'),
          '#name' => 'save_previous_media',
          '#submit' => ['::savePreviousToMedia'],
          '#limit_validation_errors' => [],
          '#ajax' => ['callback' => '::ajaxGenerate', 'wrapper' => 'ai-narration-chapter-feedback'],
          '#attributes' => ['class' => ['button']],
        ];
      }
      if ($this->linkedStoryboard($form_state)) {
        $form['previous_generation_result']['actions']['save_storyboard'] = $this->storyboardButton(TRUE);
      }
    }
    if ($metadata !== []) {
      $items = [];
      $items[] = $this->t('Segments: @count', ['@count' => count($files)]);
      foreach ($metadata as $key => $value) {
        if (is_array($value)) {
          $value = json_encode($value, JSON_UNESCAPED_SLASHES);
        }
        if ($value !== NULL && $value !== '') {
          $items[] = $this->t('@key: @value', ['@key' => ucwords(str_replace('_', ' ', (string) $key)), '@value' => (string) $value]);
        }
      }
      $form['previous_generation_result']['metadata'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Saved generation metadata'),
        '#items' => $items,
      ];
    }
  }

  /** Starts sentence-aligned chapter generation as a Drupal batch. */
  public function startNarrationBatch(array &$form, FormStateInterface $form_state): void {
    $chapter = $this->entity;
    $form_state->setRedirect('entity.ai_narration_chapter.edit_form', [
      'ai_narration_chapter' => $chapter->id(),
    ]);
    $project = $chapter->get('project_id')->entity;
    if ($project === NULL) {
      $this->messenger()->addError($this->t('Choose a narration project before generating audio.'));
      return;
    }
    $text = (string) $chapter->get('text')->value;
    $settings = $form_state->getValue('job_settings') ?? [];
    $model = (string) ($settings['model'] ?? $project->get('model')->value);
    if ($model === '') {
      $this->messenger()->addError($this->t('The selected narration project has no text-to-speech model.'));
      return;
    }
    $model_limit = $this->generator->getInputCharacterLimit($model) ?? 4096;
    $project_limit = (int) $project->get('max_input_characters')->value;
    $limit = $project_limit > 0 ? min($project_limit, $model_limit) : $model_limit;
    if ($limit < 100) {
      $this->messenger()->addError($this->t('The effective input-character limit must be at least 100.'));
      return;
    }
    // Respect the provider's known request limit and any stricter project cap.
    try {
      $chunks = $this->textChunker->split($text, $limit);
    }
    catch (\InvalidArgumentException $exception) {
      $this->messenger()->addError($this->t('Narration text could not be divided into provider-safe sentences: @error', ['@error' => $exception->getMessage()]));
      return;
    }
    if ($chunks === []) {
      $this->messenger()->addError($this->t('Add narration text before generating audio.'));
      return;
    }
    $voice = (string) ($settings['voice'] ?? $project->get('voice')->value);
    $format = (string) ($settings['format'] ?? $project->get('format')->value);
    $parameters = [
      'moderation_mode' => (int) ($project->get('moderation_mode')->value ?? 0),
      'language' => (string) ($settings['language'] ?? $project->get('language')->value),
      'speed' => $settings['speed'] ?? ($project->get('speed')->value ?: 1),
      'render_speed' => $settings['render_speed'] ?? ($project->get('render_speed')->value ?: 1),
      'text_normalization' => (bool) ($settings['text_normalization'] ?? $project->get('text_normalization')->value),
    ];
    \Drupal::service('user.data')->set('ai_narration', $this->currentUser()->id(), 'player_mode', (string) $form_state->getValue('player_mode'));
    $chapter->set('status', 'queued');
    $chapter->set('error_message', '');
    $chapter->save();
    \Drupal::keyValue('ai_narration.chapter_generation')->set((int) $chapter->id(), [
      'status' => 'queued',
      'message' => (string) $this->t('Starting sentence-aligned narration batch.'),
      'current' => 0,
      'total' => count($chunks),
      'active_part' => 0,
      'queued_at' => $this->time->getRequestTime(),
    ]);
    batch_set([
      'title' => $this->t('Generating narration for @title', ['@title' => $chapter->label()]),
      'operations' => [[NarrationChapterBatch::class . '::generateStep', [
        (int) $chapter->id(),
        $chunks,
        [
          'input_characters' => mb_strlen($text),
          'model' => $model,
          'voice' => $voice,
          'format' => $format,
          'parameters' => $parameters,
        ],
      ]]],
      'finished' => [NarrationChapterBatch::class, 'finished'],
    ]);
    $redirect = Url::fromRoute('entity.ai_narration_chapter.edit_form', [
      'ai_narration_chapter' => $chapter->id(),
    ]);
    $response = batch_process($redirect);
    $batch = &batch_get();
    if (!empty($batch['id'])) {
      $generation = \Drupal::keyValue('ai_narration.chapter_generation')->get((int) $chapter->id(), []);
      $generation['batch_id'] = (int) $batch['id'];
      \Drupal::keyValue('ai_narration.chapter_generation')->set((int) $chapter->id(), $generation);
    }
    $form_state->setResponse($response);
  }

  /** Finds a batch for this chapter in the current user's session. */
  private function findActiveChapterBatch(int $chapterId): ?int {
    $sessionBatches = \Drupal::request()->getSession()->get('batches', []);
    foreach (array_keys($sessionBatches) as $batchId) {
      $batch = \Drupal::service('batch.storage')->load($batchId);
      if (!$batch) {
        continue;
      }
      $redirect = $batch['batch_redirect'] ?? NULL;
      $set = $batch['sets'][$batch['current_set'] ?? 0] ?? [];
      if ($redirect instanceof Url
        && $redirect->getRouteName() === 'entity.ai_narration_chapter.edit_form'
        && (int) ($redirect->getRouteParameters()['ai_narration_chapter'] ?? 0) === $chapterId
        && ($set['finished'][0] ?? NULL) === NarrationChapterBatch::class) {
        return (int) $batchId;
      }
    }
    return NULL;
  }

  public function ajaxGenerate(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    $response->addCommand(new ReplaceCommand('#ai-narration-chapter-feedback', $form['generation_feedback']));
    if (isset($form['previous_generation_result'])) {
      $response->addCommand(new ReplaceCommand('#ai-narration-chapter-previous-result', $form['previous_generation_result']));
    }
    return $response;
  }

  private function buildGenerationFeedback(array &$feedback, FormStateInterface $form_state): void {
    if ($error = $form_state->get('generation_error')) {
      $feedback['#attributes']['class'] = ['messages', 'messages--error', 'ai-narration-result'];
      $feedback['error'] = ['#markup' => $this->t('Narration could not be generated: @error', ['@error' => $error])];
      $form_state->set('generation_error', NULL);
      if (($excerpt = $form_state->getTemporaryValue('moderation_excerpt')) !== NULL && $excerpt !== '') {
        $feedback['excerpt'] = ['#markup' => $this->t('<p>Flagged passage (not an exact trigger): “@excerpt”</p>', ['@excerpt' => $excerpt])];
      }
      return;
    }
    if (!$result = $form_state->get('generation_result')) {
      return;
    }
    $feedback['#attributes']['class'] = ['messages', 'messages--status', 'ai-narration-result'];
    $feedback['title'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Narration generated')];
    if (!empty($result['media_url'])) {
      $feedback['media_saved'] = $this->buildMediaSaveStatus($result['media_url']);
    }
    $feedback['actions'] = ['#type' => 'container', '#attributes' => ['class' => ['ai-narration-result__actions']]];
    if (!empty($result['entire']['url'])) {
      $feedback['actions']['entire'] = ['#type' => 'container', '#attributes' => ['class' => ['ai-narration-result__segment']], 'label' => ['#markup' => '<strong>' . $this->t('Entire') . '</strong>'], 'player' => ['#type' => 'html_tag', '#tag' => 'audio', '#attributes' => ['controls' => TRUE, 'src' => $result['entire']['url'], 'data-ai-narration-segment-markers' => json_encode($result['entire']['markers'] ?? [])]], 'download' => ['#type' => 'link', '#title' => $this->t('Download entire audio'), '#url' => Url::fromUri($result['entire']['url']), '#attributes' => ['download' => TRUE, 'class' => ['button']]]];
    }
    foreach ($result['segments'] ?? [['url' => $result['url'], 'name' => 'Audio']] as $index => $segment) {
      $feedback['actions']['segment_' . $index] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['ai-narration-result__segment']],
        'label' => ['#markup' => '<strong>' . $this->t('Part @part', ['@part' => $index + 1]) . '</strong>'],
        'player' => ['#type' => 'html_tag', '#tag' => 'audio', '#attributes' => ['controls' => TRUE, 'src' => $segment['url']]],
        'download' => ['#type' => 'link', '#title' => $this->t('Download part @part', ['@part' => $index + 1]), '#url' => Url::fromUri($segment['url']), '#attributes' => ['download' => TRUE, 'class' => ['button']]],
      ];
    }
    $feedback['actions']['share'] = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => $this->t('Share Audio'),
      '#attributes' => ['type' => 'button', 'class' => ['button', 'ai-narration-share'], 'data-ai-narration-share-url' => $result['url'], 'data-ai-narration-share-title' => $this->t('Narration: @title', ['@title' => $this->entity->label()])],
    ];
    if ($this->linkedStoryboard($form_state)) {
      $feedback['actions']['save_storyboard'] = $this->storyboardButton(FALSE);
    }
    if (empty($result['media_url'])) {
      $feedback['actions']['save_media'] = [
        '#type' => 'submit',
          '#value' => $this->t('Save current to Media Library'),
        '#name' => 'save_media',
        '#submit' => ['::saveToMedia'],
        '#limit_validation_errors' => [],
        '#ajax' => ['callback' => '::ajaxGenerate', 'wrapper' => 'ai-narration-chapter-feedback'],
        '#attributes' => ['class' => ['button']],
      ];
    }
    else {
      $feedback['actions']['view_media'] = [
        '#type' => 'link',
        '#title' => $this->t('View in Media Library'),
        '#url' => Url::fromUri($result['media_url']),
        '#attributes' => ['class' => ['button']],
      ];
    }
    $feedback['metadata'] = ['#theme' => 'item_list', '#title' => $this->t('Generation details'), '#items' => [
      $this->t('Model: @model', ['@model' => $result['model']]),
      $result['voice'] === '' ? $this->t('Voice: provider default') : $this->t('Voice: @voice', ['@voice' => $result['voice']]),
      $this->t('Segments: @count', ['@count' => count($result['segments'] ?? []) ?: 1]),
      $this->t('Input: @characters characters', ['@characters' => $result['characters']]),
      $this->t('File: @size bytes (@mime)', ['@size' => number_format($result['bytes']), '@mime' => $result['mime']]),
      $result['duration'] === NULL ? $this->t('Clip runtime: unavailable') : $this->t('Clip runtime: @duration', ['@duration' => $this->formatDuration($result['duration'])]),
      $this->t('Generation time: @seconds seconds', ['@seconds' => number_format($result['seconds'], 2)]),
      $this->t('Generated: @date', ['@date' => $this->formatGenerationDate((int) $result['generated_at'])]),
      $this->t('Provider-reported price: unavailable'),
    ]];
  }

  private function getDurationInspector(): NarrationDurationInspector {
    return $this->durationInspector ??= \Drupal::service('ai_narration.duration_inspector');
  }

  /**
   * Publishes the most recently generated chapter audio to Media.
   */
  private function linkedStoryboard(FormStateInterface $state) {
    if (!\Drupal::moduleHandler()->moduleExists('ai_storyboard')) {
      return NULL;
    }
    if ($this->entity->hasField('storyboard_id') && ($storyboard = $this->entity->get('storyboard_id')->entity)) {
      return $storyboard;
    }
    $project = $this->entity->get('project_id')->entity;
    return $project && $project->hasField('storyboard_id') ? $project->get('storyboard_id')->entity : NULL;
  }

  private function storyboardButton(bool $previous): array {
    return [
      '#type' => 'submit',
      '#value' => $this->t('Save to Storyboard'),
      '#name' => $previous ? 'previous_storyboard' : 'save_storyboard',
      '#submit' => [$previous ? '::savePreviousToStoryboard' : '::saveToStoryboard'],
      '#limit_validation_errors' => [],
      '#ajax' => ['callback' => '::ajaxGenerate', 'wrapper' => 'ai-narration-chapter-feedback'],
      '#attributes' => ['class' => ['button']],
    ];
  }

  public function saveToStoryboard(array &$form, FormStateInterface $state): void {
    $this->publishStoryboard($state, FALSE);
  }

  public function savePreviousToStoryboard(array &$form, FormStateInterface $state): void {
    $this->publishStoryboard($state, TRUE);
  }

  private function publishStoryboard(FormStateInterface $state, bool $previous): void {
    try {
      $storyboard = $this->linkedStoryboard($state);
      if (!$storyboard || !$storyboard->access('update')) {
        throw new \RuntimeException('The linked storyboard is unavailable or cannot be edited.');
      }
      $storyboardLangcode = $this->entity->hasField('storyboard_langcode')
        ? (string) ($this->entity->get('storyboard_langcode')->value ?? '')
        : '';
      if ($storyboardLangcode !== '' && !$storyboard->hasTranslation($storyboardLangcode)) {
        throw new \RuntimeException('The linked Storyboard translation is no longer available.');
      }
      if ($storyboardLangcode !== '') {
        $storyboard = $storyboard->getTranslation($storyboardLangcode);
      }
      if (!$storyboard->access('update')) {
        throw new \RuntimeException('The linked Storyboard translation cannot be edited.');
      }
      $result = $state->get('generation_result') ?? [];
      $metadata = json_decode((string) $this->entity->get('generation_metadata')->value, TRUE) ?: [];
      $fid = $previous ? ($metadata['entire_file_id'] ?? $this->entity->get('last_generated_audio')->target_id) : ($result['fid'] ?? NULL);
      $file = $fid ? $this->entityTypeManager->getStorage('file')->load($fid) : NULL;
      if (!$file || !$file->access('view')) {
        throw new \RuntimeException('The narration file is unavailable.');
      }
      $storage = $this->entityTypeManager->getStorage('media');
      $type = $this->entityTypeManager->getStorage('media_type')->load('audio');
      $sourceField = $type ? ($type->getSource()->getConfiguration()['source_field'] ?? '') : '';
      if ($sourceField === '') {
        throw new \RuntimeException('The Audio media source field is not configured.');
      }
      $existing = $storage->getQuery()->accessCheck(TRUE)->condition('bundle', 'audio')->condition($sourceField . '.target_id', $fid)->range(0, 1)->execute();
      $media = $existing ? $storage->load(reset($existing)) : NULL;
      if (!$media) {
        if (!$storage->createAccess('audio')) {
          throw new \RuntimeException('You cannot create Audio media.');
        }
        $languageCode = (string) ($metadata['parameters']['language_code'] ?? $metadata['parameters']['language'] ?? '');
        $media = $this->mediaPublisher->publish(
          $file,
          (string) $this->t('AI narration: @title', ['@title' => $this->entity->label()]),
          $languageCode,
          (string) $this->entity->label(),
        );
      }
      $storyboard->set('audio_media', $media->id());
      $storyboard->save();
      $this->messenger()->addStatus($this->t('Storyboard audio updated.'));
    }
    catch (\Throwable $exception) {
      $state->set('generation_error', $exception->getMessage());
    }
    $state->setRebuild();
  }

  public function saveToMedia(array &$form, FormStateInterface $form_state): void {
    $result = $form_state->get('generation_result');
    $file = !empty($result['fid']) ? $this->entityTypeManager->getStorage('file')->load($result['fid']) : NULL;
    if (!$file) {
      $form_state->set('generation_error', $this->t('The generated narration file is no longer available.'));
      $form_state->setRebuild();
      return;
    }
    try {
      $metadata = json_decode((string) $this->entity->get('generation_metadata')->value, TRUE) ?: [];
      $languageCode = (string) ($metadata['parameters']['language_code'] ?? $metadata['parameters']['language'] ?? '');
      $old_audio_url = $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri());
      $media = $this->mediaPublisher->publish(
        $file,
        (string) $this->t('AI narration: @title', ['@title' => $this->entity->label()]),
        $languageCode,
        (string) $this->entity->label(),
      );
      $new_audio_url = $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri());
      if (($result['url'] ?? NULL) === $old_audio_url) {
        $result['url'] = $new_audio_url;
      }
      if (($result['entire']['url'] ?? NULL) === $old_audio_url) {
        $result['entire']['url'] = $new_audio_url;
      }
      foreach ($result['segments'] ?? [] as $index => $segment) {
        if (($segment['url'] ?? NULL) === $old_audio_url) {
          $result['segments'][$index]['url'] = $new_audio_url;
        }
      }
      $result['media_url'] = $media->toUrl('canonical', ['absolute' => TRUE])->toString();
      $form_state->set('generation_result', $result);
    }
    catch (\Throwable $exception) {
      $form_state->set('generation_error', $exception->getMessage());
    }
    $form_state->setRebuild();
  }

  /**
   * Publishes the Chapter's stored previous-generation file to Media.
   */
  public function savePreviousToMedia(array &$form, FormStateInterface $form_state): void {
    $file = $this->entity->get('last_generated_audio')->entity;
    $metadata = json_decode((string) $this->entity->get('generation_metadata')->value, TRUE) ?: [];
    if (!empty($metadata['entire_file_id'])) {
      $file = $this->entityTypeManager->getStorage('file')->load((int) $metadata['entire_file_id']) ?: $file;
    }
    if (!$file) {
      $form_state->set('generation_error', $this->t('The previous narration file is no longer available.'));
      $form_state->setRebuild();
      return;
    }
    try {
      $languageCode = (string) ($metadata['parameters']['language_code'] ?? $metadata['parameters']['language'] ?? '');
      $media = $this->mediaPublisher->publish(
        $file,
        (string) $this->t('AI narration: @title', ['@title' => $this->entity->label()]),
        $languageCode,
        (string) $this->entity->label(),
      );
      $form_state->set('previous_media_url', $media->toUrl('canonical', ['absolute' => TRUE])->toString());
    }
    catch (\Throwable $exception) {
      $form_state->set('generation_error', $exception->getMessage());
    }
    $form_state->setRebuild();
  }

  /**
   * Builds the success message and link for a newly created Media item.
   */
  private function buildMediaSaveStatus(string $mediaUrl): array {
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['messages', 'messages--status', 'ai-narration-media-save-status'],
        'role' => 'status',
      ],
      'message' => [
        '#type' => 'item',
        '#markup' => $this->t('Narration saved to the Media Library.'),
      ],
      'link' => [
        '#type' => 'link',
        '#title' => $this->t('Open created Media'),
        '#url' => Url::fromUri($mediaUrl),
        '#attributes' => ['class' => ['button']],
      ],
    ];
  }

  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Narration chapter %title has been saved.', ['%title' => $this->entity->label()]));
    $form_state->setRedirect('entity.ai_narration_chapter.collection');
    return $result;
  }

  private function formatDuration(float $seconds): string {
    $seconds = (int) round($seconds);
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
  }

  /** Formats a generation timestamp in the site's configured timezone. */
  private function formatGenerationDate(int $timestamp): string {
    return \Drupal::service('date.formatter')->format($timestamp, 'custom', 'j M Y, g:i:s a T');
  }

}
