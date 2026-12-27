<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\Access\DraftGate;
use Drupal\aincient_core\WorkingCopy\Access\DraftPeople;
use Drupal\aincient_core\WorkingCopy\WorkingCopyBase;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormatException;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKinds;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyMerge;
use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Component\Datetime\TimeInterface;
use Psr\Log\LoggerInterface;

/**
 * `process(page)`: judge every queued batch of one page (drawing frame 4).
 *
 * Takes the document's lock, picks the batches by arrival, and per batch, in its own savepoint: still allowed (checked as
 * the batch's owner, never as whoever runs this), still valid (the target's
 * grammar as it is now), the sender may write now (0658), fits with newer changes (a trial merge);
 * then saves the next version. Any "no" rejects the batch with a reason; a
 * batch that throws is rejected "internal error (logged)" on its own and the
 * rest go on (S9). Every outcome is written to the batch's own row, so each
 * sender reads its answer from there, whoever processed it (S1).
 *
 * Idempotent, and the only writer of outcomes: the push, a status check and
 * cron all call it (0624). No network or AI call runs inside the lock.
 */
final class DraftProcessor {

  /**
   * How many versions back a conflict reason looks for who changed a value.
   */
  private const CONFLICT_LOOKBACK = 50;

  public function __construct(
    private readonly DraftStore $store,
    private readonly DraftChannels $channels,
    private readonly WorkingCopyKinds $kinds,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
    private readonly DraftGate $gate,
    private readonly DraftPeople $people,
  ) {}

