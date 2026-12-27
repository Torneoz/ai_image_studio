<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard_billing;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Enforces owner-only access to saved provider connections.
 */
final class ProviderConnectionAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResult {
    if ($account->hasPermission('administer ai storyboard billing')) {
      return AccessResult::allowed()->cachePerUser();
    }
    $owned = $account->isAuthenticated()
      && (int) $entity->get('uid')->target_id === (int) $account->id();
    $allowed = $owned && in_array($operation, ['view', 'view label', 'update', 'delete', 'create'], TRUE);
    return AccessResult::allowedIf($allowed)
      ->cachePerUser()
      ->addCacheableDependency($entity);
  }

}
