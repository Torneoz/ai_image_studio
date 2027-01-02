<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates a Narration chapter from one translated Storyboard script.
 */
final class NarrationFromStoryboardForm extends FormBase {

  /**
   * Creates the Storyboard-to-Narration workflow form.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LanguageManagerInterface $languageManager,
  ) {}

  /**
   * Creates the form from the service container.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('language_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_narration_from_storyboard';
  }

  /**
   * Builds the project selection and translated-script confirmation form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, int $storyboard_id = 0): array {
    $storyboard = $this->entityTypeManager->getStorage('ai_storyboard')->load($storyboard_id);
    $langcode = (string) $this->getRequest()->query->get('langcode', '');
    if (!$storyboard || !$storyboard->hasTranslation($langcode)) {
      $this->messenger()->addError($this->t('The selected Storyboard translation is unavailable or cannot be edited.'));
      $form['cancel'] = [
        '#type' => 'link',
        '#title' => $this->t('Return to Storyboards'),
        '#url' => Url::fromRoute('entity.ai_storyboard.collection'),
        '#attributes' => ['class' => ['button']],
      ];
      return $form;
    }

    $translation = $storyboard->getTranslation($langcode);
    if (!$translation->access('update')) {
      throw new AccessDeniedHttpException();
    }
    $source_langcode = $storyboard->getUntranslated()->language()->getId();
    if ($langcode === $source_langcode) {
      $this->messenger()->addError($this->t('Voice-over creation from this screen is available for translated Storyboards.'));
      $form['cancel'] = [
        '#type' => 'link',
        '#title' => $this->t('Return to Storyboard'),
        '#url' => $translation->toUrl(),
        '#attributes' => ['class' => ['button']],
      ];
      return $form;
    }
    $form_state->set('storyboard_id', $storyboard_id);
    $form_state->set('storyboard_langcode', $langcode);

    $projects = $this->entityTypeManager->getStorage('ai_narration_project')->loadMultiple();
    $options = [];
    $default_project = NULL;
    foreach ($projects as $project) {
      if (!$project->access('update')) {
        continue;
      }
      $options[$project->id()] = (string) $project->label();
      if ($project->hasField('storyboard_id') && (int) $project->get('storyboard_id')->target_id === $storyboard_id) {
        $default_project ??= (int) $project->id();
      }
    }
    if ($default_project === NULL && count($options) === 1) {
      $default_project = (int) array_key_first($options);
    }

    $language = $this->languageManager->getLanguage($langcode);
    $form['intro'] = [
      '#type' => 'item',
      '#title' => $this->t('Source translation'),
      '#plain_text' => $this->t('@title · @language · @characters characters', [
        '@title' => (string) $translation->label(),
        '@language' => $language?->getName() ?? $langcode,
        '@characters' => number_format(mb_strlen((string) $translation->get('script')->value)),
      ]),
    ];
    $form['project_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Narration project'),
      '#options' => $options,
      '#empty_option' => $this->t('- Select a Narration project -'),
      '#default_value' => $default_project,
      '#required' => TRUE,
      '#disabled' => $options === [],
      '#description' => $this->t('The chapter inherits this project’s provider, voice, language, and speech-speed settings.'),
    ];
    $form['script_preview'] = [
      '#type' => 'details',
      '#title' => $this->t('Translated script to narrate'),
      '#open' => FALSE,
      'text' => ['#plain_text' => (string) $translation->get('script')->value],
    ];
    if ($options === []) {
      $form['no_projects'] = [
        '#type' => 'item',
        '#title' => $this->t('No Narration projects are available.'),
        'link' => [
          '#type' => 'link',
          '#title' => $this->t('Create a Narration project'),
          '#url' => Url::fromRoute('entity.ai_narration_project.add_form'),
        ],
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['create'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create Narration chapter'),
      '#button_type' => 'primary',
      '#disabled' => $options === [] || trim((string) $translation->get('script')->value) === '',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => $translation->toUrl(),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  /**
   * Creates a chapter from the selected Storyboard translation.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $storyboard_id = (int) $form_state->get('storyboard_id');
    $langcode = (string) $form_state->get('storyboard_langcode');
    $storyboard = $this->entityTypeManager->getStorage('ai_storyboard')->load($storyboard_id);
    $project = $this->entityTypeManager->getStorage('ai_narration_project')->load((int) $form_state->getValue('project_id'));
    if (!$storyboard || !$storyboard->hasTranslation($langcode) || !$project || !$project->access('update')) {
      $this->messenger()->addError($this->t('The Storyboard translation or Narration project is no longer available.'));
      return;
    }
    $translation = $storyboard->getTranslation($langcode);
    $text = trim((string) $translation->get('script')->value);
    if ($text === '') {
      $this->messenger()->addError($this->t('The translated Storyboard script is empty.'));
      return;
    }

    $chapter_storage = $this->entityTypeManager->getStorage('ai_narration_chapter');
    $last_positions = $chapter_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('project_id', (int) $project->id())
      ->sort('position', 'DESC')
      ->range(0, 1)
      ->execute();
    $last_chapter = $last_positions ? $chapter_storage->load((int) reset($last_positions)) : NULL;
    $values = [
      'project_id' => (int) $project->id(),
      'title' => (string) $translation->label(),
      'position' => $last_chapter ? (int) $last_chapter->get('position')->value + 1 : 1,
      'text' => $text,
    ];
    $chapter = $chapter_storage->create($values);
    if ($chapter->hasField('storyboard_id')) {
      $chapter->set('storyboard_id', $storyboard_id);
    }
    $chapter->set('storyboard_langcode', $langcode);
    $chapter->save();

    $this->messenger()->addStatus($this->t('A Narration chapter was created from the @language Storyboard script. Review the project settings, then choose Generate narration.', [
      '@language' => $this->languageManager->getLanguage($langcode)?->getName() ?? $langcode,
    ]));
    $form_state->setRedirect('entity.ai_narration_chapter.edit_form', [
      'ai_narration_chapter' => $chapter->id(),
    ]);
  }

}
