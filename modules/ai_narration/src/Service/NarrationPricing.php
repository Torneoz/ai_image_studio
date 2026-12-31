<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Service;

/**
 * Validates and estimates from the editable Narration pricing data.
 */
final class NarrationPricing {

  /**
   * Returns the initial, editable USD pricing data.
   */
  public static function defaultData(): array {
    return [
      'currency' => 'USD',
      'last_updated' => '2026-12-31',
      'description' => 'Provider list-price estimates. Verify rates with the linked provider source before budgeting.',
      'rates' => [
        self::speechTokenRate('openai', 'gpt-4o-mini-tts', 0.6, 12),
        self::speechTokenRate('openai_realtime', 'gpt-realtime-2.1-mini', 0.6, 20),
        self::characterRate('openai', 'tts-1-hd', 30, 'https://openai.com/api/pricing/'),
        self::characterRate('openai', 'tts-1', 15, 'https://openai.com/api/pricing/'),
        self::characterRate('elevenlabs', 'turbo', 40, 'https://elevenlabs.io/pricing/api'),
        self::characterRate('elevenlabs', 'flash', 40, 'https://elevenlabs.io/pricing/api'),
        self::characterRate('elevenlabs', 'conversational', 40, 'https://elevenlabs.io/pricing/api'),
        self::characterRate('elevenlabs', '*', 80, 'https://elevenlabs.io/pricing/api'),
        self::characterRate('grok', '*', 15, 'https://grok.com/product/api/voice'),
        self::speechTokenRate('gemini', 'gemini-3.8-flash-lite-tts', 0.5, 6),
        self::speechTokenRate('gemini', 'gemini-3.8-flash-tts', 0.5, 9),
        self::speechTokenRate('gemini', 'gemini-3.1-flash-tts', 1, 20),
        self::speechTokenRate('gemini', 'gemini-2.5-pro', 1, 20),
        self::speechTokenRate('gemini', 'gemini-2.5-flash', 0.5, 10),
      ],
    ];
  }

  /**
   * Creates a character-priced provider model rate.
   */
  private static function characterRate(string $provider, string $model, float $price, string $source): array {
    return [
      'provider' => $provider,
      'model_contains' => $model,
      'unit' => 'characters',
      'usd_per_million' => $price,
      'source_url' => $source,
    ];
  }

  /**
   * Creates a token-priced TTS model rate.
   */
  private static function speechTokenRate(string $provider, string $model, float $inputRate, float $audioRate): array {
    return [
      'provider' => $provider,
      'model_contains' => $model,
      'unit' => 'speech_tokens',
      'input_usd_per_million_tokens' => $inputRate,
      'audio_usd_per_million_tokens' => $audioRate,
      'audio_tokens_per_second' => 25,
      'estimated_characters_per_minute' => 900,
      'source_url' => match ($provider) {
        'gemini' => 'https://cloud.google.com/text-to-speech/pricing',
        'openai_realtime' => 'https://developers.openai.com/api/docs/models/gpt-realtime-2.1-mini',
        default => 'https://developers.openai.com/api/docs/models/gpt-4o-mini-tts',
      },
    ];
  }

  /**
   * Parses and validates JSON pricing data.
   */
  public static function decode(string $json): array {
    $data = json_decode($json, TRUE);
    if (!is_array($data) || !isset($data['rates']) || !is_array($data['rates'])) {
      throw new \InvalidArgumentException('Pricing data must be a JSON object containing a rates array.');
    }
    foreach ($data['rates'] as $rate) {
      if (!is_array($rate) || empty($rate['provider']) || empty($rate['model_contains']) || empty($rate['unit'])) {
        throw new \InvalidArgumentException('Every pricing rate needs provider, model_contains, and unit values.');
      }
      if ($rate['unit'] === 'characters' && (!isset($rate['usd_per_million']) || !is_numeric($rate['usd_per_million']) || $rate['usd_per_million'] < 0)) {
        throw new \InvalidArgumentException('Character pricing rates need a non-negative usd_per_million value.');
      }
      if ($rate['unit'] === 'speech_tokens') {
        foreach ([
          'input_usd_per_million_tokens',
          'audio_usd_per_million_tokens',
          'audio_tokens_per_second',
          'estimated_characters_per_minute',
        ] as $field) {
          if (!isset($rate[$field]) || !is_numeric($rate[$field]) || $rate[$field] <= 0) {
            throw new \InvalidArgumentException('Speech token rates need positive input, audio, token-rate, and duration-estimate values.');
          }
        }
      }
    }
    return $data;
  }

  /**
   * Estimates a preview request cost from its input text.
   */
  public static function estimate(string $modelOption, int $characters, array $data): ?array {
    [$provider, $model] = array_pad(explode('__', $modelOption, 2), 2, '');
    if ($provider === '' || $model === '') {
      return NULL;
    }
    $matches = array_values(array_filter($data['rates'] ?? [], static fn(array $rate): bool =>
      ($rate['provider'] ?? '') === $provider
      && (($rate['model_contains'] ?? '') === '*' || str_contains(strtolower($model), strtolower((string) ($rate['model_contains'] ?? ''))))));
    usort($matches, static fn(array $a, array $b): int => strlen((string) $b['model_contains']) <=> strlen((string) $a['model_contains']));
    $rate = $matches[0] ?? NULL;
    if (!$rate) {
      return NULL;
    }
    if ($rate['unit'] === 'characters') {
      return ['amount' => $characters * (float) $rate['usd_per_million'] / 1_000_000, 'approximate' => FALSE];
    }
    if ($rate['unit'] === 'speech_tokens') {
      $textTokens = $characters / 4;
      $seconds = ($characters / (float) $rate['estimated_characters_per_minute']) * 60;
      $audioTokens = $seconds * (float) $rate['audio_tokens_per_second'];
      $amount = ($textTokens * (float) $rate['input_usd_per_million_tokens'] / 1_000_000)
        + ($audioTokens * (float) $rate['audio_usd_per_million_tokens'] / 1_000_000);
      return ['amount' => $amount, 'approximate' => TRUE];
    }
    return NULL;
  }

}
