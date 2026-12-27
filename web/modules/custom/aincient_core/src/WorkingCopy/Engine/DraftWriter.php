<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Psr\Log\LoggerInterface;

/**
 * The one door for a batch, whoever sends it (0595, 0655): check it, store it,
 * process it, answer. The HTTP push and every agent on the server come through
 * here, so they are all told the same.
 */
final class DraftWriter {

  public function __construct(
    private readonly DraftIntake $intake,
    private readonly DraftProcessor $processor,
    private readonly DraftAnswers $answers,
    private readonly DraftDeferred $deferred,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * @param array $batch
   *   As {@see DraftIntake::accept()} takes it.
   * @param bool $wait
   *   Wait for another request that is writing in the same document. Without it
   *   the answer may still be `queued`, and is finished after the response.
   *
   * @return array{status: int, refusal: \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal|null, answer: array|null}
   *   200 answered, 202 still queued (`answer` in both), or why nothing was
   *   stored.
   */
  public function send(DraftSender $sender, WorkingCopyTarget $target, array $batch, bool $wait = FALSE): array {
    $intake = $this->intake->accept($sender, $target, $batch);
    if (!$intake->isStored()) {
      return ['status' => $intake->status, 'refusal' => $intake->refusal, 'answer' => NULL];
    }
    try {
      $done = $this->processor->process($intake->target, !$wait);
    }
    catch (\Throwable $e) {
      // Stored, so not lost: the next try (after the response, status or
      // cron) finishes it.
      $this->logger->error('Shared drafts: processing @document for a push failed; deferred: @message', [
        '@document' => $intake->target->label(),
        '@message' => $e->getMessage(),
        'exception' => $e,
      ]);
      $done = FALSE;
    }
    $answer = $this->answers->answer((int) $intake->op);
    if ($answer === NULL) {
      // Deleted between store and answer (the page went, M3).
      return ['status' => 404, 'refusal' => new WorkingCopyRefusal(WorkingCopyRefusal::REOPEN, 'That draft no longer exists.'), 'answer' => NULL];
    }
    if (!$done || $answer['state'] !== 'done') {
      $this->deferred->add($intake->target);
      return ['status' => 202, 'refusal' => NULL, 'answer' => $answer];
    }
    return ['status' => 200, 'refusal' => NULL, 'answer' => $answer];
  }

}
