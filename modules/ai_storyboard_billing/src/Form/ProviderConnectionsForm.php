<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard_billing\Form;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai_storyboard_billing\Service\ProviderCredentialManager;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lets a user manage provider credentials and choose request billing mode.
 */
final class ProviderConnectionsForm extends FormBase {

  /**
   * The account whose provider connections are being managed.
   *
   * @var \Drupal\user\UserInterface
   */
  private UserInterface $targetUser;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly UserDataInterface $userData,
    private readonly ConfigFactoryInterface $billingConfigFactory,
    private readonly ProviderCredentialManager $credentialManager,
    private readonly AiProviderPluginManager $providerManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
      $container->get('user.data'),
      $container->get('config.factory'),
      $container->get('ai_storyboard_billing.credential_manager'),
      $container->get('ai.provider'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_storyboard_billing_provider_connections';
  }

  /**
   * {@inheritdoc}
   *
   * This form uses explicit submit handlers for each operation button.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * Checks that a user can manage their own connections or administer them.
   */
  public static function access(AccountInterface $account, UserInterface $user): AccessResult {
    $allowed = $account->isAuthenticated()
      && ((int) $account->id() === (int) $user->id()
        || $account->hasPermission('administer ai storyboard billing'));
    return AccessResult::allowedIf($allowed)
      ->cachePerUser();
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?UserInterface $user = NULL): array {
    if (!$user) {
      throw new \InvalidArgumentException('A user account is required to manage provider connections.');
    }
    $this->targetUser = $user;
    $settings = $this->billingConfigFactory->get('ai_storyboard_billing.settings');
    $enabled = (bool) $settings->get('allow_user_provider_keys');
    $uid = (int) $user->id();

    $form['mode'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Provider billing mode'),
    ];
    $form['mode']['use_personal_keys'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Use my provider keys when generating with a matching provider'),
      '#description' => $this->t('When enabled, matching AI requests use your provider account and are billed by that provider. Requests will not silently fall back to AIIS platform credentials.'),
      '#default_value' => (bool) $this->userData->get('ai_storyboard_billing', $uid, 'use_personal_keys'),
      '#disabled' => !$enabled,
    ];
    $form['mode']['save_mode'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save billing mode'),
      '#submit' => ['::saveMode'],
      '#limit_validation_errors' => [],
      '#disabled' => !$enabled,
    ];
    if (!$enabled) {
      $form['mode']['notice'] = [
        '#type' => 'item',
        '#markup' => $this->t('User-managed provider keys are currently disabled by the site administrator.'),
      ];
    }

    $form['connections'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('My provider connections'),
      '#description' => $this->t('Provider keys are encrypted before storage. The full key is never shown after saving.'),
    ];
    $form['connections']['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Connection'),
        $this->t('Provider'),
        $this->t('Key'),
        $this->t('Default'),
        $this->t('Status'),
        $this->t('Last tested'),
        $this->t('Operations'),
      ],
      '#empty' => $this->t('No provider keys have been added.'),
    ];
    $storage = $this->entityTypeManager->getStorage('aiis_provider_connection');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $uid)
      ->sort('provider_id', 'ASC')
      ->execute();
    foreach ($storage->loadMultiple($ids) as $connection) {
      $id = (int) $connection->id();
      $provider_id = (string) $connection->get('provider_id')->value;
      $provider = $this->providerManager->getDefinition($provider_id, FALSE);
      $form['connections']['table'][$id]['label'] = ['#plain_text' => $connection->label()];
      $form['connections']['table'][$id]['provider'] = ['#plain_text' => (string) ($provider['label'] ?? $provider_id)];
      $form['connections']['table'][$id]['suffix'] = ['#plain_text' => '••••' . (string) $connection->get('key_last_four')->value];
      $form['connections']['table'][$id]['default'] = ['#plain_text' => $connection->get('is_default')->value ? (string) $this->t('Yes') : ''];
      $form['connections']['table'][$id]['status'] = ['#plain_text' => (string) $connection->get('status')->value];
      $tested = (int) $connection->get('last_tested')->value;
      $form['connections']['table'][$id]['last_tested'] = [
        '#plain_text' => $tested
          ? $this->dateFormatter->format($tested, 'short')
          : (string) $this->t('Never'),
      ];
      $form['connections']['table'][$id]['operations']['test'] = [
        '#type' => 'submit',
        '#value' => $this->t('Test'),
        '#name' => 'test_connection_' . $id,
        '#connection_id' => $id,
        '#submit' => ['::testConnection'],
        '#limit_validation_errors' => [],
        '#disabled' => !$enabled,
      ];
      $form['connections']['table'][$id]['operations']['default'] = [
        '#type' => 'submit',
        '#value' => $this->t('Make default'),
        '#name' => 'default_connection_' . $id,
        '#connection_id' => $id,
        '#submit' => ['::makeDefault'],
        '#limit_validation_errors' => [],
        '#disabled' => !$enabled || (bool) $connection->get('is_default')->value,
      ];
      $form['connections']['table'][$id]['operations']['delete'] = [
        '#type' => 'submit',
        '#value' => $this->t('Delete'),
        '#name' => 'delete_connection_' . $id,
        '#connection_id' => $id,
        '#submit' => ['::deleteConnection'],
        '#limit_validation_errors' => [],
        '#disabled' => !$enabled,
      ];
    }

    $form['add'] = [
      '#type' => 'details',
      '#title' => $this->t('Add or rotate a provider key'),
      '#open' => TRUE,
      '#access' => $enabled,
    ];
    $provider_options = [];
    foreach ($this->providerManager->getDefinitions() as $id => $definition) {
      $provider_options[$id] = (string) $definition['label'];
    }
    $form['add']['provider_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Provider'),
      '#options' => $provider_options,
      '#required' => TRUE,
    ];
    $form['add']['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Connection label'),
      '#maxlength' => 128,
      '#required' => TRUE,
    ];
    $form['add']['secret'] = [
      '#type' => 'password',
      '#title' => $this->t('Provider API key'),
      '#description' => $this->t('Enter a new key to create or replace this provider connection.'),
      '#required' => TRUE,
      '#attributes' => ['autocomplete' => 'new-password'],
    ];
    $form['add']['make_default'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Use this key by default for the selected provider'),
      '#default_value' => TRUE,
    ];
    $form['add']['save_connection'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save provider key'),
      '#submit' => ['::saveConnection'],
      '#limit_validation_errors' => [['add']],
    ];

    return $form;
  }

  /**
   * Saves the user's billing mode preference.
   */
  public function saveMode(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->targetUser->id();
    $this->userData->set(
      'ai_storyboard_billing',
      $uid,
      'use_personal_keys',
      (bool) $form_state->getValue(['mode', 'use_personal_keys']),
    );
    $this->messenger()->addStatus($this->t('Provider billing mode saved.'));
  }

  /**
   * Encrypts and saves a provider credential, replacing the same provider.
   */
  public function saveConnection(array &$form, FormStateInterface $form_state): void {
    $provider_id = (string) $form_state->getValue(['add', 'provider_id']);
    $label = trim((string) $form_state->getValue(['add', 'label']));
    $secret = trim((string) $form_state->getValue(['add', 'secret']));
    if (!$this->providerManager->hasDefinition($provider_id) || $secret === '') {
      $this->messenger()->addError($this->t('Choose an available provider and enter its key.'));
      return;
    }
    try {
      $key_id = $this->credentialManager->vault()->getConfiguredKeyId();
      $connection = $this->entityTypeManager->getStorage('aiis_provider_connection')->create([
        'uid' => (int) $this->targetUser->id(),
        'provider_id' => $provider_id,
      ]);
      $existing_connection = $this->credentialManager->findConnection((int) $this->targetUser->id(), $provider_id);
      $make_default = (bool) $form_state->getValue(['add', 'make_default']) || !$existing_connection;
      if ($make_default) {
        $existing_ids = $this->entityTypeManager->getStorage('aiis_provider_connection')->getQuery()
          ->accessCheck(FALSE)
          ->condition('uid', (int) $this->targetUser->id())
          ->condition('provider_id', $provider_id)
          ->execute();
        foreach ($this->entityTypeManager->getStorage('aiis_provider_connection')->loadMultiple($existing_ids) as $existing) {
          $existing->set('is_default', FALSE)->save();
        }
      }
      $connection->set('label', $label);
      $connection->set('provider_id', $provider_id);
      $connection->set('encrypted_secret', $this->credentialManager->vault()->encrypt($secret, $key_id));
      $connection->set('encryption_key_id', $key_id);
      $connection->set('key_last_four', substr($secret, -4));
      $connection->set('is_default', $make_default);
      $connection->set('status', 'untested');
      $connection->set('last_tested', NULL);
      $connection->save();
      $this->messenger()->addStatus($this->t('Provider key saved. Test the connection before using it.'));
      $form_state->setRedirect('ai_storyboard_billing.account_keys', ['user' => $this->targetUser->id()]);
    }
    catch (\Throwable $exception) {
      $this->getLogger('ai_storyboard_billing')->error('Provider key save failed for user @uid and provider @provider: @message', [
        '@uid' => $this->targetUser->id(),
        '@provider' => $provider_id,
        '@message' => $exception->getMessage(),
      ]);
      $this->messenger()->addError($this->t('The key could not be saved. Check that the site encryption key is configured and available.'));
    }
  }

  /**
   * Tests a saved provider connection without exposing its secret.
   */
  public function testConnection(array &$form, FormStateInterface $form_state): void {
    $id = (int) ($form_state->getTriggeringElement()['#connection_id'] ?? 0);
    $connection = $this->loadOwnedConnection($id);
    if (!$connection) {
      $this->messenger()->addError($this->t('Provider connection not found.'));
      return;
    }
    try {
      $models = $this->credentialManager->getCredentialModels($connection, NULL, FALSE);
      $connection->set('status', 'valid');
      $connection->set('last_tested', time());
      $connection->save();
      $this->messenger()->addStatus($this->formatPlural(count($models), 'Provider connection passed model discovery with 1 model.', 'Provider connection passed model discovery with @count models.'));
    }
    catch (\Throwable $exception) {
      $connection->set('status', 'invalid');
      $connection->set('last_tested', time());
      $connection->save();
      $this->messenger()->addError($this->t('Provider connection test failed: @message', ['@message' => $exception->getMessage()]));
    }
    $form_state->setRedirect('ai_storyboard_billing.account_keys', ['user' => $this->targetUser->id()]);
  }

  /**
   * Deletes a saved provider connection.
   */
  public function deleteConnection(array &$form, FormStateInterface $form_state): void {
    $id = (int) ($form_state->getTriggeringElement()['#connection_id'] ?? 0);
    $connection = $this->loadOwnedConnection($id);
    if ($connection) {
      $connection->delete();
      $this->messenger()->addStatus($this->t('Provider connection deleted.'));
    }
    else {
      $this->messenger()->addError($this->t('Provider connection not found.'));
    }
    $form_state->setRedirect('ai_storyboard_billing.account_keys', ['user' => $this->targetUser->id()]);
  }

  /**
   * Marks a connection as the default for its provider.
   */
  public function makeDefault(array &$form, FormStateInterface $form_state): void {
    $id = (int) ($form_state->getTriggeringElement()['#connection_id'] ?? 0);
    $connection = $this->loadOwnedConnection($id);
    if (!$connection) {
      $this->messenger()->addError($this->t('Provider connection not found.'));
      return;
    }
    $storage = $this->entityTypeManager->getStorage('aiis_provider_connection');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', (int) $this->targetUser->id())
      ->condition('provider_id', (string) $connection->get('provider_id')->value)
      ->execute();
    foreach ($storage->loadMultiple($ids) as $other) {
      $other->set('is_default', (int) $other->id() === $id)->save();
    }
    $this->messenger()->addStatus($this->t('Default provider key updated.'));
    $form_state->setRedirect('ai_storyboard_billing.account_keys', ['user' => $this->targetUser->id()]);
  }

  /**
   * Loads a connection only when it belongs to the account being managed.
   */
  private function loadOwnedConnection(int $id): ?object {
    $connection = $this->entityTypeManager->getStorage('aiis_provider_connection')->load($id);
    return $connection && (int) $connection->getOwnerId() === (int) $this->targetUser->id() ? $connection : NULL;
  }

}
