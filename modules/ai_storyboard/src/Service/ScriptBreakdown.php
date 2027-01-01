<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Service;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\Core\Config\ConfigFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Converts a script into structured, production-aware shots. */
final class ScriptBreakdown {

  public function __construct(
    private readonly AiProviderPluginManager $providerManager,
    private readonly LoggerInterface $logger,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /** Extract individual character cards from the canonical project bible. */
  public function characterCards(string $modelOption, string $bible, string $script = '', bool $skipModeration = FALSE): array {
    if (trim($bible) === '' && trim($script) === '') {
      throw new \InvalidArgumentException('Save a script or character bible first.');
    }
    $parts = explode('__', $modelOption);
    if (count($parts) !== 2) {
      throw new \InvalidArgumentException('Select a valid chat model.');
    }
    $provider = $this->providerManager->createInstance($parts[0], ['http_client_options' => ['timeout' => $this->getRequestTimeout()]]);
    $model = $this->providerManager->getModelNameFromSimpleOption($modelOption);
    if ((!$provider->isUsable() && !$this->usingPersonalProviderKeys()) || $model === '') {
      throw new \InvalidArgumentException('The selected chat model is unavailable.');
    }
    $input = new ChatInput([new ChatMessage('user', implode("\n\n", [
      "EXISTING CHARACTER BIBLE:\n{$bible}",
      "SCRIPT:\n{$script}",
    ]))]);
    $input->setSystemPrompt('Create one project character card for every distinct named story character or person discussed, introduced, or described in the supplied script and character bible. Include people discussed by an original narrator or presenter even when they are not physically present in the shot breakdown. Do not create a card for a narrator or presenter unless they are themselves a named story subject. Preserve names and use only supported appearance, wardrobe, distinguishing traits, relationships, and voice details. If visual details are missing, state that they are unspecified and avoid inventing distinctive traits. Return only JSON with a characters array; each entry has name, bible and voice strings.');
    $tags = ['ai_storyboard'];
    if ($parts[0] === 'openai' && $skipModeration) {
      $tags[] = 'skip_moderation';
    }
    $text = $provider->chat($input, $model, $tags)->getNormalized()->getText();
    $data = json_decode($this->stripCodeFence($text), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data['characters'] ?? NULL)) {
      throw new \UnexpectedValueException('The provider returned no character cards.');
    }
    return $data['characters'];
  }

  /**
   * Leaves headroom within the worker's execution limit and queue lease.
   */
  public function getRequestTimeout(): int {
    return max(30, min(480, (int) ($this->configFactory->get('ai_storyboard.settings')->get('breakdown_timeout') ?? 300)));
  }

  /**
   * Returns configured chat provider/model options. */
  public function getModelOptions(): array {
    if (\Drupal::hasService('ai_storyboard_billing.credential_manager')) {
      $credentials = \Drupal::service('ai_storyboard_billing.credential_manager');
      if ($credentials->usesPersonalKeys()) {
        return $credentials->getUserModelOptions('chat');
      }
    }
    return $this->providerManager->getSimpleProviderModelOptions('chat', TRUE);
  }

  /**
   * Breaks a script into a continuity bible and ordered shots. */
  public function breakdown(
    string $script,
    string $modelOption,
    string $brief = '',
    string $continuityBible = '',
    string $characterBible = '',
    array $existing = [],
    bool $skipModeration = FALSE,
  ): array {
    $parts = explode('__', $modelOption);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
      throw new \InvalidArgumentException('The selected chat provider/model is unavailable.');
    }
    // Supply transport options at construction, not as model parameters.
    // Keep the AI provider proxy so normal provider events still run.
    $provider = $this->providerManager->createInstance($parts[0], [
      'http_client_options' => [
        'timeout' => $this->getRequestTimeout(),
        'connect_timeout' => 30,
      ],
    ]);
    $model = $this->providerManager->getModelNameFromSimpleOption($modelOption);
    if ((!$provider->isUsable() && !$this->usingPersonalProviderKeys()) || $model === '') {
      throw new \InvalidArgumentException('The selected chat provider/model is unavailable.');
    }

