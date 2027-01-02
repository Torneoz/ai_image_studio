<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/** Filters the Storyboards overview by translated title and language. */
final class StoryboardOverviewFilterForm extends FormBase {

  public function __construct(
    private readonly LanguageManagerInterface $languageManager,
    private readonly RequestStack $overviewRequestStack,
  ) {}

  /** {@inheritdoc} */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('language_manager'), $container->get('request_stack'));
  }

  /** {@inheritdoc} */
  public function getFormId(): string {
    return 'ai_storyboard_overview_filter_form';
  }

  /** {@inheritdoc} */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $request = $this->overviewRequestStack->getCurrentRequest();
    $languages = ['' => $this->t('- All languages -')];
    foreach ($this->languageManager->getLanguages() as $langcode => $language) {
      $languages[$langcode] = $language->getName();
    }
    $form['#attributes']['class'][] = 'ai-storyboard-overview-filters';
    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Title'),
      '#default_value' => (string) ($request?->query->get('title', '') ?? ''),
      '#size' => 32,
      '#maxlength' => 255,
    ];
    $form['langcode'] = [
      '#type' => 'select',
      '#title' => $this->t('Language'),
      '#options' => $languages,
      '#default_value' => (string) ($request?->query->get('langcode', '') ?? ''),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['filter'] = [
      '#type' => 'submit',
      '#value' => $this->t('Apply filters'),
      '#attributes' => ['class' => ['button--primary']],
    ];
    $form['actions']['reset'] = [
      '#type' => 'link',
      '#title' => $this->t('Reset'),
      '#url' => Url::fromRoute('entity.ai_storyboard.collection'),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  /** {@inheritdoc} */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $query = [];
    $title = trim((string) $form_state->getValue('title'));
    $langcode = (string) $form_state->getValue('langcode');
    if ($title !== '') {
      $query['title'] = $title;
    }
    if ($langcode !== '') {
      $query['langcode'] = $langcode;
    }
    $form_state->setRedirect('entity.ai_storyboard.collection', [], ['query' => $query]);
  }

}
