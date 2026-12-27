<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Psr\Log\LoggerInterface;

/**
 * The records of finished assistant runs: how much they are, and how long they
 * are kept (0683). For ever, unless the owner says otherwise.
 *
 * A record is a run, the runs below it, and every step with what went in and
 * came out. Conversations are no records: they stay, with their cards and the
 * questions that were asked. FlowDrop's own workflow snapshots are no records
 * either; it deletes them itself after some days.
 */
final class RunRecords {

  /**
   * The owner's setting. Not shipped: without it, records stay for ever.
   */
  public const CONFIG = 'aincient_chat.run_records';

  public const DEFAULT_DAYS = 180;

  public const MOST_DAYS = 36500;

  /**
   * One cron run works this long at most, in seconds, and goes on next time.
   */
  private const SECONDS = 30;

  /**
   * Runs looked at in one go.
   */
  private const BATCH = 50;

  private const TABLES = ['flowdrop_pipeline', 'flowdrop_pipeline__job_id', 'flowdrop_job', 'flowdrop_job__depends_on'];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TurnPipelines $pipelines,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * How many days records are kept; NULL for ever.
   */
  public function keepDays(): ?int {
    $config = $this->configFactory->get(self::CONFIG);
    $days = (int) $config->get('days');
    return $config->get('limited') === TRUE && $days > 0 ? min($days, self::MOST_DAYS) : NULL;
  }

  /**
   * How many runs are on record, since when, and the space they take.
   *
   * @return array{runs: int, since: int|null, bytes: int}
   */
  public function size(): array {
    if (!$this->entityTypeManager->hasDefinition('flowdrop_pipeline')) {
      return ['runs' => 0, 'since' => NULL, 'bytes' => 0];
    }
    $row = $this->database->query('SELECT COUNT(*) AS runs, MIN(created) AS since FROM {flowdrop_pipeline} WHERE parent_pipeline_id IS NULL')->fetchObject();
    $bytes = 0;
    foreach (self::TABLES as $table) {
      if ($this->database->schema()->tableExists($table)) {
        $bytes += (int) $this->database->query('SELECT pg_total_relation_size(CAST(:table AS regclass))', [':table' => $this->database->getPrefix() . $table])->fetchField();
      }
    }
    return ['runs' => (int) $row->runs, 'since' => $row->since === NULL ? NULL : (int) $row->since, 'bytes' => $bytes];
  }

  /**
   * How many runs are older than so many days, those that still wait included.
   */
  public function olderThan(int $days): int {
    return !$this->entityTypeManager->hasDefinition('flowdrop_pipeline') ? 0 : (int) $this->untouchedSince(time() - $days * 86400)->count()->execute();
  }

  /**
   * Delete what is older than the owner wants to keep. Does nothing without
   * their setting.
   *
   * @return int
   *   The runs that were deleted, those below others not counted.
   */
  public function clean(): int {
    $days = $this->keepDays();
    if ($days === NULL || !$this->entityTypeManager->hasDefinition('flowdrop_pipeline')) {
      return 0;
    }
    $before = time() - $days * 86400;
    $until = microtime(TRUE) + self::SECONDS;
    $deleted = 0;
    $last = 0;
    do {
      $ids = $this->untouchedSince($before)->condition('id', $last, '>')->sort('id')->range(0, self::BATCH)->execute();
      foreach ($ids as $id) {
        $last = (int) $id;
        try {
          $deleted += (int) $this->delete((string) $id, $before);
        }
        catch (\Throwable $e) {
          $this->logger->error('The record of run @id could not be deleted: @m', ['@id' => $id, '@m' => $e->getMessage()]);
        }
        if (microtime(TRUE) >= $until) {
          break 2;
        }
      }
    } while ($ids !== []);
    if ($deleted > 0) {
      $this->logger->info('@count records of assistant runs older than @days days were deleted.', ['@count' => $deleted, '@days' => $days]);
    }
    return $deleted;
  }

