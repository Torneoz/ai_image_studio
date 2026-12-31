<?php

declare(strict_types=1);

namespace Drupal\ai_narration_openai_realtime\Plugin\AiProvider;

use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechInput;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechOutput;
use Drupal\ai_provider_openai\Plugin\AiProvider\OpenAiProvider;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * OpenAI Realtime provider bridge for the AI Narration TTS operation.
 */
#[AiProvider(
  id: 'openai_realtime',
  label: new TranslatableMarkup('OpenAI Realtime'),
)]
final class OpenAiRealtimeProvider extends OpenAiProvider {

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    return $this->configFactory->get('ai_provider_openai.settings');
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    if ($operation_type !== NULL && $operation_type !== 'text_to_speech') {
      return FALSE;
    }
    if (trim((string) $this->getConfig()->get('host')) !== '') {
      return FALSE;
    }
    $keyId = (string) $this->getConfig()->get('api_key');
    if ($keyId === '') {
      return FALSE;
    }
    try {
      return (string) $this->keyRepository->getKey($keyId)?->getKeyValue() !== '';
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['text_to_speech'];
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    if (($operation_type !== NULL && $operation_type !== 'text_to_speech') || !$this->isUsable()) {
      return [];
    }
    return ['gpt-realtime-2.1-mini' => 'GPT-Realtime 2.1 mini (Realtime)'];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function textToSpeech(string|TextToSpeechInput $input, string $model_id, array $tags = []): TextToSpeechOutput {
    $text = $input instanceof TextToSpeechInput ? $input->getText() : $input;
    $this->moderationEndpoints($text, $tags);
    $audio = \Drupal::service('ai_narration_openai_realtime.client')->generate(
      $text,
      $model_id,
      (string) ($this->configuration['voice'] ?? 'marin'),
    );
    return new TextToSpeechOutput([$audio], [], []);
  }

}
