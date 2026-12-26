<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard_billing\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configures user-managed provider key availability.
 */
final class BillingSettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_storyboard_billing_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['ai_storyboard_billing.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('ai_storyboard_billing.settings');

    $form['allow_user_provider_keys'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow users to configure their own provider keys'),
      '#description' => $this->t('When enabled, users can save provider credentials on their account and choose to use their own provider accounts for matching AI operations.'),
      '#default_value' => $config->get('allow_user_provider_keys') ?? FALSE,
    ];

    $form['credential_encryption_key'] = [
      '#type' => 'key_select',
      '#title' => $this->t('Credential encryption key'),
      '#key_filters' => ['type_group' => 'encryption'],
      '#default_value' => $config->get('credential_encryption_key') ?? '',
      '#description' => $this->t('Select a Key-managed encryption key stored outside exported configuration, such as in an environment variable, protected file, or external secret store. Keep the selected key available when rotating it because existing credentials record which key encrypted them.'),
      '#required' => FALSE,
      '#empty_option' => $this->t('- Not configured -'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('allow_user_provider_keys') && !$form_state->getValue('credential_encryption_key')) {
      $form_state->setErrorByName(
        'credential_encryption_key',
        $this->t('Select a Key-managed encryption key before enabling user provider keys.'),
      );
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('ai_storyboard_billing.settings')
      ->set('allow_user_provider_keys', (bool) $form_state->getValue('allow_user_provider_keys'))
      ->set('credential_encryption_key', (string) $form_state->getValue('credential_encryption_key'))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
