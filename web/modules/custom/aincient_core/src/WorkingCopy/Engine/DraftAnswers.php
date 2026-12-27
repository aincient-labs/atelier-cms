<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;

/**
 * What a sender is told about its batch (drawing frame 5, 0627), read from
 * the batch's own row: whoever processed it, the answer is the same (S1).
 *
 * Per change: done, or rejected with a code, its facts and a sentence. Per batch: the draft's
 * current version and whether to fetch it again: no only when the batch was
 * applied on the latest version exactly as sent (not adjusted: no id made
 * up, no value clamped) and nothing changed the draft since. Applied,
 * adjusted and merged stay in the pool.
 */
final class DraftAnswers {

  public function __construct(private readonly DraftStore $store) {}

  /**
   * The answer for pool row $op, or NULL when there is no such row.
   *
   * @return array{op: int, seq: int, kind: string, state: string, changes: list<array{result: string, code?: string, reason?: string, facts?: array}>, version: int|null, refetch: bool, dropped?: list<array{path: string, value?: mixed}>, borrowed?: list<array{path: string, value: mixed}>, page?: string|null}|null
   */
  public function answer(int $op): ?array {
    if (!DraftStore::validId($op)) {
      return NULL;
    }
    $row = $this->store->connection()->select('aincient_op', 'o')
      ->fields('o')
      ->condition('id', $op)
      ->execute()
      ->fetchAssoc();
    if ($row === FALSE) {
      return NULL;
    }
    $draft = $this->store->draft((int) $row['draft']);
    $version = $draft === NULL ? NULL : (int) $draft['version'];
    $kind = (string) ($row['kind'] ?? DraftKind::EDIT);
    // An edit is answered per change; every other kind is one action.
    $count = $kind === DraftKind::EDIT ? count(json_decode((string) $row['changes'], TRUE) ?: []) : 1;
    $answer = ['op' => (int) $row['id'], 'seq' => (int) $row['seq'], 'kind' => $kind, 'state' => (string) $row['state'], 'changes' => [], 'version' => $version, 'refetch' => FALSE, 'locked' => $draft !== NULL && $draft['state'] !== 'active'];
    if ($row['state'] !== 'done') {
      return $answer;
    }
    $reasons = json_decode((string) $row['reason'], TRUE) ?: [];
    if ($row['outcome'] === 'rejected') {
      $others = new WorkingCopyRefusal(WorkingCopyRefusal::WITH_OTHERS, 'Another change in this batch was refused, so none of it was saved.');
      for ($i = 0; $i < $count; $i++) {
        $why = $reasons[$i] ?? $reasons['batch'] ?? $others->toArray();
        // Judged before refusals had codes: only the sentence was kept.
        $answer['changes'][] = ['result' => 'rejected'] + (is_array($why) ? $why : ['code' => WorkingCopyRefusal::RULE, 'reason' => (string) $why]);
      }
    }
    else {
      $answer['changes'] = array_fill(0, $count, ['result' => 'done']);
      if (in_array($kind, [DraftKind::UPDATE, DraftKind::VERSION], TRUE)) {
        // Update from page (0631): the draft's values the page's replaced; an
        // earlier version: its values that no longer fit.
        $answer['dropped'] = is_array($reasons['dropped'] ?? NULL) ? $reasons['dropped'] : [];
      }
      if (is_array($reasons['borrowed'] ?? NULL)) {
        // The draft's own text stands where the source's changed (0666): the
        // source's, as it is now.
        $answer['borrowed'] = $reasons['borrowed'];
      }
    }
    if ($kind === DraftKind::RECORD) {
      // The page version that holds the draft. Whoever acts on it next (a
      // Publish) names this one: the newest may be somebody else's by now.
      $answer['page'] = $row['result_page'] === NULL ? NULL : (string) $row['result_page'];
    }
    // The version this batch made: what differs in a later one is somebody
    // else's, also when this answer is read late.
    $answer['stored'] = $row['result_version'] === NULL ? NULL : (int) $row['result_version'];
    $answer['refetch'] = $kind === DraftKind::EDIT
      ? $row['outcome'] !== 'applied' || $version === NULL || (int) $row['result_version'] !== $version
      // Nothing of the draft's document changed for an applied action
      // (a Record of exactly the draft); a locked draft must be
      // opened again.
      : $row['outcome'] !== 'applied' || $draft === NULL || $draft['state'] !== 'active';
    return $answer;
  }

  /**
   * The answers to a channel's batches after seq $after, oldest first.
   *
   * @return list<array>
   *   {@see self::answer()} for each, at most $limit.
   */
  public function forChannel(string $channel, int $after, int $limit = 50): array {
    $ids = $this->store->connection()->select('aincient_op', 'o')
      ->fields('o', ['id'])
      ->condition('channel', $channel)
      ->condition('seq', max(0, $after), '>')
      ->orderBy('seq')
      ->range(0, $limit)
      ->execute()
      ->fetchCol();
    return array_values(array_filter(array_map(fn($id): ?array => $this->answer((int) $id), $ids)));
  }

}
