<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Database\Query\SelectInterface;

/**
 * What became of each turn: one row per number (docs/chat-turns.md).
 *
 * A row is open (accepted, stored) or settled, and a settled one never changes.
 */
final class TurnRecords {

  public const TABLE = 'aincient_chat_turns';

  /**
   * Noted; nothing was done yet.
   */
  public const ACCEPTED = 'accepted';

  /**
   * The message (or the answer to the card) is stored; work may have happened.
   */
  public const STORED = 'stored';

  public const DONE = 'done';
  public const NEEDS_YOU = 'needs_you';
  public const STOPPED = 'stopped';
  public const FAILED = 'failed';
  public const BROKE_OFF = 'broke_off';

  /**
   * Never did anything, and never will.
   */
  public const WITHDRAWN = 'withdrawn';

  public const OPEN = [self::ACCEPTED, self::STORED];

  /**
   * How long a settled row is kept, in seconds.
   */
  private const KEEP = 30 * 86400;

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * The table.
   */
  public static function schema(): array {
    return [
      'description' => 'What became of each turn of a console conversation. Holds no text.',
      'fields' => [
        'id' => ['type' => 'serial', 'unsigned' => TRUE, 'not null' => TRUE],
        'uid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
        'number' => ['type' => 'varchar_ascii', 'length' => 36, 'not null' => TRUE, 'description' => 'The number the browser gave it.'],
        'thread' => ['type' => 'varchar', 'length' => 191, 'not null' => TRUE],
        'card' => ['type' => 'varchar_ascii', 'length' => 64, 'not null' => FALSE, 'description' => 'The card it answers.'],
        'state' => ['type' => 'varchar_ascii', 'length' => 16, 'not null' => TRUE],
        'stop' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE, 'default' => 0, 'description' => 'When the person asked to stop it.'],
        'stored' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE, 'default' => 0, 'description' => 'When it was stored; 0: nothing was done.'],
        'message_id' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => FALSE, 'description' => 'The stored message.'],
        'step' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE, 'default' => ''],
        'created' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        'changed' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
      'unique keys' => ['number' => ['uid', 'number']],
      'indexes' => ['thread' => ['uid', 'thread', 'state'], 'state' => ['state', 'changed']],
    ];
  }

  /**
   * The row of a number, or NULL.
   */
  public function find(int $uid, string $number): ?object {
    return $this->select()->condition('uid', $uid)->condition('number', $number)->execute()->fetchObject() ?: NULL;
  }

  /**
   * The open rows, oldest first; of one conversation, or all.
   *
   * @return list<object>
   */
  public function open(?int $uid = NULL, string $thread = ''): array {
    $query = $this->select()->condition('state', self::OPEN, 'IN')->orderBy('id');
    if ($uid !== NULL) {
      $query->condition('uid', $uid)->condition('thread', $thread);
    }
    return $query->execute()->fetchAll();
  }

  /**
   * The last row that answered a card, or NULL.
   */
  public function lastOfCard(int $uid, string $card): ?object {
    return $this->select()->condition('uid', $uid)->condition('card', $card)->condition('stored', 0, '>')->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchObject() ?: NULL;
  }

  /**
   * Note a number; FALSE when it has a row already.
   */
  public function add(int $uid, string $number, string $thread, string $state, ?string $card = NULL): bool {
    $now = $this->time->getCurrentTime();
    try {
      $this->database->insert(self::TABLE)
        ->fields(['uid' => $uid, 'number' => $number, 'thread' => $thread, 'state' => $state, 'card' => $card, 'created' => $now, 'changed' => $now])
        ->execute();
      return TRUE;
    }
    catch (IntegrityConstraintViolationException) {
      return FALSE;
    }
  }

  /**
   * The message is stored. FALSE when the person stopped it before.
   */
  public function stored(int $id, ?int $messageId): bool {
    $now = $this->time->getCurrentTime();
    return (bool) $this->database->update(self::TABLE)
      ->fields(['state' => self::STORED, 'stored' => $now, 'message_id' => $messageId, 'changed' => $now])
      ->condition('id', $id)->condition('state', self::ACCEPTED)->condition('stop', 0)
      ->execute();
  }

  /**
   * Settle an open row, together with what is written last: both or neither.
   */
  public function end(int $id, string $state, ?callable $write = NULL): void {
    $transaction = $this->database->startTransaction();
    try {
      if ($write !== NULL) {
        $write();
      }
      $this->database->update(self::TABLE)
        ->fields(['state' => $state, 'step' => '', 'changed' => $this->time->getCurrentTime()])
        ->condition('id', $id)->condition('state', self::OPEN, 'IN')
        ->execute();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $transaction->commitOrRelease();
  }

  /**
   * The person wants it to end.
   */
  public function stop(int $id): void {
    $this->database->update(self::TABLE)->fields(['stop' => $this->time->getCurrentTime()])
      ->condition('id', $id)->condition('state', self::OPEN, 'IN')->condition('stop', 0)
      ->execute();
  }

  /**
   * Whether the person asked to stop it.
   */
  public function stopping(int $id): bool {
    return (int) $this->database->select(self::TABLE, 't')->fields('t', ['stop'])->condition('id', $id)->execute()->fetchField() > 0;
  }

  /**
   * What it is doing now.
   */
  public function step(int $id, string $step): void {
    $this->database->update(self::TABLE)->fields(['step' => mb_substr($step, 0, 255)])->condition('id', $id)->condition('state', self::OPEN, 'IN')->execute();
  }

  /**
   * Forget what is settled for long.
   */
  public function forgetOld(): void {
    $this->database->delete(self::TABLE)->condition('state', self::OPEN, 'NOT IN')->condition('changed', $this->time->getCurrentTime() - self::KEEP, '<')->execute();
  }

  /**
   * Forget a deleted account's.
   */
  public function forgetUser(int $uid): void {
    $this->database->delete(self::TABLE)->condition('uid', $uid)->execute();
  }

  private function select(): SelectInterface {
    return $this->database->select(self::TABLE, 't')->fields('t');
  }

}