  /**
   * The runs of their own (not below another) nothing happened in since then.
   */
  private function untouchedSince(int $time): QueryInterface {
    return $this->entityTypeManager->getStorage('flowdrop_pipeline')->getQuery()
      ->accessCheck(FALSE)
      ->notExists('parent_pipeline_id')
      ->condition('changed', $time, '<');
  }

  /**
   * Delete one run with everything below it; FALSE when it is still needed.
   */
  private function delete(string $root, int $before): bool {
    $runs = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $tree = $runs->loadMultiple($this->pipelines->withDescendants($root));
    $session = $this->pipelines->sessionId($root);
    // Its conversation was deleted: nobody goes on with it, whatever its state.
    $isLost = $session !== NULL && $this->entityTypeManager->getStorage('flowdrop_session')->load($session) === NULL;
    // One that is paused has ended too, unless something can still wake it:
    // whoever writes on instead of answering starts a new run.
    $ended = [...PipelineStatus::terminalStatuses(), PipelineStatus::Paused->value];
    foreach ($tree as $run) {
      if ((int) $run->getChangedTime() >= $before || (!$isLost && !in_array($run->getStatus(), $ended, TRUE))) {
        return FALSE;
      }
    }
    $ids = array_map('strval', array_keys($tree));
    $transaction = $this->database->startTransaction();
    try {
      if (!$this->settleQuestions($ids, $session, $isLost, $before)) {
        return FALSE;
      }
      $jobs = $this->entityTypeManager->getStorage('flowdrop_job');
      foreach (array_chunk($jobs->getQuery()->accessCheck(FALSE)->condition('pipeline_id', $ids, 'IN')->execute(), 50) as $some) {
        $jobs->delete($jobs->loadMultiple($some));
        $jobs->resetCache($some);
      }
      // "chat_output.1: completed in 213µs": a line for each step, in FlowDrop's
      // own playground only.
      if ($session !== NULL && !$isLost) {
        $messages = $this->entityTypeManager->getStorage('flowdrop_session_message');
        $lines = $messages->getQuery()->accessCheck(FALSE)->condition('session_id', $session)->condition('role', 'log')->condition('execution_id', $ids, 'IN')->execute();
        foreach (array_chunk($lines, 100) as $some) {
          $messages->delete($messages->loadMultiple($some));
          $messages->resetCache($some);
        }
      }
      $runs->delete(array_reverse($tree, TRUE));
      $runs->resetCache($ids);
      return TRUE;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Tie the questions of these runs to their conversation: one that does not
   * name it is found only through the runs ({@see TurnPipelines::raisedBy()}).
   * FlowDrop's own notes and signals go with the record, and so do the questions
   * of a deleted conversation.
   *
   * FALSE when an answer, a timer or another system can still wake one of the
   * runs, or did so lately: the answer is stored before the run goes on.
   */
  private function settleQuestions(array $ids, ?int $session, bool $isLost, int $before): bool {
    if (!$this->entityTypeManager->hasDefinition('flowdrop_interrupt')) {
      return TRUE;
    }
    $storage = $this->entityTypeManager->getStorage('flowdrop_interrupt');
    $query = $storage->getQuery()->accessCheck(FALSE);
    $found = $query->condition($query->orConditionGroup()->condition('pipeline_id', $ids, 'IN')->condition('target_pipeline_id', $ids, 'IN'))->execute();
    $storage->resetCache($found);
    $questions = $storage->loadMultiple($found);
    $isQuestion = static fn(object $q): bool => !$isLost && in_array($q->get('type')->value, TurnPipelines::QUESTIONS, TRUE);
    $wakes = [...TurnPipelines::QUESTIONS, InterruptType::Timer->value, InterruptType::ExternalCall->value];
    foreach ($questions as $question) {
      if (!$isLost && in_array($question->get('type')->value, $wakes, TRUE) && ($question->get('status')->value === 'pending' || (int) $question->get('changed')->value >= $before)) {
        return FALSE;
      }
    }
    foreach ($questions as $question) {
      if (!$isQuestion($question)) {
        $question->delete();
      }
      elseif ($session !== NULL && $question->get('session_id')->isEmpty()) {
        $question->set('session_id', $session)->save();
      }
    }
    return TRUE;
  }

}
