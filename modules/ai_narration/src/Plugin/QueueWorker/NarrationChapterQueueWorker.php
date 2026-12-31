<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Plugin\QueueWorker;

use Drupal\ai_narration\Service\NarrationDurationInspector;
use Drupal\ai_narration\Service\NarrationGenerator;
use Drupal\ai_narration\Service\NarrationModerationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Generates narration for one chapter outside the browser response.
 */
#[QueueWorker(
  id: 'ai_narration_chapter_generation',
  title: new TranslatableMarkup('AI Narration chapter generation'),
  cron: ['time' => 900],
)]
final class NarrationChapterQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  use StringTranslationTrait;

  /**
   * Constructs the chapter generation worker.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly NarrationGenerator $generator,
    private readonly NarrationDurationInspector $durationInspector,
    private readonly LoggerInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('ai_narration.generator'),
      $container->get('ai_narration.duration_inspector'),
      $container->get('logger.channel.ai_narration'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $chapterId = (int) ($data['chapter_id'] ?? 0);
    $chapter = $chapterId ? $this->entityTypeManager->getStorage('ai_narration_chapter')->load($chapterId) : NULL;
    $state = \Drupal::keyValue('ai_narration.chapter_generation');
    if (!$chapter || !in_array($chapter->get('status')->value, ['queued', 'generating'], TRUE)) {
      return;
    }

    // Queue workers run after the browser response. Give slow provider requests
    // longer than the ordinary web-request execution limit to finish.
    if (function_exists('set_time_limit')) {
      @set_time_limit(900);
    }
    @ignore_user_abort(TRUE);

    $chunks = (array) ($data['chunks'] ?? []);
    $total = count($chunks);
    if ($total === 0) {
      $this->fail($chapter, $state, 'No provider-safe narration segments were queued.');
      return;
    }
    $started = microtime(TRUE);
    $state->set($chapterId, [
      'status' => 'processing',
      'message' => (string) $this->t('Starting narration generation.'),
      'current' => 0,
      'total' => $total,
      'active_part' => 0,
      'processing_at' => \Drupal::time()->getCurrentTime(),
    ]);
    $chapter->set('status', 'generating');
    $chapter->set('error_message', '');
    $chapter->save();

    try {
      $files = [];
      $segmentDurations = [];
      foreach ($chunks as $index => $chunk) {
        $part = $index + 1;
        $state->set($chapterId, [
          'status' => 'processing',
          'message' => (string) $this->t('Generating segment @segment of @total.', [
            '@segment' => $part,
            '@total' => $total,
          ]),
          'current' => $index,
          'total' => $total,
          'active_part' => $part,
          'processing_at' => \Drupal::time()->getCurrentTime(),
        ]);
        $file = $this->generator->generate(
          (string) $chunk,
          (string) ($data['model'] ?? ''),
          (string) ($data['voice'] ?? ''),
          (string) ($data['format'] ?? ''),
          (array) ($data['parameters'] ?? []),
          (string) $chapter->label() . '-' . $part,
        );
        $files[] = $file;
        $segmentDurations[] = [
          'duration' => $this->durationInspector->getDuration($file) ?? 0.0,
          'label' => 'Segment ' . $part,
        ];
        $state->set($chapterId, [
          'status' => 'processing',
          'message' => (string) $this->t('Completed @current of @total segments.', [
            '@current' => $part,
            '@total' => $total,
          ]),
          'current' => $part,
          'total' => $total,
          'active_part' => 0,
          'processing_at' => \Drupal::time()->getCurrentTime(),
        ]);
      }

      $lastFile = $files[array_key_last($files)];
      $entire = \Drupal::service('ai_narration.audio_merger')->merge($files, (string) $chapter->label());
      $metadata = [
        'model' => (string) ($data['model'] ?? ''),
        'voice' => (string) ($data['voice'] ?? ''),
        'format' => (string) ($data['format'] ?? ''),
        'parameters' => $data['parameters'] ?? [],
        'input_characters' => (int) ($data['input_characters'] ?? 0),
        'file_ids' => array_map(static fn ($file): int => (int) $file->id(), $files),
        'entire_file_id' => $entire?->id(),
        'audio_segments' => count($files),
        'segment_durations' => $segmentDurations,
        'bytes' => (int) $lastFile->getSize(),
        'mime' => $lastFile->getMimeType(),
        'runtime_seconds' => array_sum(array_column($segmentDurations, 'duration')),
        'generation_seconds' => microtime(TRUE) - $started,
        'generated_at' => gmdate(DATE_ATOM),
      ];
      $chapter->set('audio_files', array_map(static fn ($file): array => ['target_id' => $file->id()], $files));
      $chapter->set('last_generated_audio', ['target_id' => $lastFile->id()]);
      $chapter->set('generation_metadata', json_encode($metadata, JSON_UNESCAPED_SLASHES));
      $chapter->set('status', 'complete');
      $chapter->set('error_message', '');
      $chapter->save();
      $state->set($chapterId, [
        'status' => 'complete',
        'message' => (string) $this->t('Narration generation completed with @count segments.', ['@count' => $total]),
        'current' => $total,
        'total' => $total,
        'active_part' => 0,
        'completed_at' => \Drupal::time()->getCurrentTime(),
      ]);
    }
    catch (\Throwable $exception) {
      $message = $exception instanceof NarrationModerationException
        ? (string) $this->t('Generation was blocked by moderation. @message', ['@message' => $exception->getMessage()])
        : $exception->getMessage();
      $this->logger->error('Chapter @id narration generation failed: @message', [
        '@id' => $chapterId,
        '@message' => $exception->getMessage(),
      ]);
      $this->fail($chapter, $state, $message);
    }
  }

  /**
   * Marks a queued chapter generation as failed and exposes its error.
   */
  private function fail(object $chapter, object $state, string $message): void {
    $progress = (array) $state->get((int) $chapter->id(), []);
    $chapter->set('status', 'failed');
    $chapter->set('error_message', $message);
    $chapter->save();
    $state->set((int) $chapter->id(), [
      'status' => 'failed',
      'message' => $message,
      'current' => (int) ($progress['current'] ?? 0),
      'total' => (int) ($progress['total'] ?? 0),
      'active_part' => (int) ($progress['active_part'] ?? 0),
      'failed_at' => \Drupal::time()->getCurrentTime(),
    ]);
  }

}
