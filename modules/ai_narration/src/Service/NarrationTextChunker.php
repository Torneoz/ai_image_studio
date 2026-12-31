<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Service;

/**
 * Splits narration text into provider-safe requests at sentence boundaries.
 */
final class NarrationTextChunker {

  /**
   * Splits between complete sentences without breaking words or sentences.
   *
   * @return string[]
   *   Non-empty chunks, each no longer than $maximumCharacters.
   */
  public function split(string $text, int $maximumCharacters): array {
    if ($maximumCharacters < 100) {
      throw new \InvalidArgumentException('The maximum narration request length must be at least 100 characters.');
    }
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if ($text === '') {
      return [];
    }
    $sentences = $this->sentences($text);
    $chunks = [];
    $current = '';
    foreach ($sentences as $sentence) {
      $sentence = trim($sentence);
      $sentenceLength = mb_strlen($sentence);
      if ($sentenceLength > $maximumCharacters) {
        throw new \InvalidArgumentException(sprintf(
          'A narration sentence is %d characters long, which exceeds this model limit of %d. Add a sentence break before generating.',
          $sentenceLength,
          $maximumCharacters,
        ));
      }
      $candidate = $current === '' ? $sentence : $current . ' ' . $sentence;
      if (mb_strlen($candidate) <= $maximumCharacters) {
        $current = $candidate;
        continue;
      }
      if ($current !== '') {
        $chunks[] = $current;
      }
      $current = $sentence;
    }
    if ($current !== '') {
      $chunks[] = $current;
    }
    return $chunks;
  }

  /**
   * Finds punctuation-delimited sentences and keeps closing quotes attached.
   *
   * @return string[]
   *   Sentence-like units from the supplied script.
   */
  private function sentences(string $text): array {
    preg_match_all('/[.!?]+["\'”’)]*(?=\s|$)/u', $text, $matches, PREG_OFFSET_CAPTURE);
    $sentences = [];
    $offset = 0;
    foreach ($matches[0] as [$boundary, $boundaryOffset]) {
      $end = $boundaryOffset + strlen($boundary);
      $sentence = trim(substr($text, $offset, $end - $offset));
      if ($sentence === '') {
        continue;
      }
      if (preg_match('/(?:^|\s)(?:Mr|Mrs|Ms|Dr|Prof|Sr|Jr|St|Mt|Capt|Gen|Sgt|vs|etc|e\.g|i\.e)\.$/i', $sentence)
        || preg_match('/(?:^|\s)(?:[A-Za-z]\.){2,}$/', $sentence)
        || preg_match('/(?:^|\s)[A-Z]\.$/', $sentence)) {
        continue;
      }
      $sentences[] = $sentence;
      $offset = $end;
      while ($offset < strlen($text) && ctype_space($text[$offset])) {
        $offset++;
      }
    }
    $tail = trim(substr($text, $offset));
    if ($tail !== '') {
      $sentences[] = $tail;
    }
    return $sentences;
  }

}
