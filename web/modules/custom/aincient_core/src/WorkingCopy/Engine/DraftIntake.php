<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\Access\DraftGate;
use Drupal\aincient_core\WorkingCopy\Access\DraftPeople;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKinds;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Flood\FloodInterface;

/**
 * The front door (docs/shared-drafts.md, drawing frame 2).
 *
 * Checks a batch before anything is stored, in this order: authenticated and
 * the channel is yours; not too often; sent before (a resend is answered as
 * the first time, the same number with other changes is refused); the page
 * exists and you may edit it; the draft is the page's and not locked; you do
 * not only watch it; well
 * formed; not too big; the channel's number rises and it has no batch still
 * waiting. Any "no" answers 400 · 403 · 404 · 409 · 429 with a reason and
 * stores nothing; 503 means "this channel's other request is in the front
 * door right now: send this same batch again". A "yes" stores the batch queued; processing judges it.
 *
 * The front door only refuses what can be told now; processing checks again
 * under the document's lock (access, the draft's state, validity), so nothing here
 * is trusted for having passed.
 */
final class DraftIntake {

  public const FLOOD_EVENT = 'aincient_core.shared_drafts.batch';

  public function __construct(
    private readonly Connection $database,
    private readonly DraftChannels $channels,
    private readonly DraftStore $store,
    private readonly WorkingCopyKinds $kinds,
    private readonly DraftPolicy $policy,
    private readonly FloodInterface $flood,
    private readonly TimeInterface $time,
    private readonly DraftGate $gate,
    private readonly DraftPeople $people,
  ) {}

