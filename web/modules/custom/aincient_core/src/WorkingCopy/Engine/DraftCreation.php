<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\Access\DraftGate;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKinds;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;

/**
 * Writes a document's first version, so that a draft can open on it (0633).
 *
 * An operation of its own, never part of a draft: the edits after it need a
 * saved version to build on. It is no batch, because a batch belongs to a draft
 * and this document has none; it takes the same lock.
 */
final class DraftCreation {

  public function __construct(
    private readonly DraftStore $store,
    private readonly WorkingCopyKinds $kinds,
    private readonly DraftGate $gate,
  ) {}

  /**
   * Write the first version of $target (canonical), unless it has one.
   *
   * It saves the document, as Record does. The caller has checked that the
   * sender may do that ({@see \Drupal\aincient_core\WorkingCopy\Access\DraftGrants::mayRecord()})
   * and may edit the document.
   *
   * @return array{created: bool, refusal: \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal|null}
   *   `created` FALSE with no refusal: it was there already.
   */
  public function create(WorkingCopyTarget $target, DraftSender $sender, string $channelKind): array {
    $type = $this->kinds->get($target->kind) ?? throw new \InvalidArgumentException('Nothing serves ' . $target->kind . '.');
    $transaction = $this->store->connection()->startTransaction();
    try {
      $this->store->hold($target);
      if ($type->lifecycle->written($target)) {
        $transaction->commitOrRelease();
        return ['created' => FALSE, 'refusal' => NULL];
      }
      $result = $this->gate->as($sender, fn() => $type->lifecycle->create($target, [
        'took_part' => $channelKind === DraftChannels::MACHINE ? [DraftStore::participant($sender->id(), $channelKind, '')] : [],
      ]));
      if (!$result->isRecorded()) {
        $transaction->rollBack();
        return ['created' => FALSE, 'refusal' => $result->refusal];
      }
      $transaction->commitOrRelease();
      return ['created' => TRUE, 'refusal' => NULL];
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

}
