<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Kernel;

use Drupal\aincient_chat\Chat\FlowDropDispatcher;
use Aincient\Inference\AincientReasonResult;
use Drupal\flowdrop_session\DTO\TurnResult;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The console dispatcher reads a turn's whole pipeline tree, not just its root.
 *
 * Once a studio places the agent engine (DECISIONS 0463) the engine runs as a
 * child pipeline: its tool jobs, scratchpad and any interrupt live below the
 * studio's run. Against REAL nested pipelines (shipped engine, scripted
 * reasoner) this pins the four dispatcher rules:
 *
 * - the widget harvest walks descendants (a tool's card is not dropped);
 * - a nested resume streams the ROOT chat_output, not "The flow finished.";
 * - a nested resume persists that reply + its widgets (reload keeps them);
 * - the scratchpad sweep drops the engine's scratchpad too.
 *
 * @group aincient_flows
 */
#[RunTestsInSeparateProcesses]
final class NestedTurnDispatchTest extends ConsoleTurnTestBase {

  /**
   * What the open stream was given while the turn ran.
   */
  private array $relayed = [];

  /**
   * The dispatcher service.
   */
  private function dispatcher(): FlowDropDispatcher {
    return $this->container->get('aincient_chat.flow_dispatcher');
  }

  /**
   * Calls one of the dispatcher's private readers.
   */
  private function call(string $method, mixed ...$args): mixed {
    return (new \ReflectionMethod(FlowDropDispatcher::class, $method))->invoke($this->dispatcher(), ...$args);
  }

  /**
   * The pipelines a turn ran in, root first.
   *
   * @return list<string>
   *   Pipeline ids.
   */
  private function tree(string $rootId): array {
    return $this->container->get('aincient_chat.turn_pipelines')->withDescendants($rootId);
  }

  /**
   * Seeds a scratchpad record for a pipeline.
   */
  private function seedScratchpad(string $pipelineId): void {
    $this->container->get('flowdrop_memory.manager')
      ->set('pipeline', $pipelineId, 'scratchpad', [['role' => 'tool', 'content' => 'x']], 86400, 'entity');
  }

  /**
   * Whether a pipeline's scratchpad record exists.
   */
  private function hasScratchpad(string $pipelineId): bool {
    return $this->container->get('flowdrop_memory.manager')->has('pipeline', $pipelineId, 'scratchpad', 'entity');
  }

  /**
   * A completed turn: the engine's tool card is harvested from the child run.
   */
  public function testHarvestReadsTheEngineChildPipeline(): void {
    $result = $this->turn($this->parent('nested_harvest'), 'Tour please');
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status, $this->jobTrail($this->loadPipeline((string) $result->pipelineId)));

    $tree = $this->tree((string) $result->pipelineId);
    $this->assertCount(2, $tree, 'The engine ran as one child pipeline.');

    $widgets = $this->call('harvestTurnWidgets', (string) $result->pipelineId);
    $this->assertSame(['studio_tour'], array_column($widgets, 'widget'),
      'The tool ran inside the engine; its widget must reach the console.');

    // The sweep drops the scratchpad of every pipeline in the turn.
    foreach ($tree as $id) {
      $this->seedScratchpad($id);
    }
    $this->container->get('aincient_chat.turn_scratchpad_sweeper')->dropIfTerminal('completed', (string) $result->pipelineId);
    foreach ($tree as $id) {
      $this->assertFalse($this->hasScratchpad($id), "scratchpad of pipeline $id survived the sweep");
    }
  }

  /**
   * Approve inside the engine: reply streams, persists, and keeps its widget.
   */
  public function testNestedResumeStreamsAndPersistsTheRootReply(): void {
    $parent = $this->parent('nested_resume', ['approval_tools' => 'capability_studio_tour']);
    $result = $this->turn($parent, 'Tour please', 'thread-1');
    $rootId = (string) $result->pipelineId;
    $this->assertSame(TurnResult::STATUS_AWAITING_INPUT, $result->status, $this->jobTrail($this->loadPipeline($rootId)));

    $interrupts = $this->container->get('flowdrop_interrupt.manager');
    $pending = $interrupts->getPendingInterruptsForPipeline($this->tree($rootId)[1]);
    $this->assertNotEmpty($pending, 'The confirmation is raised in the engine pipeline.');
    $interrupt = reset($pending);
    $this->assertNotSame($rootId, (string) $interrupt->getPipelineId(), 'The interrupt belongs to the child run.');

    $sessionId = $this->container->get('aincient_chat.turn_pipelines')->sessionId($rootId);
    $this->assertNotNull($sessionId);

    $events = $this->answerCard($interrupt->uuid(), TRUE, 'thread-1');
    $payloads = $events;

    // Live: the tool card, then the ROOT chat_output text.
    $toolCalls = array_values(array_filter($payloads, static fn (array $p) => ($p['type'] ?? '') === 'tool_call'));
    $this->assertCount(1, $toolCalls, json_encode($payloads) ?: '');
    $results = array_values(array_filter($payloads, static fn (array $p) => ($p['type'] ?? '') === 'result'));
    $this->assertNotEmpty($results, json_encode($payloads) ?: '');
    $this->assertStringContainsString(self::ANSWER, (string) json_encode(end($results)), 'Not the "The flow finished." fallback.');

    // Reload: the reply is a stored assistant message, and the card hangs on it.
    $messages = $this->container->get('flowdrop_session.service')->getMessages($sessionId, NULL, 100, NULL, TRUE);
    $assistant = array_values(array_filter($messages, static fn ($m) => (string) $m->getRole() === 'assistant' && trim((string) $m->getContent()) === self::ANSWER));
    $this->assertCount(1, $assistant, 'The resumed reply is persisted exactly once.');
    $session = $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->load($sessionId);
    $widgets = $session->getMetadata()['ain_widgets'] ?? [];
    $this->assertSame(['studio_tour'], array_column($widgets[(string) $assistant[0]->getSequenceNumber()] ?? [], 'widget'));
  }


  /**
   * Decline inside the engine: the agent is told, answers, and the reply lands.
   */
  public function testNestedDeclineStillReplies(): void {
    $parent = $this->parent('nested_decline', ['approval_tools' => 'capability_studio_tour']);
    $result = $this->turn($parent, 'Tour please', 'thread-2');
    $rootId = (string) $result->pipelineId;
    $this->assertSame(TurnResult::STATUS_AWAITING_INPUT, $result->status, $this->jobTrail($this->loadPipeline($rootId)));

    $pending = $this->container->get('flowdrop_interrupt.manager')->getPendingInterruptsForPipeline($this->tree($rootId)[1]);
    $interrupt = reset($pending);
    $events = $this->answerCard($interrupt->uuid(), FALSE, 'thread-2');
    $payloads = $events;

    $tree = $this->tree($rootId);
    $trail = $this->jobTrail($this->loadPipeline($rootId)) . "\n--- engine ---\n" . $this->jobTrail($this->loadPipeline($tree[1]));
    $this->assertSame('completed', $this->loadPipeline($tree[1])->getStatus(), 'Engine run did not finish after a decline. ' . $trail);
    $this->assertSame('completed', $this->loadPipeline($rootId)->getStatus(), 'Studio run did not finish after a decline. ' . $trail);
    $results = array_values(array_filter($payloads, static fn (array $p) => $p['type'] === 'result'));
    $this->assertStringContainsString(self::ANSWER, (string) json_encode(end($results)), $trail);
    // The model was told the call was declined.
    $tool = array_values(array_filter(ScriptedReasoner::$requests[1]->getMessages(), static fn ($m) => $m->getRole() === 'tool'));
    $this->assertStringContainsString('declined', $tool[0]->getContent() ?? '');
  }

  /**
   * Stop during the model's first answer: its tool does not run any more, the
   * chat says so and keeps it, and the next message is an ordinary turn.
   */
  public function testStopEndsTheTurnAtItsNextStep(): void {
    [$events, $session] = $this->stoppedAt(1);
    $this->assertSame(['Stopped. Nothing was changed.'], $this->texts($events), (string) json_encode($events));
    $this->assertNotContains('tool_call', array_column($events, 'type'));
    $this->assertStringNotContainsString('cancelled', (string) json_encode($this->relayed), 'What the person stopped is no fault.');
    $this->assertCount(1, ScriptedReasoner::$requests, 'The model is not asked again.');

    ScriptedReasoner::$onRequest = NULL;
    ScriptedReasoner::$script = [new AincientReasonResult('Hello again.')];
    $this->assertSame(['Hello again.'], $this->texts($this->say('And now?', 'thr_stop')));
    $heard = (string) json_encode(array_map(static fn($m) => $m->getContent(), end(ScriptedReasoner::$requests)->getMessages()));
    $this->assertStringContainsString('Stopped. Nothing was changed.', $heard, 'The model knows of it.');
    $stored = array_map(static fn($m): string => trim((string) $m->getContent()), array_filter($this->container->get('flowdrop_session.service')->getMessages($session, NULL, 100, NULL, TRUE), static fn($m): bool => (string) $m->getRole() === 'assistant'));
    $this->assertSame(['Stopped. Nothing was changed.', 'Hello again.'], array_values($stored));
  }

  /**
   * Stop after a tool has done its work: its card is shown.
   */
  public function testStopShowsWhatWasDone(): void {
    [$events] = $this->stoppedAt(2);
    $this->assertSame(['Stopped. The card above says what was done until then.'], $this->texts($events), (string) json_encode($events));
    $this->assertCount(1, array_keys(array_column($events, 'type'), 'tool_call', TRUE));
  }

  /**
   * A turn whose model's answer number $nth comes after Stop was pressed.
   *
   * @return array{list<array>, int}
   */
  private function stoppedAt(int $nth): array {
    $this->parent('aincient_choice_demo');
    $session = NULL;
    ScriptedReasoner::$onRequest = function (int $n) use ($nth, &$session): void {
      $ids = $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->getQuery()->accessCheck(FALSE)->condition('name', 'console:thr_stop')->execute();
      $session = (int) reset($ids);
      if ($n === $nth) {
        $this->container->get('aincient_chat.turn_door')->stopThread((int) $this->container->get('current_user')->id(), 'thr_stop');
      }
    };
    $this->container->get('aincient_chat.stream_relay')->arm(function ($event): void {
      $this->relayed[] = $event->data;
    });
    $events = $this->say('Tour please', 'thr_stop');
    $this->assertNotEmpty($this->relayed);
    $this->assertNotNull($session);
    return [$events, $session];
  }

}
