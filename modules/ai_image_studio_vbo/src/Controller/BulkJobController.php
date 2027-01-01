<?php

declare(strict_types=1);

namespace Drupal\ai_image_studio_vbo\Controller;

use Drupal\ai_image_studio_vbo\Service\BulkGenerationManager;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Displays shared bulk image-generation jobs and their source items.
 */
final class BulkJobController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly BulkGenerationManager $bulkManager,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly EntityTypeManagerInterface $studioEntityTypeManager,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('ai_image_studio_vbo.batch_manager'),
      $container->get('date.formatter'),
      $container->get('entity_type.manager'),
      $container->get('file_url_generator'),
    );
  }

  /**
   * Lists bulk jobs visible to the current user.
   */
  public function listing(): array {
    $query = $this->database->select('ai_image_studio_vbo_job', 'j')
      ->fields('j')
      ->orderBy('created', 'DESC')
      ->range(0, 100);
    if (!$this->currentUser()->hasPermission('view any ai image studio vbo job')) {
      $query->condition('uid', (int) $this->currentUser()->id());
    }
    $jobs = $query->execute()->fetchAll();
    $rows = [];
    foreach ($jobs as $job) {
      $counts = $this->itemCounts((int) $job->id);
      $configuration = json_decode((string) $job->configuration, TRUE) ?: [];
      $rows[] = [
        Link::fromTextAndUrl(
          $this->t('Job @id', ['@id' => $job->id]),
          Url::fromRoute('ai_image_studio_vbo.job', ['job_id' => $job->id]),
        ),
        str_starts_with((string) ($configuration['source_type'] ?? ''), 'storyboard')
          ? (($configuration['source_type'] ?? '') === 'storyboard_video'
            ? $this->t('Storyboard video')
            : $this->t('Storyboard frames'))
          : $this->t('Content'),
        $job->status,
        (string) array_sum($counts),
        (string) (($counts['completed'] ?? 0) + ($counts['published'] ?? 0)),
        (string) ($counts['failed'] ?? 0),
        $this->dateFormatter->format((int) $job->created, 'short'),
      ];
    }
    return [
      'description' => [
        'intro' => [
          '#markup' => '<p>' . $this->t('Create a bulk image job from an AI Storyboard, or from the <a href=":url">Image Studio Content</a> view using Views Bulk Operations (VBO).', [
            ':url' => Url::fromRoute('view.image_studio_content.page_1')->toString(),
          ]) . '</p>',
        ],
        'instructions' => [
          '#theme' => 'item_list',
          '#items' => [
            $this->t('Select the content items you want to process, choose “Generate images with AI Image Studio” from the Action list, and apply it to the selection.'),
            $this->t('Choose the content type and destination image or Media field in the action form. Generated Media is published and assigned to the selected Media field.'),
            $this->t('Keep an active job page open to advance its queue while the page refreshes. Drupal cron remains a fallback.'),
          ],
        ],
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Job'),
          $this->t('Source'),
          $this->t('Status'),
          $this->t('Items'),
          $this->t('Succeeded'),
          $this->t('Failed'),
          $this->t('Created'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No bulk image jobs are available.'),
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Displays one job and its item-level results.
   */
  public function view(int $job_id): array {
    $job = $this->bulkManager->loadJob($job_id);
    if ($job === NULL) {
      throw new NotFoundHttpException();
    }
    $is_storyboard = str_starts_with(
      (string) ($job->configuration['source_type'] ?? ''),
      'storyboard',
    );
    $is_video_job = ($job->configuration['source_type'] ?? '') === 'storyboard_video';
    $storyboard_id = (int) ($job->configuration['storyboard_id'] ?? 0);
    $query = $this->database->select('ai_image_studio_vbo_item', 'i');
    $query->leftJoin('ai_image_studio_turn', 't', 't.id = i.turn_id');
    $query->fields('i');
    // Cost fields may be absent on older installations that have not applied
    // the field-storage update yet, or may be in the entity data table after a
    // translation storage migration. Keep the job page usable in either case.
    $schema = $this->database->schema();
    $turn_data_table = 'ai_image_studio_turn_field_data';
    $data_alias = NULL;
    $data_has_default_flag = $schema->tableExists($turn_data_table)
      && $schema->fieldExists($turn_data_table, 'default_langcode');
    $needs_data_join = FALSE;
    foreach (['estimated_cost', 'cost_source'] as $field_name) {
      if (!$schema->fieldExists('ai_image_studio_turn', $field_name)
        && $schema->tableExists($turn_data_table)
        && $schema->fieldExists($turn_data_table, $field_name)) {
        $needs_data_join = TRUE;
      }
    }
    if ($needs_data_join) {
      $condition = 'td.id = i.turn_id';
      if ($data_has_default_flag) {
        $condition .= ' AND td.default_langcode = 1';
      }
      $data_alias = $query->leftJoin($turn_data_table, 'td', $condition);
    }
    foreach (['estimated_cost', 'cost_source'] as $field_name) {
      if ($schema->fieldExists('ai_image_studio_turn', $field_name)) {
        $query->addField('t', $field_name);
      }
      elseif ($data_alias && $schema->fieldExists($turn_data_table, $field_name)) {
        $query->addField($data_alias, $field_name);
      }
      else {
        $query->addExpression('NULL', $field_name);
      }
    }
    $items = $query
      ->condition('job_id', $job_id)
      ->orderBy('id')
      ->execute()
      ->fetchAll();
    if ($is_video_job) {
      $this->syncVideoJob($job, $items);
    }
    $media_ids = array_values(array_filter(array_map(
      static fn (object $item): int => (int) ($item->media_id ?? 0),
      $items,
    )));
    $media_items = $media_ids === []
      ? []
      : $this->studioEntityTypeManager->getStorage('media')->loadMultiple($media_ids);
    $rows = [];
    foreach ($items as $item) {
      $source_link = $is_storyboard
        ? Link::fromTextAndUrl($item->label, Url::fromRoute(
          'entity.ai_storyboard_shot.edit_form',
          [
            'ai_storyboard' => $storyboard_id,
            'ai_storyboard_shot' => $item->node_id,
          ],
        ))
        : Link::fromTextAndUrl(
          $item->label,
          Url::fromRoute('entity.node.canonical', ['node' => $item->node_id]),
        );
      $result = '';
      if ($item->media_id) {
        $result = Link::fromTextAndUrl(
          $this->t('Media @id', ['@id' => $item->media_id]),
          Url::fromRoute('entity.media.canonical', ['media' => $item->media_id]),
        );
      }
      elseif ($is_storyboard && $storyboard_id) {
        $result = Link::fromTextAndUrl(
          $this->t('View storyboard'),
          Url::fromRoute('entity.ai_storyboard.canonical', [
            'ai_storyboard' => $storyboard_id,
          ]),
        );
      }
      elseif ($item->turn_id && $job->session_id) {
        $result = Link::fromTextAndUrl(
          $this->t('Studio result'),
          Url::fromRoute('entity.ai_image_studio_session.canonical', [
            'ai_image_studio_session' => $job->session_id,
          ]),
        );
      }
      $cost = $this->formatCost($item->estimated_cost);
      $preview = isset($media_items[$item->media_id])
        ? $this->mediaPreview($media_items[$item->media_id])
        : $this->turnPreview((int) ($item->turn_id ?? 0), $item->label);
      $regenerate = '';
      if (!$is_storyboard
        && !in_array($item->status, ['queued', 'processing'], TRUE)
        && $this->currentUser()->hasPermission('run ai image studio vbo generation')) {
        $regenerate = Link::fromTextAndUrl(
          $this->t('Regenerate'),
          Url::fromRoute('ai_image_studio_vbo.regenerate', [
            'job_id' => $job_id,
            'item_id' => $item->id,
          ]),
        )->toRenderable();
        $regenerate['#attributes']['class'] = ['button', 'button--small'];
      }
      $rows[] = [
        $source_link,
        $is_storyboard ? '—' : $item->langcode,
        $item->status,
        (string) $item->attempt_count,
        $cost,
        ['data' => $preview],
        $result,
        ['data' => $regenerate],
        ['data' => ['#plain_text' => $this->formatItemError((string) ($item->error_message ?? ''))]],
      ];
    }
    $active = array_filter(
      $items,
      static fn (object $item): bool => in_array(
        $item->status,
        ['queued', 'processing'],
        TRUE,
      ),
    );
    $build = [
      'actions' => [
        '#type' => 'actions',
        'regenerate_all' => [
          '#type' => 'link',
          '#title' => $this->t('Regenerate all with new settings'),
          '#url' => Url::fromRoute('ai_image_studio_vbo.regenerate_job', [
            'job_id' => $job_id,
          ]),
          '#attributes' => ['class' => ['button', 'button--primary']],
          '#access' => $active === []
          && !$is_storyboard
          && $this->currentUser()->hasPermission('run ai image studio vbo generation'),
        ],
      ],
      'summary' => [
        '#theme' => 'item_list',
        '#items' => [
          $this->t('Status: @status', ['@status' => $job->status]),
          $this->t('Created: @created', [
            '@created' => $this->dateFormatter->format((int) $job->created, 'short'),
          ]),
          $this->t('Prompt: @prompt', ['@prompt' => $job->prompt_template]),
        ],
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [
          $is_storyboard ? $this->t('Shot') : $this->t('Node'),
          $this->t('Language'),
          $this->t('Status'),
          $this->t('Attempts'),
          $this->t('Cost'),
          $this->t('Image'),
          $this->t('Result'),
          $this->t('Operations'),
          $this->t('Error'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No items have been queued for this job.'),
      ],
      '#cache' => ['max-age' => 0],
    ];
    if ($active !== []) {
      $build['processing'] = [
        '#theme' => 'status_messages',
        '#message_list' => [
          'status' => [
            $this->t('Image generation is in progress. This page refreshes every 5 seconds until the job finishes.'),
          ],
        ],
        '#status_headings' => [
          'status' => $this->t('Status message'),
        ],
        '#weight' => -10,
      ];
      $build['#attached']['html_head'][] = [
        [
          '#tag' => 'meta',
          '#attributes' => [
            'http-equiv' => 'refresh',
            'content' => '5',
          ],
        ],
        'ai_image_studio_vbo_job_refresh',
      ];
    }
    return $build;
  }

  /**
   * Returns the page title for a job.
   */
  public function title(int $job_id): string {
    return (string) $this->t('Bulk image job @id', ['@id' => $job_id]);
  }

  /**
   * Checks job ownership or broad job-view permission.
   */
  public function access(AccountInterface $account, int $job_id): AccessResult {
    $job = $this->bulkManager->loadJob($job_id);
    if ($job === NULL) {
      return AccessResult::forbidden();
    }
    return AccessResult::allowedIf(
      $account->hasPermission('view any ai image studio vbo job')
      || ($account->hasPermission('view ai image studio vbo jobs')
        && (int) $job->uid === (int) $account->id())
      || (str_starts_with(
        (string) ($job->configuration['source_type'] ?? ''),
        'storyboard',
      )
        && $account->hasPermission('access ai storyboard')
        && (int) $job->uid === (int) $account->id()),
    )->addCacheContexts(['user.permissions', 'user']);
  }

  /**
   * Returns item counts grouped by status.
   */
  private function itemCounts(int $job_id): array {
    $query = $this->database->select('ai_image_studio_vbo_item', 'i');
    $query->addField('i', 'status');
    $query->addExpression('COUNT(*)', 'item_count');
    $query->condition('job_id', $job_id)->groupBy('status');
    return $query->execute()->fetchAllKeyed();
  }

  /** Turns monthly token quota failures into an actionable message. */
  private function formatItemError(string $message): string {
    if (!preg_match(
      '/Monthly AI token quota exceeded for user \d+\. Budget:\s*(\d+),\s*consumed:\s*(\d+)/i',
      $message,
      $matches,
    )) {
      return $message;
    }
    $budget = (int) $matches[1];
    $consumed = (int) $matches[2];
    $over = max(0, $consumed - $budget);
    return (string) $this->t(
      'Monthly AI token limit reached. Usage is @consumed tokens against a limit of @budget tokens (@over tokens over). Wait for the quota to reset or ask your site administrator to increase it, then retry this failed item.',
      [
        '@consumed' => number_format($consumed),
        '@budget' => number_format($budget),
        '@over' => number_format($over),
      ],
    );
  }

  /**
   * Formats a provider-reported or estimated USD cost.
   */
  private function formatCost(mixed $value): string {
    if ($value === NULL || $value === '') {
      return '—';
    }
    $cost = (float) $value;
    $precision = $cost !== 0.0 && abs($cost) < 0.01 ? 6 : 2;
    return '$' . number_format($cost, $precision, '.', '');
  }

  /**
   * Builds a compact preview of the file published to an image Media item.
   */
  private function mediaPreview(MediaInterface $media): array {
    $source_field = (string) ($media->getSource()->getConfiguration()['source_field'] ?? '');
    if ($source_field === '' || !$media->hasField($source_field)) {
      return [];
    }
    $source_item = $media->get($source_field)->first();
    $file = $source_item?->entity;
    if (!$file instanceof FileInterface) {
      return [];
    }
    $source_value = $source_item->getValue();
    return [
      '#theme' => 'image',
      '#uri' => $file->getFileUri(),
      '#alt' => (string) ($source_value['alt'] ?? $media->label()),
      '#width' => 160,
      '#attributes' => [
        'loading' => 'lazy',
      ],
    ];
  }

  /**
   * Builds a compact preview directly from an Image Studio turn.
   */
  private function turnPreview(int $turn_id, string $label): array {
    if ($turn_id === 0) {
      return [];
    }
    $turn = $this->studioEntityTypeManager
      ->getStorage('ai_image_studio_turn')->load($turn_id);
    $video = $turn?->get('video')->entity;
    if ($video instanceof FileInterface) {
      $poster = $turn->get('source_file_id')->entity;
      return [
        '#type' => 'html_tag',
        '#tag' => 'video',
        '#attributes' => [
          'src' => $this->fileUrlGenerator->generateAbsoluteString($video->getFileUri()),
          'poster' => $poster instanceof FileInterface
            ? $this->fileUrlGenerator->generateAbsoluteString($poster->getFileUri())
            : NULL,
          'controls' => 'controls',
          'preload' => 'metadata',
          'width' => 240,
        ],
      ];
    }
    $file = $turn?->get('image')->entity;
    if (!$file instanceof FileInterface) {
      return [];
    }
    return [
      '#theme' => 'image',
      '#uri' => $file->getFileUri(),
      '#alt' => $label,
      '#width' => 160,
      '#attributes' => ['loading' => 'lazy'],
    ];
  }

  /**
   * Synchronizes shared job items with asynchronous video turns.
   */
  private function syncVideoJob(object $job, array $items): void {
    $active = FALSE;
    $failed = FALSE;
    foreach ($items as $item) {
      $turn = $item->turn_id
        ? $this->studioEntityTypeManager->getStorage('ai_image_studio_turn')->load((int) $item->turn_id)
        : NULL;
      if ($turn) {
        $turn_status = (string) $turn->get('status')->value;
        $status = match ($turn_status) {
          'completed' => 'completed',
          'failed', 'expired', 'cancelled' => 'failed',
          'processing' => 'processing',
          default => 'queued',
        };
        if ($status !== $item->status) {
          $item->status = $status;
          $item->error_message = $status === 'failed'
            ? (string) $turn->get('error_message')->value
            : NULL;
          $this->database->update('ai_image_studio_vbo_item')->fields([
            'status' => $status,
            'error_message' => $item->error_message,
            'changed' => time(),
          ])->condition('id', (int) $item->id)->execute();
        }
      }
      $active = $active || in_array($item->status, ['queued', 'processing'], TRUE);
      $failed = $failed || $item->status === 'failed';
    }
    $status = $active ? 'active' : ($failed ? 'completed_with_errors' : 'completed');
    if ($status !== $job->status) {
      $job->status = $status;
      $this->database->update('ai_image_studio_vbo_job')->fields([
        'status' => $status,
        'changed' => time(),
      ])->condition('id', (int) $job->id)->execute();
    }
  }

}
