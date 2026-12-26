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
      '#description' => $this->t('This is a rollout setting for customer-owned provider connections. User connection management and request-time key routing are not implemented yet.'),
      '#default_value' => $config->get('allow_user_provider_keys') ?? FALSE,
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('ai_storyboard_billing.settings')
      ->set('allow_user_provider_keys', (bool) $form_state->getValue('allow_user_provider_keys'))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
