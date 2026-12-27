<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\WorkingCopyKinds;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * Cron's cleanup (plans/shared-drafts.md m3-2, m3-5, m3-7; 0626, 0627,
 * 0629, 0631).
 *
 * - Locked drafts past the retention are deleted with their versions and
 *   pool rows, one transaction each, under the document's lock (busy pages wait
 *   for the next run). Never: by default, each page's
 *   latest locked draft, while the document exists. Retention
 *   off deletes nothing.
 * - Active drafts: one whose page was deleted ends on the next run (when no
 *   batch did it); a paused one is left
 *   alone; with "keep idle active drafts" off, one idle past the limit with
 *   nothing unrecorded ends.
 * - Versions no queued batch needs as its base, beyond the latest
 *   {@see self::VERSIONS_KEPT} and older than an hour, are pruned; so are
 *   answered pool rows of active drafts after {@see self::POOL_DAYS} (each
 *   channel keeps its last, which its next seq must rise past).
 * - Channels unused for {@see self::CHANNEL_IDLE_DAYS} with nothing queued
 *   are deleted.
 *
 * A locked draft is dead (0626): nothing queued is left on it and the front
 * door refuses it, so deleting it races with nothing.
 */
final class DraftCleanup {

  public const CHANNEL_IDLE_DAYS = 30;

  public const POOL_DAYS = 7;

  /**
   * The latest versions of an active draft always kept: what clients hold
   * and conflict reasons look back over.
   */
  public const VERSIONS_KEPT = 50;

  /**
   * Seconds a version is kept at least.
   */
  public const VERSION_MIN_AGE = 3600;

  /**
   * Drafts one run looks at, per pass.
   */
  public const BATCH = 200;

  /**
   * Where each pass's scan resumes, so drafts that are kept never starve the
   * ones behind them.
   */
  public const CURSOR = 'aincient_core.shared_drafts.cleanup_cursor';

  /**
   * State: since when a run did not get through; absent while all is well.
   */
  public const FAILING = 'aincient_core.shared_drafts.cleanup_failing';

  /**
   * Whether something in this run failed.
   */
  private bool $failed = FALSE;

