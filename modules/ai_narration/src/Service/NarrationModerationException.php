<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Service;

/**
 * Keeps private review text separate from the persistent error message.
 */
final class NarrationModerationException extends \RuntimeException {

  private function __construct(string $message, public readonly string $excerpt = '') {
    parent::__construct($message);
  }

  /**
   * Rechecks overlapping windows in one bounded batch, never retries speech.
   */
  public static function diagnose(string $text, callable $check): self {
    $message = 'OpenAI moderation flagged the narration before audio generation.';
    $length = mb_strlen($text);
    if ($length <= 160) {
      return new self($message, $text);
    }
    $windows = [];
    for ($start = 0; $start < $length && count($windows) < 32; $start += 128) {
      $windows[] = mb_substr($text, $start, 160);
      if ($start + 160 >= $length) {
        break;
      }
    }
    try {
      $results = $check($windows);
      foreach ($windows as $i => $window) {
        if (!empty($results[$i]['flagged'])) {
          $offset = 128 * $i;
          $categories = array_keys(array_filter($results[$i]['categories'] ?? []));
          if ($categories) {
            $message .= ' Passage categories: ' . implode(', ', $categories) . '.';
          }
          return new self($message . sprintf(' Review characters %d–%d of this part.', $offset + 1, $offset + mb_strlen($window)), $window);
        }
      }
    }
    catch (\Throwable) {
      // Never replace the original rejection with a diagnostic failure.
    }
    return new self($message . ' No specific passage could be isolated.');
  }

}
