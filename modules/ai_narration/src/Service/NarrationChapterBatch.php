<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Service;

/**
 * Runs chapter speech synthesis in resumable Drupal Batch API operations.
 */
final class NarrationChapterBatch {

  /**
   * Generates one short narration segment.
   */
  public static function generateChunk(
    int $chapterId,
    string $text,
    string $model,
    string $voice,
    string $format,
    array $parameters,
    int $part,
    int $total,
    int $totalInputCharacters,
    array &$context,
  ): void {
    if (!empty($context['results']['error'])) {
      return;
    }
    $context['message'] = t('Generating part @part of @total.', ['@part' => $part, '@total' => $total]);
    $started = microtime(TRUE);
    try {
      $chapter = \Drupal::entityTypeManager()->getStorage('ai_narration_chapter')->load($chapterId);
      if (!$chapter) {
        throw new \RuntimeException('The narration chapter could not be found.');
      }
      $file = \Drupal::service('ai_narration.generator')->generate(
        $text,
        $model,
        $voice,
        $format,
        $parameters,
        (string) $chapter->label() . '-' . $part,
      );
      $context['results']['chapter_id'] = $chapterId;
      $context['results']['file_ids'][] = (int) $file->id();
      $context['results']['part_durations'][] = \Drupal::service('ai_narration.duration_inspector')->getDuration($file) ?? 0.0;
      $context['results']['generation_seconds'] = (float) ($context['results']['generation_seconds'] ?? 0) + microtime(TRUE) - $started;
      $context['results']['model'] = $model;
      $context['results']['voice'] = $voice;
      $context['results']['format'] = $format;
      $context['results']['parameters'] = $parameters;
      $context['results']['input_characters'] = $totalInputCharacters;
    }
    catch (\Throwable $exception) {
      $context['results']['chapter_id'] = $chapterId;
      $context['results']['error'] = sprintf('Part %d of %d failed: %s', $part, $total, $exception->getMessage());
      $context['finished'] = 1;
    }
  }

  /**
   * Saves the completed chapter result after all batch operations finish.
   */
  public static function finish(bool $success, array $results, array $operations): void {
    $chapterId = (int) ($results['chapter_id'] ?? 0);
    $chapter = $chapterId ? \Drupal::entityTypeManager()->getStorage('ai_narration_chapter')->load($chapterId) : NULL;
    if (!$chapter) {
      \Drupal::messenger()->addError(t('Narration generation finished, but its chapter could not be found.'));
      return;
    }
    if (!$success || !empty($results['error']) || empty($results['file_ids'])) {
      $message = (string) ($results['error'] ?? t('The generation batch did not complete.'));
      $chapter->set('status', 'failed');
      $chapter->set('error_message', $message);
      $chapter->save();
      \Drupal::messenger()->addError(t('Narration could not be generated: @error', ['@error' => $message]));
      return;
    }

    try {
      $storage = \Drupal::entityTypeManager()->getStorage('file');
      $files = array_values(array_filter(array_map(static fn (int $id) => $storage->load($id), $results['file_ids'])));
      if (count($files) !== count($results['file_ids'])) {
        throw new \RuntimeException('One or more generated audio files could not be loaded.');
      }
      $durations = array_map('floatval', $results['part_durations'] ?? []);
      $segmentDurations = [];
      foreach ($files as $index => $file) {
        $segmentDurations[] = [
          'duration' => $durations[$index] ?? 0.0,
          'label' => 'Part ' . ($index + 1),
        ];
      }
      $lastFile = $files[array_key_last($files)];
      $entire = \Drupal::service('ai_narration.audio_merger')->merge($files, (string) $chapter->label());
      $metadata = [
        'model' => (string) ($results['model'] ?? ''),
        'voice' => (string) ($results['voice'] ?? ''),
        'format' => (string) ($results['format'] ?? ''),
        'parameters' => $results['parameters'] ?? [],
        'input_characters' => (int) ($results['input_characters'] ?? 0),
        'file_ids' => array_map(static fn ($file): int => (int) $file->id(), $files),
        'entire_file_id' => $entire?->id(),
        'audio_segments' => count($files),
        'segment_durations' => $segmentDurations,
        'bytes' => (int) $lastFile->getSize(),
        'mime' => $lastFile->getMimeType(),
        'runtime_seconds' => array_sum($durations),
        'generation_seconds' => (float) ($results['generation_seconds'] ?? 0),
        'generated_at' => gmdate(DATE_ATOM),
      ];
      $chapter->set('audio_files', array_map(static fn ($file): array => ['target_id' => $file->id()], $files));
      $chapter->set('last_generated_audio', ['target_id' => $lastFile->id()]);
      $chapter->set('generation_metadata', json_encode($metadata, JSON_UNESCAPED_SLASHES));
      $chapter->set('status', 'complete');
      $chapter->set('error_message', '');
      $chapter->save();
      \Drupal::messenger()->addStatus(t('Narration generation completed with @count parts.', ['@count' => count($files)]));
    }
    catch (\Throwable $exception) {
      $chapter->set('status', 'failed');
      $chapter->set('error_message', $exception->getMessage());
      $chapter->save();
      \Drupal::messenger()->addError(t('Narration could not be finalized: @error', ['@error' => $exception->getMessage()]));
    }
  }

}
