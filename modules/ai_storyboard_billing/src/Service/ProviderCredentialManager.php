<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard_billing\Service;

use Drupal\ai\AiProviderPluginManager;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\user\UserDataInterface;

/**
 * Resolves provider credentials and available models for the active account.
 */
final class ProviderCredentialManager {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly UserDataInterface $userData,
    private readonly AccountProxyInterface $currentUser,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly CredentialVault $vault,
    private readonly AiProviderPluginManager $providerManager,
    private readonly CacheBackendInterface $cache,
  ) {}

  /**
   * Reports whether customer-managed keys are enabled for this user.
   */
  public function usesPersonalKeys(int $uid = 0): bool {
    if (!(bool) $this->configFactory->get('ai_storyboard_billing.settings')->get('allow_user_provider_keys')) {
      return FALSE;
    }
    $uid = $uid ?: (int) $this->currentUser->id();
    return $uid > 0 && (bool) $this->userData->get('ai_storyboard_billing', $uid, 'use_personal_keys');
  }

  /**
   * Finds a user's connection for a provider.
   */
  public function findConnection(int $uid, string $provider_id): ?object {
    $ids = $this->entityTypeManager->getStorage('aiis_provider_connection')->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $uid)
      ->condition('provider_id', $provider_id)
      ->sort('is_default', 'DESC')
      ->sort('changed', 'DESC')
      ->range(0, 1)
      ->execute();
    if (!$ids) {
      return NULL;
    }
    $connection = $this->entityTypeManager->getStorage('aiis_provider_connection')->load(reset($ids));
    return $connection ?: NULL;
  }

  /**
   * Resolves the user's credential, or NULL for platform billing.
   */
  public function getCredentialForCurrentUser(string $provider_id): ?string {
    if (!$this->usesPersonalKeys()) {
      return NULL;
    }
    $connection = $this->findConnection((int) $this->currentUser->id(), $provider_id);
    if (!$connection) {
      throw new \RuntimeException(sprintf(
        'Your own-provider mode is enabled, but no %s connection is configured. Add a provider key or switch back to platform providers.',
        $provider_id,
      ));
    }
    return $this->vault->decrypt(
      (string) $connection->get('encrypted_secret')->value,
      (string) $connection->get('encryption_key_id')->value,
    );
  }

  /**
   * Returns the configured master encryption Key ID.
   */
  public function getEncryptionKeyId(): string {
    return $this->vault->getConfiguredKeyId();
  }

  /**
   * Returns models available through this user's saved credential.
   */
  public function getCredentialModels(
    object $connection,
    ?string $operation_type = NULL,
    bool $use_cache = TRUE,
  ): array {
    $encrypted_secret = (string) $connection->get('encrypted_secret')->value;
    $cache_id = 'ai_storyboard_billing:models:' . (int) $connection->id()
      . ':' . hash('sha256', $encrypted_secret)
      . ':' . ($operation_type ?? 'all');
    if ($use_cache && ($cached = $this->cache->get($cache_id))) {
      return $cached->data;
    }
    $provider_id = (string) $connection->get('provider_id')->value;
    if (!$this->providerManager->hasDefinition($provider_id)) {
      throw new \RuntimeException('The provider module for this saved connection is no longer enabled.');
    }
    $secret = $this->vault->decrypt($encrypted_secret, (string) $connection->get('encryption_key_id')->value);
    $provider = $this->providerManager->createInstance($provider_id);
    $provider->setAuthentication($secret);
    $models = $provider->getConfiguredModels($operation_type);
    if ($use_cache && $models) {
      $this->cache->set($cache_id, $models, time() + 900, $connection->getCacheTags());
    }
    return $models;
  }

  /**
   * Returns model options from connections belonging to the active user.
   */
  public function getUserModelOptions(string $operation_type): array {
    if (!$this->usesPersonalKeys()) {
      return [];
    }
    $uid = (int) $this->currentUser->id();
    $ids = $this->entityTypeManager->getStorage('aiis_provider_connection')->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $uid)
      ->sort('provider_id', 'ASC')
      ->sort('is_default', 'DESC')
      ->sort('changed', 'DESC')
      ->execute();
    $options = [];
    $seen_providers = [];
    foreach ($this->entityTypeManager->getStorage('aiis_provider_connection')->loadMultiple($ids) as $connection) {
      try {
        $provider_id = (string) $connection->get('provider_id')->value;
        if (isset($seen_providers[$provider_id])) {
          continue;
        }
        $seen_providers[$provider_id] = TRUE;
        $definition = $this->providerManager->getDefinition($provider_id, FALSE);
        if (!$definition) {
          continue;
        }
        foreach ($this->getCredentialModels($connection, $operation_type) as $model_id => $model_label) {
          $options[$provider_id . '__' . $model_id] = (string) $definition['label']
            . ' - ' . (string) $model_label . ' (your key)';
        }
      }
      catch (\Throwable) {
        // Invalid or unavailable saved keys should not break the page.
      }
    }
    return $options;
  }

  /**
   * Tests a provider key by requesting that provider's configured models.
   */
  public function testCredentials(string $provider_id, string $secret): array {
    if (!$this->providerManager->hasDefinition($provider_id)) {
      throw new \RuntimeException('The selected provider module is not enabled.');
    }
    if (trim($secret) === '') {
      throw new \InvalidArgumentException('Enter a provider key to test the connection.');
    }
    $provider = $this->providerManager->createInstance($provider_id);
    $provider->setAuthentication($secret);
    $models = $provider->getConfiguredModels();
    if (!$models) {
      throw new \RuntimeException('The provider returned no models for this key.');
    }
    return $models;
  }

  /**
   * Exposes the vault for secure creation and rotation of a saved connection.
   */
  public function vault(): CredentialVault {
    return $this->vault;
  }

}
