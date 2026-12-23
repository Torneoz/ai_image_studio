<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Form;

use Drupal\ai_image_studio\Service\BadgePolicy;
use Drupal\ai_image_studio\Service\ImageGenerator;
use Drupal\ai_storyboard\Service\StoryboardManager;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Generates one storyboard keyframe and reports the render result.
 */
final class GenerateShotForm extends FormBase {

  private object $storyboard;

  private object $shot;

  public function __construct(
    private readonly StoryboardManager $manager,
    private readonly ImageGenerator $imageGenerator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('ai_storyboard.manager'),
      $container->get('ai_image_studio.generator'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_storyboard_generate_shot_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?object $ai_storyboard = NULL, ?object $ai_storyboard_shot = NULL): array {
    if (!$ai_storyboard_shot || (int) $ai_storyboard_shot->get('storyboard_id')->target_id !== (int) $ai_storyboard?->id()) {
      throw new NotFoundHttpException();
    }
    $this->storyboard = $ai_storyboard;
    $this->shot = $ai_storyboard_shot;
    $models = $this->imageGenerator->getModelOptions('text_to_image');
    $form['#prefix'] = '<div id="ai-storyboard-generate-shot">';
    $form['#suffix'] = '</div>';
    $form['#attached']['library'][] = 'ai_storyboard/generate_shot';
    $form['#attached']['drupalSettings']['aiStoryboardGenerateShot']['statusUrl'] = Url::fromRoute('ai_storyboard.generate_shot_status', [
      'ai_storyboard' => $this->storyboard->id(),
      'ai_storyboard_shot' => $this->shot->id(),
    ])->toString();
    $form['question'] = [
      '#type' => 'html_tag',
      '#tag' => 'h1',
      '#value' => $this->t('Generate a keyframe for “@shot”', ['@shot' => $this->shot->label()]),
    ];
    $form['description'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('This sends the shot prompt and continuity bible to the selected image provider and may incur provider charges. Regenerating keeps the earlier Image Studio turn in its history.'),
    ];
    $form['context_links'] = [
      '#type' => 'actions',
      '#weight' => -5,
      '#attributes' => ['class' => ['ai-storyboard-generation-context-links']],
      'storyboard' => Link::fromTextAndUrl(
        $this->t('Back to storyboard: @title', ['@title' => $this->storyboard->label()]),
        Url::fromRoute('entity.ai_storyboard.canonical', ['ai_storyboard' => $this->storyboard->id()]),
      )->toRenderable(),
    ];
    if ($scene = $this->resolveShotScene()) {
      $form['context_links']['scene'] = Link::fromTextAndUrl(
        $this->t('View Scene @number: @title', [
          '@number' => $scene->get('scene_number')->value,
          '@title' => $scene->label(),
        ]),
        Url::fromRoute('entity.ai_storyboard_scene.canonical', ['ai_storyboard_scene' => $scene->id()]),
      )->toRenderable();
    }
    $form['image_model'] = [
      '#type' => 'select',
      '#title' => $this->t('Keyframe generation model'),
      '#options' => $models,
      '#default_value' => isset($models[$ai_storyboard->get('image_model')->value])
        ? $ai_storyboard->get('image_model')->value
        : (string) array_key_first($models),
      '#required' => TRUE,
      '#description' => $this->t('The selected model and render cost are shown after generation.'),
    ];
    $form['badges'] = BadgePolicy::requestControls($this->config('ai_image_studio.settings')->getRawData());
    $form['result'] = $this->buildResult($form_state);
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['generate'] = [
      '#type' => 'submit',
      '#value' => $this->t('Generate keyframe'),
      '#button_type' => 'primary',
      '#ajax' => [
        'callback' => '::ajaxGenerate',
        'wrapper' => 'ai-storyboard-generate-shot',
        'progress' => ['type' => 'throbber', 'message' => $this->t('Generating keyframe…')],
      ],
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('entity.ai_storyboard.canonical', ['ai_storyboard' => $this->storyboard->id()]),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  /** Resolves the Scene belonging to this shot's project and scene number. */
  private function resolveShotScene(): ?object {
    $scene = $this->shot->get('scene_id')->entity;
    $scene_number = (int) $this->shot->get('scene_number')->value;
    if ($scene
      && (int) $scene->get('storyboard_id')->target_id === (int) $this->storyboard->id()
      && ($scene_number < 1 || (int) $scene->get('scene_number')->value === $scene_number)) {
      return $scene;
    }
    if ($scene_number < 1) {
      return NULL;
    }
    $storage = \Drupal::entityTypeManager()->getStorage('ai_storyboard_scene');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('storyboard_id', $this->storyboard->id())
      ->condition('scene_number', $scene_number)
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    return $ids ? $storage->load(reset($ids)) : NULL;
  }

  /**
   * Generates the selected keyframe.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $model = (string) $form_state->getValue('image_model');
      $available_models = $this->imageGenerator->getModelOptions('text_to_image');
      if (!isset($available_models[$model])) {
        throw new \InvalidArgumentException('Select an available keyframe generation model.');
      }
      $this->storyboard->set('image_model', $model)->save();
      $turn = $this->manager->generateShot($this->storyboard, $this->shot, (array) $form_state->getValue('badges'), TRUE);
      $this->storeTurnResult($form_state, $turn);
    }
    catch (\Throwable $e) {
      $form_state->set('render_error', $e->getMessage());
      $form_state->set('render_turn_id', NULL);
    }
    $form_state->setRebuild();
  }

  /**
   * Replaces the generate form with updated result feedback.
   */
  public function ajaxGenerate(array &$form, FormStateInterface $form_state): AjaxResponse {
    return (new AjaxResponse())->addCommand(new ReplaceCommand('#ai-storyboard-generate-shot', $form));
  }

  /**
   * Saves render feedback including the exact prompt and diagnostics.
   */
  private function storeTurnResult(FormStateInterface $form_state, object $turn): void {
    $form_state->set('render_turn_id', (int) $turn->id());
    $form_state->set('render_success', $turn->get('status')->value === 'completed');
    $form_state->set('render_status', (string) $turn->get('status')->value);
    $form_state->set('render_error', (string) $turn->get('error_message')->value);
    $form_state->set('render_prompt', (string) $turn->get('prompt')->value);
  }

  /**
   * Builds a success or failure result box with render details.
   */
  private function buildResult(FormStateInterface $form_state): array {
    if (!$form_state->get('render_turn_id') && !$form_state->get('render_error')) {
      $previous_turn = $this->shot->get('studio_turn_id')->entity;
      if ($previous_turn) {
        $this->storeTurnResult($form_state, $previous_turn);
      }
    }
    $error = (string) $form_state->get('render_error');
    $turn_id = (int) $form_state->get('render_turn_id');
    $render_status = (string) $form_state->get('render_status');
    $pending = in_array($render_status, ['queued', 'processing', 'pending'], TRUE);
    if ($error === '' && $turn_id === 0) {
      return ['#type' => 'container', '#attributes' => ['id' => 'ai-storyboard-generate-shot-result']];
    }
    $message_class = $error !== '' || (!$pending && !$form_state->get('render_success'))
      ? 'messages--error'
      : ($pending ? 'messages--warning' : 'messages--status');
    $result = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'ai-storyboard-generate-shot-result',
        'class' => ['messages', $message_class, 'ai-storyboard-generation-result'],
      ],
    ];
    if ($pending) {
      $result['#attributes']['class'][] = 'ai-storyboard-render-pending';
      $result['title'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Keyframe queued')];
      $result['message'] = ['#plain_text' => $this->t('The provider is rendering this keyframe. This panel will update automatically with the result or full error details.')];
      return $result;
    }
    if ($error !== '') {
      $result['title'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Keyframe generation failed')];
      $turn = $turn_id > 0 ? \Drupal::entityTypeManager()->getStorage('ai_image_studio_turn')->load($turn_id) : NULL;
      $diagnostics = (array) ($turn?->get('provider_metadata')->first()?->getValue() ?? []);
      $error_items = [$this->t('Error: @message', ['@message' => $error])];
      foreach ([
        'exception_class' => $this->t('Exception type'),
        'failure_type' => $this->t('Failure type'),
        'http_status' => $this->t('HTTP status'),
        'provider_code' => $this->t('Provider code'),
        'provider_type' => $this->t('Provider error type'),
        'provider_param' => $this->t('Provider parameter'),
        'request_id' => $this->t('Provider request ID'),
        'safety_categories' => $this->t('Safety categories'),
      ] as $key => $label) {
        if (isset($diagnostics[$key]) && is_scalar($diagnostics[$key]) && (string) $diagnostics[$key] !== '') {
          $error_items[] = $this->t('@label: @value', ['@label' => $label, '@value' => (string) $diagnostics[$key]]);
        }
      }
      $result['error_details'] = ['#theme' => 'item_list', '#items' => $error_items];
      $prompt = (string) $form_state->get('render_prompt');
      if ($prompt !== '') {
        $result['prompt'] = [
          '#type' => 'details',
          '#title' => $this->t('Prompt used for the failed render'),
          'text' => ['#plain_text' => $prompt],
        ];
      }
      return $result;
    }
    $turn = \Drupal::entityTypeManager()->getStorage('ai_image_studio_turn')->load($turn_id);
    $file = $turn?->get('image')->entity;
    $success = (bool) $form_state->get('render_success');
    $result['title'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $success ? $this->t('Keyframe generated') : $this->t('Keyframe generation @status', ['@status' => (string) $form_state->get('render_status')])];
    if ($file instanceof FileInterface) {
      $result['image'] = ['#theme' => 'image', '#uri' => $file->getFileUri(), '#alt' => $this->shot->label()];
    }
    if ($turn) {
      $metadata = (array) ($turn->get('provider_metadata')->first()?->getValue() ?? []);
      $settings = (array) ($turn->get('generation_settings')->first()?->getValue() ?? []);
      $cost_source = (string) $turn->get('cost_source')->value;
      $cost_label = match ($cost_source) {
        'reported' => $this->t('Provider-reported'),
        'estimated' => $this->t('Estimated'),
        default => $this->t('Unavailable'),
      };
      $cost = $turn->get('estimated_cost')->isEmpty()
        ? $this->t('Cost unavailable')
        : $this->t('@source · $@cost USD', ['@source' => $cost_label, '@cost' => number_format((float) $turn->get('estimated_cost')->value, 6, '.', '')]);
      $items = [
        $this->t('Shot: @shot', ['@shot' => $this->shot->label()]),
        $this->t('Provider: @provider', ['@provider' => (string) $turn->get('provider_id')->value]),
        $this->t('Model: @model', ['@model' => (string) ($metadata['actual_model'] ?? $turn->get('model_id')->value)]),
        $this->t('Cost: @cost', ['@cost' => $cost]),
        $this->t('Output: @ratio · @resolution · @format', ['@ratio' => (string) ($settings['aspect_ratio'] ?? 'auto'), '@resolution' => strtoupper((string) ($settings['resolution'] ?? '1k')), '@format' => strtoupper((string) ($settings['file_type'] ?? 'png'))]),
      ];
      $duration_ms = (int) $turn->get('duration_ms')->value;
      if ($duration_ms > 0) {
        $items[] = $this->t('Render time: @seconds s', ['@seconds' => number_format($duration_ms / 1000, 1)]);
      }
      if (!empty($metadata['request_id'])) {
        $items[] = $this->t('Provider request: @id', ['@id' => (string) $metadata['request_id']]);
      }
      $result['metadata'] = ['#theme' => 'item_list', '#items' => $items];
    }
    return $result;
  }

}
