<?php

declare(strict_types=1);

namespace Drupal\aincient_brand\WorkingCopy;

use Drupal\aincient_chat\Studio\StudioSwitch;
use Drupal\aincient_core\WorkingCopy\WorkingCopyAccessInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Who may draft the brand: the Identity studio's permission, while it is on, as
 * for its routes.
 */
final class BrandDraftAccess implements WorkingCopyAccessInterface {

  public const STUDIO = 'design_system';

  public const PERMISSION = 'use aincient studio design_system';

  public function __construct(private readonly ?StudioSwitch $studios = NULL) {}

  public function mayDraft(AccountInterface $account): bool {
    return ($this->studios?->isEnabled(self::STUDIO) ?? TRUE) && $account->hasPermission(self::PERMISSION);
  }

  public function access(WorkingCopyTarget $target, AccountInterface $account, string $operation): AccessResultInterface {
    return AccessResult::allowedIf($this->mayDraft($account))->cachePerPermissions()->addCacheTags(['config:' . StudioSwitch::CONFIG]);
  }

  public function closed(WorkingCopyTarget $target, AccountInterface $account): ?WorkingCopyRefusal {
    return NULL;
  }

}
