<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Batch;

use Drupal\ai_narration\Service\NarrationModerationException;

/**
 * Runs chapter narration as Drupal Batch API operations.
 */
final class NarrationChapterBatch {

  /**
   * Generates one sentence-aligned segment per batch request.
   */
  public static function generateStep(int $chapterId, array $chunks, array $settings, array &$context): void {
    @set_time_limit(900);
    @ignore_user_abort(TRUE);
    $state = \Drupal::keyValue('ai_narration.chapter_generation');
    $storage = \Drupal::entityTypeManager()->getStorage('ai_narration_chapter');
    $chapter = $storage->load($chapterId);
    $total = count($chunks);
    if (!$chapter || $total === 0) {
      self::fail($chapterId, $chapter, $state, $context, 'The chapter or its narration segments are unavailable.');
      return;
    }

    $context['sandbox']['current'] ??= 0;
    $context['sandbox']['file_ids'] ??= [];
    $context['sandbox']['durations'] ??= [];
    $context['sandbox']['generation_seconds'] ??= 0.0;
    $current = (int) $context['sandbox']['current'];
    $chapter->set('status', 'generating');
    $chapter->set('error_message', '');

    try {
      if ($current < $total) {
        $segment = $current + 1;
        $state->set($chapterId, [
          'status' => 'processing',
          'message' => (string) t('Generating segment @segment of @total.', ['@segment' => $segment, '@total' => $total]),
          'current' => $current,
          'total' => $total,
          'active_part' => $segment,
        ]);
        $started = microtime(TRUE);
        $file = \Drupal::service('ai_narration.generator')->generate(
          (string) $chunks[$current],
          (string) ($settings['model'] ?? ''),
          (string) ($settings['voice'] ?? ''),
          (string) ($settings['format'] ?? ''),
          (array) ($settings['parameters'] ?? []),
          (string) $chapter->label() . '-' . $segment,
        );
        $context['sandbox']['generation_seconds'] += microtime(TRUE) - $started;
        $context['sandbox']['file_ids'][] = (int) $file->id();
        $context['sandbox']['durations'][] = [
          'duration' => \Drupal::service('ai_narration.duration_inspector')->getDuration($file) ?? 0.0,
          'label' => 'Segment ' . $segment,
        ];
        $context['sandbox']['current'] = $segment;
        $context['finished'] = $segment / ($total + 1);
        $context['message'] = t('Completed segment @segment of @total.', ['@segment' => $segment, '@total' => $total]);
        $state->set($chapterId, [
          'status' => 'processing',
          'message' => (string) $context['message'],
          'current' => $segment,
          'total' => $total,
          'active_part' => 0,
        ]);
        return;
      }

      $fileStorage = \Drupal::entityTypeManager()->getStorage('file');
      $loadedFiles = $fileStorage->loadMultiple($context['sandbox']['file_ids']);
      $files = [];
      foreach ($context['sandbox']['file_ids'] as $fileId) {
        if (isset($loadedFiles[$fileId])) {
          $files[] = $loadedFiles[$fileId];
        }
      }
      if (count($files) !== $total) {
        throw new \RuntimeException('One or more generated narration segments are unavailable.');
      }
      $context['message'] = t('Assembling final narration audio from @count segments.', ['@count' => $total]);
      $state->set($chapterId, [
        'status' => 'processing',
        'message' => (string) $context['message'],
        'current' => $total,
        'total' => $total,
        'active_part' => 0,
      ]);
      $lastFile = $files[array_key_last($files)];
      $entire = \Drupal::service('ai_narration.audio_merger')->merge($files, (string) $chapter->label());
      $metadata = [
        'model' => (string) ($settings['model'] ?? ''),
        'voice' => (string) ($settings['voice'] ?? ''),
        'format' => (string) ($settings['format'] ?? ''),
        'parameters' => $settings['parameters'] ?? [],
        'input_characters' => (int) ($settings['input_characters'] ?? 0),
        'file_ids' => array_map(static fn ($file): int => (int) $file->id(), $files),
        'entire_file_id' => $entire?->id(),
        'audio_segments' => count($files),
        'segment_durations' => $context['sandbox']['durations'],
        'bytes' => (int) $lastFile->getSize(),
        'mime' => $lastFile->getMimeType(),
        'runtime_seconds' => array_sum(array_column($context['sandbox']['durations'], 'duration')),
        'generation_seconds' => (float) $context['sandbox']['generation_seconds'],
        'generated_at' => gmdate(DATE_ATOM),
      ];
      $chapter->set('audio_files', array_map(static fn ($file): array => ['target_id' => $file->id()], $files));
      $chapter->set('last_generated_audio', ['target_id' => $lastFile->id()]);
      $chapter->set('generation_metadata', json_encode($metadata, JSON_UNESCAPED_SLASHES));
      $chapter->set('status', 'complete');
      $chapter->set('error_message', '');
      $chapter->save();
      $context['results'] = ['chapter_id' => $chapterId, 'success' => TRUE, 'segments' => $total];
      $context['finished'] = 1;
      $context['message'] = t('Narration generation completed with @count segments.', ['@count' => $total]);
      $state->set($chapterId, [
        'status' => 'complete',
        'message' => (string) $context['message'],
        'current' => $total,
        'total' => $total,
        'active_part' => 0,
        'completed_at' => \Drupal::time()->getCurrentTime(),
      ]);
    }
    catch (\Throwable $exception) {
      $message = $exception instanceof NarrationModerationException
        ? (string) t('Generation was blocked by moderation. @message', ['@message' => $exception->getMessage()])
        : $exception->getMessage();
      \Drupal::logger('ai_narration')->error('Chapter @id narration generation failed: @message', [
        '@id' => $chapterId,
        '@message' => $exception->getMessage(),
      ]);
      self::fail($chapterId, $chapter, $state, $context, $message);
    }
  }

  /**
   * Reports the completed batch to the user.
   */
  public static function finished(bool $success, array $results, array $operations): void {
    if (!$success || empty($results['success'])) {
      \Drupal::messenger()->addError(t('Narration generation failed. Review the batch message or Drupal log for details.'));
      return;
    }
    \Drupal::messenger()->addStatus(t('Narration generation completed with @count segments.', ['@count' => $results['segments']]));
  }

  /**
   * Saves failure status and stops the batch cleanly.
   */
  private static function fail(int $chapterId, ?object $chapter, object $state, array &$context, string $message): void {
    $progress = (array) $state->get($chapterId, []);
    if ($chapter) {
      $chapter->set('status', 'failed');
      $chapter->set('error_message', $message);
      $chapter->save();
    }
    $state->set($chapterId, [
      'status' => 'failed',
      'message' => $message,
      'current' => (int) ($progress['current'] ?? 0),
      'total' => (int) ($progress['total'] ?? 0),
      'active_part' => (int) ($progress['active_part'] ?? 0),
      'failed_at' => \Drupal::time()->getCurrentTime(),
    ]);
    $context['results'] = ['chapter_id' => $chapterId, 'success' => FALSE];
    $context['finished'] = 1;
    $context['message'] = t('Narration generation failed: @message', ['@message' => $message]);
  }

}