    $input = new ChatInput([new ChatMessage('user', implode("\n\n", [
      "CREATIVE BRIEF:\n{$brief}",
      "EXISTING CONTINUITY BIBLE — preserve and improve these directions:\n{$continuityBible}",
      "EXISTING CHARACTER BIBLE — preserve these canonical identities:\n{$characterBible}",
      "SCRIPT:\n{$script}",
      'EXISTING PRODUCTION RECORDS (IDs are authoritative): ' . json_encode($existing, JSON_THROW_ON_ERROR),
    ]))]);
    $input->setSystemPrompt('You are a meticulous film director and storyboard artist. Break the supplied script into visually distinct shots, preserving every story beat. Prefer purposeful coverage over arbitrary cuts. For each shot, list only characters who are physically visible in that exact shot. Exclude off-screen speakers, characters merely mentioned, and characters elsewhere in the scene. Use names from the canonical character bible and do not invent characters. Return only the requested structured data. Image prompts must describe a single frozen frame and must not contain dialogue text, captions, or camera motion as visible action.');
    $input->setSystemPrompt($input->getSystemPrompt() . ' Always create substantive continuity_bible and character_bible strings, even when the supplied bibles are empty. Define consistent environments, props, lighting and visual character identities from the script. If no characters exist, explicitly state that and describe any recurring subjects. Never return empty bible fields.');
    $input->setSystemPrompt($input->getSystemPrompt() . ' When existing production records are supplied, return only new or materially changed scenes and shots. Preserve authored wording and production choices unless the updated script requires a change; do not paraphrase unchanged records. Use existing_scene_id and existing_shot_id from those records; use 0 only for genuinely new records. Never identify an existing record by its position alone. Keep existing scene numbers stable and allocate new scene numbers after the highest existing number. Position is the shot order in the complete updated storyboard, not the response array index; include existing shots whose positions must change. Empty arrays mean no changes. Return existing bibles verbatim unless changes are needed. Blank values mean preserve existing content, never deletion. Omitted existing shots and scenes will be retained, not deleted.');
    $input->setChatStructuredJsonSchema([
      'name' => 'storyboard_breakdown',
      'strict' => TRUE,
      'schema' => [
        'type' => 'object',
        'additionalProperties' => FALSE,
        'properties' => [
          'continuity_bible' => ['type' => 'string', 'description' => 'Canonical prop, environment, geography, palette, lighting, and time-of-day facts to preserve across shots.'],
          'character_bible' => ['type' => 'string', 'description' => 'Canonical visual description of every character, including age, appearance, wardrobe, distinguishing features, and relationships.'],
          'scenes' => [
            'type' => 'array',
            'description' => 'One entry per scene. A change of location or dramatic time starts a new scene. Location bibles describe stable geography, architecture, materials and landmarks; conditions hold temporary time, weather and lighting. Do not invent shared library identifiers.',
            'items' => [
              'type' => 'object',
              'additionalProperties' => FALSE,
              'properties' => [
                'existing_scene_id' => ['type' => 'integer'],
                'scene_number' => ['type' => 'integer'],
                'title' => ['type' => 'string'],
                'script_excerpt' => ['type' => 'string'],
                'location_bible' => ['type' => 'string'],
                'conditions' => ['type' => 'string'],
                'action' => ['type' => 'string'],
              ],
              'required' => ['existing_scene_id', 'scene_number', 'title', 'script_excerpt', 'location_bible', 'conditions', 'action'],
            ],
          ],
          'shots' => [
            'type' => 'array',
            'items' => [
              'type' => 'object',
              'additionalProperties' => FALSE,
              'properties' => [
                'existing_shot_id' => ['type' => 'integer'],
                'existing_scene_id' => ['type' => 'integer'],
                'position' => ['type' => 'integer'],
                'scene_number' => ['type' => 'integer'],
                'shot_number' => ['type' => 'integer'],
                'title' => ['type' => 'string'],
                'action' => ['type' => 'string'],
                'dialogue' => ['type' => 'string'],
                'characters_present' => [
                  'type' => 'array',
                  'description' => 'Names of characters physically visible in this exact shot. Exclude off-screen speakers and characters only mentioned in dialogue or action.',
                  'items' => ['type' => 'string'],
                ],
                'audio' => ['type' => 'string'],
                'shot_size' => ['type' => 'string'],
                'camera_angle' => ['type' => 'string'],
                'camera_move' => ['type' => 'string'],
                'lens' => ['type' => 'string'],
                'lighting' => ['type' => 'string'],
                'duration' => ['type' => 'number'],
                'image_prompt' => ['type' => 'string'],
                'continuity_notes' => ['type' => 'string'],
              ],
              'required' => ['existing_shot_id', 'existing_scene_id', 'position', 'scene_number', 'shot_number', 'title', 'action', 'dialogue', 'characters_present', 'audio', 'shot_size', 'camera_angle', 'camera_move', 'lens', 'lighting', 'duration', 'image_prompt', 'continuity_notes'],
            ],
          ],
        ],
        'required' => ['continuity_bible', 'character_bible', 'scenes', 'shots'],
      ],
    ]);

    try {
      $tags = ['ai_storyboard'];
      if ($parts[0] === 'openai' && $skipModeration) {
        $tags[] = 'skip_moderation';
      }
      $text = $provider->chat($input, $model, $tags)->getNormalized()->getText();
      $data = json_decode($this->stripCodeFence($text), TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\Throwable $e) {
      $this->logger->error('Storyboard breakdown failed: @message', ['@message' => $e->getMessage()]);
      throw new \RuntimeException('The AI provider could not break down this script. ' . $e->getMessage(), 0, $e);
    }
    if (!is_array($data) || !is_array($data['shots'] ?? NULL) || ($data['shots'] === [] && empty($existing['shots']))) {
      throw new \UnexpectedValueException('The AI provider returned no usable shots.');
    }
    foreach (['continuity_bible', 'character_bible'] as $field) {
      if (!is_string($data[$field] ?? NULL) || trim($data[$field]) === '') {
        $previous = $field === 'continuity_bible' ? $continuityBible : $characterBible;
        if (trim($previous) !== '') {
          $data[$field] = $previous;
          continue;
        }
        throw new \UnexpectedValueException('The AI provider returned an empty ' . $field . '. Existing shots and bibles have been preserved. Retry the breakdown.');
      }
    }
    return $data;
  }

  /**
   *
   */
  private function stripCodeFence(string $text): string {
    $text = trim($text);
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $matches)) {
      return $matches[1];
    }
    return $text;
  }

  /**
   * Returns whether the current request is using the user's provider keys.
   */
  private function usingPersonalProviderKeys(): bool {
    return \Drupal::hasService('ai_storyboard_billing.credential_manager')
      && \Drupal::service('ai_storyboard_billing.credential_manager')->usesPersonalKeys();
  }

}