  /**
   * Process every queued batch of $target (canonical).
   *
   * @param bool $nowait
   *   Return at once when another request holds the document's lock.
   *
   * @return bool
   *   FALSE when the lock was busy and $nowait asked not to wait; TRUE
   *   otherwise (also when there was nothing to do).
   */
  public function process(WorkingCopyTarget $target, bool $nowait = FALSE): bool {
    $type = $this->kinds->get($target->kind) ?? throw new \InvalidArgumentException('Nothing serves ' . $target->kind . '.');
    $database = $this->store->connection();
    $transaction = $database->startTransaction();
    try {
      $held = $this->store->lock($target, $nowait);
      if ($held === FALSE) {
        $transaction->rollBack();
        return FALSE;
      }
      if ($held === NULL) {
        $transaction->commitOrRelease();
        return TRUE;
      }
      $active = $this->store->activeDraft($target);
      $ops = $this->pick($target);
      // The document as it is now, asked once per run (0628, m3-4, m3-6): a
      // deleted one ends its draft; a paused one only refuses its batches,
      // the draft is kept.
      $paused = FALSE;
      $unreadable = NULL;
      if ($active !== NULL && $ops !== []) {
        if ($type->lifecycle->gone($target, (string) $active['base'])) {
          $this->store->end((int) $active['id'], NULL, $type->lifecycle->explain(WorkingCopyLifecycleInterface::DELETED));
          $active = NULL;
        }
        else {
          $paused = $type->lifecycle->paused($target);
          try {
            $active = $this->store->upgrade($type, $active);
          }
          catch (WorkingCopyFormatException $e) {
            $unreadable = $e->refusal();
            $this->logger->error('Shared drafts: the draft of @document cannot be read: @message', ['@document' => $target->label(), '@message' => $e->getMessage(), 'exception' => $e->getPrevious() ?? $e]);
          }
        }
      }
      foreach ($ops as $op) {
        if ($active === NULL || (int) $op['draft'] !== (int) $active['id']) {
          $draft = $this->store->draft((int) $op['draft']);
          if ($op['kind'] === DraftKind::DELETED) {
            // The draft this batch would end has ended already.
            $this->finish($op, 'applied', [], NULL);
            continue;
          }
          $this->finish($op, 'rejected', ['batch' => $draft === NULL ? new WorkingCopyRefusal(WorkingCopyRefusal::REOPEN, 'That draft no longer exists.') : $this->people->locked($draft)], NULL);
          continue;
        }
        if ($paused && $op['kind'] !== DraftKind::DELETED) {
          $this->finish($op, 'rejected', ['batch' => new WorkingCopyRefusal(WorkingCopyRefusal::PAUSED, $type->lifecycle->explain(WorkingCopyLifecycleInterface::PAUSED))], NULL);
          continue;
        }
        // A deletion ends it and Start new sets it aside, unread; anything else
        // would have to read it.
        if ($unreadable !== NULL && !in_array($op['kind'], [DraftKind::DELETED, DraftKind::START_NEW], TRUE)) {
          $this->finish($op, 'rejected', ['batch' => $unreadable], NULL);
          continue;
        }
        // Waiting since before the site was updated.
        if ($op['kind'] === DraftKind::EDIT && $op['format'] !== $type->content->formats()->current()) {
          $this->finish($op, 'rejected', ['batch' => DraftIntake::otherFormat($type->content->formats()->current())], NULL);
          continue;
        }
        $savepoint = $database->startTransaction('aincient_op_' . $op['id']);
        try {
          [$outcome, $reasons, $version, $page] = $this->judge($type, $target, $active, $op) + [3 => NULL];
          $savepoint->commitOrRelease();
          unset($savepoint);
        }
        catch (\Throwable $e) {
          $savepoint->rollBack();
          unset($savepoint);
          $this->logger->error('Shared drafts: batch @op on @document threw: @message', [
            '@op' => $op['id'],
            '@document' => $target->label(),
            '@message' => $e->getMessage(),
            'exception' => $e,
          ]);
          [$outcome, $reasons, $version, $page] = ['rejected', ['batch' => self::internal()], NULL, NULL];
        }
        $this->finish($op, $outcome, $reasons, $version, $page);
        // Start new, Record and a deletion change the draft row itself:
        // read it again, so the next batch is judged on what is stored.
        $active = $this->store->draft((int) $active['id']);
        if ($active === NULL || $active['state'] !== 'active') {
          $active = NULL;
        }
      }
      $transaction->commitOrRelease();
      return TRUE;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * A document (every variant) or one variant was deleted (m3-4): put a
   * "deleted" batch in the pool of each active draft it had, then process
   * those without waiting. Called from the deletion's own
   * transaction, so a delete that rolls back takes the batches with it; a
   * document busy now is finished by its holder, a status call or cron.
   *
   * @param string|null $variant
   *   The deleted variant, or NULL for all of them.
   */
  public function deleted(string $kind, string $name, ?string $variant = NULL): void {
    // Never fail the deletion over its drafts: in a savepoint, so a database
    // error cannot abort the deleting transaction either. Processing's own
    // gone() check, and cron's cleanup, still end the drafts.
    $savepoint = $this->store->connection()->startTransaction();
    try {
      $targets = $this->store->queueDeleted($kind, $name, $variant);
      $savepoint->commitOrRelease();
    }
    catch (\Throwable $e) {
      $savepoint->rollBack();
      $this->logger->error('Shared drafts: queueing the end of deleted @document failed; left to processing and cron: @message', [
        '@document' => "$kind $name (" . ($variant ?? 'all') . ')',
        '@message' => $e->getMessage(),
        'exception' => $e,
      ]);
      return;
    }
    foreach ($targets as $target) {
      try {
        $this->process($target, TRUE);
      }
      catch (\Throwable $e) {
        // Queued, so not lost; never break the deletion over it.
        $this->logger->error('Shared drafts: ending the drafts of deleted @document failed; left to cron: @message', [
          '@document' => $target->label(),
          '@message' => $e->getMessage(),
          'exception' => $e,
        ]);
      }
    }
  }

  /**
   * The queued batches of every draft of the document, in the order to judge.
   *
   * @return list<array>
   */
  private function pick(WorkingCopyTarget $target): array {
    $ops = $this->store->queued($target);
    // A channel's own batches go in its seq order (the front door lets only
    // one in at a time; this keeps the order even if two slipped in).
    $slots = [];
    foreach ($ops as $i => $op) {
      $slots[$op['channel']][] = $i;
    }
    foreach ($slots as $positions) {
      $own = array_map(static fn(int $i): array => $ops[$i], $positions);
      usort($own, static fn(array $a, array $b): int => (int) $a['seq'] <=> (int) $b['seq']);
      foreach ($positions as $k => $i) {
        $ops[$i] = $own[$k];
      }
    }
    // A deletion goes first: nothing queued can still land on a page that
    // is gone (S7).
    $deleted = array_values(array_filter($ops, static fn(array $op): bool => $op['kind'] === DraftKind::DELETED));
    $ops = array_values(array_filter($ops, static fn(array $op): bool => $op['kind'] !== DraftKind::DELETED));
    return [...$deleted, ...$ops];
  }

  /**
   * Judge one batch on the active draft, as its owner.
   *
   * @return array{0: string, 1: array<int|string, \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal>, 2: int|null, 3?: string}
   *   The outcome (applied, adjusted, merged, rejected), the reasons by change index
   *   (or 'batch'), the new version when one was saved; for a Record that went
   *   through, the fingerprint of the page version that holds the draft.
   */
  private function judge(WorkingCopyKind $type, WorkingCopyTarget $target, array $draft, array $op): array {
    if ($op['kind'] === DraftKind::DELETED) {
      $this->store->end((int) $draft['id'], NULL, $type->lifecycle->explain(WorkingCopyLifecycleInterface::DELETED));
      return ['applied', [], NULL];
    }
    $channel = $this->channels->get((string) $op['channel']);
    // The access layer decides, as the batch's sender: go, or why not.
    $refusal = $this->gate->refusal($type, $target, $draft, $channel, (string) $op['kind']);
    if ($refusal !== NULL) {
      return ['rejected', ['batch' => $refusal], NULL];
    }
    $payload = json_decode((string) $op['changes'], TRUE, 512, JSON_THROW_ON_ERROR);
    return match ($op['kind']) {
      DraftKind::EDIT => $this->edit($type, $target, $draft, $op, $channel),
      DraftKind::START_NEW => $this->startNew($draft, $channel, is_array($payload) ? $payload : []),
      DraftKind::RECORD => $this->record($type, $target, $draft, $channel, is_array($payload) ? $payload : []),
      DraftKind::UPDATE => $this->updateFromPage($type, $target, $draft),
      DraftKind::VERSION => $this->fromVersion($type, $target, $draft, $channel, $payload[0] ?? []),
      default => ['rejected', ['batch' => new WorkingCopyRefusal(WorkingCopyRefusal::MALFORMED, 'Unknown kind of batch.')], NULL],
    };
  }

  /**
   * An edit batch: still valid, fits with newer changes, save.
   *
   * @return array{0: string, 1: array<int|string, \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal>, 2: int|null}
   */
  private function edit(WorkingCopyKind $type, WorkingCopyTarget $target, array $draft, array $op, array $channel): array {
    $draftId = (int) $draft['id'];
    $head = (int) $draft['version'];
    $baseVersion = (int) $op['base_version'];
    $base = $this->store->document($draftId, $baseVersion);
    $current = $this->store->document($draftId, $head);
    if ($base === NULL || $current === NULL) {
      return ['rejected', ['batch' => DraftIntake::versionGone($baseVersion)], NULL];
    }
    $changes = json_decode((string) $op['changes'], TRUE, 512, JSON_THROW_ON_ERROR);

    [$outcome, $reasons, $document] = $this->gate->as($this->gate->senderOf($channel), fn(): array => $this->fit($type, $target, $draftId, $baseVersion, $head, $base, $current, $changes, $channel['kind'] === DraftChannels::MACHINE));
    if ($outcome === 'rejected') {
      return ['rejected', $reasons, NULL];
    }
    $version = $this->store->save($draftId, $head, $document);
    $named = $type->content->named($changes, $base, $current, $document);
    if ($named !== $changes) {
      $this->store->keepAs((int) $op['id'], $named);
    }
    $this->gate->wrote($draft, $channel);
    return [$outcome, [], $version];
  }

  /**
   * The document $changes make of the draft's latest version, as their sender.
   *
   * @return array{0: string, 1: array<int|string, \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal>, 2: array}
   *   The outcome, why it was rejected, the document.
   */
  private function fit(WorkingCopyKind $type, WorkingCopyTarget $target, int $draftId, int $baseVersion, int $head, array $base, array $current, array $changes, bool $machine): array {
    // Still valid? The target's grammar as it is now.
    $applied = $type->content->apply($target, $base, $changes, $machine);
    if ($applied->refused !== []) {
      return ['rejected', $applied->refused, []];
    }
    // Applied on the latest version: exactly as the ops said, or adjusted
    // (an id made up, a value clamped) so the sender must fetch again.
    $outcome = $applied->exact ? 'applied' : 'adjusted';
    $document = $applied->document;
    if ($baseVersion !== $head) {
      // Fits with newer changes? A trial merge onto the current version.
      [$patch, $conflicts] = WorkingCopyMerge::merge($base, $applied->document, $current, $type->content);
      if ($conflicts !== []) {
        return ['rejected', $this->conflictReasons($type, $target, $draftId, $baseVersion, $head, $base, $current, $changes, $machine, $conflicts), []];
      }
      $document = WorkingCopyPatch::apply($current, $patch);
      // Fits the grammar? Compared by path, not as JSON: a merged-in key
      // lands last in its object while validate() writes a fixed order,
      // which is no difference. Saved as validate() writes it.
      $clamped = $type->content->validate($target, $document, $current);
      if (WorkingCopyPatch::diff($clamped, $document) !== []) {
        return ['rejected', ['batch' => new WorkingCopyRefusal(WorkingCopyRefusal::MISFIT, sprintf('Does not fit with the changes made since version %d.', $baseVersion), ['since' => $baseVersion])], []];
      }
      $document = $clamped;
      $outcome = 'merged';
    }
    return [$outcome, [], $document];
  }

  /**
   * Start new (0626): lock the active draft; its batches still queued and
   * any sent later are rejected "Locked by <name>, <time>" (+ the reason).
   * The next open() starts a new draft from the page.
   *
   * @return array{0: string, 1: array<int|string, \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal>, 2: int|null}
   */
  private function startNew(array $draft, array $channel, array $payload): array {
    $reason = is_string($payload['reason'] ?? NULL) ? trim($payload['reason']) : '';
    $this->store->end((int) $draft['id'], (int) $channel['uid'], $reason);
    return ['applied', [], NULL];
  }

  /**
   * What a Record of the draft would write now, and onto which saved version:
   * the draft itself, or, when the page was saved outside shared drafts since
   * the draft's base, its changes merged onto the page as it is now.
   *
   * @return array{head: array, document: array, page: WorkingCopyBase, borrowed: list<array{path: string, value: mixed}>}|WorkingCopyRefusal
   */
  public function plan(WorkingCopyTarget $target, array $draft): array|WorkingCopyRefusal {
    $type = $this->kinds->get($target->kind);
    $head = $this->store->document((int) $draft['id'], (int) $draft['version']);
    $base = $this->store->baseDocument($draft);
    if ($type === NULL || $head === NULL || $base === NULL) {
      return self::noBase();
    }
    $page = $type->lifecycle->loadBase($target);
    if ($page->fingerprint === (string) $draft['base']) {
      return ['head' => $head, 'document' => $head, 'page' => $page, 'borrowed' => []];
    }
    [$base, $borrowed] = $page->under($base, $head);
    [$patch, $conflicts] = WorkingCopyMerge::merge($base, $head, $page->document, $type->content);
    if ($conflicts !== []) {
      $path = (string) $conflicts[0]['p'];
      return new WorkingCopyRefusal(WorkingCopyRefusal::UPDATE_FIRST, sprintf("It was saved outside shared drafts since this draft's base, and both changed %s. Update the draft from what is saved first (the saved values win), then Record again.", $path), ['path' => $path] + array_filter(['field' => $type->content->fieldName($head, $path)]));
    }
    // Fits the grammar? As for an edit: a merge the page's rules would
    // change (a second section with the same anchor, a list over its
    // limit) is not written clamped behind the drafter's back.
    $merged = WorkingCopyPatch::apply($page->document, $patch);
    $document = $type->content->validate($target, $merged);
    if (WorkingCopyPatch::diff($document, $merged) !== []) {
      return new WorkingCopyRefusal(WorkingCopyRefusal::UPDATE_FIRST, 'Does not fit with what was saved outside shared drafts. Update the draft from what is saved first, then Record again.');
    }
    return ['head' => $head, 'document' => $document, 'page' => $page, 'borrowed' => $borrowed];
  }

  /**
   * Record (0626, D-05): save the draft as the page's next draft revision,
   * never publish. When the page was saved outside shared drafts since the
   * draft's base, the draft's changes are merged onto the page as it is now
   * ({@see plan()}); a value both changed rejects the Record, and "update
   * from page" is the way past it (0631). On success the draft's base moves
   * to the new revision and the draft goes on: when the written page holds
   * more than the draft did (outside edits merged in), that becomes the
   * draft's next version, so a later Record never writes them away.
   *
   * @param array{shown?: array{version: int, page: string}} $payload
   *   `shown`: the versions somebody was shown before they said yes (0653). Only
   *   those are saved.
   *
   * @return array{0: string, 1: array<int|string, \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal>, 2: int|null}
   */
  private function record(WorkingCopyKind $type, WorkingCopyTarget $target, array $draft, array $channel, array $payload): array {
    $plan = $this->plan($target, $draft);
    if ($plan instanceof WorkingCopyRefusal) {
      return ['rejected', ['batch' => $plan], NULL];
    }
    ['head' => $head, 'document' => $document, 'page' => $page, 'borrowed' => $borrowed] = $plan;
    $shown = $payload['shown'] ?? NULL;
    if ($shown !== NULL && ($shown['version'] !== (int) $draft['version'] || $shown['page'] !== $page->fingerprint)) {
      return ['rejected', ['batch' => new WorkingCopyRefusal(WorkingCopyRefusal::NOT_AS_SHOWN, 'It was changed since you looked at the list. Look at it again.')], NULL];
    }
    if (WorkingCopyPatch::diff($page->document, $document) === []) {
      // Nothing of the draft's own to write: the page already says it. The
      // base still moves, so the draft follows what the page holds now.
      return [...$this->recorded($draft, $this->follow($target, $draft, $page->fingerprint, $page->document, $head)), $page->fingerprint];
    }
    $tookPart = $this->store->tookPart($draft);
    if ($channel['kind'] === DraftChannels::MACHINE) {
      // The version is saved in its account's name: say that an agent did it.
      $tookPart[] = DraftStore::participant((int) $channel['uid'], (string) $channel['kind'], (string) $channel['type']);
    }
    $recorded = $this->gate->saving($this->gate->senderOf($channel), fn() => $type->lifecycle->record($target, $document, $page->fingerprint, [
      'machine' => $channel['kind'] === DraftChannels::MACHINE,
      'took_part' => $tookPart,
      'shown' => $shown !== NULL,
      'edits' => $this->store->editsWithMachines($draft),
    ]));
    if (!$recorded->isRecorded()) {
      return ['rejected', ['batch' => $recorded->refusal], NULL];
    }
    [$outcome, , $version] = $this->recorded($draft, $this->follow($target, $draft, $recorded->base->fingerprint, $recorded->base->document, $head));
    return [$outcome, $borrowed === [] ? [] : ['borrowed' => $borrowed], $version, $recorded->base->fingerprint];
  }

  /**
   * Remember up to which version the page holds the draft.
   */
  private function recorded(array $draft, array $result): array {
    $this->store->setRecorded((int) $draft['id'], $result[2] ?? (int) $draft['version']);
    return $result;
  }

  /**
   * Update from page (0631): merge the page's current revision into the
   * draft; where both changed a value, the page's value wins and the draft's
   * is listed as dropped. The base moves, so a Record then goes through.
   *
   * @return array{0: string, 1: array<int|string, mixed>, 2: int|null}
   */
  private function updateFromPage(WorkingCopyKind $type, WorkingCopyTarget $target, array $draft): array {
    $draftId = (int) $draft['id'];
    $head = $this->store->document($draftId, (int) $draft['version']);
    $base = $this->store->baseDocument($draft);
    if ($head === NULL || $base === NULL) {
      return ['rejected', ['batch' => self::noBase()], NULL];
    }
    $page = $type->lifecycle->loadBase($target);
    if ($page->fingerprint === (string) $draft['base']) {
      return ['applied', [], NULL];
    }
    [$base, $borrowed] = $page->under($base, $head);
    // The merge keeps the page's value at every conflict ("theirs") and
    // lists the draft's, which is what is dropped.
    [$patch, $conflicts] = WorkingCopyMerge::merge($base, $head, $page->document, $type->content);
    $merged = WorkingCopyPatch::apply($page->document, $patch);
    $document = $type->content->validate($target, $merged);
    $dropped = array_map(static fn(array $c): array => ['path' => (string) $c['p']] + (array_key_exists('mine', $c) ? ['value' => $c['mine']] : []), $conflicts);
    // What the page's rules changed of the draft's own values is dropped too
    // (0631: the answer lists every draft value dropped). A value the page
    // itself holds is the page's, not the draft's.
    $pageFlat = WorkingCopyPatch::flatten($page->document);
    foreach (WorkingCopyPatch::diff($merged, $document) as $change) {
      $path = (string) $change['p'];
      if (array_key_exists('b', $change) && !(array_key_exists($path, $pageFlat) && WorkingCopyPatch::same($pageFlat[$path], $change['b']))) {
        $dropped[] = ['path' => $path, 'value' => $change['b']];
      }
    }
    $followed = $this->follow($target, $draft, $page->fingerprint, $page->document, $head, $document);
    if (WorkingCopyPatch::diff($page->document, $document) === []) {
      // Nothing of the draft's own is left: nobody has unrecorded work in it.
      $this->recorded($draft, $followed);
    }
    [$outcome, , $version] = $followed;
    return [$outcome, array_filter(['dropped' => $dropped, 'borrowed' => $borrowed]), $version];
  }

  /**
   * Put an earlier saved version into the draft (0675), over what the draft
   * holds: only when nobody changed the draft since the sender looked at what
   * that does to it. What the document's rules do not take any more is listed.
   *
   * @param array{from?: int, seen?: int} $payload
   *
   * @return array{0: string, 1: array<int|string, mixed>, 2: int|null}
   */
  private function fromVersion(WorkingCopyKind $type, WorkingCopyTarget $target, array $draft, array $channel, array $payload): array {
    $head = (int) $draft['version'];
    if (($payload['seen'] ?? 0) !== $head) {
      return ['rejected', ['batch' => new WorkingCopyRefusal(WorkingCopyRefusal::NOT_AS_SHOWN, 'It was changed since you looked at the list. Look at it again.')], NULL];
    }
    $current = $this->store->document((int) $draft['id'], $head);
    $found = $current === NULL ? NULL : $this->gate->as($this->gate->senderOf($channel), fn(): ?array => self::earlier($type, $target, (int) ($payload['from'] ?? 0), $current));
    if ($found === NULL) {
      return ['rejected', ['batch' => self::noVersion()], NULL];
    }
    if (WorkingCopyPatch::diff($current, $found['document']) === []) {
      return ['applied', array_filter(['dropped' => $found['dropped']]), NULL];
    }
    $version = $this->store->save((int) $draft['id'], $head, $found['document']);
    $this->gate->wrote($draft, $channel);
    return ['merged', array_filter(['dropped' => $found['dropped']]), $version];
  }

  /**
   * An earlier saved version as a draft holding $current would take it, and
   * which of its values the document's rules do not take any more; NULL when
   * there is no such version, or the current user may not see it.
   *
   * @return array{document: array, dropped: list<array{path: string, value?: mixed}>}|null
   */
  public static function earlier(WorkingCopyKind $type, WorkingCopyTarget $target, int $from, array $current): ?array {
    $version = $type->lifecycle->version($target, $from, $current);
    if ($version === NULL) {
      return NULL;
    }
    $document = $type->content->validate($target, $version, $current);
    $dropped = [];
    foreach (WorkingCopyPatch::diff($version, $document) as $change) {
      if (array_key_exists('b', $change) && !in_array($change['b'], [NULL, '', []], TRUE)) {
        $dropped[] = ['path' => (string) $change['p'], 'value' => $change['b']];
      }
    }
    return ['document' => $document, 'dropped' => $dropped];
  }

  public static function noVersion(): WorkingCopyRefusal {
    return new WorkingCopyRefusal(WorkingCopyRefusal::MISSING, 'That version is no longer kept.');
  }

  /**
   * Move the draft's base to $fingerprint ($baseDocument) and make $document
   * (default: the base document) its next version when it differs from the
   * head.
   *
   * @return array{0: string, 1: array, 2: int|null}
   *   'applied' when the draft's document did not change, else 'merged'
   *   with the new version (the sender must fetch the draft again).
   */
  private function follow(WorkingCopyTarget $target, array $draft, string $fingerprint, array $baseDocument, array $head, ?array $document = NULL): array {
    $draftId = (int) $draft['id'];
    $this->store->moveBase($draftId, $fingerprint, $baseDocument);
    $document ??= $baseDocument;
    if (WorkingCopyPatch::diff($head, $document) === []) {
      return ['applied', [], NULL];
    }
    return ['merged', [], $this->store->save($draftId, (int) $draft['version'], $document)];
  }

  private static function noBase(): WorkingCopyRefusal {
    return new WorkingCopyRefusal(WorkingCopyRefusal::NO_BASE, 'What this draft started from is no longer kept, so it cannot be compared with what is saved. Start a new draft.');
  }

  private static function internal(): WorkingCopyRefusal {
    return new WorkingCopyRefusal(WorkingCopyRefusal::INTERNAL, 'Internal error (logged).');
  }

  /**
   * Which changes of a batch clash with newer ones, by change index, so the
   * sender can send the others again; ['batch' => why] when that cannot be
   * told change by change.
   *
   * @return array<int|string, \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal>
   */
  private function conflictReasons(WorkingCopyKind $type, WorkingCopyTarget $target, int $draft, int $from, int $head, array $base, array $current, array $changes, bool $machine, array $conflicts): array {
    $history = $this->changesSince($draft, $from, $head);
    $reasons = [];
    if (count($changes) > 1) {
      $work = $base;
      // Each try costs an apply and a merge under the document's lock. So whole runs
      // are tried, and only one that clashes is halved: a few clashes in a big
      // batch take a few tries each, not one for every change.
      $runs = [array_values($changes)];
      while ($runs !== []) {
        // Keys are the changes' places in the batch.
        $run = array_shift($runs);
        $tried = $type->content->apply($target, $work, array_values($run), $machine);
        $clash = $tried->refused === [] ? WorkingCopyMerge::merge($base, $tried->document, $current, $type->content)[1] : [];
        if ($tried->refused === [] && $clash === []) {
          $work = $tried->document;
        }
        elseif (count($run) > 1) {
          array_unshift($runs, ...array_chunk($run, intdiv(count($run) + 1, 2), TRUE));
        }
        else {
          // A refused one needed a change that is left out.
          $reasons[array_key_first($run)] = $clash === [] ? reset($tried->refused) : $this->conflictReason($draft, $from, $clash, $history);
        }
      }
    }
    return $reasons !== [] ? $reasons : [count($changes) === 1 ? 0 : 'batch' => $this->conflictReason($draft, $from, $conflicts, $history)];
  }

  /**
   * Who changed the first conflicting value, and in which version: "Anna
   * changed this in version 13 (sections/@hero/props/heading)."
   *
   * Facts: `path`, and `by` and `version` when they can be told.
   */
  private function conflictReason(int $draft, int $base, array $conflicts, array $history): WorkingCopyRefusal {
    $path = (string) $conflicts[0]['p'];
    foreach ($history as $v => $paths) {
      foreach ($paths as $p) {
        if ($p === $path || str_starts_with($p, $path . '/') || str_starts_with($path, $p . '/')) {
          $by = $this->author($draft, $v);
          return new WorkingCopyRefusal(WorkingCopyRefusal::CONFLICT, sprintf('%s changed this in version %d (%s).', $by, $v, $path), ['path' => $path, 'by' => $by, 'version' => $v]);
        }
      }
    }
    return new WorkingCopyRefusal(WorkingCopyRefusal::CONFLICT, sprintf('Conflicts with a change made since version %d (%s).', $base, $path), ['path' => $path]);
  }

  /**
   * The paths each version after $base changed, oldest first.
   *
   * Read under the document's lock, once for a batch: only the latest versions, so
   * one typed long ago cannot make the lock wait on thousands of documents.
   *
   * @return array<int, list<string>>
   */
  private function changesSince(int $draft, int $base, int $head): array {
    $from = max($base, $head - self::CONFLICT_LOOKBACK);
    $previous = $this->store->document($draft, $from);
    $out = [];
    for ($v = $from + 1; $v <= $head && $previous !== NULL; $v++) {
      $document = $this->store->document($draft, $v);
      if ($document === NULL) {
        break;
      }
      $out[$v] = array_map(static fn(array $change): string => (string) $change['p'], WorkingCopyPatch::diff($previous, $document));
      $previous = $document;
    }
    return $out;
  }

  /**
   * The name of whoever's batch made version $version.
   */
  private function author(int $draft, int $version): string {
    $uid = $this->store->connection()->query(
      'SELECT c.[uid] FROM {aincient_op} o INNER JOIN {aincient_channel} c ON c.[id] = o.[channel] WHERE o.[draft] = :draft AND o.[result_version] = :v',
      [':draft' => $draft, ':v' => $version],
    )->fetchField();
    return $this->people->displayName((int) $uid);
  }

  /**
   * Write a batch's outcome to its own row.
   *
   * @param array<int|string, mixed> $reasons
   *   Why it was rejected, by change index or 'batch'
   *   ({@see \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal}); for an update
   *   from page, 'dropped'.
   * @param string|null $page
   *   The fingerprint of the page version a Record saved.
   */
  private function finish(array $op, string $outcome, array $reasons, ?int $version, ?string $page = NULL): void {
    // Reasons quote names and page text: never let one that cannot be encoded
    // throw here, outside the batch's savepoint (it would roll back the run
    // and wedge the page on this batch).
    $encoded = $reasons === [] ? FALSE : json_encode($reasons, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    if ($reasons !== [] && $encoded === FALSE) {
      $encoded = json_encode(['batch' => self::internal()], JSON_THROW_ON_ERROR);
    }
    $this->store->connection()->update('aincient_op')
      ->fields([
        'state' => 'done',
        'outcome' => $outcome,
        'reason' => $reasons === [] ? NULL : $encoded,
        'result_version' => $version,
        'result_page' => $page,
        'finished' => $this->time->getCurrentTime(),
      ])
      ->condition('id', (int) $op['id'])
      ->condition('state', 'queued')
      ->execute();
  }

}
