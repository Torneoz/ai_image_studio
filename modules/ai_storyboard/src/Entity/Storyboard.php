<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Entity;

use Drupal\ai_storyboard\Entity\Views\StoryboardViewsData;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * Stores a storyboard project and its creative continuity bible.
 */
#[ContentEntityType(
  id: 'ai_storyboard',
  label: new TranslatableMarkup('AI Storyboard'),
  label_collection: new TranslatableMarkup('AI Storyboards'),
  translatable: TRUE,
  handlers: [
    'access' => 'Drupal\ai_storyboard\Access\StoryboardAccessControlHandler',
    'views_data' => StoryboardViewsData::class,
    // Content Translation builds its Add and Edit forms through the entity
    // form builder. StoryboardForm is a standalone workspace form, so provide
    // Drupal's standard content entity form for translation operations.
    'form' => [
      'default' => 'Drupal\Core\Entity\ContentEntityForm',
      'delete' => 'Drupal\ai_storyboard\Form\StoryboardDeleteForm',
    ],
  ],
  base_table: 'ai_storyboard',
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'title',
    'owner' => 'uid',
  ],
  admin_permission: 'administer ai storyboard',
  links: [
    'canonical' => '/admin/content/ai-storyboard/{ai_storyboard}',
    'display-only' => '/admin/content/ai-storyboard/{ai_storyboard}/view',
    'edit-form' => '/admin/content/ai-storyboard/{ai_storyboard}/edit',
    'delete-form' => '/admin/content/ai-storyboard/{ai_storyboard}/delete',
    'collection' => '/admin/content/ai-storyboard',
  ],
)]
final class Storyboard extends ContentEntityBase implements EntityOwnerInterface {

  /** Shot-transition choices supported by the FFmpeg xfade filter. */
  public const SHOT_TRANSITIONS = [
    'none' => 'Hard cut',
    'fade' => 'Fade', 'wipeleft' => 'Wipe left', 'wiperight' => 'Wipe right',
    'wipeup' => 'Wipe up', 'wipedown' => 'Wipe down', 'slideleft' => 'Slide left',
    'slideright' => 'Slide right', 'slideup' => 'Slide up', 'slidedown' => 'Slide down',
    'circlecrop' => 'Circle crop', 'rectcrop' => 'Rectangle crop', 'distance' => 'Distance',
    'fadeblack' => 'Fade to black', 'fadewhite' => 'Fade to white', 'radial' => 'Radial',
    'smoothleft' => 'Smooth left', 'smoothright' => 'Smooth right', 'smoothup' => 'Smooth up',
    'smoothdown' => 'Smooth down', 'circleopen' => 'Circle open', 'circleclose' => 'Circle close',
    'vertopen' => 'Vertical open', 'vertclose' => 'Vertical close', 'horzopen' => 'Horizontal open',
    'horzclose' => 'Horizontal close', 'dissolve' => 'Dissolve', 'pixelize' => 'Pixelize',
    'diagtl' => 'Diagonal top left', 'diagtr' => 'Diagonal top right',
    'diagbl' => 'Diagonal bottom left', 'diagbr' => 'Diagonal bottom right',
    'hlslice' => 'Horizontal slice left', 'hrslice' => 'Horizontal slice right',
    'vuslice' => 'Vertical slice up', 'vdslice' => 'Vertical slice down',
    'hblur' => 'Horizontal blur', 'fadegrays' => 'Fade grays',
    'wipetl' => 'Wipe top left', 'wipetr' => 'Wipe top right', 'wipebl' => 'Wipe bottom left',
    'wipebr' => 'Wipe bottom right', 'squeezeh' => 'Squeeze horizontal', 'squeezev' => 'Squeeze vertical',
    'zoomin' => 'Zoom in', 'fadefast' => 'Fast fade', 'fadeslow' => 'Slow fade',
    'hlwind' => 'Horizontal wind left', 'hrwind' => 'Horizontal wind right',
    'vuwind' => 'Vertical wind up', 'vdwind' => 'Vertical wind down',
    'coverleft' => 'Cover left', 'coverright' => 'Cover right', 'coverup' => 'Cover up',
    'coverdown' => 'Cover down', 'revealleft' => 'Reveal left', 'revealright' => 'Reveal right',
    'revealup' => 'Reveal up', 'revealdown' => 'Reveal down',
  ];

  use EntityChangedTrait;
  use EntityOwnerTrait;

