<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Access;

use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\user\UserInterface;

/**
 * May this sender do this now? The engine hears go, or refused with a reason,
 * and knows no users, roles or permissions itself.
 *
 * Asked twice. The front door ({@see \Drupal\aincient_core\WorkingCopy\Engine\DraftIntake})
 * asks one by one, before it stores a batch, about the login the request came
 * in by. {@see self::refusal()} asks all of it again under the document's lock, just
 * before the batch is applied, about the user as they are then: blocked or
 * deleted since, or allowed less.
 */
final class DraftGate {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly DraftGrants $grants,
    private readonly DraftPens $pens,
  ) {}

  /**
   * Why the batch is refused, or NULL to go on.
   *
   * @param array|null $channel
   *   The channel's row ({@see DraftChannels::get()}), or NULL when it is gone.
   * @param string $action
   *   The batch's kind, {@see DraftKind}.
   */
  public function refusal(WorkingCopyKind $type, WorkingCopyTarget $target, array $draft, ?array $channel, string $action): ?WorkingCopyRefusal {
    $owner = $channel === NULL ? NULL : $this->account($channel);
    if ($owner === NULL || $owner->isBlocked()) {
      return self::notAllowed();
    }
    $as = new DraftSender($owner);
    // Still allowed? As the batch's owner (S6).
    if (!$this->mayEdit($type, $target, $as)) {
      return self::mayNot($type, $target, $owner);
    }
    $sender = (string) $channel['kind'];
    // Only watching, or somebody else's pen is tied (0658)? Judged under the
    // page lock, which tying takes too, so nothing slips past.
    return $this->watching($draft, $as, $sender) ?? $this->actionRefusal($as, $sender, $action);
  }

  /**
   * What an account without edit access to the document is told.
   */
  public static function mayNot(WorkingCopyKind $type, WorkingCopyTarget $target, AccountInterface $account): WorkingCopyRefusal {
    return $type->access->closed($target, $account) ?? self::notAllowed();
  }

  public static function notAllowed(): WorkingCopyRefusal {
    return new WorkingCopyRefusal(WorkingCopyRefusal::NOT_ALLOWED, 'You may not edit this document.');
  }

  /**
   * Whether the sender may edit this document at all.
   */
  public function mayEdit(WorkingCopyKind $type, WorkingCopyTarget $target, DraftSender $sender): bool {
    return $type->access->access($target, $sender->account, 'update')->isAllowed();
  }

  /**
   * Why the sender may not write in this draft now, or NULL: it only watches,
   * or somebody else's pen is tied (0658).
   */
  public function watching(array $draft, DraftSender $sender, string $channelKind): ?WorkingCopyRefusal {
    return $this->pens->refusal($draft, $sender->id(), $channelKind);
  }

  /**
   * Why the sender may not do what goes beyond editing, or NULL.
   *
   * @param string $action
   *   {@see DraftKind}.
   */
  public function actionRefusal(DraftSender $sender, string $channelKind, string $action): ?WorkingCopyRefusal {
    if ($action === DraftKind::START_NEW && !$this->grants->mayStartNew($sender->account, $channelKind)) {
      return self::notGranted($action, $channelKind, $channelKind === DraftChannels::PERSON ? 'Starting a new draft needs the "Start new shared draft" permission.' : 'A machine may not start a new draft.');
    }
    if (in_array($action, [DraftKind::RECORD, DraftKind::UPDATE], TRUE) && !$this->grants->mayRecord($sender->account, $channelKind)) {
      return self::machineNotGranted($action, $action === DraftKind::RECORD ? 'record' : 'update the draft from what is saved');
    }
    if ($action === DraftKind::VERSION && $channelKind !== DraftChannels::PERSON) {
      return self::notGranted($action, $channelKind, 'Only a person can put an earlier version into the draft.');
    }
    return NULL;
  }

  /**
   * What a machine is told whose account may not save documents.
   *
   * @param string $does
   *   $action in words.
   */
  public static function machineNotGranted(string $action, string $does): WorkingCopyRefusal {
    return self::notGranted($action, DraftChannels::MACHINE, sprintf('This machine may not %s: an administrator must grant its account "Record shared drafts from machines".', $does));
  }

  private static function notGranted(string $action, string $channelKind, string $reason): WorkingCopyRefusal {
    return new WorkingCopyRefusal(WorkingCopyRefusal::NOT_GRANTED, $reason, ['action' => $action, 'agent' => $channelKind === DraftChannels::MACHINE]);
  }

  /**
   * The sender of a stored batch, whom {@see self::refusal()} let through.
   */
  public function senderOf(array $channel): DraftSender {
    return new DraftSender($this->account($channel) ?? throw new \LogicException('Ask refusal() first.'));
  }

  /**
   * Do $work with the sender as the current user.
   */
  public function as(DraftSender $sender, callable $work): mixed {
    $this->accountSwitcher->switchTo($sender->account);
    try {
      return $work();
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * Let $write save the document itself for a batch that was judged under the
   * page lock, as its sender.
   */
  public function saving(DraftSender $sender, callable $write): mixed {
    return $this->as($sender, fn() => $this->pens->judged($write));
  }

  /**
   * A change of the channel's sender was saved in the draft: its tied pen
   * stays tied for another full while. Under the document's lock.
   */
  public function wrote(array $draft, array $channel): void {
    $this->pens->wrote($draft, (int) $channel['uid'], (string) $channel['kind']);
  }

  private function account(array $channel): ?UserInterface {
    $account = $this->entityTypeManager->getStorage('user')->load((int) $channel['uid']);
    return $account instanceof UserInterface ? $account : NULL;
  }

}
