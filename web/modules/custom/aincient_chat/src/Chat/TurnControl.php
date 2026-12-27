<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\Core\Database\Connection;

/**
 * The turn this request runs: its locks, its row, and the wish to stop it.
 *
 * A running turn holds a database lock that lives and dies with its request's
 * connection. So "is it still working?" is answered by the database, not by a
 * status a vanished process left behind, and needs no waiting time. Others only
 * LOOK at the lock ({@see self::isHeld()}): taking it for a moment would make a
 * turn that starts just then fail.
 *
 * Stop is asked by another request: it is noted on the row, and the running turn
 * reads it between two steps ({@see \Drupal\aincient_chat\EventSubscriber\TurnStopSubscriber}).
 * It is not cut off in the middle of a step: what a step has written, it has
 * also reported.
 */
final class TurnControl {

  /**
   * Turns at the same time on the whole site. The appliance has 16 processes;
   * the others answer status, Save and visitors.
   */
  public const PLACES = 10;

  /**
   * What is being run; NULL outside of a turn.
   */
  private ?TurnRequest $request = NULL;

  /**
   * Its row's id.
   */
  private int $row = 0;

  /**
   * The state of its row, as far as this request wrote it.
   */
  private string $state = '';

  /**
   * The FlowDrop session it runs in; 0 before that is known.
   */
  private int $session = 0;

  /**
   * The locks this request holds.
   *
   * @var list<string>
   */
  private array $locks = [];

  public function __construct(
    private readonly Connection $database,
    private readonly TurnRecords $records,
  ) {}

  /**
   * Take a conversation; FALSE when another request has it.
   */
  public function take(int $uid, string $thread): bool {
    return $this->lock(self::name($uid, $thread));
  }

  /**
   * Take one of the places; FALSE when there is none.
   */
  public function takePlace(): bool {
    for ($i = 1; $i <= self::PLACES; $i++) {
      if ($this->lock('place:' . $i)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether a process is working in a conversation. Only looks.
   */
  public function isHeld(int $uid, string $thread): bool {
    return (bool) $this->database->query("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND objsubid = 1 AND granted
      AND database = (SELECT oid FROM pg_database WHERE datname = current_database())
      AND ((CAST(classid AS bigint) << 32) | CAST(objid AS bigint)) = hashtextextended(:name, 0)", [':name' => $this->prefixed(self::name($uid, $thread))])->fetchField();
  }

  /**
   * The turn is noted and starts.
   */
  public function begin(TurnRequest $request): void {
    $this->request = $request;
    $this->row = (int) $this->records->find($request->uid, $request->number)?->id;
    $this->state = TurnRecords::ACCEPTED;
  }

  /**
   * What this request runs, until it is over.
   */
  public function request(): ?TurnRequest {
    return $this->request;
  }

  /**
   * The FlowDrop session the turn runs in.
   */
  public function session(): int {
    return $this->session;
  }

  /**
   * The turn goes on in this session.
   */
  public function in(int $session): void {
    $this->session = $session;
  }

  /**
   * TRUE until the message is stored: nothing was done.
   */
  public function isFresh(): bool {
    return $this->state === TurnRecords::ACCEPTED;
  }

  /**
   * The state of the turn; '' outside of one.
   */
  public function state(): string {
    return $this->state;
  }

  /**
   * The message is being stored. Called inside that transaction: both are kept,
   * or neither.
   *
   * @param int|null $messageId
   *   The message; NULL for an answer to a card.
   * @param callable|null $kept
   *   Called once it is certain.
   *
   * @throws \Drupal\aincient_chat\Chat\TurnStoppedException
   *   When the person stopped it before.
   */
  public function stored(?int $messageId, ?callable $kept = NULL): void {
    if (!$this->records->stored($this->row, $messageId)) {
      throw new TurnStoppedException('Stopped before it began.');
    }
    $this->state = TurnRecords::STORED;
    $this->database->transactionManager()->addPostTransactionCallback(function (bool $success) use ($kept): void {
      if (!$success) {
        $this->state = TurnRecords::ACCEPTED;
      }
      elseif ($kept !== NULL) {
        $kept();
      }
    });
  }

  /**
   * The end of the turn, together with what it writes last: both or neither.
   */
  public function settle(string $state, ?callable $write = NULL): void {
    if (!in_array($this->state, TurnRecords::OPEN, TRUE)) {
      return;
    }
    $this->records->end($this->row, $state, $write);
    $this->state = $state;
  }

  /**
   * Give everything back. A row still open now reads "broke off".
   */
  public function release(): void {
    $this->request = NULL;
    $this->row = $this->session = 0;
    foreach (array_reverse($this->locks) as $name) {
      $this->database->query('SELECT pg_advisory_unlock(hashtextextended(:name, 0))', [':name' => $this->prefixed($name)]);
    }
    $this->locks = [];
  }

  /**
   * Whether somebody asked to stop the turn this request runs.
   */
  public function stopping(): bool {
    return $this->row !== 0 && $this->records->stopping($this->row);
  }

  /**
   * What the turn is doing now, for whoever asks.
   */
  public function step(string $step): void {
    if ($this->row !== 0) {
      $this->records->step($this->row, $step);
    }
  }

  private function lock(string $name): bool {
    // The same connection may take a lock twice: that would be this turn again.
    if (in_array($name, $this->locks, TRUE)) {
      return FALSE;
    }
    if (!$this->database->query('SELECT CASE WHEN pg_try_advisory_lock(hashtextextended(:name, 0)) THEN 1 ELSE 0 END', [':name' => $this->prefixed($name)])->fetchField()) {
      return FALSE;
    }
    $this->locks[] = $name;
    return TRUE;
  }

  private static function name(int $uid, string $thread): string {
    return 'turn:' . $uid . ':' . $thread;
  }

  /**
   * With the site's table prefix: sites may share a database.
   */
  private function prefixed(string $name): string {
    return $this->database->getPrefix() . 'aincient_chat.' . $name;
  }

}
