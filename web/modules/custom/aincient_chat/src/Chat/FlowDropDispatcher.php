<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\aincient_chat\Event\ChatEvent;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Psr\Log\LoggerInterface;

/**
 * A real flow dispatcher backed by FlowDrop's session chat-turn verb.
 *
 * Each console turn runs through SessionTurnService::executeTurn() (wait
 * path): FlowDrop posts the user message, executes the session's workflow
 * under the session's pinned orchestrator, writes the assistant reply back to
 * the session, and returns a TurnResult whose status says how the turn ended:
 * - completed      → stream the assistant write-back as the RESULT.
 * - awaiting_input → the workflow paused at an interrupt node (HITL); emit an
 *                    INTERRUPT event. The console renders a widget and posts
 *                    the answer to the resolve endpoint, which resumes the
 *                    paused workflow ({@see resume()}).
 * - paused         → the run hit its iteration/time budget; surface that as a
 *                    plain reply (a "continue" affordance is future work — the
 *                    pipeline carries a resumable system Pause signal).
 * - failed         → an ERROR event.
 *
 * Only called for a turn that came through the door ({@see TurnDoor}): this
 * request holds the thread, and whatever died in it before is ended. Every end
 * is settled together with what it writes last, and then shown. Stop ends a turn
 * between two steps, and the answer then is written here ({@see self::stopped()}).
 *
 * FlowDrop services are resolved lazily (not constructor-injected): the
 * aincient_chat kernel-test container does not enable FlowDrop, so a hard
 * dependency would break the suite. When the modules are absent the dispatch
 * degrades to a friendly RESULT instead of failing the turn.
 */
final class FlowDropDispatcher implements ResumableFlowDispatcherInterface {

  /**
   * The HITL demo lane (ChoiceNode pause/resume) — fixed, not configurable.
   */
  private const CHOICE_DEMO_WORKFLOW = 'aincient_choice_demo';

  /**
   * Deterministic first-run workflow that renders the "connect AI" panel.
   *
   * Pinned to the `onboarding` flow (bypasses the admin-exposed catalog) so the
   * chat controller can force it when no Anthropic key is configured — AI setup
   * is not an opt-in the admin has to expose.
   */
  private const ONBOARDING_WORKFLOW = 'aincient_onboarding';

  /**
   * The orchestrator pinned on every console session.
   *
   * Forces FlowDrop's stategraph orchestrator (cyclic agent loop: loop-back
   * edges + checkpoints) and bounds the loop, so the operator runs as an agent
   * regardless of the workflow's own config or the site default. The session
   * path already defaults to stategraph; this makes it explicit and caps
   * iterations.
   */
  private const ORCHESTRATOR_SETTINGS = [
    'type' => 'flowdrop_stategraph:stategraph',
    // NOTE: an "iteration" is an orchestrator WAVE (one ready-job dispatch
    // batch), not one agent loop — a full reason → gateway → invoke →
    // loop_back cycle spends ~4 waves, so 300 ≈ ~75 agent loops per turn.
    // This is a runaway BACKSTOP, not the everyday terminator: the loop's
    // normal exit is the boolean_gateway on `has_tool_calls` (agent is done).
    // @todo Replace this opaque wave-cap backstop with an explicit loop-count
    //   exit in the graph: extract the buffer `count` (the conversation_buffer
    //   node emits it, and it grows per loop, so it's a monotonic per-loop counter)
    //   via a Data Extractor → compare `count >= N` → boolean_gateway → END.
    //   That counts real agent loops (not waves) and is inspectable in the
    //   editor. Build it via the editor's Console/AI Assistant (don't hand-edit
    //   the workflow YAML); then this cap can drop back to a low safety value.
    'max_iterations' => 300,
    // Request-local checkpointer, EXPLICITLY: the operator's conversation
    // lives in the VISIBLE memory-backed buffer (the conversation_buffer
    // nodes / memory_read), not in a stategraph state channel — and job
    // outputs are entity-persisted — so a HITL resume needs no graph-state
    // restore. A persisted checkpoint would actively hurt: the orchestrator
    // resumes any NEW run from the thread's latest checkpoint, leaking
    // run-scoped state (iterationCount, isComplete) across turns (the
    // 2026-06-05 "same reply every turn" bug; upstream radar #8/#9).
    // Explicit (not omitted) because pin keys overwrite the stale `entity`
    // value stored on pre-existing console sessions, and because the local
    // contrib #8 patch defaults session runs to `entity`.
    'checkpointer_type' => 'memory',
    //
    // The loop's wall-clock budget in seconds (the stategraph maps the common
    // `timeout` setting to ExecutionConfig::maxExecutionTime). Session
    // settings WIN over the workflow/site default, so without this key the
    // loop would run unbudgeted. On breach the pipeline pauses with a
    // resumable system Pause signal (paused_reason=time_budget). The web
    // stack leaves ~60s headroom above this budget: DDEV PHP-FPM
    // max_execution_time 600s + nginx fastcgi_read_timeout 10m (see
    // .ddev/php/timeouts.ini); the appliance PHP max_execution_time 600s +
    // Apache Timeout 600s (see docker/Dockerfile).
    // Below what the turn has (ChatProcessor::SECONDS), so that it is this one
    // that ends a long loop, with its own sentence.
    'timeout' => 480,
  ];

  /**
   * The answer of a run that ended well and said nothing.
   */
  private const FINISHED = 'The flow finished.';

  /**
   * FlowDrop services this dispatcher needs at runtime.
   */
  private const REQUIRED_SERVICES = [
    'flowdrop_session.service',
    'flowdrop_session.turn_service',
    'flowdrop_interrupt.manager',
  ];