  /**
   * {@inheritdoc} */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['skip_moderation'] = BaseFieldDefinition::create('boolean')->setLabel(new TranslatableMarkup('Skip provider moderation pre-check'))->setDefaultValue(FALSE);
    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Title'))
      ->setRequired(TRUE)
      ->setTranslatable(TRUE)
      ->setSetting('max_length', 255)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 0]);
    $fields['localised_title'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Localised Title'))
      ->setDescription(new TranslatableMarkup('Mirrors the Storyboard Title in the language of each translation.'))
      ->setSetting('max_length', 255)
      ->setTranslatable(TRUE)
      ->setDisplayOptions('view', ['label' => 'above', 'type' => 'string', 'weight' => 1])
      ->setDisplayConfigurable('view', TRUE);
    $fields['machine_name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Machine name'))
      ->setSetting('max_length', 100)
      ->addConstraint('UniqueField');
    $fields['uid'] = BaseFieldDefinition::create('entity_reference')->setLabel(new TranslatableMarkup('Owner'))->setSetting('target_type', 'user')->setDefaultValueCallback(static::class . '::getDefaultEntityOwner');
    $fields['script'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Script'))
      ->setRequired(TRUE)
      ->setTranslatable(TRUE)
      ->setDisplayOptions('form', ['type' => 'string_textarea', 'weight' => 1]);
    $fields['script_entity_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('ScriptWriter document'))
      ->setDescription(new TranslatableMarkup('The current saved ScriptWriter document used as this project’s script.'))
      ->setSetting('target_type', 'ai_storyboard_script');
    $fields['creative_brief'] = BaseFieldDefinition::create('string_long')->setLabel(new TranslatableMarkup('Creative brief'));
    $fields['youtube_reference_url'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('YouTube Reference URL'))
      ->setSetting('max_length', 2048);
    $fields['after_prompt'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('After prompt'))
      ->setDescription(new TranslatableMarkup('Instructions appended to every generated shot prompt.'));
    $fields['continuity_bible'] = BaseFieldDefinition::create('string_long')->setLabel(new TranslatableMarkup('Continuity bible'));
    $fields['character_bible'] = BaseFieldDefinition::create('string_long')->setLabel(new TranslatableMarkup('Character bible'));
    $fields['visual_style'] = BaseFieldDefinition::create('string')->setLabel(new TranslatableMarkup('Visual style'))->setSetting('max_length', 255)->setDefaultValue('cinematic storyboard sketch');
    $fields['aspect_ratio'] = BaseFieldDefinition::create('list_string')->setLabel(new TranslatableMarkup('Aspect ratio'))->setSettings(['allowed_values' => ['16:9' => '16:9 landscape', '9:16' => '9:16 portrait', '1:1' => '1:1 square', '4:3' => '4:3 classic', '2.39:1' => '2.39:1 anamorphic']])->setDefaultValue('16:9');
    $fields['shot_transition'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Shot transitions'))
      ->setSettings(['allowed_values' => self::SHOT_TRANSITIONS])
      ->setDefaultValue('none');
    $fields['max_prompt_length'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Maximum media prompt length'))
      ->setDescription(new TranslatableMarkup('Project character limit for assembled image and video prompts.'))
      ->setSetting('unsigned', TRUE)
      ->addPropertyConstraints('value', ['Range' => ['min' => 100]]);
    $fields['chat_model'] = BaseFieldDefinition::create('string')->setLabel(new TranslatableMarkup('Breakdown model'))->setSetting('max_length', 383);
    $fields['image_model'] = BaseFieldDefinition::create('string')->setLabel(new TranslatableMarkup('Image model'))->setSetting('max_length', 383);
    $fields['video_model'] = BaseFieldDefinition::create('string')->setLabel(new TranslatableMarkup('Video model'))->setSetting('max_length', 383);
    $fields['video_sequence_mode'] = BaseFieldDefinition::create('list_string')->setLabel(new TranslatableMarkup('Video sequence mode'))->setSettings(['allowed_values' => ['animate' => 'Animate each keyframe', 'bridge' => 'Bridge consecutive keyframes']])->setDefaultValue('animate');
    $fields['video_duration'] = BaseFieldDefinition::create('integer')->setLabel(new TranslatableMarkup('Video duration'))->setSetting('unsigned', TRUE)->setDefaultValue(5);
    $fields['video_resolution'] = BaseFieldDefinition::create('list_string')->setLabel(new TranslatableMarkup('Video resolution'))->setSettings(['allowed_values' => ['480p' => '480p', '720p' => '720p', '1080p' => '1080p']])->setDefaultValue('720p');
    $fields['video_prompt'] = BaseFieldDefinition::create('string_long')->setLabel(new TranslatableMarkup('Video sequence prompt'));
    $fields['audio_prompt'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Audio prompt'))
      ->setDescription(new TranslatableMarkup('Project-wide audio instructions included in every video generation prompt.'));
    $fields['audio_media'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Audio media'))
      ->setDescription(new TranslatableMarkup('Optional Audio media item associated with this storyboard project.'))
      ->setTranslatable(TRUE)
      ->setSetting('target_type', 'media')
      ->setSetting('handler', 'default:media')
      ->setSetting('handler_settings', ['target_bundles' => ['audio' => 'audio']])
      ->setDisplayOptions('form', ['type' => 'entity_reference_autocomplete', 'weight' => 9])
      ->setDisplayOptions('view', ['label' => 'above', 'type' => 'entity_reference_entity_view', 'weight' => 9])
      ->setDisplayConfigurable('view', TRUE);
    $fields['default_thumbnail'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Default thumbnail'))
      ->setDescription(new TranslatableMarkup('The Media image used as this storyboard project’s default thumbnail.'))
      ->setSetting('target_type', 'media')
      ->setSetting('handler', 'default:media')
      ->setDisplayOptions('view', ['label' => 'above', 'type' => 'entity_reference_entity_view', 'weight' => 11])
      ->setDisplayConfigurable('view', TRUE);
    $fields['default_thumbnail_prompt'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Default thumbnail prompt'))
      ->setDescription(new TranslatableMarkup('The prompt used to generate this project’s default thumbnail.'));
    $fields['script_source_audio'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Script Source Audio'))
      ->setDescription(new TranslatableMarkup('Audio extracted from the project’s YouTube reference.'))
      ->setSetting('target_type', 'file')
      ->setDisplayOptions('view', ['label' => 'above', 'type' => 'file_default', 'weight' => 10])
      ->setDisplayConfigurable('view', TRUE);
    $fields['last_rendered_video'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Last generated full MP4'))
      ->setDescription(new TranslatableMarkup('The most recently rendered storyboard MP4.'))
      ->setSetting('target_type', 'file');
    $fields['finished_video'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Finished MP4'))
      ->setDescription(new TranslatableMarkup('The latest finished MP4 rendered for this Storyboard translation.'))
      ->setSetting('target_type', 'file')
      ->setTranslatable(TRUE)
      ->setDisplayOptions('view', ['label' => 'above', 'type' => 'file_default', 'weight' => 12])
      ->setDisplayConfigurable('view', TRUE);
    $fields['studio_session_id'] = BaseFieldDefinition::create('entity_reference')->setLabel(new TranslatableMarkup('Image Studio session'))->setSetting('target_type', 'ai_image_studio_session');
    $fields['status'] = BaseFieldDefinition::create('list_string')->setLabel(new TranslatableMarkup('Status'))->setSettings(['allowed_values' => ['draft' => 'Draft', 'in_review' => 'In review', 'approved' => 'Approved']])->setDefaultValue('draft');
    $fields['created'] = BaseFieldDefinition::create('created')->setLabel(new TranslatableMarkup('Created'));
    $fields['changed'] = BaseFieldDefinition::create('changed')->setLabel(new TranslatableMarkup('Changed'));
    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    if ($this->hasField('localised_title')) {
      foreach ($this->getTranslationLanguages() as $langcode => $language) {
        $translation = $this->getTranslation($langcode);
        $translation->set('localised_title', (string) $translation->label());
      }
    }
    parent::preSave($storage);
    $value = (string) ($this->get('machine_name')->value ?: $this->label());
    $base = \Drupal::service('ai_image_studio.session_machine_name')->normalize($value) ?: 'storyboard';
    $candidate = $base;
    $suffix = 2;
    while (TRUE) {
      $query = $storage->getQuery()->accessCheck(FALSE)->condition('machine_name', $candidate);
      if (!$this->isNew()) {
        $query->condition('id', $this->id(), '<>');
      }
      if (!$query->count()->execute()) {
        break;
      }
      $ending = '_' . $suffix++;
      $candidate = substr($base, 0, 100 - strlen($ending)) . $ending;
    }
    $this->set('machine_name', $candidate);
  }

  /** Returns this translation's finished MP4, with source-only legacy fallback. */
  public function getFinishedVideo(): ?FileInterface {
    if ($this->hasField('finished_video') && ($file = $this->get('finished_video')->entity) instanceof FileInterface) {
      return $file;
    }
    if ($this->language()->getId() === $this->getUntranslated()->language()->getId()
      && $this->hasField('last_rendered_video')
      && ($file = $this->get('last_rendered_video')->entity) instanceof FileInterface) {
      return $file;
    }
    return NULL;
  }

}
