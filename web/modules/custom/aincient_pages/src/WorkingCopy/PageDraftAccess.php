<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Drupal\aincient_core\WorkingCopy\Access\DraftPeople;
use Drupal\aincient_core\WorkingCopy\WorkingCopyAccessInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Who may draft a page (docs/shared-drafts.md).
 */
final class PageDraftAccess implements WorkingCopyAccessInterface {

  /**
   * The permission every Content studio route asks for.
   */
  public const PERMISSION = 'use aincient studio content';

  /**
   * The states in which a page is read-only for everybody (0654).
   */
  public const CLOSED = ['needs_review', 'archived'];

  public function __construct(
    private readonly PageDraftLifecycle $lifecycle,
    private readonly DraftPeople $people,
    private readonly DateFormatterInterface $dates,
  ) {}

  public function mayDraft(AccountInterface $account): bool {
    return $account->hasPermission(self::PERMISSION);
  }

  /**
   * The floor: the Content studio permission, then node access on the head.
   *
   * The head's `update` access carries the Drupal editorial read-only gate
   * (`_aincient_pages_editorial_access`): review and archived are read-only
   * in drafts too.
   */
  public function access(WorkingCopyTarget $target, AccountInterface $account, string $operation): AccessResultInterface {
    $permission = AccessResult::allowedIfHasPermission($account, self::PERMISSION);
    if (!$permission->isAllowed()) {
      return $permission;
    }
    if (!$this->lifecycle->isCanonical($target)) {
      return AccessResult::forbidden('That page does not exist.');
    }
    $head = $this->lifecycle->head($target);
    if ($head === NULL) {
      return AccessResult::forbidden('That page does not exist.');
    }
    return $head->access($operation === 'view' ? 'view' : 'update', $account, TRUE);
  }

  /**
   * A page with a reviewer, or archived, is read-only for everybody (0654): say
   * who did that, so that somebody still typing knows whom to ask.
   */
  public function closed(WorkingCopyTarget $target, AccountInterface $account): ?WorkingCopyRefusal {
    $head = $this->mayDraft($account) && $this->lifecycle->isCanonical($target) ? $this->lifecycle->head($target) : NULL;
    $state = $head !== NULL && $head->hasField('moderation_state') ? (string) $head->get('moderation_state')->value : '';
    if (!in_array($state, self::CLOSED, TRUE) || !$head instanceof RevisionLogInterface || !$head->access('view', $account)) {
      return NULL;
    }
    $uid = (int) $head->getRevisionUserId();
    $at = (int) $head->getRevisionCreationTime();
    $you = $uid === (int) $account->id();
    $name = $you ? 'You' : $this->people->displayName($uid);
    $when = $this->dates->format($at, 'custom', 'j M Y, H:i');
    return new WorkingCopyRefusal(
      $state,
      $state === 'archived'
        ? sprintf('%s archived this page (%s). It can be edited again once it is restored.', $you ? $name : ucfirst($name), $when)
        : sprintf('%s sent this page to review (%s). It can be edited again once it is approved or taken back to draft.', $you ? $name : ucfirst($name), $when),
      ['by' => $you ? NULL : $name, 'you' => $you, 'at' => $at],
    );
  }

}
