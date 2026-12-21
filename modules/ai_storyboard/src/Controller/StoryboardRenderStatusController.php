<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Returns the current status of one queued storyboard keyframe render.
 */
final class StoryboardRenderStatusController extends ControllerBase {

  public function __construct(
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('file_url_generator'));
  }

  /**
   * Returns render status and result feedback for the requested shot.
   */
  public function status(object $ai_storyboard, object $ai_storyboard_shot): JsonResponse {
    if ((int) $ai_storyboard_shot->get('storyboard_id')->target_id !== (int) $ai_storyboard->id()) {
      return new JsonResponse(['status' => 'not_found'], 404);
    }
    $turn = $ai_storyboard_shot->get('studio_turn_id')->entity;
    if (!$turn) {
      return new JsonResponse(['status' => 'not_found'], 404);
    }
    $file = $turn->get('image')->entity;
    $image_url = $file instanceof FileInterface
      ? $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri())
      : NULL;
    $metadata = (array) ($turn->get('provider_metadata')->first()?->getValue() ?? []);
    $settings = (array) ($turn->get('generation_settings')->first()?->getValue() ?? []);
    return new JsonResponse([
      'status' => (string) $turn->get('status')->value,
      'error' => (string) $turn->get('error_message')->value,
      'prompt' => (string) $turn->get('prompt')->value,
      'shot' => (string) $ai_storyboard_shot->label(),
      'provider' => (string) $turn->get('provider_id')->value,
      'model' => (string) ($metadata['actual_model'] ?? $turn->get('model_id')->value),
      'image' => $image_url,
      'cost' => $turn->get('estimated_cost')->isEmpty() ? NULL : (float) $turn->get('estimated_cost')->value,
      'cost_source' => (string) $turn->get('cost_source')->value,
      'duration_ms' => (int) $turn->get('duration_ms')->value,
      'request_id' => (string) ($metadata['request_id'] ?? ''),
      'exception_class' => $metadata['exception_class'] ?? NULL,
      'http_status' => $metadata['http_status'] ?? NULL,
      'failure_type' => $metadata['failure_type'] ?? NULL,
      'failure_reason' => $this->failureReason((string) ($metadata['failure_type'] ?? ''), $metadata['safety_categories'] ?? NULL),
      'provider_code' => $metadata['provider_code'] ?? NULL,
      'provider_type' => $metadata['provider_type'] ?? NULL,
      'provider_param' => $metadata['provider_param'] ?? NULL,
      'safety_categories' => $metadata['safety_categories'] ?? NULL,
      'aspect_ratio' => (string) ($settings['aspect_ratio'] ?? 'auto'),
      'resolution' => strtoupper((string) ($settings['resolution'] ?? '1k')),
      'format' => strtoupper((string) ($settings['file_type'] ?? 'png')),
    ]);
  }

  /**
   * Explains the provider-reported failure class without guessing its trigger.
   */
  private function failureReason(string $type, mixed $categories): ?string {
    return match ($type) {
      'safety_rejection' => is_string($categories) && $categories !== ''
        ? (string) $this->t('The provider rejected the request under its safety checks. Reported categories: @categories.', ['@categories' => $categories])
        : (string) $this->t('The provider rejected the request under its safety checks but did not return a specific category. The exact trigger is not available in this response.'),
      'account_quota' => (string) $this->t('The provider reports an account credit, quota, or spending-limit issue.'),
      'rate_limit' => (string) $this->t('The provider rate limit was reached. Waiting before retrying may help.'),
      'authentication_or_access' => (string) $this->t('The provider rejected the request because of authentication or model access.'),
      'request_validation' => (string) $this->t('The provider rejected the prompt or one of the selected model settings.'),
      'timeout' => (string) $this->t('The provider did not complete the request before the connection timed out.'),
      default => NULL,
    };
  }

}
