<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard_billing\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\key\KeyRepositoryInterface;

/**
 * Encrypts customer provider credentials using a Key-managed master secret.
 */
final class CredentialVault {

  public function __construct(
    private readonly KeyRepositoryInterface $keyRepository,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns the configured Key entity ID or throws when none is configured.
   */
  public function getConfiguredKeyId(): string {
    $key_id = (string) $this->configFactory->get('ai_storyboard_billing.settings')->get('credential_encryption_key');
    if ($key_id === '' || !$this->keyRepository->getKey($key_id)) {
      throw new \RuntimeException('AI Storyboard Billing has no available Key-managed credential encryption key.');
    }
    return $key_id;
  }

  /**
   * Encrypts a credential and returns a versioned base64 payload.
   */
  public function encrypt(string $secret, string $key_id): string {
    if (!function_exists('sodium_crypto_secretbox')) {
      throw new \RuntimeException('The sodium PHP extension is required for encrypted provider credentials.');
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $ciphertext = sodium_crypto_secretbox($secret, $nonce, $this->deriveKey($key_id));
    return 'v1:' . base64_encode($nonce . $ciphertext);
  }

  /**
   * Decrypts a stored credential.
   */
  public function decrypt(string $payload, string $key_id): string {
    if (!function_exists('sodium_crypto_secretbox_open')) {
      throw new \RuntimeException('The sodium PHP extension is required for encrypted provider credentials.');
    }
    if (!str_starts_with($payload, 'v1:')) {
      throw new \RuntimeException('The stored provider credential uses an unsupported encryption format.');
    }
    $binary = base64_decode(substr($payload, 3), TRUE);
    if (!is_string($binary) || strlen($binary) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
      throw new \RuntimeException('The stored provider credential is invalid or incomplete.');
    }
    $nonce = substr($binary, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $ciphertext = substr($binary, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $secret = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->deriveKey($key_id));
    if ($secret === FALSE) {
      throw new \RuntimeException('The credential encryption key could not decrypt this provider credential.');
    }
    return $secret;
  }

  /**
   * Derives a fixed-size secretbox key without persisting derived key material.
   */
  private function deriveKey(string $key_id): string {
    $key = $this->keyRepository->getKey($key_id);
    $master = trim((string) $key?->getKeyValue());
    if ($master === '') {
      throw new \RuntimeException('The selected Key-managed credential encryption key is empty or unavailable.');
    }
    return hash_hkdf('sha256', $master, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'ai_storyboard_billing.provider_credentials');
  }

}
