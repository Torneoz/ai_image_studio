<?php

declare(strict_types=1);

namespace Drupal\ai_image_studio\EventSubscriber;

use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Routing\RouteBuilderInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Refresh menu discovery after settings saves and configuration imports.
 */
final class MenuSettingsSubscriber implements EventSubscriberInterface {

  public function __construct(private readonly RouteBuilderInterface $router) {}

  public static function getSubscribedEvents(): array {
    return [ConfigEvents::SAVE => 'onSave'];
  }

  public function onSave(ConfigCrudEvent $event): void {
    if ($event->getConfig()->getName() !== 'ai_image_studio.settings') {
      return;
    }
    foreach (['main_menu_enabled', 'main_menu_title', 'main_menu_weight', 'main_menu_expanded'] as $key) {
      if ($event->isChanged($key)) {
        $this->router->setRebuildNeeded();
        return;
      }
    }
  }

}
