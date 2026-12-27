<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Entity;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeAccessControlHandler;

/**
 * Pages in review or archived are read-only for everybody (0654).
 *
 * Core lets "Bypass content access control" pass before it asks any access
 * hook, so an administrator could change what a reviewer is approving. They
 * take the page back to draft first, like everybody else.
 */
final class PageAccessControlHandler extends NodeAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  public function access(EntityInterface $entity, $operation, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    if ($operation === 'update' && $entity->bundle() === 'aincient_page') {
      $closed = _aincient_pages_editorial_access($entity, 'update');
      if ($closed->isForbidden()) {
        return $return_as_object ? $closed : FALSE;
      }
      $result = parent::access($entity, $operation, $account, TRUE);
      // Also a yes that came from the bypass ends when the page goes to review.
      return $return_as_object ? AccessResult::neutral()->addCacheableDependency($entity)->orIf($result) : $result->isAllowed();
    }
    return parent::access($entity, $operation, $account, $return_as_object);
  }

}
