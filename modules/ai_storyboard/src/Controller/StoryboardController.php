<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Controller;

use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\ai_storyboard\Form\StoryboardOverviewFilterForm;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Storyboard listing pages. */
final class StoryboardController extends ControllerBase {

  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly ContentTranslationManagerInterface $contentTranslationManager,
    private readonly RequestStack $requestStack,
  ) {
    $this->entityTypeManager = $entityTypeManager;
  }

  /**
   * {@inheritdoc} */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'), $container->get('date.formatter'), $container->get('content_translation.manager'), $container->get('request_stack'));
  }

  /**
   * Lists storyboards visible to the current account. */
  public function collection(): array {
    $request = $this->requestStack->getCurrentRequest();
    $title_filter = trim((string) ($request?->query->get('title', '') ?? ''));
    $language_filter = (string) ($request?->query->get('langcode', '') ?? '');
    $query = $this->entityTypeManager->getStorage('ai_storyboard')->getQuery()->accessCheck(TRUE)->sort('changed', 'DESC');
    if (!$this->currentUser()->hasPermission('administer ai storyboard')) {
      $query->condition('uid', $this->currentUser()->id());
    }
    $boards = $this->entityTypeManager->getStorage('ai_storyboard')->loadMultiple($query->execute());
    $rows = [];
    foreach ($boards as $board) {
      $translations = $board->getTranslationLanguages();
      if ($language_filter !== '' && !isset($translations[$language_filter])) {
        continue;
      }
      $display_board = $language_filter !== '' && $board->hasTranslation($language_filter)
        ? $board->getTranslation($language_filter)
        : $board;
      if ($title_filter !== '') {
        $title_matches = FALSE;
        foreach (array_keys($translations) as $langcode) {
          if (mb_stripos((string) $board->getTranslation($langcode)->label(), $title_filter) !== FALSE) {
            $title_matches = TRUE;
            break;
          }
        }
        if (!$title_matches) {
          continue;
        }
      }
      $language_labels = [];
      $source_langcode = $board->language()->getId();
      foreach ($translations as $langcode => $language) {
        $language_label = $language->getName();
        if ($langcode === $source_langcode) {
          $language_label .= ' (' . $this->t('source') . ')';
        }
        $language_labels[] = $language_label;
      }
      $shot_count = $this->entityTypeManager->getStorage('ai_storyboard_shot')->getQuery()->accessCheck(FALSE)->condition('storyboard_id', $board->id())->count()->execute();
      $operations = [
        'view' => [
          'title' => $this->t('View'),
          'url' => $display_board->toUrl('display-only'),
          'weight' => -10,
        ],
        'edit' => [
          'title' => $this->t('Edit'),
          'url' => $display_board->toUrl(),
        ],
        'delete' => [
          'title' => $this->t('Delete'),
          'url' => $board->toUrl('delete-form'),
        ],
      ];
      if ($this->contentTranslationManager->access($board)->isAllowed()) {
        $operations['translate'] = [
          'title' => $this->t('Translate'),
          'url' => $board->toUrl('drupal:content-translation-overview'),
          'weight' => 50,
        ];
      }
      $rows[] = [
        ['data' => Link::fromTextAndUrl($display_board->label(), $display_board->toUrl())->toRenderable()],
        implode(', ', $language_labels),
        (string) $shot_count,
        ucfirst(str_replace('_', ' ', (string) $board->get('status')->value)),
        $this->dateFormatter->format((int) $board->getChangedTime(), 'short'),
        [
          'data' => [
            '#type' => 'operations',
            '#links' => $operations,
          ],
        ],
      ];
    }
    $add = Link::fromTextAndUrl(
      $this->t('Add storyboard'),
      Url::fromRoute('ai_storyboard.new'),
    )->toRenderable();
    $add['#attributes']['class'] = ['button', 'button--primary'];
    $jobs = Link::fromTextAndUrl(
      $this->t('Bulk jobs'),
      Url::fromRoute('ai_image_studio_vbo.jobs'),
    )->toRenderable();
    $jobs['#attributes']['class'] = ['button'];
    return [
      'intro' => ['#markup' => '<p>' . $this->t('Turn a script into editable, production-aware shots, then generate continuity-guided keyframes through AI Image Studio.') . '</p>'],
      'filters' => $this->formBuilder()->getForm(StoryboardOverviewFilterForm::class),
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Storyboard'),
          $this->t('Language'),
          $this->t('Shots'),
          $this->t('Status'),
          $this->t('Updated'),
          $this->t('Operations'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No storyboards yet.'),
      ],
      'actions' => [
        '#type' => 'actions',
        'add' => $add,
        'jobs' => $jobs,
      ],
    ];
  }

}