  /**
   * Check a batch and store it, or refuse it.
   *
   * @param \Drupal\aincient_core\WorkingCopy\Access\DraftSender $sender
   *   Whoever the request authenticated as, by any login method.
   * @param array $batch
   *   As the client sent it: `channel` (string), `seq` (int, rising), `draft`
   *   (int, the active draft the client edits), `base_version` (int, the
   *   draft version the changes were typed on), `format` (string, the format
   *   they are in, as open gave it), `changes` (list of the target's ops). `kind` ({@see DraftKind::CLIENT}, default edit): the
   *   other kinds carry no changes, no base_version and no format; Start new may carry
   *   a `reason`.
   */
  public function accept(DraftSender $sender, WorkingCopyTarget $target, array $batch): IntakeAnswer {
    // PostgreSQL has no U+0000 in a text: one pasted along would be stored,
    // and break every look at the draft after it.
    $batch = self::withoutNul($batch);

    // 1. Authenticated, and the channel is yours.
    if ($sender->id() === 0) {
      return self::no(403, WorkingCopyRefusal::SIGNED_OUT, 'Sign in to edit drafts.');
    }
    $channelId = $batch['channel'] ?? NULL;
    if (!is_string($channelId) || !$this->channels->belongsTo($channelId, $sender->id())) {
      return self::no(403, WorkingCopyRefusal::CHANNEL, 'That channel is not yours. Open a channel first.');
    }
    $seq = $batch['seq'] ?? NULL;
    if (!is_int($seq) || $seq < 1) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'seq must be a positive whole number.');
    }

    // 2. Not too often. Every request counts, resends too.
    $perMinute = $this->policy->perMinute();
    if (!$this->flood->isAllowed(self::FLOOD_EVENT, $perMinute, 60, $channelId)) {
      return self::no(429, WorkingCopyRefusal::RATE, sprintf('Too many batches: at most %d a minute per channel.', $perMinute), ['limit' => $perMinute, 'seconds' => 60]);
    }
    $this->flood->register(self::FLOOD_EVENT, 60, $channelId);

    // 3. Sent before? Answer as the first time.
    $hash = self::hash($batch);
    $seen = $this->seen($channelId, $seq, $hash);
    if ($seen !== NULL) {
      return $seen;
    }

    // 4. The page exists, and you may edit it.
    $type = $this->kinds->get($target->kind);
    $canonical = $type?->lifecycle->canonical($target);
    if ($type !== NULL && $canonical === NULL && $type->lifecycle->paused($target)) {
      // Paused (0628): the document is there and the draft is kept, so say so
      // to whoever may edit it.
      $source = $type->lifecycle->accessWhilePaused($target);
      return $source !== NULL && $this->gate->mayEdit($type, $source, $sender)
        ? self::no(409, WorkingCopyRefusal::PAUSED, $type->lifecycle->explain(WorkingCopyLifecycleInterface::PAUSED))
        : IntakeAnswer::refused(403, DraftGate::notAllowed());
    }
    if ($type === NULL || $canonical === NULL) {
      return self::no(404, WorkingCopyRefusal::MISSING, 'No such document.');
    }
    if (!$this->gate->mayEdit($type, $canonical, $sender)) {
      return IntakeAnswer::refused(403, DraftGate::mayNot($type, $canonical, $sender->account));
    }

    // 5. The draft is this page's, and not locked.
    $draftId = $batch['draft'] ?? NULL;
    $draft = is_int($draftId) ? $this->store->draft($draftId) : NULL;
    if ($draft === NULL || !$this->store->isOf($draft, $canonical)) {
      return self::no(404, WorkingCopyRefusal::REOPEN, 'No such draft of this document. Open it again.');
    }
    if ($draft['state'] !== 'active') {
      return IntakeAnswer::refused(409, $this->people->locked($draft));
    }

    // Only watching, or somebody else's pen is tied (0658).
    $watching = $this->gate->watching($draft, $sender, (string) ($this->channels->get($channelId)['kind'] ?? DraftChannels::MACHINE));
    if ($watching !== NULL) {
      return IntakeAnswer::refused(409, $watching);
    }

    // 6. Well formed, and the kind is yours to send.
    $kind = $batch['kind'] ?? DraftKind::EDIT;
    if (!is_string($kind) || !in_array($kind, DraftKind::CLIENT, TRUE)) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, sprintf('kind is one of: %s.', implode(', ', DraftKind::CLIENT)));
    }
    if ($kind !== DraftKind::EDIT) {
      return $this->acceptAction($sender, $kind, $channelId, $seq, $hash, $draft, $batch, $canonical);
    }
    // Changes name fields and shapes of one format (0649).
    $format = $type->content->formats()->current();
    if (!is_string($batch['format'] ?? NULL)) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, sprintf('format must name the format of the changes, as open gave it (now "%s").', $format));
    }
    if ($batch['format'] !== $format) {
      return IntakeAnswer::refused(409, self::otherFormat($format));
    }
    $changes = $batch['changes'] ?? NULL;
    if (!is_array($changes) || $changes === [] || !array_is_list($changes)) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, 'changes must be a non-empty list.');
    }
    foreach ($changes as $i => $change) {
      if (!is_array($change) || !is_string($change['op'] ?? NULL) || $change['op'] === '') {
        return self::no(400, WorkingCopyRefusal::MALFORMED, sprintf('Change %d has no op.', $i));
      }
    }
    $base = $batch['base_version'] ?? NULL;
    if (!is_int($base) || $base < 1 || $base > (int) $draft['version']) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, sprintf('base_version must be a version of the draft (1 to %d).', (int) $draft['version']));
    }
    if (!$this->store->hasVersion((int) $draft['id'], $base)) {
      return IntakeAnswer::refused(409, self::versionGone($base));
    }

    // 7. Not too big.
    $maxChanges = $this->policy->maxChanges();
    if (count($changes) > $maxChanges) {
      return self::no(400, WorkingCopyRefusal::MALFORMED, sprintf('Too many changes in one batch: at most %d.', $maxChanges));
    }
    $maxBytes = $this->policy->maxChangeBytes();
    foreach ($changes as $i => $change) {
      if (strlen(json_encode($change, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > $maxBytes) {
        return self::no(400, WorkingCopyRefusal::TOO_BIG, sprintf('Change %d is too big: at most %d KB.', $i, intdiv($maxBytes, 1024)), ['change' => $i, 'kb' => intdiv($maxBytes, 1024)]);
      }
    }

    return $this->storeLocked($channelId, $seq, $hash, $draft, $base, $changes, $canonical, DraftKind::EDIT);
  }

  /**
   * Checks 6–7 for the kinds that are not edits, then check 8.
   */
  private function acceptAction(DraftSender $sender, string $kind, string $channelId, int $seq, string $hash, array $draft, array $batch, WorkingCopyTarget $canonical): IntakeAnswer {
    $channelKind = (string) ($this->channels->get($channelId)['kind'] ?? DraftChannels::MACHINE);
    $refusal = $this->gate->actionRefusal($sender, $channelKind, $kind);
    if ($refusal !== NULL) {
      return IntakeAnswer::refused(403, $refusal);
    }
    $payload = [];
    if ($kind === DraftKind::START_NEW) {
      $reason = $batch['reason'] ?? '';
      if (!is_string($reason) || mb_strlen($reason) > 255 || preg_match('//u', $reason) !== 1) {
        return self::no(400, WorkingCopyRefusal::MALFORMED, 'reason is optional text of at most 255 characters.');
      }
      if (trim($reason) !== '') {
        $payload['reason'] = trim($reason);
      }
    }
    if ($kind === DraftKind::VERSION) {
      ['from' => $from, 'seen' => $seen] = $batch + ['from' => NULL, 'seen' => NULL];
      if (!is_int($from) || $from < 1 || !is_int($seen)) {
        return self::no(400, WorkingCopyRefusal::MALFORMED, 'from names the saved version, and seen the version of the draft that was looked at.');
      }
      $payload = [['op' => DraftKind::VERSION, 'from' => $from, 'seen' => $seen]];
    }
    if ($kind === DraftKind::RECORD && isset($batch['shown'])) {
      $shown = $batch['shown'];
      if (!is_array($shown) || !is_int($shown['version'] ?? NULL) || !is_string($shown['page'] ?? NULL)) {
        return self::no(400, WorkingCopyRefusal::MALFORMED, 'shown is optional, and names the two versions that were looked at.');
      }
      $payload['shown'] = ['version' => $shown['version'], 'page' => $shown['page']];
    }
    return $this->storeLocked($channelId, $seq, $hash, $draft, (int) $draft['version'], $payload, $canonical, $kind);
  }

  /**
   * Check 8 and the insert, in a transaction of its own.
   */
  private function storeLocked(string $channelId, int $seq, string $hash, array $draft, int $base, array $changes, WorkingCopyTarget $canonical, string $kind): IntakeAnswer {
    // 8. The number rises, and one batch at a time. Checked and stored
    // under the channel's row lock, so two requests of one channel can never
    // both pass (a second one in flight is refused, not queued behind).
    $transaction = $this->database->startTransaction();
    try {
      $answer = $this->store($channelId, $seq, $hash, $draft, $base, $changes, $canonical, $kind);
      if ($answer->isStored()) {
        $transaction->commitOrRelease();
      }
      else {
        $transaction->rollBack();
      }
      return $answer;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Check 8 and the insert, in the caller's transaction.
   */
  private function store(string $channelId, int $seq, string $hash, array $draft, int $base, array $changes, WorkingCopyTarget $canonical, string $kind): IntakeAnswer {
    $held = $this->channels->lock($channelId);
    if ($held === NULL) {
      return self::no(404, WorkingCopyRefusal::CHANNEL, 'No such channel.');
    }
    if (!$held) {
      // Maybe this very batch, sent again while its first try is still in
      // the front door: the client must resend the same seq, never the next.
      return self::no(503, WorkingCopyRefusal::BUSY, 'A batch of this channel is being received right now. Send this same batch again (same seq) in a moment.');
    }
    // Under the lock, the first try of a resend may have just committed.
    $seen = $this->seen($channelId, $seq, $hash);
    if ($seen !== NULL) {
      return $seen;
    }
    // Under the channel's lock: a write to its row before the lock would
    // make a second request of the channel wait instead of being refused.
    $this->channels->touch($channelId);
    $last = $this->database->select('aincient_op', 'o')
      ->fields('o', ['id', 'seq', 'state'])
      ->condition('channel', $channelId)
      ->orderBy('seq', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if ($last !== FALSE && $seq <= (int) $last['seq']) {
      return self::no(409, WorkingCopyRefusal::CHANNEL, sprintf('seq must rise: this channel already sent %d.', (int) $last['seq']));
    }
    if ($last !== FALSE && $last['state'] === 'queued') {
      return self::no(409, WorkingCopyRefusal::WAITING, sprintf('Batch %d is still waiting. Send the next one after its answer.', (int) $last['seq']), ['seq' => (int) $last['seq']]);
    }

    // Store it, queued.
    try {
      $op = (int) $this->database->insert('aincient_op')->fields([
        'draft' => (int) $draft['id'],
        'kind' => $kind,
        'channel' => $channelId,
        'seq' => $seq,
        'hash' => $hash,
        'base_version' => $base,
        'format' => $this->kinds->get($canonical->kind)?->content->formats()->current() ?? '',
        'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
        'state' => 'queued',
        'received' => $this->time->getRequestTime(),
      ])->execute();
    }
    catch (IntegrityConstraintViolationException) {
      // The same (channel, seq) was stored by a request that raced this one.
      return $this->seen($channelId, $seq, $hash) ?? self::no(409, WorkingCopyRefusal::WAITING, 'That batch number was just used. Send it again.');
    }
    return IntakeAnswer::stored($op, $canonical);
  }

  /**
   * The answer to a batch number this channel already sent, or NULL.
   */
  private function seen(string $channelId, int $seq, string $hash): ?IntakeAnswer {
    $row = $this->database->select('aincient_op', 'o')
      ->fields('o', ['id', 'hash', 'draft'])
      ->condition('channel', $channelId)
      ->condition('seq', $seq)
      ->execute()
      ->fetchAssoc();
    if ($row === FALSE) {
      return NULL;
    }
    if (!hash_equals($row['hash'], $hash)) {
      return self::no(409, WorkingCopyRefusal::CHANNEL, 'This channel is in use elsewhere (another tab?). Open a new channel.');
    }
    $draft = $this->store->draft((int) $row['draft']);
    $target = $draft === NULL ? NULL : $this->store->target($draft);
    return $target === NULL
      ? self::no(404, WorkingCopyRefusal::REOPEN, 'That draft no longer exists.')
      : IntakeAnswer::stored((int) $row['id'], $target, TRUE);
  }

  /**
   * Why changes in another format than $format, today's, are refused (0649).
   */
  public static function otherFormat(string $format): WorkingCopyRefusal {
    return new WorkingCopyRefusal(WorkingCopyRefusal::FORMAT, 'This site was updated while you had this open, and these changes are in an older format. Nothing was changed. Load it again to go on.', ['format' => $format]);
  }

  /**
   * Why changes typed on a version that was cleaned up are refused.
   */
  public static function versionGone(int $version): WorkingCopyRefusal {
    return new WorkingCopyRefusal(WorkingCopyRefusal::REOPEN, sprintf('Version %d is no longer kept. Fetch the draft again.', $version), ['version' => $version]);
  }

  private static function withoutNul(mixed $value): mixed {
    if (is_string($value)) {
      return str_replace("\0", '', $value);
    }
    if (!is_array($value)) {
      return $value;
    }
    $out = [];
    foreach ($value as $key => $part) {
      $out[is_string($key) ? str_replace("\0", '', $key) : $key] = self::withoutNul($part);
    }
    return $out;
  }

  private static function no(int $status, string $code, string $reason, array $facts = []): IntakeAnswer {
    return IntakeAnswer::refused($status, new WorkingCopyRefusal($code, $reason, $facts));
  }

  /**
   * What makes two batches the same: the draft, the base and the changes;
   * for the other kinds the kind, the draft and what the kind carries.
   */
  public static function hash(array $batch): string {
    $kind = $batch['kind'] ?? DraftKind::EDIT;
    if ($kind === DraftKind::EDIT) {
      return hash('sha256', json_encode([$batch['draft'] ?? NULL, $batch['base_version'] ?? NULL, $batch['changes'] ?? NULL], JSON_THROW_ON_ERROR));
    }
    return hash('sha256', json_encode([$kind, $batch['draft'] ?? NULL, $batch['reason'] ?? NULL, ...(isset($batch['shown']) ? [$batch['shown']] : []), ...(isset($batch['from']) ? [$batch['from'], $batch['seen'] ?? NULL] : [])], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
  }

}
