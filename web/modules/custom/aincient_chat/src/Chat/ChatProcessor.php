<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Session\AccountInterface;
use Aincient\Inference\Deadline;
use Drupal\aincient_chat\Event\ChatEvent;
use Psr\Log\LoggerInterface;

/**
 * The chat conductor.
 *
 * Routes a turn, dispatches it to its FlowDrop workflow, and re-yields the
 * typed event stream (topology §4a).
 *
 * Single lane: every turn runs as a FlowDrop session, which IS the canonical
 * conversation store. The dispatcher's sendMessage() records the user message
 * and the workflow records the assistant reply, so this class persists nothing
 * itself — it is a thin pass-through over the router + dispatcher.
 */
class ChatProcessor implements ChatProcessorInterface {

  /**
   * What a turn may take; the web server gives up at 600.
   */
  public const SECONDS = 540;

  public function __construct(
    private readonly ChatRouterInterface $router,
    private readonly FlowDispatcherInterface $flowDispatcher,
    private readonly LoggerInterface $logger,
    private readonly TurnDoor $door,
    private readonly TurnControl $control,
    private readonly TurnReply $reply,
    private readonly AttachmentTurnPreparer $attachments,
    private readonly AccountInterface $currentUser,
    private readonly UuidInterface $uuid,
    private readonly Deadline $deadline,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function processTurn(string $message, string $threadId, ?string $flowOverride = NULL, ?string $workflow = NULL, array $clientContext = [], ?TurnRequest $request = NULL): \Generator {
    $request ??= $this->ownRequest($threadId, $message);
    yield from $this->turn($request, function () use ($message, $threadId, $flowOverride, $workflow, $clientContext, $request): \Generator {
      yield ChatEvent::status('Getting started…', ['thread_id' => $threadId]);

      $decision = $this->router->route($message, $flowOverride);
      // WHICH lane we picked, and why, is engine detail — a debug-flagged frame
      // so it stays on the wire (and in a technical-detail console) without
      // narrating our own plumbing at someone who asked for a page.
      yield ChatEvent::debugStatus(
        sprintf('Routed to "%s" (%s).', $decision->flow, $decision->reason),
        ['flow' => $decision->flow],
      );
      // The model cannot see an attachment: it reads a description (0347).
      if ($request->refs !== [] && !$this->control->stopping()) {
        $message = $this->attachments->augment($message, $request->refs, $request->uid);
      }
      if ($this->control->stopping()) {
        throw new TurnStoppedException('Stopped before it began.');
      }
      yield from $this->flowDispatcher->dispatch($message, $threadId, $decision->flow, $workflow, $clientContext);
    }, static fn(\Throwable $e): string => 'Something went wrong: ' . $e->getMessage());
  }

  /**
   * {@inheritdoc}
   *
   * The session owns persistence — the resumed workflow records the assistant
   * reply there, and a reload re-hydrates the choice from the session's
   * interrupt state, so nothing is persisted here.
   */
  public function resumeInterrupt(string $interruptId, mixed $response, string $threadId, ?TurnRequest $request = NULL): \Generator {
    $request ??= $this->ownRequest($threadId, '', $interruptId);
    yield from $this->turn($request, function () use ($interruptId, $response, $threadId): \Generator {
      if (!$this->flowDispatcher instanceof ResumableFlowDispatcherInterface) {
        yield ChatEvent::error('This flow can\'t be resumed.');
        return;
      }
      yield from $this->flowDispatcher->resume($interruptId, $response, $threadId);
    }, $this->resumeFailureMessage(...));
  }

  /**
   * One turn from the door to its end (docs/chat-turns.md).
   *
   * Whatever happens in between, it is settled before anybody hears of its end;
   * where even that fails, the row stays open and reads "broke off".
   */
  private function turn(TurnRequest $request, callable $work, callable $explain): \Generator {
    try {
      $answer = $this->door->enter($request);
    }
    catch (\Throwable $e) {
      // Without a word about the number: asking says what became of it.
      $this->logger->error('A chat turn could not begin: @m', ['@m' => $e->getMessage()]);
      yield ChatEvent::error(TurnReply::FAILED);
      yield ChatEvent::done(['thread_id' => $request->thread]);
      return;
    }
    if ($answer['state'] !== TurnRecords::ACCEPTED) {
      yield ChatEvent::turn($answer);
      if (!$request->numbered) {
        yield ChatEvent::error($answer['reason'] ?? 'The operator is still working on your previous request — give it a moment and try again.');
      }
      yield ChatEvent::done(['thread_id' => $request->thread]);
      return;
    }
    $before = $this->deadline->start(self::SECONDS);
    try {
      yield ChatEvent::turn($answer);
      try {
        yield from $work();
        // The dispatcher settles what it stored; what never got that far failed.
        $this->control->settle(TurnRecords::FAILED);
      }
      catch (TurnStoppedException) {
        $this->control->settle(TurnRecords::WITHDRAWN);
        yield ChatEvent::result('Stopped. Nothing was changed.');
      }
      catch (\Throwable $e) {
        $this->logger->error('Chat turn failed: @m', ['@m' => $e->getMessage()]);
        $this->control->settle(TurnRecords::FAILED, !$this->control->isFresh() ? fn() => $this->reply->store((int) $this->control->session(), TurnReply::FAILED) : NULL);
        yield ChatEvent::error($explain($e));
      }
      yield ChatEvent::turn($this->door->ask($request->uid, $request->number));
    }
    finally {
      $this->deadline->restore($before);
      $this->control->release();
    }
    yield ChatEvent::done(['thread_id' => $request->thread]);
  }

  /**
   * A turn nobody gave a number.
   */
  private function ownRequest(string $threadId, string $words, ?string $card = NULL): TurnRequest {
    return new TurnRequest($this->uuid->generate(), (int) $this->currentUser->id(), $threadId, $words, [], $card, numbered: FALSE);
  }

  /**
   * A person-facing reason a resume was refused.
   *
   * The engine refuses an unanswerable interrupt with a published `error_code`
   * (flowdrop 2.6.0) whose accompanying message is explicitly prose that may
   * change between releases — so the code is what we read, and the wording here
   * is ours. The three below are the ones a person can actually cause by using
   * the UI: double-clicking a choice, answering a question a second tab already
   * answered, or coming back to a stale one.
   *
   * Duck-typed on purpose. Both `RefusalCodeInterface` and the exception classes
   * that carry it are `@internal` in 2.6.0 ("Not `@api` yet"), so binding to
   * either by name would couple us to something upstream has reserved the right
   * to move. The code STRINGS are the published contract; `getErrorCode()` is
   * the only thing we ask for, and anything that cannot answer falls through to
   * the generic message.
   */
  private function resumeFailureMessage(\Throwable $e): string {
    $code = method_exists($e, 'getErrorCode') ? (string) $e->getErrorCode() : '';

    return match ($code) {
      'RESOLUTION_IN_PROGRESS' => 'That choice is already being recorded — give it a moment.',
      'INTERRUPT_NOT_PENDING' => 'That choice was already answered.',
      'INTERRUPT_EXPIRED' => 'That choice expired before it was answered.',
      default => 'Could not resume: ' . $e->getMessage(),
    };
  }

}
