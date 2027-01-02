<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Form;

use Drupal\ai_image_studio\Service\ImageGenerator;
use Drupal\ai_storyboard\Service\ScriptBreakdown;
use Drupal\ai_storyboard\Service\StoryboardManager;
use Drupal\ai_storyboard\Service\YouTubeTranscriptExtractor;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates storyboards and presents the shot workspace. */
final class StoryboardForm extends FormBase {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ScriptBreakdown $breakdown,
    protected StoryboardManager $manager,
    protected ImageGenerator $imageGenerator,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected YouTubeTranscriptExtractor $youtubeTranscriptExtractor,
    protected ContentTranslationManagerInterface $contentTranslationManager,
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * {@inheritdoc} */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('ai_storyboard.breakdown'),
      $container->get('ai_storyboard.manager'),
      $container->get('ai_image_studio.generator'),
      $container->get('file_url_generator'),
      $container->get('ai_storyboard.youtube_transcript'),
      $container->get('content_translation.manager'),
      $container->get('language_manager'),
    );
  }

  /**
   *
   */
  public function getFormId(): string {
    return 'ai_storyboard_form';
  }

  /**
   *
   */
  public function title(object $ai_storyboard): string {
    return (string) $ai_storyboard->label();
  }

  /**
   * {@inheritdoc} */
  public function buildForm(array $form, FormStateInterface $form_state, ?object $ai_storyboard = NULL): array {
    $form_state->set('storyboard_id', $ai_storyboard?->id());
    $form_state->set('storyboard_langcode', $ai_storyboard?->language()->getId());
    $breakdown_status = $ai_storyboard
      ? \Drupal::keyValue('ai_storyboard.breakdown')->get($ai_storyboard->id(), [])
      : [];
    $pending = in_array($breakdown_status['status'] ?? '', ['queued', 'processing'], TRUE);
    if ($breakdown_status) {
      $form['breakdown_progress'] = [
        '#weight' => -100,
        '#type' => 'item',
        '#title' => $this->t('Script breakdown'),
        '#plain_text' => $breakdown_status['message'] ?? $breakdown_status['status'],
      ];
    }
    if ($ai_storyboard) {
      $form['entity_actions'] = [
        '#type' => 'actions',
        '#weight' => -110,
        '#attributes' => ['class' => ['ai-storyboard-entity-actions']],
      ];
      if ($ai_storyboard->access('update')) {
        $form['entity_actions']['edit'] = Link::fromTextAndUrl(
          $this->t('Edit'),
          $ai_storyboard->toUrl('canonical'),
        )->toRenderable();
        $form['entity_actions']['edit']['#attributes']['class'] = ['button', 'button--primary'];
      }
      if ($ai_storyboard->access('delete')) {
        $form['entity_actions']['delete'] = Link::fromTextAndUrl(
          $this->t('Delete'),
          $ai_storyboard->toUrl('delete-form'),
        )->toRenderable();
        $form['entity_actions']['delete']['#attributes']['class'] = ['button', 'button--danger'];
      }
      if ($this->contentTranslationManager->access($ai_storyboard)->isAllowed()) {
        $form['entity_actions']['translate'] = Link::fromTextAndUrl(
          $this->t('Translate'),
          $ai_storyboard->toUrl('drupal:content-translation-overview'),
        )->toRenderable();
        $form['entity_actions']['translate']['#attributes']['class'] = ['button'];
      }
      if ($this->contentTranslationManager->isEnabled('ai_storyboard')) {
        $source_langcode = $ai_storyboard->getUntranslated()->language()->getId();
        $available_translations = $ai_storyboard->getTranslationLanguages();
        $translation_handler = $this->entityTypeManager->getHandler('ai_storyboard', 'translation');
        $options = [];
        foreach ($this->languageManager->getLanguages() as $langcode => $language) {
          $has_translation = isset($available_translations[$langcode]);
          $operation = $has_translation ? 'update' : 'create';
          if ($langcode !== $source_langcode && !$translation_handler->getTranslationAccess($ai_storyboard, $operation)->isAllowed()) {
            continue;
          }
          if ($langcode === $source_langcode) {
            $options[$langcode] = $this->t('@language (Source)', ['@language' => $language->getName()]);
          }
          else {
            $options[$langcode] = $has_translation
              ? $this->t('@language (Translation available)', ['@language' => $language->getName()])
              : $this->t('@language (Not created)', ['@language' => $language->getName()]);
          }
        }
        $form['entity_actions']['translation_language'] = [
          '#type' => 'select',
          // Keep the input path independent of the surrounding actions
          // container so the submit handler receives a stable scalar value.
          '#parents' => ['translation_language'],
          '#title' => $this->t('Project translation'),
          '#title_display' => 'invisible',
          '#options' => $options,
          '#default_value' => $ai_storyboard->language()->getId(),
          '#attributes' => ['aria-label' => $this->t('Project translation')],
          '#description' => $this->t('Choose a language to open its translation or create one.'),
        ];
        $form['entity_actions']['open_translation'] = [
          '#type' => 'submit',
          '#value' => $this->t('Open'),
          '#button_type' => 'secondary',
          '#validate' => [],
          '#submit' => ['::openTranslation'],
          '#limit_validation_errors' => [],
        ];
      }
    }
    $form['#attached']['library'][] = 'ai_storyboard/workspace';
    $form['project'] = ['#type' => 'details', '#title' => $this->t('Project and script'), '#open' => FALSE];
    $form['project']['title'] = ['#type' => 'textfield', '#title' => $this->t('Title'), '#required' => TRUE, '#maxlength' => 255, '#default_value' => $ai_storyboard?->label(), '#description' => $this->t('The machine name is used to generate directories and filenames.')];
    $form['project']['machine_name'] = [
      '#type' => 'machine_name',
      '#title' => $this->t('Machine name'),
      '#default_value' => $ai_storyboard?->get('machine_name')->value,
      '#maxlength' => 100,
      '#required' => TRUE,
      '#machine_name' => [
        'source' => ['project', 'title'],
        'exists' => [$this, 'machineNameExists'],
      ],
      '#description' => $this->t('A unique project identifier using lowercase letters, numbers, and underscores. Used to generate directories and filenames.'),
    ];
    $form['project']['creative_brief'] = ['#type' => 'textarea', '#title' => $this->t('Creative brief'), '#rows' => 3, '#default_value' => $ai_storyboard?->get('creative_brief')->value, '#description' => $this->t('Audience, objective, tone, runtime, platform, and production constraints.')];
    $form['youtube_reference'] = [
      '#type' => 'details',
      '#title' => $this->t('YouTube reference'),
      '#open' => FALSE,
      '#weight' => 5,
    ];
    $form['youtube_reference']['youtube_reference_url'] = [
      '#type' => 'url',
      '#title' => $this->t('YouTube Reference URL'),
      '#default_value' => $ai_storyboard?->get('youtube_reference_url')->value,
      '#description' => $this->t('Optional YouTube video to use as a project reference.'),
      '#ajax' => [
        'callback' => '::youtubeVideoPreviewAjax',
        'event' => 'change',
        'wrapper' => 'ai-storyboard-youtube-video-preview',
      ],
      '#limit_validation_errors' => [],
    ];
    $youtube_reference_url = (string) ($form_state->getValue(['youtube_reference', 'youtube_reference_url'])
      ?? $ai_storyboard?->get('youtube_reference_url')->value
      ?? '');
    $form['youtube_reference']['youtube_video_preview'] = $this->buildYoutubeVideoPreview($youtube_reference_url);
    $youtube_key = \Drupal::service('key.repository')->getKey('youtube_api');
    $youtube_key_available = $youtube_key && trim((string) $youtube_key->getKeyValue()) !== '';
    $gemini_key = \Drupal::service('key.repository')->getKey('google_gemini_api_key');
    $gemini_key_available = $gemini_key && trim((string) $gemini_key->getKeyValue()) !== '';
    $audioReadiness = \Drupal::service('ai_storyboard.youtube_source_audio')->getReadiness();
    $audioReady = $audioReadiness['yt_dlp'] !== NULL && $audioReadiness['ffmpeg'] !== NULL;
    $form['youtube_reference']['youtube_api_key_status'] = [
      '#type' => 'item',
      '#title' => $this->t('YouTube API key'),
      '#markup' => $youtube_key_available
        ? $this->t('Configured')
        : $this->t('Not configured. Add a value to the YOUTUBE_API_KEY environment variable.'),
      '#attributes' => ['class' => [$youtube_key_available ? 'color-success' : 'color-warning']],
    ];
    $youtube_upload_configured = \Drupal::service('ai_storyboard.youtube_uploader')->isConfigured();
    $form['youtube_reference']['youtube_upload_oauth_status'] = [
      '#type' => 'item',
      '#title' => $this->t('YouTube upload authorization'),
      '#markup' => $youtube_upload_configured
        ? $this->t('OAuth credentials configured.')
        : $this->t('Uploads require OAuth credentials in YOUTUBE_OAUTH_CLIENT_ID, YOUTUBE_OAUTH_CLIENT_SECRET, and YOUTUBE_OAUTH_REFRESH_TOKEN. A YouTube API key alone cannot upload videos.'),
      '#attributes' => ['class' => [$youtube_upload_configured ? 'color-success' : 'color-warning']],
    ];
    $form['youtube_reference']['gemini_api_key_status'] = [
      '#type' => 'item',
      '#title' => $this->t('Gemini API key for full transcription'),
      '#markup' => $gemini_key_available
        ? $this->t('Configured')
        : $this->t('Not configured. Add a value to the Gemini API key configuration.'),
      '#attributes' => ['class' => [$gemini_key_available ? 'color-success' : 'color-warning']],
    ];
    $form['youtube_reference']['source_audio_tools_status'] = [
      '#type' => 'item',
      '#title' => $this->t('Source audio tools'),
      '#markup' => $this->t('yt-dlp: @yt_dlp. FFmpeg: @ffmpeg.', [
        '@yt_dlp' => $audioReadiness['yt_dlp'] ?? $this->t('not available'),
        '@ffmpeg' => $audioReadiness['ffmpeg'] ?? $this->t('not available'),
      ]),
      '#attributes' => ['class' => [$audioReady ? 'color-success' : 'color-warning']],
    ];
    if ($youtube_key_available && $gemini_key_available && $ai_storyboard) {
      $form['youtube_reference']['extract_transcript'] = [
        '#type' => 'submit',
        '#value' => $this->t('Extract YouTube transcript'),
        '#submit' => ['::extractYoutubeTranscript'],
        '#limit_validation_errors' => [],
        '#access' => $ai_storyboard->access('update'),
        '#description' => $this->t('Transcribes the audio of the public YouTube video and replaces the Script field with the complete transcript. This uses Gemini video transcription rather than YouTube captions.'),
      ];
    }
    if ($ai_storyboard && $ai_storyboard->access('update')) {
      $form['youtube_reference']['extract_source_audio'] = [
        '#type' => 'submit',
        '#value' => $this->t('Extract Source Audio'),
        '#submit' => ['::extractYoutubeSourceAudio'],
        '#limit_validation_errors' => [],
        '#disabled' => !$audioReady,
        '#description' => $this->t('Downloads an MP3 audio-only copy of the YouTube reference and saves it to Script Source Audio. The installed tool versions are shown above.'),
      ];
    }
    $form['audio'] = [
      '#type' => 'details',
      '#title' => $this->t('Audio'),
      '#open' => FALSE,
      '#weight' => 8,
    ];
    $sourceAudio = $ai_storyboard?->hasField('script_source_audio') ? $ai_storyboard->get('script_source_audio')->entity : NULL;
    if ($sourceAudio) {
      $audioUrl = $this->fileUrlGenerator->generateString($sourceAudio->getFileUri());
      $form['audio']['script_source_audio'] = [
        '#type' => 'item',
        '#title' => $this->t('Script Source Audio'),
        '#markup' => Markup::create('<audio controls preload="metadata" src="' . Html::escape($audioUrl) . '"></audio>'),
        '#weight' => 1,
      ];
    }
    else {
      $form['audio']['script_source_audio'] = [
        '#type' => 'item',
        '#title' => $this->t('Script Source Audio'),
        '#plain_text' => $ai_storyboard?->hasField('script_source_audio')
          ? $this->t('No source audio extracted yet.')
          : $this->t('Run pending database updates to enable the Script Source Audio field.'),
        '#weight' => 1,
      ];
    }
    $form['project']['script'] = ['#type' => 'textarea', '#title' => $this->t('Script'), '#required' => TRUE, '#rows' => 14, '#default_value' => $ai_storyboard?->get('script')->value];
    if ($ai_storyboard && $ai_storyboard->hasField('script_entity_id') && ($script_entity = $ai_storyboard->get('script_entity_id')->entity)) {
      $form['project']['script_writer_link'] = [
        '#type' => 'link',
        '#title' => $this->t('Open this script in ScriptWriter'),
        '#url' => Url::fromRoute('ai_storyboard.script_writer', [], ['query' => ['script' => $script_entity->id()]]),
        '#weight' => 2,
      ];
      $form['project']['project_scripts_link'] = [
        '#type' => 'link',
        '#title' => $this->t('Browse this project’s saved scripts'),
        '#url' => Url::fromRoute('entity.ai_storyboard_script.collection', [], ['query' => ['project' => $ai_storyboard->id()]]),
        '#weight' => 3,
      ];
    }
    if ($ai_storyboard === NULL || $ai_storyboard->hasField('audio_media')) {
      $audio_media = $ai_storyboard?->hasField('audio_media') ? $ai_storyboard->get('audio_media')->entity : NULL;
      $form['audio']['audio_media'] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Audio media'),
        '#target_type' => 'media',
        '#selection_settings' => ['target_bundles' => ['audio']],
        '#default_value' => $audio_media,
        '#description' => $this->t('Select an Audio item from the Media Library to associate it with this storyboard project.'),
        '#weight' => 0,
        '#ajax' => [
          'callback' => '::audioMediaPreviewAjax',
          'event' => 'change',
          'wrapper' => 'ai-storyboard-audio-media-preview',
        ],
        '#limit_validation_errors' => [],
      ];
      $audio_media_value = $form_state->getValue(['audio', 'audio_media']);
      $preview_media = $audio_media_value === NULL
        ? $audio_media
        : $this->loadAudioMediaFromAutocompleteValue($audio_media_value);
      $form['audio']['audio_media_preview'] = $this->buildAudioMediaPreview($preview_media);
    }
    else {
      $form['audio']['audio_media_update'] = [
        '#type' => 'item',
        '#title' => $this->t('Audio media'),
        '#plain_text' => $this->t('Run pending database updates to enable the Audio media reference.'),
        '#weight' => 0,
      ];
    }
    $form['project']['visual_style'] = ['#type' => 'textfield', '#title' => $this->t('Visual style'), '#default_value' => $ai_storyboard?->get('visual_style')->value ?? 'cinematic storyboard sketch', '#maxlength' => 255];
    $form['project']['after_prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Global project prompt'),
      '#rows' => 5,
      '#default_value' => $ai_storyboard?->get('after_prompt')->value,
      '#description' => $this->t('Project-wide guidance for every keyframe and video prompt. Specify original visual designs, copyright boundaries, exclusions, tone and other production constraints. This is guidance, not a legal guarantee.'),
    ];
    $form['project']['aspect_ratio'] = ['#type' => 'select', '#title' => $this->t('Aspect ratio'), '#options' => ['16:9' => '16:9 landscape', '9:16' => '9:16 portrait', '1:1' => '1:1 square', '4:3' => '4:3 classic', '2.39:1' => '2.39:1 anamorphic'], '#default_value' => $ai_storyboard?->get('aspect_ratio')->value ?? '16:9'];
    $form['project']['skip_moderation'] = ['#type' => 'checkbox', '#title' => $this->t('Skip provider moderation pre-check'), '#default_value' => (bool) $ai_storyboard?->get('skip_moderation')->value, '#description' => $this->t('Applies where the OpenAI provider supports skipping its local pre-check. Provider-side safeguards remain active.')];
    // MP4 exports return here after rendering existing shot media. Provider
    // model discovery is unnecessary on that request and can fail due to
    // provider outages or exhausted credits, even though export succeeded.
    if (\Drupal::request()->query->getBoolean('skip_model_discovery')) {
      $chat_model = (string) ($ai_storyboard?->get('chat_model')->value ?? '');
      $image_model = (string) ($ai_storyboard?->get('image_model')->value ?? '');
      $chat_options = $chat_model === '' ? [] : [$chat_model => $this->modelOptionLabel($chat_model)];
      $image_options = $image_model === '' ? [] : [$image_model => $this->modelOptionLabel($image_model)];
    }
    else {
      $chat_options = $this->breakdown->getModelOptions();
      $image_options = $this->imageGenerator->getModelOptions('text_to_image');
    }
    $form['project']['max_prompt_length'] = [
      '#type' => 'number', '#title' => $this->t('Maximum media prompt length'),
      '#min' => 100, '#required' => TRUE,
      '#default_value' => $ai_storyboard?->get('max_prompt_length')->value ?: (int) (\Drupal::config('ai_image_studio.settings')->get('max_prompt_length') ?: 4000),
      '#description' => $this->t('Maximum characters for this project’s assembled image and video prompts, including retries. No automatic provider or 4K override is applied. Providers can still reject prompts beyond their own limits. Save changes before generating.'),
    ];
    $form['project']['chat_model'] = ['#type' => 'select', '#title' => $this->t('Script breakdown model'), '#options' => $chat_options, '#required' => TRUE, '#default_value' => $ai_storyboard?->get('chat_model')->value ?: (string) array_key_first($chat_options)];
    $form['project']['image_model'] = ['#type' => 'select', '#title' => $this->t('Keyframe generation model'), '#options' => $image_options, '#required' => TRUE, '#default_value' => $ai_storyboard?->get('image_model')->value ?: (string) array_key_first($image_options)];
    $form['thumbnail'] = [
      '#type' => 'details',
      '#title' => $this->t('Thumbnail'),
      '#open' => FALSE,
      '#weight' => 7,
      '#tree' => TRUE,
      '#description' => $this->t('Choose or generate the image used as the project’s default thumbnail.'),
    ];
    $thumbnail_media = $ai_storyboard?->hasField('default_thumbnail')
      ? $ai_storyboard->get('default_thumbnail')->entity
      : NULL;
    $generated_thumbnail_id = (int) $form_state->get('generated_thumbnail_id');
    if ($generated_thumbnail_id) {
      $thumbnail_media = $this->entityTypeManager->getStorage('media')->load($generated_thumbnail_id) ?: $thumbnail_media;
    }
    $media_bundle = (string) \Drupal::config('ai_image_studio.settings')->get('media_bundle');
    $form['thumbnail']['default_thumbnail'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Default thumbnail Media'),
      '#target_type' => 'media',
      '#selection_settings' => $media_bundle !== '' ? ['target_bundles' => [$media_bundle]] : [],
      '#default_value' => $thumbnail_media,
      '#description' => $this->t('Choose an existing image Media item or generate one below with AI Image Studio.'),
    ];
    if ($thumbnail_media) {
      $form['thumbnail']['preview'] = $this->buildThumbnailPreview($thumbnail_media);
    }
    $thumbnail_prompt = trim((string) ($ai_storyboard?->get('default_thumbnail_prompt')->value ?? ''));
    if ($thumbnail_prompt === '') {
      $thumbnail_prompt = implode("\n\n", array_filter([
        'Create a polished 16:9 thumbnail image for the storyboard project “' . (string) ($ai_storyboard?->label() ?? '') . '”.',
        trim((string) ($ai_storyboard?->get('creative_brief')->value ?? '')) !== ''
          ? 'CREATIVE BRIEF: ' . trim((string) $ai_storyboard->get('creative_brief')->value)
          : '',
        'VISUAL STYLE: ' . (string) ($ai_storyboard?->get('visual_style')->value ?: 'cinematic'),
        'Use a clear focal subject and strong composition that reads at small sizes. Do not include text, lettering, logos, borders, or a collage.',
      ]));
    }
    $form['thumbnail']['prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Thumbnail prompt'),
      '#rows' => 5,
      '#default_value' => $thumbnail_prompt,
      '#description' => $this->t('This prompt is saved with the project and sent to the selected Image Studio model.'),
    ];
    $form['thumbnail']['image_model'] = [
      '#type' => 'select',
      '#title' => $this->t('Image Studio model'),
      '#options' => $image_options,
      '#default_value' => $ai_storyboard?->get('image_model')->value ?: (string) array_key_first($image_options),
      '#required' => TRUE,
    ];
    $form['thumbnail']['generate'] = [
      '#type' => 'submit',
      '#value' => $this->t('Generate default thumbnail'),
      '#submit' => ['::generateDefaultThumbnail'],
      '#limit_validation_errors' => [['thumbnail']],
      '#disabled' => !$ai_storyboard || !$ai_storyboard->access('update') || !$image_options,
      '#description' => !$ai_storyboard
        ? $this->t('Save the project before generating a thumbnail.')
        : $this->t('The thumbnail prompt and selected model are saved. Save other project edits first if they should affect the prompt defaults.'),
    ];
    if ($ai_storyboard?->get('studio_session_id')->entity) {
      $form['thumbnail']['image_studio_link'] = [
        '#type' => 'link',
        '#title' => $this->t('Open this project in AI Image Studio'),
        '#url' => $ai_storyboard->get('studio_session_id')->entity->toUrl('canonical'),
        '#attributes' => ['class' => ['button']],
      ];
    }
    $form['project']['status'] = ['#type' => 'select', '#title' => $this->t('Status'), '#options' => ['draft' => $this->t('Draft'), 'in_review' => $this->t('In review'), 'approved' => $this->t('Approved')], '#default_value' => $ai_storyboard?->get('status')->value ?? 'draft'];
    $form['prompt_bibles'] = [
      '#type' => 'details',
      '#title' => $this->t('Continuity Prompts'),
      '#open' => FALSE,
      '#description' => $this->t('These reusable directions are sent with every keyframe prompt. The script breakdown can expand them; edit and save them at any time.'),
    ];
    $form['prompt_bibles']['continuity_bible'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Continuity bible'),
      '#default_value' => $ai_storyboard?->get('continuity_bible')->value,
      '#rows' => 7,
      '#description' => $this->t('Locations, props, screen direction, geography, palette, lighting, weather, and time-of-day rules.'),
    ];
    $form['prompt_bibles']['character_bible'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Character bible'),
      '#default_value' => $ai_storyboard?->get('character_bible')->value,
      '#rows' => 7,
      '#description' => $this->t('One canonical visual description per character: appearance, age, wardrobe, distinguishing features, and relationships.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['prompt_bibles']['audio_prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Audio prompt'),
      '#default_value' => $ai_storyboard?->get('audio_prompt')->value,
      '#rows' => 4,
      '#description' => $this->t('Music, ambience, sound effects, dialogue, and voice direction to include in every video generation prompt.'),
    ];
    $form['actions']['save'] = ['#type' => 'submit', '#value' => $ai_storyboard ? $this->t('Save project') : $this->t('Create and break down script'), '#button_type' => 'primary', '#submit' => ['::saveProject']];
    if ($ai_storyboard) {
      $shot_count = $this->entityTypeManager->getStorage('ai_storyboard_shot')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('storyboard_id', $ai_storyboard->id())
        ->count()
        ->execute();
      $form['storyboard_actions'] = [
        '#type' => 'container',
        '#weight' => 10,
        '#attributes' => [
          'class' => ['ai-storyboard-project-actions'],
          'aria-labelledby' => 'ai-storyboard-project-actions-title',
        ],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#value' => $this->t('Storyboard actions'),
          '#attributes' => ['id' => 'ai-storyboard-project-actions-title'],
        ],
        'description' => [
          '#markup' => '<p>' . $this->t('Generate keyframes, rebuild the shot plan, or export the current storyboard.') . '</p>',
        ],
        'buttons' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['ai-storyboard-project-actions__buttons']],
        ],
      ];
      $latest_video = method_exists($ai_storyboard, 'getFinishedVideo')
        ? $ai_storyboard->getFinishedVideo()
        : $ai_storyboard->get('last_rendered_video')->entity;
      $form['last_rendered_video_output'] = [
        '#type' => 'details',
        '#title' => $this->t('Last generated full MP4'),
        '#open' => FALSE,
        '#weight' => 11,
        '#attributes' => ['class' => ['ai-storyboard-last-rendered-video']],
      ];
      if ($latest_video) {
        $latest_video_url = Url::fromRoute('ai_storyboard.last_rendered_video', ['ai_storyboard' => $ai_storyboard->id()], [
          'query' => ['langcode' => $ai_storyboard->language()->getId()],
        ]);
        $form['last_rendered_video_output']['player'] = [
          '#type' => 'html_tag',
          '#tag' => 'video',
          '#attributes' => [
            'src' => $latest_video_url->toString(),
            'controls' => TRUE,
            'preload' => 'metadata',
            'style' => 'display:block;max-width:100%;height:auto;',
          ],
        ];
        $download_url = clone $latest_video_url;
        $download_url->setOption('query', ['download' => 1]);
        $form['last_rendered_video_output']['download'] = [
          '#type' => 'link',
          '#title' => $this->t('Download last generated MP4'),
          '#url' => $download_url,
          '#attributes' => ['class' => ['button']],
        ];
      }
      else {
        $form['last_rendered_video_output']['empty'] = ['#plain_text' => $this->t('No full MP4 has been generated for this project yet.')];
      }
      $form['storyboard_actions']['buttons']['story'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['ai-storyboard-project-actions__row', 'ai-storyboard-project-actions__row--generate'], 'aria-label' => $this->t('Generate and rebuild actions')],
      ];
      $form['storyboard_actions']['buttons']['imaging'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['ai-storyboard-project-actions__row', 'ai-storyboard-project-actions__row--other'], 'aria-label' => $this->t('Other actions')],
      ];
      $form['storyboard_actions']['buttons']['story']['generate_all'] = [
        '#type' => 'link',
        '#title' => $this->t('Generate all keyframes'),
        '#url' => Url::fromRoute('ai_storyboard.generate_all', [
          'ai_storyboard' => $ai_storyboard->id(),
        ]),
        '#attributes' => ['class' => ['button', 'button--primary']],
        '#access' => $shot_count > 0
          && $this->currentUser()->hasPermission('run ai storyboard bulk generation'),
      ];
      $form['storyboard_actions']['buttons']['story']['generate_video_sequences'] = [
        '#type' => 'link',
        '#title' => $this->t('Generate video sequences'),
        '#url' => Url::fromRoute('ai_storyboard.generate_video_sequences', [
          'ai_storyboard' => $ai_storyboard->id(),
        ]),
        '#attributes' => ['class' => ['button']],
        '#access' => $shot_count > 0
          && $this->currentUser()->hasPermission('run ai storyboard bulk generation'),
      ];
      $form['storyboard_actions']['buttons']['story']['breakdown'] = [
        '#type' => 'submit',
        '#value' => $this->t('Rebuild shots from script'),
        '#submit' => ['::rebuildShots'],
      ];
      $form['storyboard_actions']['buttons']['story']['character_cards'] = [
        '#type' => 'submit',
        '#value' => $this->t('Generate Character Cards'),
        '#submit' => ['::generateCharacterCards'],
        '#limit_validation_errors' => [],
        '#access' => $ai_storyboard->access('update') && (trim((string) $ai_storyboard->get('character_bible')->value) !== '' || trim((string) $ai_storyboard->get('script')->value) !== ''),
      ];
      $form['storyboard_actions']['buttons']['story']['scene_cards'] = [
        '#type' => 'submit',
        '#value' => $this->t('Generate Scene Cards'),
        '#submit' => ['::generateSceneCards'],
        '#limit_validation_errors' => [],
        '#access' => $ai_storyboard->access('update'),
      ];
      $form['storyboard_actions']['buttons']['story']['location_cards'] = [
        '#type' => 'submit',
        '#value' => $this->t('Generate Location Cards'),
        '#submit' => ['::generateLocationCards'],
        '#limit_validation_errors' => [],
        '#access' => $ai_storyboard->access('update'),
      ];
      $form['storyboard_actions']['buttons']['imaging']['download_images'] = [
        '#type' => 'link',
        '#title' => $this->t('Download images'),
        '#url' => Url::fromRoute('ai_storyboard.download_images', [
          'ai_storyboard' => $ai_storyboard->id(),
        ]),
        '#attributes' => ['class' => ['button']],
      ];
      $form['storyboard_actions']['buttons']['imaging']['download_video'] = [
        '#type' => 'link',
        '#title' => $this->t('Download MP4'),
        '#url' => Url::fromRoute('ai_storyboard.download_video', [
          'ai_storyboard' => $ai_storyboard->id(),
        ]),
        '#attributes' => ['class' => ['button']],
      ];
      $form['storyboard_actions']['buttons']['imaging']['upload_youtube'] = [
        '#type' => 'link',
        '#title' => $this->t('Upload to YouTube'),
        '#url' => Url::fromRoute('ai_storyboard.upload_youtube', ['ai_storyboard' => $ai_storyboard->id()]),
        '#attributes' => ['class' => ['button']],
      ];
      $form['storyboard_actions']['buttons']['imaging']['download_subtitles'] = [
        '#type' => 'link',
        '#title' => $this->t('Download subtitles (SRT)'),
        '#url' => Url::fromRoute('ai_storyboard.download_subtitles', [
          'ai_storyboard' => $ai_storyboard->id(),
        ]),
        '#attributes' => ['class' => ['button']],
      ];
      $form['storyboard_actions']['buttons']['story']['preview_subtitles'] = [
        '#type' => 'submit',
        '#value' => $this->t('Generate SRT preview'),
        '#submit' => ['::previewSubtitles'],
        '#limit_validation_errors' => [],
      ];
      if ($form_state->has('subtitle_preview')) {
        $form['subtitle_preview'] = [
          '#type' => 'details',
          '#title' => $this->t('Generated subtitles (SRT)'),
          '#open' => FALSE,
          '#weight' => 11,
        ];
        $form['subtitle_preview']['text'] = [
          '#type' => 'textarea',
          '#title' => $this->t('SRT text'),
          '#rows' => 18,
          '#default_value' => $form_state->get('subtitle_preview'),
          '#attributes' => ['readonly' => 'readonly', 'spellcheck' => 'false'],
          '#description' => $this->t('Copy this text to use the generated subtitles elsewhere. It includes every saved shot and uses screenplay dialogue when available. Save edits before refreshing it.'),
        ];
      }
      $form['script_exports'] = [
        '#type' => 'details', '#title' => $this->t('Export'),
        '#open' => FALSE, '#weight' => 90,
      ];
      $form['script_exports']['description'] = ['#markup' => '<p>' . $this->t('Exports the saved script. Save edits first. JSON also includes project, scene, shot and pinned character data (file references only). Other formats recognize basic screenplay structure; unstructured prose remains action text. Revisions, pagination and advanced Fountain markup are not converted.') . '</p>'];
      $form['script_exports']['report'] = [
        '#type' => 'link',
        '#title' => $this->t('Download complete storyboard report (Markdown)'),
        '#url' => Url::fromRoute('ai_storyboard.download_report', ['ai_storyboard' => $ai_storyboard->id()]),
        '#attributes' => ['class' => ['button', 'button--primary']],
      ];
      foreach (\Drupal\ai_storyboard\Service\ScriptExporter::FORMATS as $format => $label) {
        $form['script_exports'][$format] = [
          '#type' => 'link', '#title' => $label,
          '#url' => Url::fromRoute('ai_storyboard.download_script', ['ai_storyboard' => $ai_storyboard->id(), 'format' => $format]),
          '#attributes' => ['class' => ['button']],
        ];
      }
      $form['narrative'] = ['#type' => 'details', '#title' => $this->t('Scenes and characters'), '#open' => FALSE, '#weight' => 9];
      $form['narrative']['description'] = ['#markup' => '<p>' . $this->t('Reuse shared Locations and Characters by pinning a library version. Scene conditions and project character overrides apply only to this production. Library changes are adopted explicitly, not automatically.') . '</p>'];
      foreach (['ai_storyboard_scene' => 'Scenes', 'ai_storyboard_cast' => 'Project characters'] as $type => $label) {
        $storage = $this->entityTypeManager->getStorage($type);
        $ids = $storage->getQuery()->accessCheck(TRUE)->condition('storyboard_id', $ai_storyboard->id())->sort($type === 'ai_storyboard_scene' ? 'scene_number' : 'title')->execute();
        $items = [];
        foreach ($storage->loadMultiple($ids) as $record) {
          $items[] = $record->toLink()->toRenderable();
        }
        $form['narrative'][$type] = ['#type' => 'container'];
        $form['narrative'][$type]['list'] = ['#theme' => 'item_list', '#title' => $this->t($label), '#items' => $items, '#empty' => $this->t('None yet.')];
        $form['narrative'][$type]['add'] = ['#type' => 'link', '#title' => $type === 'ai_storyboard_scene' ? $this->t('Add scene') : $this->t('Add project character'), '#url' => Url::fromRoute('entity.' . $type . '.add_form', [], ['query' => ['project' => $ai_storyboard->id()]]), '#attributes' => ['class' => ['button']]];
      }
      $form['narrative']['global_locations'] = [
        '#type' => 'details',
        '#title' => $this->t('Global Locations'),
        '#open' => FALSE,
        '#weight' => 5,
      ];
      $form['narrative']['global_locations']['description'] = [
        '#plain_text' => $this->t('Global Locations hold stable place details and may be pinned by any number of Scenes. Scene-specific time, weather and action stay on each Scene.'),
      ];
      $location_storage = $this->entityTypeManager->getStorage('ai_storyboard_location');
      $location_ids = $location_storage->getQuery()->accessCheck(TRUE)->sort('title')->execute();
      $form['narrative']['global_locations']['items'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['ai-storyboard-character-grid']],
      ];
      foreach ($location_storage->loadMultiple($location_ids) as $location) {
        $key = 'location_' . $location->id();
        $form['narrative']['global_locations']['items'][$key] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['ai-storyboard-character-card', 'ai-storyboard-global-location']],
          'title' => $location->toLink()->toRenderable(),
          'bible' => ['#type' => 'item', '#title' => $this->t('Location Bible'), '#plain_text' => (string) $location->get('bible')->value],
          'version' => ['#type' => 'item', '#title' => $this->t('Current version'), '#plain_text' => (string) $location->getRevisionId()],
        ];
        if ($location->access('update')) {
          $form['narrative']['global_locations']['items'][$key]['edit'] = $location->toLink($this->t('Edit global Location'), 'edit-form')->toRenderable();
        }
        foreach ($location->get('references')->referencedEntities() as $file) {
          $form['narrative']['global_locations']['items'][$key]['reference_' . $file->id()] = [
            '#theme' => 'image',
            '#uri' => $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri()),
            '#alt' => $location->label(),
          ];
        }
      }
      if (!$location_ids) {
        $form['narrative']['global_locations']['items']['empty'] = ['#plain_text' => $this->t('No global Locations have been created yet.')];
      }
      $form['narrative']['global_locations']['manage'] = [
        '#type' => 'link',
        '#title' => $this->t('Open Location library'),
        '#url' => Url::fromRoute('entity.ai_storyboard_location.collection'),
        '#attributes' => ['class' => ['button']],
      ];
      if ($this->currentUser()->hasPermission('manage ai storyboard library') || $this->currentUser()->hasPermission('administer ai storyboard')) {
        $form['narrative']['global_locations']['add'] = [
          '#type' => 'link',
          '#title' => $this->t('Add global Location'),
          '#url' => Url::fromRoute('entity.ai_storyboard_location.add_form'),
          '#attributes' => ['class' => ['button']],
        ];
      }
      $form['narrative']['character_library'] = [
        '#type' => 'link',
        '#title' => $this->t('Character library'),
        '#url' => Url::fromRoute('entity.ai_storyboard_character.collection'),
        '#attributes' => ['class' => ['button']],
      ];
      $this->buildWorkspace($form, $ai_storyboard);
    }
    if ($pending) {
      foreach (['project', 'prompt_bibles', 'actions', 'storyboard_actions'] as $section) {
        if (isset($form[$section])) {
          $form[$section]['#disabled'] = TRUE;
        }
      }
      $form['#attached']['html_head'][] = [
        ['#tag' => 'meta', '#attributes' => ['http-equiv' => 'refresh', 'content' => '10']],
        'ai_storyboard_breakdown_refresh',
      ];
    }
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /** Creates a readable label for a saved provider/model option. */
  private function modelOptionLabel(string $option): string {
    $parts = explode('__', $option, 2);
    return count($parts) === 2 ? $parts[0] . ' - ' . $parts[1] : $option;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->saveProject($form, $form_state);
  }

  /** Opens the selected source or translated version of the current project. */
  public function openTranslation(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->get('storyboard_id');
    if (!$id) {
      $route_board = \Drupal::routeMatch()->getParameter('ai_storyboard');
      if (is_object($route_board) && method_exists($route_board, 'id')) {
        $id = (int) $route_board->id();
      }
      elseif (is_numeric($route_board)) {
        $id = (int) $route_board;
      }
    }
    $board = $id ? $this->entityTypeManager->getStorage('ai_storyboard')->load($id) : NULL;
    // Read the submitted scalar directly first. The actions container may be
    // flattened or nested by form alters, while this selector's DOM input is
    // explicitly named translation_language.
    $user_input = $form_state->getUserInput();
    $langcode = $user_input['translation_language'] ?? $user_input['entity_actions']['translation_language'] ?? NULL;
    if (!is_string($langcode) || $langcode === '') {
      $langcode = $form_state->getValue('translation_language');
    }
    if (!is_string($langcode) || $langcode === '') {
      $langcode = $form_state->getValue(['entity_actions', 'translation_language']);
    }
    $langcode = is_string($langcode) ? trim($langcode) : '';
    if (!$board) {
      $this->messenger()->addError($this->t('The storyboard could not be loaded. Reload the page and try again.'));
      $form_state->setRebuild();
      return;
    }
    $language = $langcode !== '' ? $this->languageManager->getLanguage($langcode) : NULL;
    $source_translation = $board->getUntranslated();
    $source_langcode = $source_translation->language()->getId();
    // The source language can remain valid for this entity even when its
    // language has since been disabled globally. Other targets must still be
    // configured languages so route negotiation has a real language object.
    if ($langcode === '' || ($langcode !== $source_langcode && !$language)) {
      $this->messenger()->addWarning($this->t('That language is no longer available. The source language is still selected.'));
      $source_language = $this->languageManager->getLanguage($source_langcode) ?: $source_translation->language();
      $form_state->setRedirectUrl($source_translation->toUrl('canonical', ['language' => $source_language]));
      return;
    }
    if ($langcode === $source_langcode && !$language) {
      $language = $source_translation->language();
    }
    if ($langcode === $source_langcode) {
      $form_state->setRedirectUrl($source_translation->toUrl('canonical', ['language' => $language]));
      return;
    }
    $has_translation = $board->hasTranslation($langcode);
    $translation_handler = $this->entityTypeManager->getHandler('ai_storyboard', 'translation');
    $operation = $has_translation ? 'update' : 'create';
    if (!$translation_handler->getTranslationAccess($board, $operation)->isAllowed()) {
      $this->messenger()->addError($this->t('You do not have permission to manage this project language.'));
      $form_state->setRebuild();
      return;
    }
    if ($has_translation) {
      if ($board->access('update')) {
        // Drupal deliberately denies the dedicated translation-edit route to
        // users who can edit the entity itself. Send editors to the ordinary
        // entity form with the target language negotiated in the URL.
        $translated_board = $board->getTranslation($langcode);
        $form_state->setRedirectUrl($translated_board->toUrl('edit-form', ['language' => $language]));
      }
      else {
        $form_state->setRedirect('entity.ai_storyboard.content_translation_edit', [
          'ai_storyboard' => $id,
          'language' => $langcode,
        ], ['language' => $language]);
      }
    }
    else {
      $form_state->setRedirect('entity.ai_storyboard.content_translation_add', [
        'ai_storyboard' => $id,
        'source' => $source_langcode,
        'target' => $langcode,
      ], ['language' => $this->languageManager->getLanguage($langcode)]);
    }
  }

  /**
   * Prevents stale forms from overwriting an active breakdown.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->get('storyboard_id');
    $status = $id ? \Drupal::keyValue('ai_storyboard.breakdown')->get($id, []) : [];
    if (in_array($status['status'] ?? '', ['queued', 'processing'], TRUE)) {
      $form_state->setErrorByName('script', $this->t('Wait for the active script breakdown to finish before saving changes.'));
    }
  }

  /** AJAX callback that refreshes the selected Audio media player. */
  public function audioMediaPreviewAjax(array &$form, FormStateInterface $form_state): array {
    return $form['audio']['audio_media_preview'];
  }

  /** Loads a selected Audio media entity from an autocomplete value. */
  private function loadAudioMediaFromAutocompleteValue(mixed $value): ?object {
    if (is_object($value) && method_exists($value, 'bundle') && $value->bundle() === 'audio') {
      return $value;
    }
    if (is_array($value)) {
      $value = $value['target_id'] ?? $value['entity'] ?? NULL;
      if (is_object($value) && method_exists($value, 'bundle') && $value->bundle() === 'audio') {
        return $value;
      }
    }
    if (is_string($value) && preg_match('/\((\d+)\)\s*$/', $value, $matches)) {
      $value = $matches[1];
    }
    if (!is_scalar($value) || !ctype_digit((string) $value)) {
      return NULL;
    }
    $media = $this->entityTypeManager->getStorage('media')->load((int) $value);
    return $media && $media->bundle() === 'audio' ? $media : NULL;
  }

  /** Builds an audio player for the selected Audio media entity. */
  private function buildAudioMediaPreview(?object $media): array {
    $preview = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'ai-storyboard-audio-media-preview',
        'class' => ['ai-storyboard-audio-media-preview'],
      ],
      '#weight' => 0.5,
    ];
    if (!$media) {
      $preview['empty'] = [
        '#type' => 'item',
        '#markup' => $this->t('Select an Audio media item to preview it here.'),
        '#attributes' => ['class' => ['description']],
      ];
      return $preview;
    }
    $source_field = (string) ($media->getSource()->getConfiguration()['source_field'] ?? '');
    $file = $source_field !== '' && $media->hasField($source_field)
      ? $media->get($source_field)->entity
      : NULL;
    if (!$file instanceof FileInterface || !$media->access('view') || !$file->access('view')) {
      $preview['unavailable'] = [
        '#type' => 'item',
        '#markup' => $this->t('The selected Audio media item has no playable file.'),
      ];
      return $preview;
    }
    $audio_url = $this->fileUrlGenerator->generateString($file->getFileUri());
    $preview['player'] = [
      '#type' => 'item',
      '#title' => $this->t('Selected Audio media'),
      '#markup' => Markup::create('<audio controls preload="metadata" src="' . Html::escape($audio_url) . '"></audio>'),
    ];
    return $preview;
  }

  /** AJAX callback that refreshes the embedded YouTube reference player. */
  public function youtubeVideoPreviewAjax(array &$form, FormStateInterface $form_state): array {
    return $form['youtube_reference']['youtube_video_preview'];
  }

  /** Builds the preview container for a valid YouTube reference URL. */
  private function buildYoutubeVideoPreview(string $url): array {
    $video_id = $this->youtubeVideoId($url);
    $preview = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'ai-storyboard-youtube-video-preview',
        'class' => ['ai-storyboard-youtube-preview'],
      ],
    ];
    if ($video_id === NULL) {
      $preview['empty'] = [
        '#type' => 'item',
        '#markup' => $this->t('Enter a YouTube video URL to preview it here.'),
        '#attributes' => ['class' => ['description']],
      ];
      return $preview;
    }

    // The ID is restricted to YouTube's URL-safe identifier characters before
    // it is inserted into this fixed privacy-enhanced embed URL.
    $preview['player'] = [
      '#type' => 'inline_template',
      '#template' => '<iframe src="https://www.youtube-nocookie.com/embed/{{ video_id }}" title="{{ title }}" loading="lazy" referrerpolicy="strict-origin-when-cross-origin" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe>',
      '#context' => [
        'video_id' => $video_id,
        'title' => (string) $this->t('YouTube reference video'),
      ],
    ];
    return $preview;
  }

  /** Extracts a video ID from supported YouTube URL forms. */
  private function youtubeVideoId(string $url): ?string {
    $parts = parse_url(trim($url));
    if (!is_array($parts) || empty($parts['host'])) {
      return NULL;
    }
    $host = strtolower((string) $parts['host']);
    $is_youtube = $host === 'youtu.be'
      || $host === 'youtube.com'
      || str_ends_with($host, '.youtube.com')
      || $host === 'youtube-nocookie.com'
      || str_ends_with($host, '.youtube-nocookie.com');
    if (!$is_youtube) {
      return NULL;
    }

    $video_id = NULL;
    if ($host === 'youtu.be') {
      $video_id = trim((string) ($parts['path'] ?? ''), '/');
    }
    else {
      parse_str((string) ($parts['query'] ?? ''), $query);
      $video_id = $query['v'] ?? NULL;
      if (!$video_id && preg_match('~^/(?:embed|shorts|live)/([^/?]+)~', (string) ($parts['path'] ?? ''), $matches)) {
        $video_id = $matches[1];
      }
    }

    return is_string($video_id) && preg_match('/^[A-Za-z0-9_-]{6,32}$/', $video_id)
      ? $video_id
      : NULL;
  }

  /** Transcribes a YouTube video and replaces the saved project script. */
  public function extractYoutubeTranscript(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->get('storyboard_id');
    $board = $id ? $this->entityTypeManager->getStorage('ai_storyboard')->load($id) : NULL;
    if (!$board || !$board->access('update')) {
      $this->messenger()->addError($this->t('You cannot update the script for this storyboard.'));
      return;
    }
    $url = trim((string) ($form_state->getValue(['youtube_reference', 'youtube_reference_url']) ?? $board->get('youtube_reference_url')->value));
    if ($url === '') {
      $this->messenger()->addError($this->t('Enter and save a YouTube Reference URL first.'));
      $form_state->setRebuild();
      return;
    }
    $board->set('youtube_reference_url', $url)->save();
    try {
      $result = $this->youtubeTranscriptExtractor->extract($url);
      $board->set('script', $result['transcript'])->save();
      $this->syncScriptDocument($board);
      $this->messenger()->addStatus($this->t('Extracted the @language transcript from “@title” and replaced the Script field with @characters characters.', [
        '@language' => $result['language'],
        '@title' => $result['title'] ?: $this->t('YouTube video'),
        '@characters' => mb_strlen($result['transcript']),
      ]));
      $form_state->setRedirect('entity.ai_storyboard.canonical', ['ai_storyboard' => $board->id()]);
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('YouTube transcript extraction failed: @error', ['@error' => $exception->getMessage()]));
      $form_state->setRebuild();
    }
  }

  /** Extracts a source MP3 from the saved YouTube reference. */
  public function extractYoutubeSourceAudio(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->get('storyboard_id');
    $board = $id ? $this->entityTypeManager->getStorage('ai_storyboard')->load($id) : NULL;
    if (!$board || !$board->access('update')) {
      $this->messenger()->addError($this->t('You cannot update source audio for this storyboard.'));
      return;
    }
    $url = trim((string) ($form_state->getValue(['youtube_reference', 'youtube_reference_url']) ?? $board->get('youtube_reference_url')->value));
    if ($url === '') {
      $this->messenger()->addError($this->t('Enter a YouTube Reference URL first.'));
      $form_state->setRebuild();
      return;
    }
    if (!$board->hasField('script_source_audio')) {
      $this->messenger()->addError($this->t('The Script Source Audio field is not installed. Run pending database updates first.'));
      return;
    }
    $board->set('youtube_reference_url', $url)->save();
    try {
      $file = \Drupal::service('ai_storyboard.youtube_source_audio')->extract($url, (int) $board->id());
      $board->set('script_source_audio', $file->id())->save();
      $this->messenger()->addStatus($this->t('Source audio was extracted and saved to Script Source Audio.'));
      $form_state->setRedirect('entity.ai_storyboard.canonical', ['ai_storyboard' => $board->id()]);
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('Source audio extraction failed: @error', ['@error' => $exception->getMessage()]));
      $form_state->setRebuild();
    }
  }

  public function removeShotVideo(array &$form, FormStateInterface $form_state): void {
    $button = $form_state->getTriggeringElement();
    $name = (string) ($button['#name'] ?? '');
    if (preg_match('/^remove_video_(\d+)$/', $name, $match)) {
      $shot = \Drupal::entityTypeManager()->getStorage('ai_storyboard_shot')->load((int) $match[1]);
      $board = $this->entityTypeManager->getStorage('ai_storyboard')->load($form_state->get('storyboard_id'));
      if ($board && $shot && (string) $shot->get('storyboard_id')->target_id === (string) $board->id() && $board->access('update') && $shot->access('update')) {
        $shot->set('video_turn_id', NULL);
        $shot->save();
        $this->messenger()->addStatus($this->t('Video removed from the shot. The keyframe and original video remain available.'));
      }
    }
    $form_state->setRebuild();
  }

  public function generateCharacterCards(array &$form, FormStateInterface $form_state): void {
    $board = $this->entityTypeManager->getStorage('ai_storyboard')->load($form_state->get('storyboard_id'));
    if (!$board || !$board->access('update') || !$this->entityTypeManager->getAccessControlHandler('ai_storyboard_cast')->createAccess()) {
      $this->messenger()->addError($this->t('You cannot create character cards for this project.'));
      return;
    }
    try {
      $cards = $this->breakdown->characterCards(
        (string) $board->get('chat_model')->value,
        (string) $board->get('character_bible')->value,
        (string) $board->get('script')->value,
        (bool) $board->get('skip_moderation')->value,
      );
      $storage = $this->entityTypeManager->getStorage('ai_storyboard_cast');
      $names = [];
      foreach ($storage->loadByProperties(['storyboard_id' => $board->id()]) as $cast) {
        $names[mb_strtolower(trim((string) $cast->label()))] = $cast;
      }
      $count = 0;
      $updated = 0;
      $portrait_successes = 0;
      $portrait_failures = 0;
      foreach ($cards as $card) {
        $name = trim((string) ($card['name'] ?? ''));
        $bible = trim((string) ($card['bible'] ?? ''));
        $key = mb_strtolower($name);
        if ($name === '' || $bible === '') {
          continue;
        }
        if (isset($names[$key]) && is_object($names[$key])) {
          $record = $names[$key];
          if (!$record->access('update')) {
            continue;
          }
          $record->set('title', mb_substr($name, 0, 255));
          $record->set('overrides', $bible);
          $record->set('voice_snapshot', (string) ($card['voice'] ?? ''));
          $updated++;
        }
        else {
          $record = $storage->create(['title' => mb_substr($name, 0, 255), 'storyboard_id' => $board->id(), 'overrides' => $bible, 'voice_snapshot' => (string) ($card['voice'] ?? '')]);
          $names[$key] = $record;
          $count++;
        }
        $record->save();
        $turn = $this->manager->generateCharacterPortrait($board, $record);
        if ($turn->get('status')->value === 'completed' && $turn->get('image')->entity) {
          $portrait_successes++;
        }
        else {
          $portrait_failures++;
          $error = trim((string) $turn->get('error_message')->value) ?: $this->t('The provider did not return an image.');
          $this->messenger()->addWarning($this->t('Portrait generation failed for @name: @error', ['@name' => $name, '@error' => $error]));
        }
      }
      if ($count === 0 && $updated === 0) {
        $this->messenger()->addWarning($this->t('No valid character cards were returned. Check that the Script or Character Bible names the characters you want to include, then try again.'));
      }
      else {
        $this->messenger()->addStatus($this->t('Character cards refreshed. Created @created and replaced @updated existing cards. Generated @portraits portraits, with @failed failures.', ['@created' => $count, '@updated' => $updated, '@portraits' => $portrait_successes, '@failed' => $portrait_failures]));
      }
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Character card generation failed: @error', ['@error' => $e->getMessage()]));
    }
    $form_state->setRebuild();
  }

  /** Generates or regenerates the portrait for one saved project character. */
  public function generateCharacterCardImage(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    $card_id = (int) ($trigger['#character_card_id'] ?? 0);
    $board = $this->entityTypeManager->getStorage('ai_storyboard')->load($form_state->get('storyboard_id'));
    $card = $this->entityTypeManager->getStorage('ai_storyboard_cast')->load($card_id);
    if (!$board || !$card || (int) $card->get('storyboard_id')->target_id !== (int) $board->id() || !$board->access('update') || !$card->access('update')) {
      $this->messenger()->addError($this->t('You cannot generate an image for this character.'));
      $form_state->setRebuild();
      return;
    }
    try {
      $turn = $this->manager->generateCharacterPortrait($board, $card);
      if ($turn->get('status')->value === 'completed' && $turn->get('image')->entity) {
        $this->messenger()->addStatus($this->t('Character image generated for @name.', ['@name' => $card->label()]));
      }
      else {
        $error = trim((string) $turn->get('error_message')->value) ?: $this->t('The provider did not return an image.');
        $this->messenger()->addError($this->t('Character image generation failed for @name: @error', ['@name' => $card->label(), '@error' => $error]));
      }
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('Character image generation failed for @name: @error', ['@name' => $card->label(), '@error' => $exception->getMessage()]));
    }
    $form_state->setRebuild();
  }

  /** Generates or regenerates the image for one saved Scene Card. */
  public function generateSceneCardImage(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    $scene_id = (int) ($trigger['#scene_card_id'] ?? 0);
    $board = $this->entityTypeManager->getStorage('ai_storyboard')->load($form_state->get('storyboard_id'));
    $scene = $this->entityTypeManager->getStorage('ai_storyboard_scene')->load($scene_id);
    if (!$board || !$scene || (int) $scene->get('storyboard_id')->target_id !== (int) $board->id() || !$board->access('update') || !$scene->access('update')) {
      $this->messenger()->addError($this->t('You cannot generate an image for this Scene Card.'));
      $form_state->setRebuild();
      return;
    }
    try {
      $turn = $this->manager->generateSceneCard($board, $scene);
      if ($turn->get('status')->value === 'completed' && $turn->get('image')->entity) {
        $this->messenger()->addStatus($this->t('Scene Card image generated for @scene.', ['@scene' => $scene->label()]));
      }
      else {
        $error = trim((string) $turn->get('error_message')->value) ?: $this->t('The provider did not return an image.');
        $this->messenger()->addError($this->t('Scene Card image generation failed for @scene: @error', ['@scene' => $scene->label(), '@error' => $error]));
      }
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('Scene Card image generation failed for @scene: @error', ['@scene' => $scene->label(), '@error' => $exception->getMessage()]));
    }
    $form_state->setRebuild();
  }

  /** Generates one representative sample image for each saved Scene. */
  public function generateSceneCards(array &$form, FormStateInterface $form_state): void {
    $board = $this->entityTypeManager->getStorage('ai_storyboard')->load($form_state->get('storyboard_id'));
    if (!$board || !$board->access('update')) {
      $this->messenger()->addError($this->t('You cannot generate Scene Cards for this project.'));
      return;
    }
    $storage = $this->entityTypeManager->getStorage('ai_storyboard_scene');
    $ids = $storage->getQuery()->accessCheck(TRUE)->condition('storyboard_id', $board->id())->sort('scene_number')->execute();
    if (!$ids) {
      $this->messenger()->addWarning($this->t('Save the shot breakdown first so there are Scenes to use for Scene Cards.'));
      $form_state->setRebuild();
      return;
    }
    $succeeded = 0;
    $failed = 0;
    foreach ($storage->loadMultiple($ids) as $scene) {
      try {
        $turn = $this->manager->generateSceneCard($board, $scene);
        $image = $turn->get('image')->entity;
        if ($turn->get('status')->value === 'completed' && $image) {
          $succeeded++;
        }
        else {
          $failed++;
          $error = trim((string) $turn->get('error_message')->value) ?: $this->t('The provider did not return an image.');
          $this->messenger()->addWarning($this->t('Scene Card failed for @scene: @error', ['@scene' => $scene->label(), '@error' => $error]));
        }
      }
      catch (\Throwable $exception) {
        $failed++;
        $this->messenger()->addWarning($this->t('Scene Card failed for @scene: @error', ['@scene' => $scene->label(), '@error' => $exception->getMessage()]));
      }
    }
    $this->messenger()->addStatus($this->t('Scene Cards generated for @success of @total Scenes. @failed failed.', [
      '@success' => $succeeded,
      '@total' => count($ids),
      '@failed' => $failed,
    ]));
    $form_state->setRebuild();
  }

  /** Generates one clean location reference image for each shared Location used by the project. */
  public function generateLocationCards(array &$form, FormStateInterface $form_state): void {
    $board = $this->entityTypeManager->getStorage('ai_storyboard')->load($form_state->get('storyboard_id'));
    if (!$board || !$board->access('update')) {
      $this->messenger()->addError($this->t('You cannot generate Location Cards for this project.'));
      return;
    }
    $storage = $this->entityTypeManager->getStorage('ai_storyboard_scene');
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('storyboard_id', $board->id())
      ->sort('scene_number')
      ->execute();
    if (!$ids) {
      $this->messenger()->addWarning($this->t('Save the shot breakdown first so Scenes can identify the shared Locations.'));
      $form_state->setRebuild();
      return;
    }
    $locations = [];
    foreach ($storage->loadMultiple($ids) as $scene) {
      if ($location_id = $scene->get('source_id')->target_id) {
        $locations[$location_id] = TRUE;
      }
    }
    if (!$locations) {
      $this->messenger()->addWarning($this->t('No shared Locations are linked to these Scenes. Edit a Scene and select its shared Location first.'));
      $form_state->setRebuild();
      return;
    }
    $location_entities = $this->entityTypeManager->getStorage('ai_storyboard_location')->loadMultiple(array_keys($locations));
    $succeeded = 0;
    $failed = 0;
    foreach ($location_entities as $location) {
      try {
        $turn = $this->manager->generateLocationCard($board, $location);
        if ($turn->get('status')->value === 'completed' && $turn->get('image')->entity) {
          $succeeded++;
          continue;
        }
        $failed++;
        $error = trim((string) $turn->get('error_message')->value) ?: $this->t('The provider did not return an image.');
        $this->messenger()->addWarning($this->t('Location Card failed for @location: @error', ['@location' => $location->label(), '@error' => $error]));
      }
      catch (\Throwable $exception) {
        $failed++;
        $this->messenger()->addWarning($this->t('Location Card failed for @location: @error', ['@location' => $location->label(), '@error' => $exception->getMessage()]));
      }
    }
    $this->messenger()->addStatus($this->t('Location Cards generated for @success of @total shared Locations. @failed failed.', [
      '@success' => $succeeded,
      '@total' => count($location_entities),
      '@failed' => $failed,
    ]));
    $form_state->setRebuild();
  }

  public function saveProject(array &$form, FormStateInterface $form_state): void {
    $board = $this->loadOrCreate($form_state);
    if ($form_state->get('storyboard_id')) {
      $this->messenger()->addStatus($this->t('The storyboard project has been saved.'));
      $form_state->setRedirectUrl($board->toUrl('canonical', ['language' => $board->language()]));
      return;
    }
    $this->runBreakdown($board, $form_state);
  }

  /** Generates a thumbnail through AI Image Studio and attaches its Media. */
  public function generateDefaultThumbnail(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->get('storyboard_id');
    $board = $id ? $this->entityTypeManager->getStorage('ai_storyboard')->load($id) : NULL;
    if (!$board || !$board->access('update')) {
      $this->messenger()->addError($this->t('Save the project before generating its default thumbnail.'));
      $form_state->setRebuild();
      return;
    }
    $prompt = trim((string) $form_state->getValue(['thumbnail', 'prompt']));
    $model = (string) $form_state->getValue(['thumbnail', 'image_model']);
    $models = $this->imageGenerator->getModelOptions('text_to_image');
    if ($prompt === '' || !isset($models[$model])) {
      $this->messenger()->addError($this->t('Enter a thumbnail prompt and select an available Image Studio model.'));
      $form_state->setRebuild();
      return;
    }
    try {
      $selected_thumbnail = $form_state->getValue(['thumbnail', 'default_thumbnail']);
      if ($selected_thumbnail !== NULL) {
        $board->set('default_thumbnail', $selected_thumbnail ?: NULL);
      }
      $board->set('default_thumbnail_prompt', $prompt);
      $board->set('image_model', $model);
      $board->save();
      $session = $this->manager->prepareSession($board);
      $turn = $this->imageGenerator->generate($session, $prompt, $model, NULL, NULL, [
        'aspect_ratio' => '16:9',
        'variations' => 1,
        'skip_moderation' => (bool) $board->get('skip_moderation')->value,
      ]);
      if ($turn->get('status')->value !== 'completed' || $turn->get('image')->isEmpty()) {
        $error = trim((string) $turn->get('error_message')->value) ?: $this->t('The provider did not return a completed image.');
        throw new \RuntimeException((string) $error);
      }
      $media = $this->imageGenerator->publish(
        $turn,
        (string) $board->label() . ' thumbnail',
        (string) $board->label(),
      );
      $board->set('default_thumbnail', $media->id())->save();
      $form_state->set('generated_thumbnail_id', (int) $media->id());
      $this->messenger()->addStatus($this->t('Default thumbnail generated in AI Image Studio and saved to this project.'));
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('Default thumbnail generation failed: @error', ['@error' => $exception->getMessage()]));
    }
    $form_state->setRebuild();
  }

  /** Builds a preview for the selected image Media item. */
  private function buildThumbnailPreview(object $media): array {
    $source_field = (string) ($media->getSource()->getConfiguration()['source_field'] ?? '');
    if ($source_field === '' || !$media->hasField($source_field)) {
      return [
        '#type' => 'item',
        '#title' => $this->t('Selected thumbnail'),
        '#plain_text' => $media->label(),
      ];
    }
    $file = $media->get($source_field)->entity;
    if (!$file instanceof FileInterface) {
      return [
        '#type' => 'item',
        '#title' => $this->t('Selected thumbnail'),
        '#plain_text' => $this->t('The selected Media item has no usable image file.'),
      ];
    }
    return [
      '#theme' => 'image',
      '#uri' => $this->fileUrlGenerator->generateString($file->getFileUri()),
      '#alt' => $media->label(),
      '#attributes' => ['class' => ['ai-storyboard-thumbnail-preview']],
    ];
  }

  /**
   * Saves and deliberately replaces the generated breakdown. */
  public function rebuildShots(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->get('storyboard_id');
    $board = $this->entityTypeManager->getStorage('ai_storyboard')->load($id);
    if (!$board) {
      $this->messenger()->addError($this->t('The storyboard project could not be loaded.'));
      return;
    }

    // Rebuild only from the script already saved on the project. Saving the
    // whole form here risks treating the clicked submit button as a field
    // value, which can overwrite the script. Model selections are the one
    // project setting users commonly change immediately before rebuilding.
    $input = $form_state->getUserInput();
    $project_input = is_array($input['project'] ?? NULL) ? $input['project'] : [];
    $model_options = [
      'chat_model' => $this->breakdown->getModelOptions(),
      'image_model' => $this->imageGenerator->getModelOptions('text_to_image'),
    ];
    foreach ($model_options as $field => $available) {
      $value = $form_state->getValue(['project', $field])
        ?? $form_state->getValue($field)
        ?? $project_input[$field]
        ?? NULL;
      if (is_string($value) && isset($available[$value])) {
        $board->set($field, $value);
      }
    }
    $board->save();
    $this->runBreakdown($board, $form_state, TRUE);
  }

  /** Generates and displays the current saved SRT subtitle text. */
  public function previewSubtitles(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->get('storyboard_id');
    $board = $id ? $this->entityTypeManager->getStorage('ai_storyboard')->load($id) : NULL;
    if (!$board) {
      $this->messenger()->addError($this->t('Save the storyboard before generating a subtitle preview.'));
      $form_state->set('subtitle_preview', '');
      $form_state->setRebuild();
      return;
    }
    try {
      $controller = \Drupal\ai_storyboard\Controller\StoryboardExportController::create(\Drupal::getContainer());
      $langcode = (string) $form_state->get('storyboard_langcode');
      if ($langcode !== '' && $board->hasTranslation($langcode)) {
        $board = $board->getTranslation($langcode);
      }
      $subtitles = $controller->buildSubtitlePreview($board);
      if ($subtitles === '') {
        $this->messenger()->addError($this->t('No dialogue was found in the saved shots or screenplay.'));
      }
      $form_state->set('subtitle_preview', $subtitles);
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('The subtitle preview could not be generated: @message', ['@message' => $exception->getMessage()]));
      $form_state->set('subtitle_preview', '');
    }
    $form_state->setRebuild();
  }

  /**
   *
   */
  private function loadOrCreate(FormStateInterface $form_state): object {
    $storage = $this->entityTypeManager->getStorage('ai_storyboard');
    $board = $form_state->get('storyboard_id') ? $storage->load($form_state->get('storyboard_id')) : $storage->create(['uid' => $this->currentUser()->id()]);
    $langcode = (string) $form_state->get('storyboard_langcode');
    if ($board && $langcode !== '' && $board->hasTranslation($langcode)) {
      $board = $board->getTranslation($langcode);
    }
    $input = $form_state->getUserInput();
    $project_input = is_array($input['project'] ?? NULL) ? $input['project'] : [];
    $fields = ['title', 'creative_brief', 'youtube_reference_url', 'script', 'visual_style', 'after_prompt', 'aspect_ratio', 'chat_model', 'image_model', 'status'];
    if ($board->hasField('audio_media')) {
      $fields[] = 'audio_media';
    }
    if ($board->hasField('default_thumbnail')) {
      $fields[] = 'default_thumbnail';
    }
    foreach ($fields as $field) {
      $value = ($field === 'youtube_reference_url' ? $form_state->getValue(['youtube_reference', $field]) : NULL)
        ?? ($field === 'audio_media' ? $form_state->getValue(['audio', $field]) : NULL)
        ?? ($field === 'default_thumbnail' ? $form_state->getValue(['thumbnail', $field]) : NULL)
        ?? $form_state->getValue(['project', $field])
        ?? $form_state->getValue($field)
        ?? $project_input[$field]
        ?? (is_array($input['youtube_reference'] ?? NULL) ? ($input['youtube_reference'][$field] ?? NULL) : NULL)
        ?? NULL;
      if ($value !== NULL) {
        $board->set($field, $value);
      }
    }
    if ($board->hasField('default_thumbnail_prompt')) {
      $thumbnail_prompt = $form_state->getValue(['thumbnail', 'prompt'])
        ?? $form_state->getValue('default_thumbnail_prompt');
      if ($thumbnail_prompt !== NULL) {
        $board->set('default_thumbnail_prompt', $thumbnail_prompt);
      }
    }
    $prompt_input = is_array($input['prompt_bibles'] ?? NULL) ? $input['prompt_bibles'] : [];
    foreach (['continuity_bible', 'character_bible', 'audio_prompt'] as $field) {
      $value = $form_state->getValue(['prompt_bibles', $field])
        ?? $form_state->getValue($field)
        ?? $prompt_input[$field]
        ?? NULL;
      if ($value !== NULL) {
        $board->set($field, $value);
      }
    }
    $board->set('skip_moderation', (bool) ($form_state->getValue(['project', 'skip_moderation']) ?? $form_state->getValue('skip_moderation') ?? FALSE));
    $max_prompt_length = $form_state->getValue(['project', 'max_prompt_length'])
      ?? $form_state->getValue('max_prompt_length')
      ?? $project_input['max_prompt_length']
      ?? NULL;
    if ($max_prompt_length !== NULL && $max_prompt_length !== '') {
      $board->set('max_prompt_length', (int) $max_prompt_length);
    }
    $machine_name = $form_state->getValue(['project', 'machine_name'])
      ?? $form_state->getValue('machine_name')
      ?? $project_input['machine_name']
      ?? NULL;
    if ($machine_name !== NULL) {
      $board->set('machine_name', (string) $machine_name);
    }
    $board->save();
    // A translated script is a localized Storyboard snapshot. Keep it from
    // overwriting the shared source ScriptWriter document.
    if ($board->language()->getId() === $board->getUntranslated()->language()->getId()) {
      $this->syncScriptDocument($board);
    }
    return $board;
  }

  /** Keeps the parent project's script snapshot linked to its Script entity. */
  private function syncScriptDocument(object $board): void {
    if (!$board->hasField('script_entity_id') || trim((string) $board->get('script')->value) === '') {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('ai_storyboard_script');
    $script = $board->get('script_entity_id')->entity;
    if (!$script || ($script->get('storyboard_id')->target_id && (int) $script->get('storyboard_id')->target_id !== (int) $board->id())) {
      $script = $storage->create(['uid' => $board->getOwnerId()]);
      $script->set('title', $board->label());
      $script->set('writing_mode', 'draft');
      $script->set('model', (string) $board->get('chat_model')->value);
    }
    $script->set('storyboard_id', $board->id());
    $script->setOwnerId((int) $board->getOwnerId());
    $script->set('brief', (string) $board->get('creative_brief')->value);
    $script->set('script_text', (string) $board->get('script')->value);
    $script->save();
    if ((int) $board->get('script_entity_id')->target_id !== (int) $script->id()) {
      $board->set('script_entity_id', $script->id());
      $board->save();
    }
  }

  /**
   * Checks machine-name uniqueness, excluding the current storyboard.
   */
  public function machineNameExists(string $value, array $element, FormStateInterface $form_state): bool {
    $query = $this->entityTypeManager->getStorage('ai_storyboard')->getQuery()
      ->accessCheck(FALSE)->condition('machine_name', $value);
    if ($form_state->get('storyboard_id')) {
      $query->condition('id', $form_state->get('storyboard_id'), '<>');
    }
    return (bool) $query->count()->execute();
  }

  /**
   *
   */
  private function runBreakdown(object $board, FormStateInterface $form_state, bool $clearExisting = FALSE): void {
    if (trim((string) $board->get('script')->value) === '') {
      $this->messenger()->addError($this->t('Add a script before rebuilding shots.'));
      $form_state->setRedirect('entity.ai_storyboard.canonical', ['ai_storyboard' => $board->id()]);
      return;
    }
    $model_option = (string) $board->get('chat_model')->value;
    if (!isset($this->breakdown->getModelOptions()[$model_option])) {
      $this->messenger()->addError($this->t('Select an available script breakdown model and save the project before rebuilding shots.'));
      $form_state->setRedirect('entity.ai_storyboard.canonical', ['ai_storyboard' => $board->id()]);
      return;
    }
    $state = \Drupal::keyValue('ai_storyboard.breakdown');
    $status = $state->get($board->id(), []);
    $now = \Drupal::time()->getCurrentTime();
    $stale_after = 900;
    if (($status['status'] ?? '') === 'processing'
      && $now - (int) ($status['processing_at'] ?? $now) < $stale_after) {
      $this->messenger()->addStatus($this->t('This script breakdown is already processing.'));
      $form_state->setRedirect('entity.ai_storyboard.canonical', ['ai_storyboard' => $board->id()]);
      return;
    }
    if (($status['status'] ?? '') === 'queued'
      && $now - (int) ($status['queued_at'] ?? 0) < $stale_after) {
      $this->messenger()->addStatus($this->t('This script breakdown is already queued.'));
      $form_state->setRedirect('entity.ai_storyboard.canonical', ['ai_storyboard' => $board->id()]);
      return;
    }
    $cleared = ['shots' => 0, 'scenes' => 0, 'characters' => 0];
    if ($clearExisting) {
      try {
        $cleared = $this->manager->clearProjectComponents($board);
      }
      catch (\Throwable $exception) {
        $this->messenger()->addError($this->t('Existing project components could not be cleared, so the rebuild was not queued: @error', ['@error' => $exception->getMessage()]));
        $form_state->setRedirect('entity.ai_storyboard.canonical', ['ai_storyboard' => $board->id()]);
        return;
      }
    }
    $state->set($board->id(), [
      'status' => 'queued',
      'message' => (string) ($clearExisting
        ? $this->t('Cleared @scenes Scenes, @shots Shots, and @characters Character Cards. Queued a fresh breakdown. This page refreshes automatically.', [
          '@scenes' => $cleared['scenes'],
          '@shots' => $cleared['shots'],
          '@characters' => $cleared['characters'],
        ])
        : $this->t('Queued: generating shots and continuity bibles. This page refreshes automatically.')),
      'queued_at' => $now,
    ]);
    \Drupal::queue('ai_storyboard_breakdown')->createItem(['storyboard_id' => (int) $board->id()]);
    \Drupal::service('ai_image_studio.observability')->record('breakdown.queued', [
      'storyboard_id' => (int) $board->id(),
      'status' => 'queued',
      'model' => $model_option,
    ], ['ai_image_studio', 'ai_storyboard']);
    $this->messenger()->addStatus($clearExisting
      ? $this->t('Cleared @scenes Scenes, @shots Shots, and @characters Character Cards, and removed their project Location assignments. Your saved Script, bibles, audio, and shared Location and Character library records were kept. A fresh breakdown is queued.', [
        '@scenes' => $cleared['scenes'],
        '@shots' => $cleared['shots'],
        '@characters' => $cleared['characters'],
      ])
      : $this->t('Script breakdown queued. Your project has been saved.'));
    $form_state->setRedirect('entity.ai_storyboard.canonical', ['ai_storyboard' => $board->id()]);
  }

  /**
   * Builds Scene Cards, Character Cards and the saved shot workspace.
   */
  private function buildWorkspace(array &$form, object $board): void {
    $sceneStorage = $this->entityTypeManager->getStorage('ai_storyboard_scene');
    $sceneIds = $sceneStorage->getQuery()->accessCheck(TRUE)->condition('storyboard_id', $board->id())->sort('scene_number')->execute();
    $form['location_cards'] = ['#type' => 'details', '#title' => $this->t('Location Cards'), '#open' => FALSE, '#weight' => 17];
    $form['location_cards']['grid'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ai-storyboard-character-grid']],
    ];
    $scenes = $sceneStorage->loadMultiple($sceneIds);
    $location_scenes = [];
    foreach ($scenes as $scene) {
      if ($location_id = $scene->get('source_id')->target_id) {
        $location_scenes[$location_id][] = $scene;
      }
    }
    $location_storage = $this->entityTypeManager->getStorage('ai_storyboard_location');
    $locations = $location_storage->loadMultiple(array_keys($location_scenes));
    foreach ($locations as $location) {
      $card_key = 'location_' . $location->id();
      $location_name = $location->label();
      $form['location_cards']['grid'][$card_key] = [
        '#type' => 'details',
        '#title' => $location_name,
        '#attributes' => ['class' => ['ai-storyboard-character-card', 'ai-storyboard-location-card']],
        'location' => ['#type' => 'item', '#title' => $this->t('Location'), '#plain_text' => $location_name],
        'bible' => ['#type' => 'item', '#title' => $this->t('Location Bible'), '#plain_text' => (string) $location->get('bible')->value],
      ];
      $form['location_cards']['grid'][$card_key]['edit_location'] = $location->toLink($this->t('Edit shared Location'), 'edit-form')->toRenderable();
      $image = $location->get('location_card_image')->entity;
      if ($image) {
        $form['location_cards']['grid'][$card_key]['image'] = [
          '#theme' => 'image',
          '#uri' => $this->fileUrlGenerator->generateAbsoluteString($image->getFileUri()),
          '#alt' => $location_name,
        ];
      }
      else {
        $form['location_cards']['grid'][$card_key]['image_status'] = [
          '#type' => 'item',
          '#plain_text' => $this->t('Location image not generated yet. Use Generate Location Cards to create it.'),
        ];
      }
      $form['location_cards']['grid'][$card_key]['used_by'] = [
        '#type' => 'item',
        '#title' => $this->t('Used by Scenes'),
        '#markup' => implode(', ', array_map(static fn($scene) => $scene->toLink()->toString(), $location_scenes[$location->id()] ?? [])),
      ];
    }
    if (!$locations) {
      $form['location_cards']['grid']['empty'] = ['#plain_text' => $this->t('No shared Locations are linked to these Scenes yet. Edit a Scene to select a reusable Location, then generate Location Cards.')];
    }
    $form['scene_cards'] = ['#type' => 'details', '#title' => $this->t('Scene Cards'), '#open' => FALSE, '#weight' => 18];
    $form['scene_cards']['grid'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ai-storyboard-character-grid']],
    ];
    foreach ($sceneStorage->loadMultiple($sceneIds) as $scene) {
      $cardKey = 'scene_' . $scene->id();
      $globalLocation = $scene->get('source_id')->entity;
      $form['scene_cards']['grid'][$cardKey] = [
        '#type' => 'details',
        '#open' => TRUE,
        '#title' => $this->t('Scene @number — @title', ['@number' => $scene->get('scene_number')->value, '@title' => $scene->label()]),
        '#attributes' => ['class' => ['ai-storyboard-character-card', 'ai-storyboard-scene-card']],
        'location' => ['#type' => 'item', '#title' => $this->t('Global Location'), '#plain_text' => (string) ($scene->get('source_label')->value ?: $this->t('No global Location pinned'))],
        'location_bible' => ['#type' => 'item', '#title' => $this->t('Pinned Location Bible'), '#plain_text' => (string) $scene->get('bible_snapshot')->value],
        'location_override' => ['#type' => 'item', '#title' => $this->t('Scene Location Override'), '#plain_text' => (string) $scene->get('overrides')->value],
        'location_version' => ['#type' => 'item', '#title' => $this->t('Pinned Location Version'), '#plain_text' => (string) ($scene->get('source_revision')->value ?: $this->t('None'))],
        'conditions' => ['#type' => 'item', '#title' => $this->t('Conditions'), '#plain_text' => (string) $scene->get('conditions')->value],
        'action' => ['#type' => 'item', '#title' => $this->t('Scene action'), '#plain_text' => (string) $scene->get('action')->value],
        'characters' => ['#theme' => 'item_list', '#title' => $this->t('Characters'), '#items' => array_map(static fn(object $character): string => (string) $character->label(), $scene->get('cast_ids')->referencedEntities())],
      ];
      if ($globalLocation && $globalLocation->access('update')) {
        $form['scene_cards']['grid'][$cardKey]['edit_location'] = $globalLocation->toLink($this->t('Edit global Location'), 'edit-form')->toRenderable();
      }
      $image = $scene->get('scene_card_image')->entity;
      if ($image) {
        $form['scene_cards']['grid'][$cardKey]['image'] = [
          '#theme' => 'image',
          '#uri' => $this->fileUrlGenerator->generateAbsoluteString($image->getFileUri()),
          '#alt' => $scene->label(),
        ];
      }
      else {
        $form['scene_cards']['grid'][$cardKey]['image_status'] = [
          '#type' => 'item',
          '#plain_text' => $this->t('Sample image not generated yet. Run Generate Scene Cards to create it.'),
        ];
      }
      $form['scene_cards']['grid'][$cardKey]['generate_image'] = [
        '#type' => 'submit',
        '#value' => $image ? $this->t('Regenerate image') : $this->t('Generate image'),
        '#submit' => ['::generateSceneCardImage'],
        '#limit_validation_errors' => [],
        '#scene_card_id' => (int) $scene->id(),
        '#access' => $scene->access('update') && $board->access('update'),
        '#attributes' => ['class' => ['button']],
      ];
      $form['scene_cards']['grid'][$cardKey]['edit'] = $scene->toLink($this->t('Edit scene'))->toRenderable();
    }
    if (!$sceneIds) {
      $form['scene_cards']['grid']['empty'] = ['#plain_text' => $this->t('No Scenes yet. Save the shot breakdown, then generate Scene Cards.')];
    }

    $castStorage = $this->entityTypeManager->getStorage('ai_storyboard_cast');
    $castIds = $castStorage->getQuery()->accessCheck(TRUE)->condition('storyboard_id', $board->id())->sort('title')->execute();
    $form['character_cards'] = ['#type' => 'details', '#title' => $this->t('Character Cards'), '#open' => FALSE, '#weight' => 19];
    $form['character_cards']['grid'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ai-storyboard-character-grid']],
    ];
    foreach ($castStorage->loadMultiple($castIds) as $card) {
      $bible = (string) ($card->get('overrides')->value ?: $card->get('bible_snapshot')->value);
      $form['character_cards']['grid']['card_' . $card->id()] = [
        '#type' => 'details', '#title' => $card->label(), '#open' => TRUE,
        '#attributes' => ['class' => ['ai-storyboard-character-card']],
        'bible' => ['#plain_text' => $bible],
        'voice' => ['#plain_text' => (string) $card->get('voice_snapshot')->value],
        'edit' => $card->toLink($this->t('Edit character'), 'edit-form')->toRenderable(),
      ];
      $form['character_cards']['grid']['card_' . $card->id()]['generate_image'] = [
        '#type' => 'submit',
        '#value' => $card->get('reference_snapshot')->isEmpty() ? $this->t('Generate image') : $this->t('Regenerate image'),
        '#submit' => ['::generateCharacterCardImage'],
        '#limit_validation_errors' => [],
        '#character_card_id' => (int) $card->id(),
        '#access' => $card->access('update') && $board->access('update'),
        '#attributes' => ['class' => ['button']],
      ];
      foreach ($card->get('reference_snapshot')->referencedEntities() as $file) {
        $form['character_cards']['grid']['card_' . $card->id()]['portrait_' . $file->id()] = [
          '#theme' => 'image', '#uri' => $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri()), '#alt' => $card->label(),
        ];
      }
      if ($card->get('reference_snapshot')->isEmpty()) {
        $form['character_cards']['grid']['card_' . $card->id()]['portrait_status'] = [
          '#type' => 'item',
          '#plain_text' => $this->t('Portrait not generated yet. Run Generate Character Cards to create it.'),
        ];
      }
    }
    if (!$castIds) {
      $form['character_cards']['grid']['empty'] = ['#plain_text' => $this->t('No character cards yet. Generate them from the saved character bible.')];
    }
    $shot_storage = $this->entityTypeManager->getStorage('ai_storyboard_shot');
    $ids = $shot_storage->getQuery()->accessCheck(FALSE)->condition('storyboard_id', $board->id())->sort('position')->execute();
    $shots = $shot_storage->loadMultiple($ids);
    $total = 0.0;
    $form['workspace'] = ['#type' => 'details', '#title' => $this->t('Scenes and Shots'), '#open' => FALSE, '#attributes' => ['class' => ['ai-storyboard-workspace']], '#weight' => 20];
    if (!$shots) {
      $form['workspace']['empty'] = ['#markup' => '<p>' . $this->t('No shots yet. Save the script, then rebuild its shot breakdown.') . '</p>'];
      return;
    }
    foreach ($shots as $shot) {
      $total += (float) $shot->get('duration')->value;
      $scene_name = $shot->get('scene_id')->entity?->label() ?: $this->t('Scene @number', ['@number' => $shot->get('scene_number')->value]);
      $turn = $shot->get('studio_turn_id')->entity;
      $image = $turn?->get('image')->entity;
      $video_turn = $shot->get('video_turn_id')->entity;
      $video = $video_turn?->get('video')->entity;
      $video_estimate = $this->estimateShotVideoCost($board);
      $poster = $video_turn?->get('source_file_id')->entity ?? $image;
      $render_feedback = [];
      $prompt = trim((string) $shot->get('image_prompt')->value);
      if ($turn) {
        $provider_metadata = (array) ($turn->get('provider_metadata')->first()?->getValue() ?? []);
        $settings = (array) ($turn->get('generation_settings')->first()?->getValue() ?? []);
        $cost_source = (string) $turn->get('cost_source')->value;
        $cost_label = match ($cost_source) {
          'reported' => $this->t('Provider-reported'),
          'estimated' => $this->t('Estimated'),
          default => $this->t('Unavailable'),
        };
        $cost_value = $turn->get('estimated_cost')->isEmpty()
          ? $this->t('Cost unavailable')
          : $this->t('@source · $@cost USD', [
            '@source' => $cost_label,
            '@cost' => number_format((float) $turn->get('estimated_cost')->value, 6, '.', ''),
          ]);
        $model = (string) ($provider_metadata['actual_model'] ?? '') ?: (string) $turn->get('model_id')->value;
        $render_values = [
          $this->t('Provider: @provider', ['@provider' => (string) $turn->get('provider_id')->value]),
          $this->t('Model: @model', ['@model' => $model]),
          $this->t('Cost: @cost', ['@cost' => $cost_value]),
        ];
        $prompt = trim((string) $turn->get('prompt')->value) ?: $prompt;
        $duration_ms = (int) $turn->get('duration_ms')->value;
        if ($duration_ms > 0) {
          $render_values[] = $this->t('Render time: @seconds s', ['@seconds' => number_format($duration_ms / 1000, 1)]);
        }
        $render_values[] = $this->t('Output: @ratio · @resolution · @format', [
          '@ratio' => (string) ($settings['aspect_ratio'] ?? 'auto'),
          '@resolution' => strtoupper((string) ($settings['resolution'] ?? '1k')),
          '@format' => strtoupper((string) ($settings['file_type'] ?? 'png')),
        ]);
        if (!empty($provider_metadata['request_id'])) {
          $render_values[] = $this->t('Request: @id', ['@id' => (string) $provider_metadata['request_id']]);
        }
        $render_feedback = [
          '#theme' => 'item_list',
          '#items' => $render_values,
          '#attributes' => ['class' => ['ai-storyboard-shot__render-feedback']],
        ];
      }
      $frame = $image
        ? ['#theme' => 'image', '#uri' => $this->fileUrlGenerator->generateAbsoluteString($image->getFileUri()), '#alt' => $shot->label()]
        : ['#markup' => '<div class="ai-storyboard-shot__placeholder">' . $this->t('Keyframe not generated') . '</div>'];
      $edit_link = Link::fromTextAndUrl($this->t('Edit shot'), Url::fromRoute('entity.ai_storyboard_shot.edit_form', ['ai_storyboard' => $board->id(), 'ai_storyboard_shot' => $shot->id()]))->toRenderable();
      $edit_link['#attributes']['class'] = ['button', 'button--small'];
      $generate_link = Link::fromTextAndUrl($image ? $this->t('Regenerate keyframe') : $this->t('Generate keyframe'), Url::fromRoute('ai_storyboard.generate_shot', ['ai_storyboard' => $board->id(), 'ai_storyboard_shot' => $shot->id()]))->toRenderable();
      $generate_link['#attributes']['class'] = ['button', 'button--primary', 'button--small'];
      $form['workspace']['shot_' . $shot->id()] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['ai-storyboard-shot']],
        'frame' => ['#type' => 'container', '#attributes' => ['class' => ['ai-storyboard-shot__frame']], 'image' => $frame],
        'body' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['ai-storyboard-shot__body']],
          'heading' => ['#markup' => '<h3>' . $this->t('@scene : Shot @shot : @title', ['@scene' => $scene_name, '@shot' => $shot->get('shot_number')->value, '@title' => $shot->label()]) . '</h3>'],
          'technical' => ['#markup' => '<p class="ai-storyboard-shot__technical">' . implode(' · ', array_filter([$shot->get('shot_size')->value, $shot->get('camera_angle')->value, $shot->get('camera_move')->value, $shot->get('lens')->value, $shot->get('duration')->value . 's'])) . '</p>'],
          'cost_estimate' => [
            '#type' => 'item',
            '#title' => $this->t('Estimated video cost'),
            '#plain_text' => $video_estimate === NULL
              ? $this->t('Unavailable for the selected model and settings.')
              : $this->t('$@cost USD per shot', ['@cost' => number_format($video_estimate, 6, '.', '')]),
            '#attributes' => ['class' => ['ai-storyboard-shot__cost-estimate']],
          ],
          'render_feedback' => $render_feedback,
          'render_prompt' => $prompt !== '' ? [
            '#type' => 'details',
            '#title' => $turn && trim((string) $turn->get('prompt')->value) !== '' ? $this->t('Prompt used for this render') : $this->t('Prompt for this shot'),
            '#open' => FALSE,
            '#attributes' => ['class' => ['ai-storyboard-shot__render-prompt']],
            'text' => ['#plain_text' => $prompt],
          ] : [],
          'review_media' => [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#value' => $this->t('Draft — existing media has been retained. Review or regenerate it before exporting.'),
            '#access' => ($image || $video) && $shot->get('status')->value === 'draft',
          ],
          'action' => ['#markup' => '<p><strong>' . $this->t('Action') . ':</strong> ' . nl2br(htmlspecialchars((string) $shot->get('action')->value)) . '</p>'],
          'dialogue' => ['#markup' => $shot->get('dialogue')->value ? '<p><strong>' . $this->t('Dialogue') . ':</strong> ' . nl2br(htmlspecialchars((string) $shot->get('dialogue')->value)) . '</p>' : ''],
          'links' => [
            '#type' => 'container',
            '#attributes' => ['class' => ['ai-storyboard-shot__actions']],
            'edit' => $edit_link,
            'generate' => $generate_link,
            'remove_video' => [
              '#type' => 'submit',
              '#value' => $this->t('Remove Video'),
              '#name' => 'remove_video_' . $shot->id(),
              '#submit' => ['::removeShotVideo'],
              '#limit_validation_errors' => [],
              '#attributes' => ['class' => ['button', 'button--small']],
              '#access' => (bool) $video_turn && $board->access('update') && $shot->access('update'),
            ],
            'sequence' => [
              '#type' => 'link',
              '#title' => $this->t('Generate Keyframe Sequences'),
              '#url' => Url::fromRoute('ai_storyboard.generate_shot_sequence', [
                'ai_storyboard' => $board->id(),
                'ai_storyboard_shot' => $shot->id(),
              ]),
              '#attributes' => ['class' => ['button', 'button--small']],
              '#access' => (bool) $image && $this->currentUser()->hasPermission('run ai storyboard bulk generation'),
            ],
          ],
          'video' => $video ? [
            '#type' => 'html_tag',
            '#tag' => 'video',
            '#attributes' => [
              'src' => $this->fileUrlGenerator->generateAbsoluteString($video->getFileUri()),
              'poster' => $poster ? $this->fileUrlGenerator->generateAbsoluteString($poster->getFileUri()) : NULL,
              'controls' => 'controls',
              'preload' => 'metadata',
              'playsinline' => 'playsinline',
              'class' => ['ai-storyboard-shot__video'],
            ],
          ] : [],
        ],
      ];
      $card = &$form['workspace']['shot_' . $shot->id()];
      $body = $card['body'];
      $characters_present = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $shot->get('characters_present')->value) ?: [])));
      $card = [
        '#type' => 'details',
        '#title' => $this->t('@scene : Shot @shot : @title', ['@scene' => $scene_name, '@shot' => $shot->get('shot_number')->value, '@title' => $shot->label()]),
        '#open' => TRUE,
        '#attributes' => ['class' => ['ai-storyboard-shot']],
        'header' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['ai-storyboard-shot__header']],
          'specs' => ['#type' => 'container', '#attributes' => ['class' => ['ai-storyboard-shot__specs']]],
        ],
        'media' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['ai-storyboard-shot__media']],
          'frame' => [
            '#type' => 'container', '#attributes' => ['class' => ['ai-storyboard-shot__asset']],
            'label' => ['#markup' => '<div class="ai-storyboard-shot__media-label">' . $this->t('Keyframe') . '</div>'],
            'image' => $frame,
          ],
        ],
        'body' => [
          '#type' => 'container', '#attributes' => ['class' => ['ai-storyboard-shot__body']],
          'render_prompt' => $body['render_prompt'],
          'cost_estimate' => $body['cost_estimate'],
          'review_media' => $body['review_media'],
          'action' => $body['action'], 'dialogue' => $body['dialogue'],
          'characters_present' => [
            '#theme' => 'item_list',
            '#title' => $this->t('Characters visible in this shot'),
            '#items' => $characters_present ?: [$this->t('None listed')],
            '#attributes' => ['class' => ['ai-storyboard-shot__characters']],
          ],
        ],
        'actions' => $body['links'],
      ];
      foreach (['shot_size', 'camera_angle', 'camera_move', 'lens', 'duration'] as $field) {
        $value = (string) $shot->get($field)->value;
        if ($value !== '') {
          $card['header']['specs'][$field] = [
            '#type' => 'html_tag', '#tag' => 'span',
            '#value' => htmlspecialchars($value . ($field === 'duration' ? 's' : '')),
          ];
        }
      }
      if ($video) {
        $card['media']['video'] = [
          '#type' => 'container', '#attributes' => ['class' => ['ai-storyboard-shot__asset']],
          'label' => ['#markup' => '<div class="ai-storyboard-shot__media-label">' . $this->t('Video sequence') . '</div>'],
          'player' => $body['video'],
        ];
      }
      unset($card);
    }
    $form['workspace']['#title'] = $this->t('Scenes and Shots — @shots · @seconds seconds estimated runtime', ['@shots' => $this->formatPlural(count($shots), '1 shot', '@count shots'), '@seconds' => round($total, 1)]);
  }

  /** Estimates one shot's video cost with the shared pricing catalogue. */
  private function estimateShotVideoCost(object $board): ?float {
    if (!\Drupal::hasService('torneo_ai.pricing_catalog')) {
      return NULL;
    }
    $model = (string) $board->get('video_model')->value;
    if ($model === '') {
      return NULL;
    }
    [$provider, $modelId] = array_pad(explode('__', $model, 2), 2, '');
    if ($provider === '' || $modelId === '') {
      return NULL;
    }
    $operation = $this->imageGenerator->supportsReferenceVideo($model)
      && $board->get('video_sequence_mode')->value === 'bridge'
      ? 'reference_to_video'
      : 'image_to_video';
    try {
      $cost = \Drupal::service('torneo_ai.pricing_catalog')->estimate(
        $provider,
        $operation,
        $modelId,
        [
          'duration' => (int) ($board->get('video_duration')->value ?: 5),
          'resolution' => (string) ($board->get('video_resolution')->value ?: '720p'),
        ],
      );
      return is_numeric($cost) ? (float) $cost : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

}
