<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * Edits shared library definitions and project-specific pinned uses.
 */
final class NarrativeForm extends ContentEntityForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    if ($this->entity->isNew() && $this->entity->getEntityTypeId() === 'ai_storyboard_scene' && !$form_state->get('scene_copied')) {
      $copy_id = (int) $this->getRequest()->query->get('copy', 0);
      $source = $copy_id ? $this->entityTypeManager->getStorage('ai_storyboard_scene')->load($copy_id) : NULL;
      if ($source && $source->access('view')) {
        foreach ([
          'title', 'source_id', 'source_revision', 'source_label',
          'bible_snapshot', 'reference_snapshot', 'overrides',
          'script_excerpt', 'conditions', 'action', 'character_states',
        ] as $field) {
          $this->entity->set($field, $source->get($field)->getValue());
        }
        $form_state->set('scene_copied', TRUE);
      }
    }
    if ($this->entity->isNew() && $this->entity->hasField('storyboard_id')) {
      $id = (int) $this->getRequest()->query->get('project', 0);
      $project = $id ? $this->entityTypeManager->getStorage('ai_storyboard')->load($id) : NULL;
      if ($project && $project->access('update')) {
        $this->entity->set('storyboard_id', $id);
      }
    }
    $form = parent::form($form, $form_state);
    if ($this->entity->hasField('voice_model')) {
      $options = $this->voiceModelOptions();
      $selected = (string) $this->entity->get('voice_model')->value;
      if ($selected !== '' && !isset($options[$selected])) {
        $options[$selected] = $this->t('@model (currently unavailable)', ['@model' => $selected]);
      }
      $form['voice_model']['#type'] = 'select';
      $form['voice_model']['#title'] = $this->t('Rendered voice provider/model');
      $form['voice_model']['#options'] = ['' => $this->t('- Use project default -')] + $options;
      $form['voice_model']['#default_value'] = $selected;
      $form['voice_model']['#description'] = $this->t('Select the text-to-speech provider/model to use when rendering this character’s voice.');
      $form['voice_model']['#weight'] = 7;
    }
    if ($this->entity->hasField('bible')) {
      $form['guidance'] = [
        '#type' => 'item',
        '#weight' => -20,
        '#markup' => $this->t('Each save creates a library version. Add a Source/reference image from Media Library or upload Reference images below. Existing projects keep their pinned bible, voice and reference images until explicitly refreshed. Reference images are supplied to keyframe generation for models supporting multi-image input; other models use the bible text.'),
      ];
    }
    if ($this->entity->hasField('source_id')) {
      if ($this->entity->getEntityTypeId() === 'ai_storyboard_scene') {
        $form['source_id']['#title'] = $this->t('Global Location');
        $form['source_id']['#description'] = $this->t('Choose a reusable Location. One Location may be used by many Scenes. Pin its version below, then use Scene location overrides for details unique to this Scene.');
        $form['global_location_add'] = [
          '#type' => 'link',
          '#title' => $this->t('Create a global Location'),
          '#url' => \Drupal\Core\Url::fromRoute('entity.ai_storyboard_location.add_form'),
          '#attributes' => ['class' => ['button']],
          '#weight' => 3,
          '#access' => \Drupal::currentUser()->hasPermission('manage ai storyboard library') || \Drupal::currentUser()->hasPermission('administer ai storyboard'),
        ];
      }
      $form['library_version'] = [
        '#type' => 'item',
        '#title' => $this->t('Pinned library version'),
        '#plain_text' => (string) ($this->entity->get('source_revision')->value ?: 'Not selected'),
      ];
      $form['refresh_library'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Refresh from the latest library version when saving'),
        '#description' => $this->entity->getEntityTypeId() === 'ai_storyboard_scene'
          ? $this->t('Adopts the selected global Location’s current bible and reference images. Scene conditions, action and location overrides remain unchanged.')
          : $this->t('Updates the pinned bible, voice and reference images. Your project or scene overrides remain unchanged.'),
      ];
      $source = $this->entity->get('source_id')->entity;
      if ($source) {
        $storage = $this->entityTypeManager->getStorage($source->getEntityTypeId());
        $versions = $storage->getQuery()->allRevisions()->accessCheck(TRUE)->condition('id', $source->id())->sort('revision_id', 'DESC')->execute();
        $options = [];
        foreach (array_keys($versions) as $revision_id) {
          $options[$revision_id] = $this->t('Version @id', ['@id' => $revision_id]);
        }
        $form['selected_version'] = [
          '#type' => 'select',
          '#title' => $this->t('Library version'),
          '#options' => $options,
          '#default_value' => $this->entity->get('source_revision')->value,
          '#description' => $this->t('Select a saved version, or check refresh to adopt the latest. Changing the library selection pins its latest version.'),
        ];
      }
      $form['pinned_bible'] = [
        '#type' => 'details',
        '#title' => $this->entity->getEntityTypeId() === 'ai_storyboard_scene' ? $this->t('Global Location Bible') : $this->t('Pinned bible'),
        'text' => ['#plain_text' => (string) $this->entity->get('bible_snapshot')->value],
      ];
      if ($source && $source->access('update')) {
        $form['pinned_bible']['edit_global_location'] = $source->toLink($this->t('Edit global Location'))->toRenderable();
      }
    }
    return $form;
  }

  /**
   * Returns configured text-to-speech provider/model options.
   */
  private function voiceModelOptions(): array {
    try {
      if (\Drupal::hasService('ai_storyboard_billing.credential_manager')) {
        $credentials = \Drupal::service('ai_storyboard_billing.credential_manager');
        if ($credentials->usesPersonalKeys()) {
          return $credentials->getUserModelOptions('text_to_speech');
        }
      }
      return \Drupal::service('ai.provider')->getSimpleProviderModelOptions('text_to_speech', FALSE);
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $entity = parent::validateForm($form, $form_state);
    if ($entity->hasField('storyboard_id')) {
      $project = $entity->get('storyboard_id')->entity;
      if (!$project || !$project->access('update')) {
        $form_state->setErrorByName('storyboard_id', $this->t('Choose a project you can edit.'));
      }
      $original = $entity->isNew() ? NULL : $this->entityTypeManager->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
      if ($original && $original->get('storyboard_id')->target_id != $entity->get('storyboard_id')->target_id) {
        $form_state->setErrorByName('storyboard_id', $this->t('Existing records cannot be moved between projects.'));
      }
      if ($entity->hasField('cast_ids')) {
        $duplicates = $this->entityTypeManager->getStorage('ai_storyboard_scene')->getQuery()->accessCheck(FALSE)->condition('storyboard_id', $entity->get('storyboard_id')->target_id)->condition('scene_number', $entity->get('scene_number')->value);
        if (!$entity->isNew()) {
          $duplicates->condition('id', $entity->id(), '<>');
        }
        if ($duplicates->count()->execute()) {
          $form_state->setErrorByName('scene_number', $this->t('This project already has a scene with that number. Choose another number.'));
        }
        foreach ($entity->get('cast_ids') as $item) {
          if ($item->entity && $item->entity->get('storyboard_id')->target_id != $entity->get('storyboard_id')->target_id) {
            $form_state->setErrorByName('cast_ids', $this->t('Scene characters must belong to this project.'));
          }
        }
      }
    }
    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    if ($this->entity->hasField('source_id') && $form_state->getValue('refresh_library')) {
      $this->entity->refreshLibrary();
    }
    elseif (!$this->entity->isNew() && $this->entity->hasField('source_id') && $form_state->getValue('selected_version')) {
      $original = $this->entityTypeManager->getStorage($this->entity->getEntityTypeId())->loadUnchanged($this->entity->id());
      if ($original && $original->get('source_id')->target_id == $this->entity->get('source_id')->target_id) {
        $this->entity->refreshLibrary((int) $form_state->getValue('selected_version'));
      }
    }
    $status = $this->entity->save();
    $this->messenger()->addStatus($this->t('Saved @name.', ['@name' => $this->entity->label()]));
    $form_state->setRedirect('entity.' . $this->entity->getEntityTypeId() . '.edit_form', [$this->entity->getEntityTypeId() => $this->entity->id()]);
    return $status;
  }

}
