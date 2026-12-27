<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Access;

use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\RoleInterface;

/**
 * Who may do the batches that go beyond editing (plans/shared-drafts.md M3):
 * Start new (a permission; machines never, 0626) and, for machines,
 * Record and update from page (C-17: an explicit grant).
 *
 * The machine grant is read from the account's roles' own permission lists,
 * never with hasPermission(): an `is_admin` role and the super user pass
 * every hasPermission(), so an administrator's agent would Record with no
 * grant given on purpose.
 */
final class DraftGrants {

  /**
   * Lock the active draft and start over.
   */
  public const START_NEW = 'start new shared draft';

  /**
   * Let a machine channel of this account Record and update from page.
   */
  public const MACHINE_RECORD = 'record shared drafts from machines';

  public function __construct(private readonly EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * Start new: people with the permission, machines never.
   */
  public function mayStartNew(AccountInterface $account, string $channelKind): bool {
    return $channelKind === DraftChannels::PERSON && $account->hasPermission(self::START_NEW);
  }

  /**
   * Record and update from page: people who may edit the page (checked
   * apart), machines only with the explicit role grant.
   */
  public function mayRecord(AccountInterface $account, string $channelKind): bool {
    return $channelKind === DraftChannels::PERSON || $this->grantedExplicitly($account, self::MACHINE_RECORD);
  }

  /**
   * Whether one of the account's roles lists $permission itself.
   */
  public function grantedExplicitly(AccountInterface $account, string $permission): bool {
    if ($account->isAnonymous()) {
      return FALSE;
    }
    $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple($account->getRoles());
    foreach ($roles as $role) {
      if ($role instanceof RoleInterface && in_array($permission, $role->getPermissions(), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
