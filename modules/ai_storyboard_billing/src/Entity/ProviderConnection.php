<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard_billing\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * Stores one tenant-owned connection to an AI provider.
 *
 * @ContentEntityType(
 *   id = "aiis_provider_connection",
 *   label = @Translation("AI provider connection"),
 *   base_table = "aiis_provider_connection",
 *   handlers = {
 *     "access" = "Drupal\ai_storyboard_billing\ProviderConnectionAccessControlHandler"
 *   },
 *   entity_keys = {
 *     "id" = "id",
 *     "uuid" = "uuid",
 *     "label" = "label",
 *     "owner" = "uid"
 *   }
 * )
 */
final class ProviderConnection extends ContentEntityBase implements EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['id'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('ID'))
      ->setReadOnly(TRUE);
    $fields['uuid'] = BaseFieldDefinition::create('uuid')
      ->setLabel(t('UUID'))
      ->setReadOnly(TRUE);
    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Owner'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);
    $fields['label'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Label'))
      ->setRequired(TRUE)
      ->setSettings(['max_length' => 128]);
    $fields['provider_id'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Provider'))
      ->setRequired(TRUE)
      ->setSettings(['max_length' => 64]);
    $fields['encrypted_secret'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Encrypted credential'))
      ->setRequired(TRUE)
      ->setInternal(TRUE)
      ->setDisplayConfigurable('view', FALSE)
      ->setDisplayConfigurable('form', FALSE);
    $fields['encryption_key_id'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Encryption key ID'))
      ->setRequired(TRUE)
      ->setInternal(TRUE)
      ->setSettings(['max_length' => 128]);
    $fields['key_last_four'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Credential suffix'))
      ->setSettings(['max_length' => 4]);
    $fields['is_default'] = BaseFieldDefinition::create('boolean')
      ->setLabel(t('Default provider connection'))
      ->setDefaultValue(FALSE);
    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Validation status'))
      ->setSetting('allowed_values', [
        'untested' => 'Not tested',
        'valid' => 'Valid',
        'invalid' => 'Invalid',
      ])
      ->setDefaultValue('untested');
    $fields['last_tested'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(t('Last tested'));
    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'));
    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'));
    return $fields;
  }

}
