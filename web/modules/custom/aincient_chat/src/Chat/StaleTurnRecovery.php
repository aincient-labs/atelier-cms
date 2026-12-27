<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Psr\Log\LoggerInterface;

/**
 * Releases a console thread whose turn went away without ending.
 *
 * FlowDrop refuses a second turn while the session is RUNNING and reads the
 * status alone. If the process disappears in the middle of the graph, nobody
 * clears it, and the thread refuses every later message for good. FlowDrop's
 * own repair in cron skips a session whose run still says "running", and cron
 * is rare on the appliance; so the console repairs at the door, before a turn.
 *
 * Only asked by a request that holds the thread ({@see TurnControl}): then no
 * other console turn is running, and one of the console that died is ended for
 * certain ({@see self::breakOff()}). A run that something else started (an
 * answer given in FlowDrop's inbox) does not hold it, so its job counts as alive
 * for the time a turn may take.
 *
 * It does NOT resume the dead turn: nothing records whether the side effects
 * of its last job landed, so a re-run could apply the same edit twice.
 */
final class StaleTurnRecovery {

  /**
   * Seconds without a sign of life before a run not started by the console is
   * judged at all: between two jobs nothing is running for a moment.
   */
  private const STALE_AFTER = 60;

  /**
   * Seconds after which a running job has no process any more: more than the
   * web server lets a request run (600 s).
   */
  private const DEAD_AFTER = 660;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TurnPipelines $pipelines,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Make a session ready for a turn, if it is not really busy.
   *
   * @return bool
   *   FALSE when something is still working on it.
   */
  public function release(string $sessionId): bool {
    $session = $this->loadSession($sessionId);
    // AWAITING_INPUT is a pause whose resume IS the next message.
    if ($session === NULL || $session->getStatus() !== SessionStatus::Running->value) {
      return TRUE;
    }
    $age = time() - $session->getChangedTime();
    if ($age < self::STALE_AFTER || $this->hasWorkInFlight($session)) {
      return FALSE;
    }
    $this->finish($sessionId);
    // WARNING, not info: a turn died without ending, which is a fault
    // somewhere else, and this line is the only trace of it.
    $this->logger->warning('Released session @session: a turn on it ended without clearing its own status, last touched @age seconds ago.', [
      '@session' => $sessionId,
      '@age' => $age,
    ]);
    return TRUE;
  }

  /**
   * End a turn of the console whose process is gone: its message, its runs with
   * the cards they raised, the session.
   *
   * The message first: FlowDrop's cron starts the run of one that still says
   * "processing" again, up to three times, and without the console's lock.
   */
  public function breakOff(string $sessionId, ?int $messageId): void {
    $message = $messageId === NULL ? NULL : $this->entityTypeManager->getStorage('flowdrop_session_message')->load($messageId);
    if ($message !== NULL && $message->getStatus() !== MessageStatus::Failed->value) {
      $message->setStatus(MessageStatus::Failed->value)->save();
    }
    $this->cancelCards((int) $sessionId);
    $this->finish($sessionId);
    $this->logger->warning('A turn on session @session ended with its process; what was left of it is ended.', ['@session' => $sessionId]);
  }

  /**
   * Cancel the open cards of a session, those of runs below its own included, and
   * FlowDrop's own rows for runs that wait for each other.
   */
  public function cancelCards(int $sessionId): void {
    while (($card = $this->pipelines->waiting($sessionId)) !== NULL) {
      if (!\Drupal::service('flowdrop_interrupt.manager')->cancelInterrupt($card->uuid())) {
        return;
      }
    }
  }

  /**
   * End what is left of a turn: its unfinished runs, their jobs, the session.
   */
  public function finish(string $sessionId): void {
    $session = $this->loadSession($sessionId);
    if ($session === NULL) {
      return;
    }
    foreach ($this->unfinished($session) as $pipeline) {
      $over = in_array($pipeline->getStatus(), PipelineStatus::terminalStatuses(), TRUE);
      foreach ($pipeline->getJobs() as $job) {
        if (in_array($job->getStatus(), [JobStatus::Running->value, JobStatus::Pending->value], TRUE)) {
          $job->markAsCancelled();
          $job->save();
        }
      }
      if (!$over) {
        $pipeline->markAsCancelled();
        $pipeline->save();
      }
    }
    if (in_array($session->getStatus(), [SessionStatus::Running->value, SessionStatus::AwaitingInput->value], TRUE)) {
      $session->setStatus(SessionStatus::Idle->value);
      $session->setCurrentPipelineId(NULL);
      $session->save();
    }
  }

  /**
   * Whether a run of this session has a job that a process can still be on.
   *
   * IDLE jobs are not work in flight: they wait for one that is.
   */
  private function hasWorkInFlight(FlowDropSessionInterface $session): bool {
    foreach ($this->unfinished($session) as $pipeline) {
      foreach ($pipeline->getJobs() as $job) {
        if (in_array($job->getStatus(), [JobStatus::Running->value, JobStatus::Pending->value], TRUE)
          && time() - max($job->getStarted(), $job->getChangedTime()) < self::DEAD_AFTER) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * The unfinished runs of a session with every run below them.
   *
   * @return list<\Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface>
   */
  private function unfinished(FlowDropSessionInterface $session): array {
    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $open = [PipelineStatus::Pending->value, PipelineStatus::Running->value];
    $ids = $storage->getQuery()
      ->condition('session_id', $session->id())
      ->condition('status', $open, 'IN')
      // The system deciding whether a lock is dead, not a person reading.
      ->accessCheck(FALSE)
      ->execute();
    $all = [];
    while ($ids !== []) {
      $all += $ids;
      $below = $storage->getQuery()->condition('parent_pipeline_id', array_values($ids), 'IN')->accessCheck(FALSE)->execute();
      $ids = array_diff_key($below, $all);
    }
    return array_values(array_filter($storage->loadMultiple($all), static fn(mixed $p): bool => $p instanceof FlowDropPipelineInterface));
  }

  /**
   * Loads a session, tolerating a build where FlowDrop is not installed.
   *
   * The chat kernel-test container does not enable FlowDrop, and the dispatcher
   * degrades rather than fails when it is absent; this stays consistent with
   * that rather than making the entity type a hard dependency.
   */
  private function loadSession(string $sessionId): ?FlowDropSessionInterface {
    if (!$this->entityTypeManager->hasDefinition('flowdrop_session')) {
      return NULL;
    }
    $session = $this->entityTypeManager
      ->getStorage('flowdrop_session')
      ->load($sessionId);

    return $session instanceof FlowDropSessionInterface ? $session : NULL;
  }

}
