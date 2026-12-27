<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\Core\Flood\FloodInterface;
use Psr\Log\LoggerInterface;

/**
 * Who may start a turn, and what became of one (docs/chat-turns.md).
 *
 * Every turn comes in here, and every question about one. An answer is
 * {state, number, changed?, card?, step?}: a state of the row
 * ({@see TurnRecords}), or one of those below. `changed` says of an end whether
 * anything may have been done.
 */
final class TurnDoor {

  /**
   * It runs, or is on its way to an end.
   */
  public const WORKING = 'working';
  public const STOPPING = 'stopping';

  /**
   * The server never heard of this number.
   */
  public const UNKNOWN = 'unknown';

  /**
   * Not now: another message is worked on, or all places are taken.
   */
  public const BUSY = 'busy';

  /**
   * Not known yet which: another request has just taken the conversation.
   */
  public const STARTING = 'starting';

  /**
   * Never: not this person's conversation, or a finished one.
   */
  public const REFUSED = 'refused';

  /**
   * New numbers, and stops of unknown ones, a person may bring in a minute.
   */
  private const PER_MINUTE = 60;

  public function __construct(
    private readonly TurnControl $control,
    private readonly TurnRecords $records,
    private readonly StaleTurnRecovery $recovery,
    private readonly SessionThreadStore $threads,
    private readonly TurnPipelines $pipelines,
    private readonly TurnReply $reply,
    private readonly TurnRecapRecorder $recaps,
    private readonly FloodInterface $flood,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Start a turn. On `accepted` this request holds the conversation until
   * {@see TurnControl::release()}; on any other answer it holds nothing.
   *
   * @return array{state: string, number: string, reason?: string, changed?: bool, card?: array}
   */
  public function enter(TurnRequest $request): array {
    $entered = FALSE;
    try {
      $answer = $this->refusal($request);
      if ($answer === NULL && !$this->control->takePlace()) {
        $answer = ['state' => self::BUSY, 'reason' => 'The assistant is busy with other people\'s requests.'];
      }
      if ($answer === NULL && !$this->control->take($request->uid, $request->thread)) {
        // It may be this very number, sent twice.
        $answer = $this->refusal($request) ?? ['state' => $this->records->open($request->uid, $request->thread) === [] ? self::STARTING : self::BUSY];
      }
      if ($answer === NULL) {
        // Once more, now that nobody else can change it.
        $this->settleOlder($request->uid, $request->thread);
        $answer = $this->refusal($request) ?? $this->free($request);
      }
      if ($answer === NULL && !$this->records->add($request->uid, $request->number, $request->thread, TurnRecords::ACCEPTED, $request->card)) {
        // Withdrawn at this very moment.
        $answer = $this->ask($request->uid, $request->number);
      }
      if ($answer === NULL) {
        // Deleted in another tab a moment ago, and yet they go on here.
        $this->threads->keep($request->thread, $request->uid);
        $this->control->begin($request);
        $entered = TRUE;
        $answer = ['state' => TurnRecords::ACCEPTED];
      }
      return $answer + ['number' => $request->number];
    }
    finally {
      if (!$entered) {
        $this->control->release();
      }
    }
  }

  /**
   * What became of a number. Changes nothing.
   */
  public function ask(int $uid, string $number): array {
    $row = $this->records->find($uid, $number);
    if ($row !== NULL && in_array($row->state, TurnRecords::OPEN, TRUE) && !$this->control->isHeld($uid, $row->thread)) {
      // It may have ended between the two looks.
      $row = $this->records->find($uid, $number);
      if ($row !== NULL && in_array($row->state, TurnRecords::OPEN, TRUE)) {
        $row->state = TurnRecords::BROKE_OFF;
      }
    }
    if ($row === NULL) {
      return ['state' => self::UNKNOWN, 'number' => $number];
    }
    if (in_array($row->state, TurnRecords::OPEN, TRUE)) {
      return ['state' => (int) $row->stop > 0 ? self::STOPPING : self::WORKING, 'number' => $number, 'thread_id' => $row->thread, 'changed' => (int) $row->stored > 0, 'step' => $row->step];
    }
    return ['state' => $row->state, 'number' => $number, 'thread_id' => $row->thread, 'changed' => (int) $row->stored > 0];
  }

  /**
   * What is worked on in a conversation, or broke off there and is not written
   * down yet; NULL when it is at rest.
   */
  public function running(int $uid, string $thread): ?array {
    $open = $this->records->open($uid, $thread);
    $row = end($open);
    $answer = $row === FALSE ? NULL : $this->ask($uid, $row->number) + ['card' => $row->card];
    return $answer !== NULL && in_array($answer['state'], [self::WORKING, self::STOPPING, TurnRecords::BROKE_OFF], TRUE) ? $answer : NULL;
  }

  /**
   * End a turn at its next step; one that never arrived never starts.
   */
  public function stop(int $uid, string $number, string $thread): array {
    $answer = $this->withdraw($uid, $number, $thread);
    if ($answer['state'] === self::WORKING) {
      $this->records->stop((int) $this->records->find($uid, $number)?->id);
      return $this->ask($uid, $number);
    }
    return $answer;
  }

  /**
   * Make sure: a number that never arrived never starts. Ends no work.
   */
  public function withdraw(int $uid, string $number, string $thread): array {
    $answer = $this->ask($uid, $number);
    if ($answer['state'] !== self::UNKNOWN || !$this->isAllowed($uid)) {
      return $answer;
    }
    // Its message may arrive at this moment: then that row counts.
    $this->records->add($uid, $number, $thread, TurnRecords::WITHDRAWN);
    return $this->ask($uid, $number);
  }

  /**
   * End whatever runs in a conversation; FALSE when nothing does.
   */
  public function stopThread(int $uid, string $thread): bool {
    $open = $this->control->isHeld($uid, $thread) ? $this->records->open($uid, $thread) : [];
    foreach ($open as $row) {
      $this->records->stop((int) $row->id);
    }
    return $open !== [];
  }

  /**
   * Do something with a conversation while no turn runs in it.
   *
   * @return mixed
   *   What it gave, or NULL when a turn is running.
   */
  public function alone(int $uid, string $thread, callable $work): mixed {
    if (!$this->control->take($uid, $thread)) {
      return NULL;
    }
    try {
      $this->settleOlder($uid, $thread);
      return $work();
    }
    finally {
      $this->control->release();
    }
  }

  /**
   * How long a deleted conversation waits for the console to delete it for good.
   *
   * Longer than an outage in which "Undo" could not arrive.
   */
  private const DELETED_WAIT = 3600;

  /**
   * Delete what a person deleted and their console did not finish: a closed tab,
   * a lost line, a turn that was still running (0687).
   */
  public function finishDeleting(): void {
    foreach ($this->threads->deletedBefore(time() - self::DELETED_WAIT) as ['uid' => $uid, 'thread' => $thread, 'number' => $number]) {
      try {
        // It may have been taken back since the list was read.
        if ($this->alone($uid, $thread, fn(): int => $this->threads->deletion($thread, $uid) === $number ? $this->threads->delete($thread, $uid) : 0) === NULL) {
          // A turn runs in it: it ends now, and the next cron deletes.
          $this->stopThread($uid, $thread);
        }
      }
      catch (\Throwable $e) {
        $this->logger->error('A deleted conversation could not be removed: @m', ['@m' => $e->getMessage()]);
      }
    }
  }

  /**
   * Settle every turn whose process is gone, and forget what is long over.
   */
  public function sweep(): void {
    foreach ($this->records->open() as $row) {
      try {
        $this->alone((int) $row->uid, $row->thread, static fn(): bool => TRUE);
      }
      catch (\Throwable $e) {
        // The others count too: FlowDrop's cron comes next.
        $this->logger->error('A turn that broke off could not be ended: @m', ['@m' => $e->getMessage()]);
      }
    }
    $this->records->forgetOld();
  }

  /**
   * Why this may not start, whoever holds the conversation; NULL when it may.
   */
  private function refusal(TurnRequest $request): ?array {
    if ($this->threads->belongsToSomeoneElse($request->thread, $request->uid)) {
      return ['state' => self::REFUSED, 'reason' => 'This conversation isn\'t available. Start a new thread to keep going.'];
    }
    $known = $this->ask($request->uid, $request->number);
    if ($known['state'] !== self::UNKNOWN) {
      return $known;
    }
    if ($this->threads->isLocked($request->thread, $request->uid)) {
      return ['state' => self::REFUSED, 'reason' => 'This conversation is wrapped up. Start a new thread to keep going.'];
    }
    if ($request->numbered && $this->threads->isArchived($request->thread, $request->uid)) {
      return ['state' => self::REFUSED, 'reason' => 'This conversation is archived. Start a new thread to keep going.'];
    }
    return NULL;
  }

  /**
   * The conversation is ours: is it free, and does nothing wait for an answer?
   */
  private function free(TurnRequest $request): ?array {
    $session = $this->threads->sessionId($request->thread, $request->uid);
    if ($session !== NULL && !$this->recovery->release($session)) {
      return ['state' => self::BUSY, 'reason' => 'The assistant is still working on the previous request.'];
    }
    if ($request->numbered && !$this->isAllowed($request->uid)) {
      return ['state' => self::BUSY, 'reason' => 'Too many requests in a short time.'];
    }
    $card = $request->numbered && $request->card === NULL && $session !== NULL ? $this->pipelines->openCard((int) $session) : NULL;
    if ($card !== NULL && $card->uuid() !== $request->insteadOf) {
      return ['state' => TurnRecords::NEEDS_YOU, 'changed' => FALSE, 'card' => ['uuid' => $card->uuid(), 'prompt' => $card->getMessage(), 'schema' => $card->getSchema()]];
    }
    return NULL;
  }

  /**
   * End the turns of a conversation we hold that died. FlowDrop first, the row
   * last: dying here as well, the next one starts over.
   */
  private function settleOlder(int $uid, string $thread): void {
    foreach ($this->records->open($uid, $thread) as $row) {
      $session = (int) $row->stored > 0 ? $this->threads->sessionId($thread, $uid) : NULL;
      if ($session !== NULL) {
        $this->recovery->breakOff($session, $row->message_id === NULL ? NULL : (int) $row->message_id);
      }
      $this->records->end((int) $row->id, TurnRecords::BROKE_OFF, $session === NULL ? NULL : fn() => $this->reply->store((int) $session, TurnReply::BROKE_OFF));
      if ($session !== NULL) {
        $this->recaps->say((int) $session, TurnReply::BROKE_OFF);
      }
    }
  }

  private function isAllowed(int $uid): bool {
    if (!$this->flood->isAllowed('aincient_chat.turn', self::PER_MINUTE, 60, (string) $uid)) {
      return FALSE;
    }
    $this->flood->register('aincient_chat.turn', 60, (string) $uid);
    return TRUE;
  }

}