  public function __construct(
    private readonly DraftStore $store,
    private readonly WorkingCopyKinds $kinds,
    private readonly DraftPolicy $policy,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * One cleanup run.
   *
   * @return array{deleted: int, ended: int, versions: int, ops: int, channels: int}
   */
  public function run(): array {
    $this->failed = FALSE;
    try {
      return [
        'deleted' => $this->deleteLocked(),
        'ended' => $this->endActive(),
        'versions' => $this->pruneVersions(),
        'ops' => $this->prunePool(),
        'channels' => $this->deleteChannels(),
      ];
    }
    catch (\Throwable $e) {
      $this->failed = TRUE;
      throw $e;
    }
    finally {
      if (!$this->failed) {
        $this->state->delete(self::FAILING);
      }
      elseif ($this->state->get(self::FAILING) === NULL) {
        $this->state->set(self::FAILING, $this->time->getRequestTime());
      }
    }
  }

  /**
   * Delete locked drafts past the retention (m3-2).
   */
  public function deleteLocked(): int {
    $days = $this->policy->retentionDays();
    if ($days === NULL) {
      return 0;
    }
    $cut = $this->time->getRequestTime() - $days * 86400;
    $deleted = 0;
    foreach ($this->scan('locked', 'd.[state] = :locked AND d.[locked_at] < :cut', [':locked' => 'locked', ':cut' => $cut]) as $row) {
      $target = $this->store->target($row);
      $type = $this->kinds->get($target->kind);
      $deleted += (int) $this->underLock($target, function () use ($row, $cut, $target, $type): bool {
        $draft = $this->store->draft((int) $row['id']);
        if ($draft === NULL || $draft['state'] !== 'locked' || (int) $draft['locked_at'] >= $cut) {
          return FALSE;
        }
        // The latest locked draft is kept only while there is a page to
        // read it against (0631).
        $exists = $type !== NULL && !$type->lifecycle->gone($target);
        if ($exists && $this->policy->keepLatestLocked() && $this->isLatestLocked($draft)) {
          return FALSE;
        }
        $this->store->delete((int) $draft['id']);
        $this->store->dropDocument($target);
        return TRUE;
      });
    }
    return $deleted;
  }

  /**
   * End active drafts whose page is gone (when no batch did it),
   * whatever their age; and, when policy lets idle drafts end, those idle past the limit with nothing unrecorded (m3-2, m3-6).
   */
  public function endActive(): int {
    $ended = 0;
    // A draft with a batch queued is ended by processing.
    $noQueue = 'NOT EXISTS (SELECT 1 FROM {aincient_op} o WHERE o.[draft] = d.[id] AND o.[state] = :queued)';
    foreach ($this->scan('gone', 'd.[state] = :active AND ' . $noQueue, [':active' => 'active', ':queued' => 'queued']) as $row) {
      $target = $this->store->target($row);
      $type = $this->kinds->get($target->kind);
      $draft = $this->store->draft((int) $row['id']);
      if ($type === NULL || $draft === NULL || !$type->lifecycle->gone($target, (string) $draft['base'])) {
        continue;
      }
      $ended += (int) $this->underLock($target, function () use ($row, $type): bool {
        $draft = $this->store->draft((int) $row['id']);
        if ($draft === NULL || $draft['state'] !== 'active' || $this->hasQueued((int) $draft['id'])) {
          return FALSE;
        }
        $this->store->end((int) $draft['id'], NULL, $type->lifecycle->explain(WorkingCopyLifecycleInterface::DELETED));
        return TRUE;
      });
    }
    if ($this->policy->keepIdleActive()) {
      return $ended;
    }
    $days = $this->policy->idleDays();
    $cut = $this->time->getRequestTime() - $days * 86400;
    $rows = $this->scan('active', 'd.[state] = :active AND d.[changed] < :cut AND ' . $noQueue, [':active' => 'active', ':cut' => $cut, ':queued' => 'queued']);
    foreach ($rows as $row) {
      $target = $this->store->target($row);
      $type = $this->kinds->get($target->kind);
      if ($type === NULL) {
        continue;
      }
      $ended += (int) $this->underLock($target, function () use ($row, $cut, $target, $type, $days): bool {
        $draft = $this->store->draft((int) $row['id']);
        if ($draft === NULL || $draft['state'] !== 'active' || (int) $draft['changed'] >= $cut || $this->hasQueued((int) $draft['id'])) {
          return FALSE;
        }
        // A paused draft never ends by idleness (0628).
        if ($type->lifecycle->paused($target) || $this->store->unrecorded($draft)) {
          return FALSE;
        }
        $this->store->end((int) $draft['id'], NULL, sprintf('No changes for %d days and nothing unrecorded.', $days));
        return TRUE;
      });
    }
    return $ended;
  }

  /**
   * Prune versions no queued batch needs (m3-5). A locked draft is only
   * ever read as it was at the end.
   */
  public function pruneVersions(): int {
    return (int) $this->store->connection()->delete('aincient_draft_version')
      ->condition('created', $this->time->getRequestTime() - self::VERSION_MIN_AGE, '<')
      ->where(
        '[draft] IN (SELECT d.[id] FROM {aincient_draft} d)'
        // Version 1 is the base of a draft that has no base document.
        . ' AND NOT ([version] = 1 AND EXISTS (SELECT 1 FROM {aincient_draft} d WHERE d.[id] = {aincient_draft_version}.[draft] AND d.[base_document] IS NULL))'
        . ' AND [version] < (SELECT CASE WHEN d.[state] = :wc_active THEN d.[version] - :wc_kept ELSE d.[version] END FROM {aincient_draft} d WHERE d.[id] = {aincient_draft_version}.[draft])'
        . ' AND NOT EXISTS (SELECT 1 FROM {aincient_op} o WHERE o.[draft] = {aincient_draft_version}.[draft] AND o.[state] = :wc_queued AND o.[base_version] <= {aincient_draft_version}.[version])',
        [':wc_active' => 'active', ':wc_kept' => self::VERSIONS_KEPT, ':wc_queued' => 'queued'],
      )
      ->execute();
  }

  /**
   * Prune answered pool rows (m3-5), except edits of an active draft the
   * page does not hold yet: they say whose they are. A channel's last row
   * stays while the channel does: its next seq must rise past it.
   */
  public function prunePool(): int {
    return (int) $this->store->connection()->delete('aincient_op')
      ->condition('state', 'done')
      ->condition('finished', $this->time->getRequestTime() - self::POOL_DAYS * 86400, '<')
      ->where(
        'NOT EXISTS (SELECT 1 FROM {aincient_draft} d WHERE d.[id] = {aincient_op}.[draft] AND d.[state] = :wc_active AND {aincient_op}.[result_version] > d.[recorded_version])'
        . ' AND ([seq] < (SELECT MAX(o2.[seq]) FROM {aincient_op} o2 WHERE o2.[channel] = {aincient_op}.[channel])'
        . ' OR NOT EXISTS (SELECT 1 FROM {aincient_channel} c WHERE c.[id] = {aincient_op}.[channel]))',
        [':wc_active' => 'active'],
      )
      ->execute();
  }

  /**
   * Delete channels unused for 30 days with nothing queued (m3-7, 0629).
   */
  public function deleteChannels(): int {
    $database = $this->store->connection();
    $deleted = (int) $database->delete('aincient_channel')
      ->condition('last_seen', $this->time->getRequestTime() - self::CHANNEL_IDLE_DAYS * 86400, '<')
      ->where('NOT EXISTS (SELECT 1 FROM {aincient_op} o WHERE o.[channel] = {aincient_channel}.[id] AND o.[state] = :wc_queued)', [':wc_queued' => 'queued'])
      // Whose the unrecorded edits of an active draft are.
      ->where('NOT EXISTS (SELECT 1 FROM {aincient_op} o INNER JOIN {aincient_draft} d ON d.[id] = o.[draft] WHERE o.[channel] = {aincient_channel}.[id] AND d.[state] = :wc_active AND o.[result_version] > d.[recorded_version])', [':wc_active' => 'active'])
      ->execute();
    return $deleted;
  }

  /**
   * Up to {@see self::BATCH} drafts matching $where, resuming after the last
   * one the pass looked at (and from the start once it reaches the end).
   *
   * @return list<array{id: string, kind: string, name: string, variant: string}>
   */
  private function scan(string $pass, string $where, array $args): array {
    $cursors = $this->state->get(self::CURSOR, []);
    $after = (int) ($cursors[$pass] ?? 0);
    $sql = 'SELECT d.[id], t.[kind], t.[name], t.[variant] FROM {aincient_draft} d INNER JOIN {aincient_draft_document} t ON t.[id] = d.[document] WHERE ' . $where . ' AND d.[id] > :after ORDER BY d.[id]';
    $rows = $this->store->connection()->queryRange($sql, 0, self::BATCH, $args + [':after' => $after])->fetchAll(FetchAs::Associative);
    if ($rows === [] && $after > 0) {
      $rows = $this->store->connection()->queryRange($sql, 0, self::BATCH, $args + [':after' => 0])->fetchAll(FetchAs::Associative);
    }
    $cursors[$pass] = count($rows) < self::BATCH ? 0 : (int) end($rows)['id'];
    $this->state->set(self::CURSOR, $cursors);
    return $rows;
  }

  /**
   * Run $work in its own transaction under the document's lock, without waiting:
   * a busy page is left for the next run.
   */
  private function underLock(WorkingCopyTarget $target, callable $work): bool {
    $database = $this->store->connection();
    $transaction = $database->startTransaction();
    try {
      if ($this->store->lock($target, TRUE) === FALSE) {
        $transaction->rollBack();
        return FALSE;
      }
      $done = (bool) $work();
      $transaction->commitOrRelease();
      return $done;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $this->failed = TRUE;
      $this->logger->error('Shared drafts: cleanup of @document failed: @message', [
        '@document' => $target->label(),
        '@message' => $e->getMessage(),
        'exception' => $e,
      ]);
      return FALSE;
    }
  }

  /**
   * Whether $draft is its page's most recently locked draft that still
   * holds unrecorded work (0627: work pushed aside by Start new can always
   * be read). Drafts with nothing unrecorded (ended by idleness, or never
   * changed) neither count nor are kept.
   */
  private function isLatestLocked(array $draft): bool {
    foreach ($this->store->lockedDrafts($this->store->target($draft)) as $id) {
      $candidate = $id === (int) $draft['id'] ? $draft : $this->store->draft($id);
      if ($candidate !== NULL && $this->store->unrecorded($candidate)) {
        return $id === (int) $draft['id'];
      }
    }
    return FALSE;
  }

  private function hasQueued(int $draft): bool {
    return (bool) $this->store->connection()->queryRange(
      'SELECT 1 FROM {aincient_op} WHERE [draft] = :draft AND [state] = :queued',
      0,
      1,
      [':draft' => $draft, ':queued' => 'queued'],
    )->fetchField();
  }

}
