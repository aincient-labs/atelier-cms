<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Who may draft the documents of one kind (docs/shared-drafts.md, layer 4).
 * Always asked for an explicit account, the batch's sender, never as the
 * request's current user (0624).
 */
interface WorkingCopyAccessInterface {

  /**
   * The security floor for $operation ('view' or 'update') on the target.
   *
   * Never tunable: policy only narrows what this allows. Always asked for an
   * explicit account (the batch's owner), never the current user.
   */
  public function access(WorkingCopyTarget $target, AccountInterface $account, string $operation): AccessResultInterface;

  /**
   * Whether $account may draft this kind at all, before any one target: the
   * gate of the draft endpoints (plans/shared-drafts.md m2-4). Per target
   * access is still {@see access()}.
   */
  public function mayDraft(AccountInterface $account): bool;

  /**
   * Why nobody edits the target right now, for an account that {@see access()}
   * does not let update it: it is with a reviewer, say, and who sent it there.
   * NULL when it is only this account that may not, or when the account may not
   * even see it.
   */
  public function closed(WorkingCopyTarget $target, AccountInterface $account): ?WorkingCopyRefusal;

}