  public function __construct(
    private readonly LoggerInterface $logger,
    private readonly WorkflowCatalog $catalog,
    private readonly StaleTurnRecovery $staleTurns,
    private readonly TurnScratchpadSweeper $scratchpadSweeper,
    private readonly TurnPipelines $pipelines,
    private readonly TurnRecapRecorder $recaps,
    private readonly DocsAnswerVerifier $docsVerifier,
    private readonly TurnControl $control,
    private readonly TurnRecords $records,
    private readonly TurnReply $reply,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function dispatch(string $message, string $threadId, string $flow, ?string $workflow = NULL, array $clientContext = []): \Generator {
    foreach (self::REQUIRED_SERVICES as $sid) {
      if (!\Drupal::hasService($sid)) {
        yield ChatEvent::result('FlowDrop is not enabled, so this flow can\'t run yet.');
        return;
      }
    }

    $sessions = \Drupal::service('flowdrop_session.service');
    $turns = \Drupal::service('flowdrop_session.turn_service');

    $workflowId = $this->workflowForFlow($flow, $workflow);
    $workflow = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_workflow')
      ->load($workflowId);
    if ($workflow === NULL) {
      $this->logger->warning('FlowDrop workflow @id not found.', ['@id' => $workflowId]);
      yield ChatEvent::result('That flow is not installed yet.');
      return;
    }

    // Name the agent, not the engine: "FlowDrop" is an implementation
    // dependency like Drupal, and the workflow's label is what the user already
    // sees in the agent picker ("Page Studio", "Atelier Assistant").
    yield ChatEvent::status(
      sprintf('Handing this to %s…', (string) $workflow->label()),
      ['flow' => $flow],
    );

    // One FlowDrop session per console thread (reused), so repeated turns
    // don't spawn a new session each time.
    $session = $this->sessionForThread($sessions, $workflow, $threadId);
    $this->control->in((int) $session->id());
    yield from $this->runTurn($sessions, $turns, $workflow, $workflowId, $session, $message, $flow, $clientContext);
  }

  /**
   * One turn on a session this request holds.
   */
  private function runTurn(object $sessions, object $turns, object $workflow, string $workflowId, object $session, string $message, string $flow, array $clientContext): \Generator {
    try {
      // The wait path executes the turn inline within this request (we hold
      // it open to stream SSE anyway) and returns the final stop status with
      // the assistant write-back ids.
      // Per-turn client context (the page studio's draft schema, the brand
      // console's preview draft, …) rides in as the workflow's declared
      // `variables` input — each agent maps it into a system-prompt
      // PromptTemplate node. Already filtered to non-empty by the controller.
      // It lives only in turn state — the persisted conversation buffer is
      // untouched, and no value leaks onto an ambient side channel.
      $inputs = $this->offerableInputs($workflow, $clientContext);
      $turn = $turns->executeTurn(
        (string) $session->id(),
        $message,
        new TurnOptions(wait: TRUE, inputs: $inputs),
      );
    }
    catch (\Throwable $e) {
      if ($this->control->isFresh()) {
        // Nothing was stored, so there is nothing to answer in the conversation.
        throw $this->control->stopping() ? new TurnStoppedException('Stopped before it began.', 0, $e) : $e;
      }
      if ($this->control->stopping()) {
        yield from $this->stopped((int) $session->id());
        return;
      }
      // Wait-path execution failures propagate rather than folding into the
      // result; turn them into a chat error instead of a broken stream.
      $this->logger->error('FlowDrop turn failed: @m', ['@m' => $e->getMessage()]);
      yield from $this->failed((int) $session->id());
      return;
    }

    // Pressed Stop, and it came in time. A turn that was through already
    // answers as always.
    if ($this->control->stopping() && $this->pipelineStatus($turn->pipelineId) !== 'completed') {
      yield from $this->stopped((int) $session->id(), $turn->pipelineId);
      return;
    }

    // Tier-B hygiene: a terminal turn's scratchpad is dead weight. Paused and
    // awaiting-input turns continue in the same pipeline and keep it.
    $this->scratchpadSweeper->dropIfTerminal((string) $turn->status, $turn->pipelineId);

    switch ($turn->status) {
      case $turn::STATUS_AWAITING_INPUT:
        // The workflow paused at an interrupt node (HITL): the input request
        // IS the assistant's reply for this turn. The console posts the answer
        // to the interrupt endpoint, which resumes the workflow and streams the
        // rest.
        yield from $this->waits((int) $session->id(), $turn->pipelineId, $flow);
        return;

      case $turn::STATUS_PAUSED:
        $this->logger->notice('FlowDrop turn paused (pipeline @id, reason @reason).', [
          '@id' => $turn->pipelineId ?? '?',
          '@reason' => $this->pausedReason($turn->pipelineId),
        ]);
        yield from $this->says((int) $session->id(), TurnReply::PAUSED, $turn->pipelineId);
        return;

      case $turn::STATUS_FAILED:
        // A failed pipeline does NOT mean a fruitless turn. One bad tool call
        // marks the run failed, but the agent loop keeps going and usually
        // recovers — we watched it re-issue a `preview_page` with correctly
        // typed args seconds after the first was rejected, succeed, and then
        // have that success thrown away here because this branch returned an
        // error and nothing else. Salvage first: surface whatever the turn
        // actually produced, and fall back to the error only when it produced
        // nothing. (The deeper fix — a tool failure that degrades instead of
        // failing the run — is the reserved `error` port work in plans/.)
        $salvaged = $this->harvestTurnWidgets($turn->pipelineId);
        $rescued = $this->chatOutputMessage($turn->pipelineId);
        if ($rescued !== '' && !$this->isNodeStatusEcho($rescued)) {
          $this->repairStatusEcho($turn->assistantMessageIds, $rescued);
          yield from $this->answer((int) $session->id(), $rescued, $salvaged, $turn->assistantMessageIds, $turn->pipelineId);
        }
        elseif ($salvaged !== []) {
          // Work landed but the agent never got to speak — say so plainly
          // rather than claiming failure over a preview the user can see.
          yield from $this->answer((int) $session->id(), TurnReply::PARTLY, $salvaged, [], $turn->pipelineId);
        }
        else {
          yield from $this->failed((int) $session->id(), $turn->pipelineId);
        }
        return;

      default:
        // STATUS_COMPLETED (and any future statuses) → the assistant
        // write-back is the result. A workflow may instead write back a widget
        // envelope, which resultEvents() unwraps into a tool-call + summary.
        //
        // When the operator runs as an agent, a workflow-as-tool's widget
        // envelope is NOT the final reply — it's buried in an Invoke node's
        // tool results and fed back to the agent, which answers in prose. Surface
        // those tool-produced widgets first (so the card renders inline), then
        // the agent's prose. The direct path has no Invoke jobs, so this is a
        // no-op there and resultEvents() still does the unwrapping.
        $text = $this->assistantText($turn->assistantMessageIds);
        // A write-back that captured the chat_output NODE'S STATUS instead of the
        // message it was handed ("success") is not a reply — recover the real
        // text from the node's input and repair the stored message in place.
        if ($this->isNodeStatusEcho($text)) {
          $recovered = $this->chatOutputMessage($turn->pipelineId);
          if ($recovered !== '') {
            $this->repairStatusEcho($turn->assistantMessageIds, $recovered);
            $text = $recovered;
          }
        }
        if ($text === '') {
          $text = $this->chatOutputMessage($turn->pipelineId) ?: self::FINISHED;
        }
        $widgets = $this->harvestTurnWidgets($turn->pipelineId);
        $text = $this->truthful($text, $widgets, (int) $session->id(), $turn->assistantMessageIds);
        $text = yield from $this->checkAgainstDocs($text, $turn->pipelineId, (int) $session->id(), $turn->assistantMessageIds, $message, $workflowId);
        yield from $this->answer((int) $session->id(), $text, $widgets, $turn->assistantMessageIds, $turn->pipelineId);
    }
  }

  /**
   * The end of a turn that was done: its cards and text are kept together with
   * its record, and only then shown.
   */
  private function answer(int $sessionId, string $text, array $widgets, array $messageIds, ?string $pipelineId, string $state = TurnRecords::DONE, string $interruptId = ''): \Generator {
    // The same id live and in the history: what a card changes is done once.
    $number = (string) $this->control->request()?->number;
    $widgets = array_map(static fn(array $widget, int $i): array => $widget + ['id' => $number . ':' . $i], $widgets, array_keys($widgets));
    $this->control->settle($state, function () use ($sessionId, $text, $widgets, $messageIds, $pipelineId, $interruptId): void {
      // Nothing of the run carries the text yet: keep it, or a reload loses it.
      $messageIds = $messageIds !== [] ? $messageIds : $this->reply->store($sessionId, $text, $pipelineId, $interruptId);
      $this->persistTurnWidgets($sessionId, $widgets, $messageIds);
    });
    $this->recaps->record($sessionId, $widgets);
    foreach ($widgets as $widget) {
      yield ChatEvent::toolCall($widget['widget'], $widget['payload'], $widget['id']);
    }
    yield from $this->resultEvents($text);
  }

  /**
   * The end of a turn in a sentence of ours: for a reload and for the model too.
   */
  private function says(int $sessionId, string $text, ?string $pipelineId = NULL, string $state = TurnRecords::DONE): \Generator {
    $this->control->settle($state, fn() => $this->reply->store($sessionId, $text, $pipelineId));
    $this->recaps->say($sessionId, $text);
    yield $state === TurnRecords::FAILED ? ChatEvent::error($text) : ChatEvent::result($text);
  }

  private function failed(int $sessionId, ?string $pipelineId = NULL): \Generator {
    yield from $this->says($sessionId, TurnReply::FAILED, $pipelineId, TurnRecords::FAILED);
  }

  /**
   * The end of a turn whose run waits: for the person, or because a run below
   * it is at its budget, which nobody can answer.
   */
  private function waits(int $sessionId, ?string $pipelineId, string $flow): \Generator {
    $card = $this->pipelines->openCard($sessionId);
    if ($card === NULL) {
      $this->staleTurns->cancelCards($sessionId);
      yield from $this->says($sessionId, TurnReply::PAUSED, $pipelineId);
      return;
    }
    $this->control->settle(TurnRecords::NEEDS_YOU);
    yield ChatEvent::interrupt($card->uuid(), $card->getMessage(), $card->getSchema(), ['session_id' => $sessionId, 'flow' => $flow]);
  }

  /**
   * The answer of a turn the person stopped: the cards of what it did until
   * then, and a sentence written here, kept for a reload and for the model.
   */
  private function stopped(int $sessionId, ?string $pipelineId = NULL): \Generator {
    $pipelineId ??= $this->lastPipeline($sessionId);
    if ($pipelineId !== NULL) {
      $this->scratchpadSweeper->dropIfTerminal('cancelled', $pipelineId);
    }
    // A question of the last step goes with the turn it belongs to.
    $this->staleTurns->cancelCards($sessionId);
    $this->staleTurns->finish((string) $sessionId);
    $widgets = $this->harvestTurnWidgets($pipelineId);
    $text = $widgets === []
      ? 'Stopped. Nothing was changed.'
      : 'Stopped. The card' . (count($widgets) === 1 ? '' : 's') . ' above say' . (count($widgets) === 1 ? 's' : '') . ' what was done until then.';
    // Stored first: the recap of the cards is added to what the model reads last.
    $this->recaps->say($sessionId, $text);
    yield from $this->answer($sessionId, $text, $widgets, [], $pipelineId, TurnRecords::STOPPED);
  }

  /**
   * The newest top-level run of a session.
   */
  private function lastPipeline(int $sessionId): ?string {
    $ids = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline')->getQuery()
      ->accessCheck(FALSE)
      ->condition('session_id', $sessionId)
      ->notExists('parent_pipeline_id')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    return $ids === [] ? NULL : (string) reset($ids);
  }

  /**
   * The brand assistant's reply, or what really happened when that differs.
   */
  private function truthful(string $text, array $widgets, int $sessionId, array $messageIds): string {
    $outcome = BrandOutcome::reply($widgets);
    if ($outcome === NULL) {
      return $text;
    }
    $this->replaceStoredReply($messageIds, $text, $outcome);
    $this->recaps->reviseLastReply($sessionId, $text, $outcome);
    return $outcome;
  }

  /**
   * Run the docs verifier on a reply whose turn used the docs tools (0525).
   *
   * Only plain-prose replies are checked (a widget envelope is not a claim), and
   * only when the turn retrieved docs text — that text is the verifier's whole
   * world. A revision replaces the reply everywhere it lives: what streams now,
   * the stored session message (what a reload shows) and the model's buffer
   * (what its next turn remembers).
   *
   * @return \Generator<int, \Drupal\aincient_chat\Event\ChatEvent, mixed, string>
   *   Yields status frames; returns the reply to show.
   */
  private function checkAgainstDocs(string $text, ?string $pipelineId, int $sessionId, array $messageIds, string $question = '', string $workflowId = ''): \Generator {
    if (trim($text) === '' || WidgetEnvelope::decode($text) !== NULL) {
      return $text;
    }
    [$evidence, $toolResults] = $this->toolResults($pipelineId);
    $agentSearched = $evidence !== [];
    if (!$agentSearched && $workflowId === WorkflowCatalog::FALLBACK_WORKFLOW && \Drupal::hasService('aincient_core.search_index')) {
      // The General assistant answered without searching (eval 2026-11-13:
      // "where do I change colours" → straight from its prompt). Its reply is
      // still checked — against the docs search for the user's own question,
      // so a claim the docs don't back can't slip through by skipping the tool.
      $index = \Drupal::service('aincient_core.search_index');
      $evidence = [$index::formatDocsHits($question, $index->searchDocs($question, 5))];
    }
    if ($evidence === []) {
      return $text;
    }
    $facts = DocsAnswerVerifier::consoleFacts($workflowId !== '' ? $workflowId : WorkflowCatalog::FALLBACK_WORKFLOW);
    yield ChatEvent::status('Checking the answer against the docs…');
    $check = $this->docsVerifier->verify($text, $facts === '' ? $evidence : array_merge($evidence, [$facts]), $toolResults);
    yield ChatEvent::debugStatus(sprintf('Docs check: %s%s', $check['status'], $check['unsupported'] === [] ? '' : ' — removed: ' . implode(' | ', $check['unsupported'])), ['docs_check' => $check['status'], 'docs_removed' => $check['unsupported']]);
    if ($check['status'] === 'supported' && $agentSearched) {
      // A grounded answer names its source: add the top page when the reply
      // links none (the eval's alt-text answer was right but unsourced).
      $withLink = self::withDocsLink($text, $evidence);
      if ($withLink !== $text) {
        $check = ['status' => 'revised', 'text' => $withLink, 'unsupported' => []];
      }
    }
    if ($check['status'] === 'revised' && $agentSearched && $check['unsupported'] !== []) {
      $check['text'] = self::withDocsLink($check['text'], $evidence);
    }
    if (!$agentSearched && in_array($check['status'], ['supported', 'revised'], TRUE) && !str_contains($check['text'], 'aincient-labs.com/docs')) {
      // The assistant skipped the search but its checked reply names a room
      // or page the dispatcher's search found: link that page, so the answer
      // still names its source (eval G5: "where do I change colours", 0/3).
      $source = DocsAnswerVerifier::namedSource($check['text'], $evidence);
      if ($source !== '') {
        $check = [
          'status' => 'revised',
          'text' => rtrim($check['text']) . "\n\nMore in the docs: " . $source,
          'unsupported' => $check['unsupported'],
        ];
        yield ChatEvent::debugStatus('Docs link added from the dispatcher search: ' . $source, ['docs_link' => 'dispatcher']);
      }
    }
    elseif (!$agentSearched && $check['status'] === 'revised' && str_contains($check['text'], 'aincient-labs.com/docs')) {
      // The check's rewrite already linked a page from the dispatcher search.
      yield ChatEvent::debugStatus('Docs link from the dispatcher search kept by the check', ['docs_link' => 'dispatcher']);
    }
    if ($check['status'] === 'supported' || $check['status'] === 'skipped') {
      return $text;
    }
    $this->logger->notice('Docs check revised a reply (pipeline @p): @claims', [
      '@p' => $pipelineId ?? '?',
      '@claims' => implode(' | ', $check['unsupported']),
    ]);
    $this->replaceStoredReply($messageIds, $text, $check['text']);
    $this->recaps->reviseLastReply($sessionId, $text, $check['text']);
    return $check['text'];
  }

  /**
   * The reply plus a "More in the docs" link when it links no docs page.
   */
  private static function withDocsLink(string $text, array $evidence): string {
    if (str_contains($text, 'aincient-labs.com/docs')) {
      return $text;
    }
    $source = DocsAnswerVerifier::firstSource($evidence);
    return $source === '' ? $text : rtrim($text) . "\n\nMore in the docs: " . $source;
  }

  /**
   * The tools' results from a turn's job trail, in order.
   *
   * @return array{list<string>, list<string>}
   *   What the docs tools returned, and what the others did.
   */
  private function toolResults(?string $pipelineId): array {
    if ($pipelineId === NULL || $pipelineId === '') {
      return [[], []];
    }
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline');
    $evidence = $others = [];
    foreach ($storage->loadMultiple($this->pipelines->withDescendants($pipelineId)) as $pipeline) {
      if (!method_exists($pipeline, 'getJobs')) {
        continue;
      }
      foreach ($pipeline->getJobs() as $job) {
        $output = (string) ($job->get('output_data')->value ?? '');
        if (!str_contains($output, 'tool_results') && !str_contains($output, 'tool_messages')) {
          continue;
        }
        $data = json_decode($output, TRUE);
        $rows = is_array($data) ? ($data['tool_results'] ?? $data['tool_messages'] ?? NULL) : NULL;
        foreach (is_array($rows) ? $rows : [] as $row) {
          $content = $row['content'] ?? NULL;
          if (!is_string($content)) {
            continue;
          }
          $inner = json_decode($content, TRUE);
          $candidate = is_array($inner) && isset($inner['message']) && is_string($inner['message']) ? $inner['message'] : $content;
          if (DocsAnswerVerifier::isEvidence($candidate)) {
            $evidence[$candidate] = $candidate;
          }
          else {
            $others[$candidate] = $candidate;
          }
        }
      }
    }
    return [array_values($evidence), array_values($others)];
  }

  /**
   * Rewrite the stored assistant message that carried the original reply.
   */
  private function replaceStoredReply(array $messageIds, string $original, string $revised): void {
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_session_message');
    foreach ($messageIds as $id) {
      try {
        $message = $storage->load($id);
        if ($message !== NULL && trim((string) $message->getContent()) === trim($original)) {
          $message->set('content', $revised)->save();
        }
      }
      catch (\Throwable $e) {
        $this->logger->warning('Could not store the checked reply (@id): @msg', ['@id' => $id, '@msg' => $e->getMessage()]);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function resume(string $interruptId, mixed $response, string $threadId): \Generator {
    foreach (self::REQUIRED_SERVICES as $sid) {
      if (!\Drupal::hasService($sid)) {
        yield ChatEvent::error('FlowDrop is not enabled, so this flow can\'t resume.');
        return;
      }
    }

    $interrupts = \Drupal::service('flowdrop_interrupt.manager');
    $sessions = \Drupal::service('flowdrop_session.service');

    $interrupt = $interrupts->getInterrupt($interruptId);
    if ($interrupt === NULL) {
      yield ChatEvent::error('That choice has expired or was already answered.');
      return;
    }
    // Capture the paused pipeline NOW, before resolving: a workflow-as-tool that
    // produced a widget envelope runs in this same pipeline once resumed (the
    // operator's confirmation gate pauses here, then the Invoke node runs), and
    // the session's current_pipeline_id is cleared on completion — so this is the
    // only reliable handle for the post-resume widget harvest below.
    $pipelineId = $interrupt->getPipelineId();
    // An interrupt raised inside the agent engine (0463) belongs to the
    // ENGINE's pipeline, a child of the turn's. The turn's chat_output, its
    // session and the tree its widgets live in all hang off the ROOT.
    $rootId = $this->pipelines->root($pipelineId);
    $nested = $rootId !== NULL && $rootId !== '' && $rootId !== $pipelineId;
    // Capture the session before resolving (the field persists either way). A
    // nested interrupt carries none, so read it off the root run.
    $sessionId = (int) ($interrupt->getSessionId() ?? 0);
    if ($sessionId === 0 && $nested) {
      $sessionId = $this->pipelines->sessionId($rootId) ?? 0;
    }

    // Ownership (0511): only the person whose console thread raised the
    // interrupt may answer it. The interrupt id alone proves nothing, and the
    // body's thread_id is the caller's claim, so both are checked against the
    // session the interrupt actually belongs to. The refusal reads like an
    // expired choice so it does not confirm that someone else's exists.
    if (!$this->ownsSession($sessionId, $threadId)) {
      yield ChatEvent::error('That choice has expired or was already answered.');
      return;
    }

    $this->control->in($sessionId);
    // Asked again under the lock: open, and its run is really waiting for it.
    // One whose run died in between is answered for nobody.
    $stored = \Drupal::entityTypeManager()->getStorage('flowdrop_interrupt')->loadUnchanged($interrupt->id());
    if ($stored === NULL || !$stored->isPending() || $this->pipelineStatus($pipelineId) !== 'paused') {
      $last = $this->records->lastOfCard((int) \Drupal::currentUser()->id(), $interruptId);
      if ($last === NULL && $stored?->isPending()) {
        // Its run died. Or it would stand in the way of the next message.
        $this->staleTurns->cancelCards($sessionId);
      }
      yield ChatEvent::error($last === NULL ? 'This question is no longer open.' : 'That choice was already answered.');
      return;
    }
    yield from $this->resumeTurn($sessions, $interrupts, $interruptId, $response, $sessionId, $pipelineId, $rootId, $nested);
  }

  /**
   * Answers an interrupt on a session this request holds.
   */
  private function resumeTurn(object $sessions, object $interrupts, string $interruptId, mixed $response, int $sessionId, ?string $pipelineId, ?string $rootId, bool $nested): \Generator {
    yield ChatEvent::status('Recording your choice…', ['flow' => 'flowdrop']);
    $turnId = $nested ? $rootId : $pipelineId;
    $before = $sessions->getAssistantMessageIdsForExecution((string) $sessionId, (string) $turnId);

    // Resolving dispatches an event that resumes the pipeline synchronously
    // (routed to the workflow's declared orchestrator via the executor
    // resolver, so a stategraph agent loop resumes as a stategraph; a nested
    // interrupt resumes the engine and then the studio run above it).
    try {
      $interrupts->resolveInterrupt($interruptId, $response, (int) \Drupal::currentUser()->id());
    }
    catch (\Throwable $e) {
      if (!$this->control->stopping()) {
        throw $e;
      }
      if ($this->control->isFresh()) {
        throw new TurnStoppedException('Stopped before it began.', 0, $e);
      }
      yield from $this->stopped($sessionId, $turnId);
      return;
    }

    // How it ended is what its run says. The text comes from this run only: the
    // last message of the conversation may be an older answer.
    $status = $this->pipelineStatus($turnId);
    if ($this->control->stopping() && $status !== 'completed') {
      yield from $this->stopped($sessionId, $turnId);
      return;
    }
    // The flow may pause again (chained HITL), or at its budget.
    if ($status === 'paused') {
      yield from $this->waits($sessionId, $turnId, 'flowdrop');
      return;
    }
    $this->scratchpadSweeper->dropIfTerminal($status, $turnId);
    if ($status !== 'completed') {
      yield from $this->failed($sessionId, $turnId);
      return;
    }

    // Tool-produced widgets (e.g. an approved weather lookup), and the agent's
    // prose. FlowDrop writes a resumed turn's reply only for an interrupt bound
    // to a session, which a nested one is not: then it is stored with them.
    $widgets = $this->harvestTurnWidgets($turnId);
    $messageIds = array_values(array_diff($sessions->getAssistantMessageIdsForExecution((string) $sessionId, (string) $turnId), $before));
    $text = $messageIds === [] ? $this->chatOutputMessage($turnId) : $this->assistantText($messageIds);
    if ($this->isNodeStatusEcho($text) || $text === '') {
      $text = $this->chatOutputMessage($turnId) ?: self::FINISHED;
      $this->repairStatusEcho($messageIds, $text);
    }
    yield from $this->answer($sessionId, $this->truthful($text, $widgets, $sessionId, $messageIds), $widgets, $messageIds, $turnId, interruptId: $interruptId);
  }

  /**
   * The client context narrowed to what this workflow actually declares.
   *
   * Per-turn client context is OFFERED by the platform, not demanded by the
   * caller: `variables` carries the studio's draft plus the context policy
   * (DECISIONS 0379), and a workflow opts in by declaring the port. FlowDrop's
   * launcher is strict — an undeclared key is a hard refusal — which is right
   * for a real parameter (`location` on the weather flow) and wrong for ambient
   * context: it turned every workflow that declares no inputs (onboarding, the
   * first-run path; any hand-authored flow) into a dead chat with "The flow hit
   * an unexpected error".
   *
   * Dropping is logged, never silent. A workflow that was SUPPOSED to carry the
   * policy and lost it is the 0379 bug back with no symptom, so the drop has to
   * leave a trace somewhere a human looks. The build-time half of the contract
   * is {@see \Drupal\Tests\aincient_chat\Kernel\ContextPolicyReachesAgentsTest}.
   *
   * @param object $workflow
   *   The resolved workflow entity.
   * @param array<string, mixed> $clientContext
   *   The offered inputs.
   *
   * @return array<string, mixed>
   *   Only the offers this workflow declares a port for.
   */
  private function offerableInputs(object $workflow, array $clientContext): array {
    if ($clientContext === []) {
      return [];
    }
    $declared = [];
    foreach ((array) $workflow->getInputPorts() as $port) {
      if (is_array($port) && isset($port['name'])) {
        $declared[] = (string) $port['name'];
      }
    }
    $accepted = array_intersect_key($clientContext, array_flip($declared));
    $dropped = array_keys(array_diff_key($clientContext, $accepted));
    if ($dropped !== []) {
      $this->logger->warning(
        'Workflow @id declares no input port for @keys, so that context was not offered to the agent.',
        ['@id' => (string) ($workflow->id() ?? '(new)'), '@keys' => implode(', ', $dropped)],
      );
    }
    return $accepted;
  }

  /**
   * The workflow id a console flow runs.
   *
   * The default lane runs the user's pick when it's in the admin-exposed
   * catalog, otherwise the configured default (`aincient_chat.settings`,
   * /admin/config/aincient-chat) — {@see WorkflowCatalog::resolve()} is the
   * gate, so an unexposed id can never be dispatched. The `/choose` demo lane
   * stays pinned. Note: the pick only matters for a NEW thread — an existing
   * thread reuses its session, and the session keeps the workflow it was
   * created with.
   */
  private function workflowForFlow(string $flow, ?string $requested): string {
    if ($flow === 'onboarding') {
      return self::ONBOARDING_WORKFLOW;
    }
    if ($flow === 'flowdrop') {
      return self::CHOICE_DEMO_WORKFLOW;
    }
    return $this->catalog->resolve($requested);
  }

  /**
   * Whether a session is the current user's console session for a thread.
   *
   * @param int $sessionId
   *   The session an interrupt belongs to (0 when none could be found).
   * @param string $threadId
   *   The console thread the caller says it answers for.
   */
  private function ownsSession(int $sessionId, string $threadId): bool {
    if ($sessionId === 0 || $threadId === '') {
      return FALSE;
    }
    $session = \Drupal::entityTypeManager()->getStorage('flowdrop_session')->load($sessionId);
    if ($session === NULL) {
      return FALSE;
    }
    return (int) $session->getOwnerId() === (int) \Drupal::currentUser()->id()
      && $session->getName() === 'console:' . $threadId;
  }

  /**
   * The reusable FlowDrop session for a console thread, or a new one.
   *
   * Keyed 1:1 to the console thread (session name "console:<threadId>") so a
   * conversation maps to a single FlowDrop session instead of one per turn. A
   * question still open is cancelled in the moment the message that replaces it
   * is stored ({@see \Drupal\aincient_chat\Hook\TurnHooks}), not before.
   */
  private function sessionForThread(object $sessions, object $workflow, string $threadId): object {
    $name = 'console:' . $threadId;
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_session');
    // Only the caller's own session is reused (0511): ChatController refuses a
    // thread id that belongs to someone else, and this keeps the dispatcher
    // from replaying another person's conversation even if a caller didn't.
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('name', $name)
      ->condition('uid', (int) \Drupal::currentUser()->id())
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    if ($ids !== []) {
      $session = $storage->load((int) reset($ids));
      if ($session !== NULL) {
        // Re-assert the pin on reused sessions. Only this dispatcher writes
        // console session settings, so the CURRENT pin is authoritative —
        // pin keys overwrite stale stored values (a session created under an
        // older cap/budget picks the new one up on its next turn); keys the
        // pin doesn't manage are preserved.
        $settings = $session->getOrchestratorSettings();
        $merged = self::ORCHESTRATOR_SETTINGS + $settings;
        if ($merged !== $settings) {
          $session->setOrchestratorSettings($merged)->save();
        }
        return $session;
      }
    }
    return $this->createPinnedSession($sessions, $workflow, $name);
  }

  /**
   * Create a console session with the agent-loop orchestrator pinned.
   *
   * Forces FlowDrop's stategraph orchestrator — the cyclic agent loop with
   * loop-back edges + checkpoints — and bounds the loop, overriding both the
   * workflow's own config and the site default. The session-level setting wins
   * (see SessionExecutionService::getOrchestratorSettings()), so the operator
   * workflow stays orchestrator-agnostic in config.
   */
  private function createPinnedSession(object $sessions, object $workflow, string $name): object {
    $session = $sessions->createSession($workflow, $name);
    $session->setOrchestratorSettings(self::ORCHESTRATOR_SETTINGS)->save();
    return $session;
  }

  /**
   * The concatenated text of the turn's assistant write-back messages.
   *
   * @param array<int, string> $messageIds
   *   Assistant message ids from the TurnResult.
   */
  private function assistantText(array $messageIds): string {
    if ($messageIds === []) {
      return '';
    }
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_session_message');
    $texts = [];
    foreach ($messageIds as $id) {
      $message = $storage->load($id);
      if ($message !== NULL) {
        $text = trim((string) $message->getContent());
        if ($text !== '') {
          $texts[] = $text;
        }
      }
    }
    return implode("\n\n", $texts);
  }

  /**
   * The bare words a node's `status` uses. Never a real assistant reply.
   */
  private const NODE_STATUS_WORDS = ['success', 'completed', 'failed', 'error', 'skipped', 'pending', 'running', 'ok'];

  /**
   * TRUE if a write-back is a node STATUS that leaked into the reply slot.
   *
   * FlowDrop writes the turn's assistant message from the `chat_output` node.
   * When it captures that node's OUTPUT (`{"status":"success"}`) rather than the
   * `message` input it was handed, the thread shows the single word "success" and
   * the real sentence is lost — the failure mode users kept reporting as "the
   * agent replied success and did nothing" (the work HAD happened).
   *
   * Detection is deliberately narrow: an exact, case-insensitive match on a bare
   * status word. A genuine reply is a sentence; it is never the single token
   * "success". Anything longer is left alone.
   */
  private function isNodeStatusEcho(string $text): bool {
    return in_array(strtolower(trim($text)), self::NODE_STATUS_WORDS, TRUE);
  }

  /**
   * The message a turn's `chat_output` node was GIVEN — its input, not its status.
   *
   * The authoritative reply text when the write-back captured a status instead:
   * the workflow put the sentence on the node's `message` input, so that input is
   * what the user was meant to read. The LAST chat_output job wins (an agent loop
   * can pass through more than one; the final one is the turn's answer).
   */
  private function chatOutputMessage(?string $pipelineId): string {
    if ($pipelineId === NULL || $pipelineId === '') {
      return '';
    }
    $pipeline = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline')->load($pipelineId);
    if ($pipeline === NULL || !method_exists($pipeline, 'getJobs')) {
      return '';
    }
    $text = '';
    foreach ($pipeline->getJobs() as $job) {
      if (!method_exists($job, 'getMetadataValue') || $job->getMetadataValue('node_type_id') !== 'chat_output') {
        continue;
      }
      $input = json_decode((string) ($job->get('input_data')->value ?? ''), TRUE);
      $message = is_array($input) ? trim((string) ($input['message'] ?? '')) : '';
      if ($message !== '') {
        $text = $message;
      }
    }
    return $text;
  }

  /**
   * Rewrite a status-echo write-back with the message it should have carried.
   *
   * Repairing the STORED message (rather than only what we stream now) is what
   * makes the reload consistent: {@see SessionThreadStore} replays a thread from
   * these rows, so a live-only fix would show the real sentence once and "success"
   * forever after. Best-effort — a failure here must never break the turn, which
   * is already streaming its answer.
   */
  private function repairStatusEcho(array $messageIds, string $text): void {
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_session_message');
    foreach ($messageIds as $id) {
      try {
        $message = $storage->load($id);
        if ($message !== NULL && $this->isNodeStatusEcho((string) $message->getContent())) {
          $message->set('content', $text)->save();
        }
      }
      catch (\Throwable $e) {
        $this->logger->warning('Could not repair a status-echo assistant message (@id): @msg', [
          '@id' => $id,
          '@msg' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Turn an assistant write-back into the chat events that render it.
   *
   * The generative-UI bridge: a workflow whose reply is a widget envelope
   * (`{"__widget__": <tool>, "payload": {…}}`) gets surfaced as a `tool_call`
   * frame carrying the structured payload as its `arguments` — so a registered
   * assistant-ui widget (e.g. `weather_card`) renders it inline — plus a plain
   * text RESULT (the summary) that persists as the readable turn. Any other
   * reply is a plain RESULT, exactly as before. Generic on `__widget__`, so the
   * same path serves future widgets, not just weather.
   *
   * @return array<int, \Drupal\aincient_chat\Event\ChatEvent>
   */
  private function resultEvents(string $text): array {
    $envelope = WidgetEnvelope::decode($text);
    if ($envelope === NULL) {
      return [ChatEvent::result($text)];
    }
    return [
      ChatEvent::toolCall($envelope['widget'], $envelope['payload']),
      ChatEvent::result($envelope['summary']),
    ];
  }

  /**
   * Widget envelopes any of a turn's tools produced.
   *
   * The tool-path arm of the generative-UI bridge. When the operator runs as an
   * agent, a workflow-as-tool that returns a `{"__widget__", "payload"}` envelope
   * does NOT surface it as the assistant reply — the envelope is recorded in an
   * Invoke node's tool results (a tool-role message fed back to the agent, which
   * then answers in prose). This walks the turn's pipeline jobs and pulls every
   * such envelope out of the Invoke results. The caller turns each into a live
   * `tool_call` frame (so the widget renders inline, independent of the agent's
   * prose) AND persists it on the session for reload {@see persistTurnWidgets}.
   * Generic on `__widget__`, like resultEvents().
   *
   * @return array<int, array{widget: string, payload: array, summary: string}>
   *   The widget envelopes the turn's tools produced (empty when none).
   */
  private function harvestTurnWidgets(?string $pipelineId): array {
    if ($pipelineId === NULL || $pipelineId === '') {
      return [];
    }
    // The whole turn tree: the shared agent engine (0463) runs as a
    // sub-workflow, so its Invoke jobs — and every tool envelope — sit in a
    // descendant pipeline, not the turn's own.
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline');
    $jobs = [];
    foreach ($storage->loadMultiple($this->pipelines->withDescendants($pipelineId)) as $pipeline) {
      if (method_exists($pipeline, 'getJobs')) {
        $jobs = array_merge($jobs, $pipeline->getJobs());
      }
    }
    if ($jobs === []) {
      return [];
    }
    $widgets = [];
    // The Brand merge node is deterministic and idempotent, but the stategraph
    // drains terminal-branch nodes across several waves — so it can leave more
    // than one identical brand_apply_slices job. Keep only the LAST one so the
    // turn shows exactly one merged brand card (the authoritative end state).
    $mergeWidget = NULL;
    foreach ($jobs as $job) {
      $output = (string) ($job->get('output_data')->value ?? '');
      if ($output === '' || !str_contains($output, '__widget__')) {
        continue;
      }
      // The Brand merge node (brand_apply_slices) is NOT an Invoke: its output
      // is {"widget": "<brand_preview envelope>", …}, the turn's single
      // authoritative apply. Decode it directly — this is the PERSISTED source
      // of truth (Half B's live per-slice frames are transient, not harvested).
      if (method_exists($job, 'getMetadataValue')
        && $job->getMetadataValue('node_type_id') === 'aincient_flows_brand_apply_slices') {
        $data = json_decode($output, TRUE);
        $widgetJson = is_array($data) ? (string) ($data['widget'] ?? '') : '';
        $envelope = $widgetJson !== '' ? WidgetEnvelope::decode($widgetJson) : NULL;
        if ($envelope !== NULL) {
          $mergeWidget = $envelope;
        }
        continue;
      }
      // Cheap pre-filter: only an Invoke node's results carry tool envelopes.
      // BOTH key names are accepted — see widgetEnvelopesFromInvokeOutput().
      if (!str_contains($output, 'tool_results') && !str_contains($output, 'tool_messages')) {
        continue;
      }
      foreach ($this->widgetEnvelopesFromInvokeOutput($output) as $envelope) {
        $widgets[] = $envelope;
      }
    }
    if ($mergeWidget !== NULL) {
      $widgets[] = $mergeWidget;
    }
    return $widgets;
  }

  /**
   * Decode widget envelopes out of an Invoke node's serialized output.
   *
   * {@see ToolInvoke} returns the same per-tool content under TWO keys:
   * `tool_results` (`[{name, tool_call_id, content}, …]`) and `tool_messages`
   * (`[{role, tool_call_id, content}, …]`, the LLM-shaped one that feeds the
   * conversation). Either is a valid source — we only read `content`.
   *
   * Reading both is what makes this robust rather than tidy. FlowDrop persists
   * only a node's EXPOSED outputs, and exposure is per workflow-INSTANCE config:
   * the alpha13 upgrade rewrote the pages-agent Invoke node from `config: {}` to
   * an explicit port list marking the unwired `tool_results` `exposed: false`, so
   * from that moment the persisted job carried `tool_messages` alone. This
   * harvester read `tool_results` only, found nothing, emitted no `page_preview`
   * frame — and every studio preview silently stopped applying while the tool
   * itself kept reporting success. Keying off which port someone happened to wire
   * is the bug; the content is the same either way.
   *
   * Each `content` is itself a JSON string — typically the tool's
   * `{"message": "<envelope>", "status": …}`. Try the inner `message` first, then
   * the raw content, and keep whatever decodes to a valid envelope.
   *
   * @return array<int, array{widget: string, payload: array, summary: string}>
   */
  private function widgetEnvelopesFromInvokeOutput(string $output): array {
    $data = json_decode($output, TRUE);
    if (!is_array($data)) {
      return [];
    }
    $rows = $data['tool_results'] ?? $data['tool_messages'] ?? NULL;
    if (!is_array($rows)) {
      return [];
    }
    $envelopes = [];
    foreach ($rows as $result) {
      $content = $result['content'] ?? NULL;
      if (!is_string($content) || $content === '') {
        continue;
      }
      $inner = json_decode($content, TRUE);
      $candidates = [];
      if (is_array($inner) && isset($inner['message']) && is_string($inner['message'])) {
        $candidates[] = $inner['message'];
      }
      $candidates[] = $content;
      foreach ($candidates as $candidate) {
        $envelope = WidgetEnvelope::decode($candidate);
        if ($envelope !== NULL) {
          $envelopes[] = $envelope;
          break;
        }
      }
    }
    return $envelopes;
  }

  /**
   * Persist a turn's tool-produced widgets so they re-render on reload.
   *
   * Live, {@see harvestTurnWidgets} surfaces a tool-path widget as a transient
   * `tool_call` SSE frame — but the envelope lives only in the Invoke pipeline
   * job, and the persisted assistant message is the agent's plain prose. So on
   * reload nothing would tie the card to the thread. We stash each widget on the
   * session metadata under `ain_widgets`, keyed by the SEQUENCE NUMBER of the
   * turn's final assistant message, so {@see SessionThreadStore::threadTurns}
   * can re-attach it to that turn's bubble (the direct-path envelope, by
   * contrast, IS the assistant message and needs no metadata). The session is
   * re-loaded before the write so we don't clobber metadata the turn just wrote.
   *
   * @param int $sessionId
   *   The console session the turn ran on.
   * @param array<int, array{widget: string, payload: array, summary: string}> $widgets
   *   Harvested widget envelopes for the turn.
   * @param array<int, string> $assistantMessageIds
   *   The turn's assistant write-back ids (empty on the resume path).
   */
  private function persistTurnWidgets(int $sessionId, array $widgets, array $assistantMessageIds): void {
    if ($widgets === []) {
      return;
    }
    $seq = $this->targetAssistantSequence($assistantMessageIds, $sessionId);
    if ($seq === NULL) {
      return;
    }
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_session');
    $session = $storage->loadUnchanged($sessionId);
    if ($session === NULL) {
      return;
    }
    $meta = $session->getMetadata();
    $meta['ain_widgets'][(string) $seq] = array_map(
      static fn(array $w): array => ['widget' => $w['widget'], 'payload' => $w['payload'], 'id' => $w['id']],
      $widgets,
    );
    SessionThreadStore::write($session, $meta);
  }

  /**
   * The sequence number of the assistant message a turn's widgets belong to.
   *
   * The widgets attach to the turn's FINAL assistant message (the prose the
   * agent wrote after the tool ran), so they render in that same bubble. On the
   * dispatch path we get the turn's write-back ids; on the resume path (no ids)
   * we fall back to the session's latest assistant message, which is the prose
   * the just-resumed run wrote.
   *
   * @param array<int, string> $assistantMessageIds
   *   The turn's assistant write-back ids, if known.
   * @param int $sessionId
   *   The console session id (the resume-path fallback's lookup scope).
   */
  private function targetAssistantSequence(array $assistantMessageIds, int $sessionId): ?int {
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_session_message');
    $sequences = [];
    foreach ($assistantMessageIds as $id) {
      $message = $storage->load($id);
      if ($message !== NULL && (string) $message->getRole() === 'assistant'
        && trim((string) $message->getContent()) !== '') {
        $sequences[] = (int) $message->getSequenceNumber();
      }
    }
    if ($sequences !== []) {
      return max($sequences);
    }
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('session_id', $sessionId)
      ->condition('role', 'assistant')
      ->sort('sequence_number', 'DESC')
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }
    $message = $storage->load((int) reset($ids));
    return $message !== NULL ? (int) $message->getSequenceNumber() : NULL;
  }

  /**
   * A pipeline's status string, or 'unknown' when it cannot be read.
   */
  private function pipelineStatus(?string $pipelineId): string {
    try {
      if ($pipelineId === NULL || $pipelineId === '') {
        return 'unknown';
      }
      $pipeline = \Drupal::entityTypeManager()
        ->getStorage('flowdrop_pipeline')
        ->load($pipelineId);
      return $pipeline !== NULL && method_exists($pipeline, 'getStatus')
        ? (string) $pipeline->getStatus()
        : 'unknown';
    }
    catch (\Throwable) {
      return 'unknown';
    }
  }

  /**
   * The machine-readable pause reason stamped on a pipeline, if any.
   */
  private function pausedReason(?string $pipelineId): string {
    if ($pipelineId === NULL || $pipelineId === '') {
      return 'unknown';
    }
    $pipeline = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->load($pipelineId);
    if ($pipeline === NULL) {
      return 'unknown';
    }
    return (string) ($pipeline->getExecutionContext()['paused_reason'] ?? 'unknown');
  }

}
