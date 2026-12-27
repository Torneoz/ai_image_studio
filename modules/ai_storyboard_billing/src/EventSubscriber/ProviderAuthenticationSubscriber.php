<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard_billing\EventSubscriber;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai_storyboard_billing\Service\ProviderCredentialManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Applies the active user's provider key to Drupal AI requests when selected.
 */
final class ProviderAuthenticationSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly ProviderCredentialManager $credentialManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [PreGenerateResponseEvent::EVENT_NAME => ['onPreGenerateResponse', 100]];
  }

  /**
   * Sets request authentication without changing the site's provider config.
   */
  public function onPreGenerateResponse(PreGenerateResponseEvent $event): void {
    $credential = $this->credentialManager->getCredentialForCurrentUser($event->getProviderId());
    if ($credential !== NULL) {
      $event->setAuthentication($credential);
    }
  }

}
