<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Kernel;

use Aincient\Inference\AincientReasonResult;
use Drupal\aincient_chat\Chat\TurnRequest;
use Drupal\aincient_chat\Controller\ChatController;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Event\StatementExecutionStartEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * One number, at most one piece of work, whatever dies (docs/chat-turns.md).
 *
 * Processes are real: a second one with a connection of its own runs the turn
 * and is killed at a named step.
 *
 * @group aincient_flows
 */
#[RunTestsInSeparateProcesses]
final class TurnFaultsTest extends ConsoleTurnTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->parent('aincient_choice_demo');
  }

  /**
   * An ordinary turn: noted, stored, done; and told in that order.
   */
  public function testATurnIsNotedFromTheDoorToItsEnd(): void {
    $told = [];
    $this->container->get('aincient_chat.stream_relay')->arm(function ($event) use (&$told): void {
      if ($event->type->value === 'turn') {
        $told[] = $event->data['state'];
      }
    });
    $request = $this->request('Tour please');
    $seen = NULL;
    ScriptedReasoner::$onRequest = function () use ($request, &$seen, &$left): void {
      $left = $this->container->get('aincient_core.inference.deadline')->left();
      $seen ??= $this->state($request);
    };
    $events = $this->say($request->words, request: $request);
    $this->assertSame(['accepted', 'done'], $this->states($events), json_encode($events));
    $this->assertSame(['stored'], $told);
    $this->assertSame('working', $seen);
    $this->assertEqualsWithDelta(540, $left, 10, 'Every call gets what the turn has left.');
    $this->assertNull($this->container->get('aincient_core.inference.deadline')->left());
    $this->assertSame([self::ANSWER], $this->texts($events));
    $this->assertSame('done', $this->state($request));
    // A card has one id, live and later.
    $live = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === 'tool_call'));
    $turns = $this->history()['turns'];
    $this->assertSame([$request->number . ':0'], array_map(static fn(array $e): string => $e['data']['id'], $live));
    $this->assertSame([$request->number . ':0'], array_column(end($turns)['widgets'], 'id'));

    // The same number again: its state, and no work.
    $asked = count(ScriptedReasoner::$requests);
    $this->assertSame(['done'], $this->states($this->say($request->words, request: $request)));
    $this->assertCount($asked, ScriptedReasoner::$requests);
    $this->assertSame(['user' => 1, 'assistant' => 1], $this->roles());
    // Another account does not hear of it.
    $this->assertSame('unknown', $this->door()->ask(77, $request->number)['state']);
  }

  /**
   * The message keeps its number, the words as typed, and its files.
   */
  public function testTheMessageCarriesWhatWasTyped(): void {
    $this->installEntitySchema('aincient_context_entry');
    $request = $this->request('Tour please', refs: ['context:99']);
    $this->say('/op Tour please', request: $request);
    $message = $this->messages('user')[0];
    $this->assertSame(['number' => $request->number, 'words' => 'Tour please', 'refs' => ['context:99']], $message->getMessageMetadata()['ain_turn']);
    $turn = $this->container->get('aincient_chat.thread_store')->threadTurns('thr_x', $request->uid)[0];
    $this->assertSame(['Tour please', $request->number, ['context:99']], [$turn['text'], $turn['number'], $turn['refs']]);
  }

  /**
   * A process killed at a step: what is said, what is done, and the next message.
   */
  #[DataProvider('deaths')]
  public function testAProcessDies(string $where, string $state, bool $changed, array $roles): void {
    $request = $this->request('Tour please');
    $this->dieAt($where, $request);

    $answer = $this->door()->ask($request->uid, $request->number);
    $this->assertSame([$state, $changed], [$answer['state'], $answer['changed'] ?? FALSE]);
    $history = $this->history();
    $this->assertNull($history['turn'], 'Nothing to wait for.');
    $sentence = 'This answer was interrupted. We can\'t tell for sure what was changed.';
    $this->assertSame($state === 'broke_off' && $changed, (end($history['turns'])['text'] ?? '') === $sentence, 'It is said at once.');
    // Asking changes nothing, and the same number does no work.
    ScriptedReasoner::$requests = [];
    $this->assertSame([$state], $this->states($this->say($request->words, request: $request)));
    $this->assertCount(0, ScriptedReasoner::$requests);
    $this->assertSame($roles, $this->roles());

    // FlowDrop's cron, after ours, starts nothing again.
    $this->cron();
    $this->assertCount(0, ScriptedReasoner::$requests);
    $this->assertSame($state, $this->state($request));
    $said = array_map(static fn($m): string => trim((string) $m->getContent()), $this->messages('assistant'));
    $this->assertSame($state === 'broke_off' && $changed ? 1 : 0, count(array_keys($said, $sentence, TRUE)), json_encode($said));

    // And the conversation goes on.
    ScriptedReasoner::$script = [new AincientReasonResult('Hello again.')];
    $events = $this->say('And now?', request: $this->request('And now?'));
    $this->assertSame(['accepted', 'done'], $this->states($events), json_encode($events));
    $this->assertSame(['Hello again.'], $this->texts($events));
    $this->assertSame($state, $this->state($request), 'A settled record never changes.');
  }

  /**
   * Where it dies, what is said then, whether something may have changed, and
   * the messages there are.
   */
  public static function deaths(): array {
    return [
      'K2 accepted' => ['accepted', 'broke_off', FALSE, []],
      'K3 while the message is stored' => ['storing', 'broke_off', FALSE, []],
      'K4 while the model works' => ['working', 'broke_off', TRUE, ['user' => 1]],
      'K4 after a tool' => ['tool', 'broke_off', TRUE, ['user' => 1]],
      'K5 the answer is written' => ['written', 'broke_off', TRUE, ['user' => 1, 'assistant' => 1]],
      'K6 settled, not told' => ['settled', 'done', TRUE, ['user' => 1, 'assistant' => 1]],
    ];
  }

  /**
   * Two processes with the same number: one works, the other says so.
   */
  public function testTheSameNumberAtTheSameMoment(): void {
    $request = $this->request('Tour please');
    $other = $this->inAnotherProcess(function () use ($request): void {
      ScriptedReasoner::$onRequest = static fn() => usleep(400_000);
      $this->say($request->words, request: $request);
    });
    $this->until(fn(): bool => $this->state($request) === 'working');
    $this->assertSame([$request->number, 'working', NULL], [$this->history()['turn']['number'], $this->history()['turn']['state'], $this->history()['turn']['card']]);
    $this->assertSame(['working'], $this->states($this->say($request->words, request: $request)));
    // Another message of the same conversation waits; another conversation not.
    $second = $this->request('Second');
    $this->assertSame(['busy'], $this->states($this->say('Second', request: $second)));
    $this->assertSame('unknown', $this->state($second), 'Refused, so it may be sent again.');
    $this->assertNull($this->door()->alone($request->uid, 'thr_x', static fn(): int => 1), 'It is not deleted meanwhile.');
    ScriptedReasoner::$script = [new AincientReasonResult('Elsewhere.')];
    $this->assertSame(['Elsewhere.'], $this->texts($this->say('Hi', 'thr_y', $this->request('Hi', 'thr_y'))));
    pcntl_waitpid($other, $status);
    $this->assertSame('done', $this->state($request));
    $this->assertSame(['user' => 1, 'assistant' => 1], $this->roles());
  }

  /**
   * Asking and stopping never get in the way of a turn that starts.
   */
  public function testLookingTakesNoLock(): void {
    $control = $this->container->get('aincient_chat.turn_control');
    $request = $this->request('x');
    $other = $this->inAnotherProcess(function () use ($request): void {
      for ($i = 0; $i < 3000; $i++) {
        $this->door()->ask($request->uid, $request->number);
        $this->container->get('aincient_chat.turn_control')->isHeld($request->uid, 'thr_x');
        $this->door()->stopThread($request->uid, 'thr_x');
      }
    });
    $refused = 0;
    for ($i = 0; $i < 1500; $i++) {
      $refused += $control->take($request->uid, 'thr_x') ? 0 : 1;
      $control->release();
    }
    pcntl_waitpid($other, $status);
    $this->assertSame(0, $refused);
  }

  /**
   * Withdraw and Stop for a number that never arrived: it never starts.
   */
  public function testWhatNeverArrivedNeverStarts(): void {
    foreach (['withdraw', 'stop'] as $how) {
      $request = $this->request('Tour please');
      $this->assertSame('withdrawn', $this->door()->$how($request->uid, $request->number, 'thr_x')['state']);
      $this->assertSame(['withdrawn'], $this->states($this->say($request->words, request: $request)));
    }
    $this->assertCount(0, ScriptedReasoner::$requests);
    $this->assertSame([], $this->roles());
  }

  /**
   * S3: in a conversation that is finished or archived nothing starts, also from
   * a tab that does not know it yet.
   */
  public function testAFinishedConversationTakesNothing(): void {
    $this->say('Tour please', request: $this->request('Tour please'));
    $store = $this->container->get('aincient_chat.thread_store');
    $asked = count(ScriptedReasoner::$requests);
    foreach (['lock', 'archive'] as $end) {
      $request = $this->request('And now?');
      $this->assertSame(1, $store->{$end}('thr_x', $request->uid, TRUE));
      $this->assertSame(['refused'], $this->states($this->say($request->words, request: $request)), $end);
      $this->assertCount($asked, ScriptedReasoner::$requests);
      $this->assertSame(['user' => 1, 'assistant' => 1], $this->roles());
      $store->{$end}('thr_x', $request->uid, FALSE);
    }
    ScriptedReasoner::$script = [new AincientReasonResult('Hello again.')];
    $this->assertSame(['accepted', 'done'], $this->states($this->say('Open again', request: $this->request('Open again'))));
  }

  /**
   * Stop belongs to a number, Withdraw ends no work, and both say how it ended.
   */
  public function testStopWhileItWorks(): void {
    $request = $this->request('Tour please');
    $answers = [];
    ScriptedReasoner::$onRequest = function () use ($request, &$answers): void {
      $answers[] = $this->door()->withdraw($request->uid, $request->number, 'thr_x')['state'];
      $answers[] = $this->door()->stop($request->uid, $request->number, 'thr_x')['state'];
    };
    $events = $this->say($request->words, request: $request);
    $this->assertSame(['working', 'stopping'], $answers);
    $this->assertSame(['accepted', 'stopped'], $this->states($events), json_encode($events));
    $this->assertSame('stopped', $this->door()->stop($request->uid, $request->number, 'thr_x')['state']);
    // The next one is not stopped by the wish of the last.
    ScriptedReasoner::$onRequest = NULL;
    ScriptedReasoner::$script = [new AincientReasonResult('Hello again.')];
    $this->assertSame(['accepted', 'done'], $this->states($this->say('And now?', request: $this->request('And now?'))));
  }

  /**
   * Stop between "accepted" and "stored": nothing was done, nothing is kept.
   */
  public function testStopBeforeItIsStored(): void {
    $request = $this->request('Tour please');
    $states = [];
    foreach ($this->container->get('aincient_chat.processor')->processTurn($request->words, 'thr_x', 'flowdrop', NULL, [], $request) as $event) {
      if ($event->type->value === 'turn') {
        $states[] = $event->data['state'];
      }
      if ($event->type->value === 'status' && str_starts_with($event->data['message'] ?? '', 'Handing')) {
        $this->door()->stop($request->uid, $request->number, 'thr_x');
      }
    }
    $this->assertSame(['accepted', 'withdrawn'], $states);
    $this->assertSame([], $this->roles());
    $this->assertCount(0, ScriptedReasoner::$requests);
  }

  /**
   * An error is an end too, and its sentence stays in the conversation.
   */
  public function testAFailureIsKept(): void {
    ScriptedReasoner::$script = [];
    $request = $this->request('Tour please');
    $events = $this->say($request->words, request: $request);
    $this->assertSame(['accepted', 'failed'], $this->states($events), json_encode($events));
    $this->assertSame('done', end($events)['type']);
    $this->assertSame($this->texts($events), [trim((string) $this->messages('assistant')[0]->getContent())]);
  }

  /**
   * All places taken: busy, before anything is noted; a free one is used.
   */
  public function testPlaces(): void {
    $others = [];
    for ($i = 1; $i <= 10; $i++) {
      $others[] = $this->inAnotherProcess(function (): void {
        $this->container->get('aincient_chat.turn_control')->takePlace();
        sleep(20);
      });
    }
    $request = $this->request('Tour please');
    $control = $this->container->get('aincient_chat.turn_control');
    $this->until(static function () use ($control): bool {
      $free = $control->takePlace();
      $control->release();
      return !$free;
    });
    $this->assertSame(['busy'], $this->states($this->say($request->words, request: $request)));
    $this->assertSame('unknown', $this->state($request));
    // One process dies: its place is free at once.
    posix_kill($others[3], SIGKILL);
    pcntl_waitpid($others[3], $status);
    $this->until(fn(): bool => $this->states($this->say($request->words, request: $request)) === ['accepted', 'done']);
    foreach ($others as $pid) {
      posix_kill($pid, SIGKILL);
      pcntl_waitpid($pid, $status);
    }
  }

  /**
   * An open question is replaced only by a message that says so (S9).
   */
  public function testAnOpenCard(): void {
    $this->withApproval();
    $first = $this->request('Tour please');
    $events = $this->say($first->words, request: $first);
    $this->assertSame(['accepted', 'needs_you'], $this->states($events), json_encode($events));
    $card = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === 'interrupt'))[0]['data'] ?? [];
    $uuid = $this->container->get('aincient_chat.turn_pipelines')->openCard((int) $this->session())->uuid();
    $this->assertContains($uuid, $card);
    // It is there after a reload too, although the engine's run raised it.
    $turns = $this->container->get('aincient_chat.thread_store')->threadTurns('thr_x', $first->uid);
    $this->assertSame($uuid, end($turns)['interrupt']['uuid'] ?? NULL);

    $second = $this->request('Something else');
    $refused = $this->say($second->words, request: $second);
    $this->assertSame(['needs_you'], $this->states($refused));
    $this->assertSame($uuid, $refused[0]['data']['card']['uuid']);
    $this->assertSame('unknown', $this->state($second));
    $this->assertNotNull($this->container->get('aincient_chat.turn_pipelines')->openCard((int) $this->session()));

    ScriptedReasoner::$script = [new AincientReasonResult('Something else then.')];
    $third = $this->request('Something else', insteadOf: $uuid);
    $this->assertSame(['accepted', 'done'], $this->states($this->say($third->words, request: $third)));
    $this->assertNull($this->container->get('aincient_chat.turn_pipelines')->openCard((int) $this->session()));
    // Answering the replaced one is refused in words, and is no turn.
    $late = $this->request('', card: $uuid);
    $events = $this->answerCard($uuid, TRUE, request: $late);
    $this->assertSame(['accepted', 'failed'], $this->states($events));
    $this->assertSame(['This question is no longer open.'], $this->texts($events));
    $this->assertSame('done', end($events)['type'], 'Without it the console looks busy for ever.');

    // Pressed in another tab while a newer question is open: that one stays.
    ScriptedReasoner::$script = [new AincientReasonResult('Let me look.', [
      ['name' => 'capability_studio_tour', 'args' => ['rooms' => ['content']], 'tool_call_id' => 'call_9'],
    ]), new AincientReasonResult(self::ANSWER)];
    $this->assertSame(['accepted', 'needs_you'], $this->states($this->say('Tour again', request: $this->request('Tour again'))));
    $live = $this->openCard()->uuid();
    $this->assertSame(['This question is no longer open.'], $this->texts($this->answerCard($uuid, TRUE, request: $this->request('', card: $uuid))));
    $this->assertSame($live, $this->openCard()->uuid());

    // Its run is gone (C2): said, and it does not stand in the way.
    $run = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->loadUnchanged($this->openCard()->getPipelineId());
    $run->markAsCancelled();
    $run->save();
    $this->assertSame(['This question is no longer open.'], $this->texts($this->answerCard($live, TRUE, request: $this->request('', card: $live))));
    $this->assertNull($this->container->get('aincient_chat.turn_pipelines')->waiting((int) $this->session()));
  }

  /**
   * An answer to a card is a turn: pressed twice it works once, and its process
   * may die like any other.
   */
  #[DataProvider('cardDeaths')]
  public function testAnAnswerToACard(?string $where, string $state, bool $changed, bool $open): void {
    $this->withApproval();
    $this->say('Tour please', request: $this->request('Tour please'));
    $pipelines = $this->container->get('aincient_chat.turn_pipelines');
    $uuid = $pipelines->openCard((int) $this->session())->uuid();
    $press = $this->request('', card: $uuid);
    if ($where === NULL) {
      $events = $this->answerCard($uuid, TRUE, request: $press);
      $this->assertSame(['accepted', $state], $this->states($events), json_encode($events));
      $this->assertSame([self::ANSWER], $this->texts($events));
    }
    else {
      $this->dieAt($where, $press, $uuid);
    }
    $answer = $this->door()->ask($press->uid, $press->number);
    $this->assertSame([$state, $changed], [$answer['state'], $answer['changed']]);
    $this->cron();
    $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->resetCache();
    $this->assertSame($open, $pipelines->openCard((int) $this->session()) !== NULL);
    $asked = count(ScriptedReasoner::$requests);
    $again = $this->answerCard($uuid, TRUE, request: $this->request('', card: $uuid));
    if ($open) {
      $this->assertSame([self::ANSWER], $this->texts($again), json_encode($again));
    }
    else {
      $this->assertSame(['That choice was already answered.'], $this->texts($again));
      $this->assertCount($asked, ScriptedReasoner::$requests);
    }
  }

  /**
   * The answer as the console sends it.
   */
  public function testTheConsoleAnswersACard(): void {
    $this->withApproval();
    $this->say('Tour please', request: $this->request('Tour please'));
    $pipelines = $this->container->get('aincient_chat.turn_pipelines');
    $press = $this->request('', card: $pipelines->openCard((int) $this->session())->uuid());
    $response = ChatController::create($this->container)->resolveInterrupt($press->card, Request::create('/', 'POST', [], [], [], [], json_encode([
      'number' => $press->number,
      'thread_id' => 'thr_x',
      'response' => TRUE,
    ])));
    // Streaming ends every output buffer; the test runner wants its own back.
    $levels = ob_get_level();
    $response->sendContent();
    while (ob_get_level() < $levels) {
      ob_start();
    }
    $this->assertSame('done', $this->door()->ask($press->uid, $press->number)['state']);
    $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->resetCache();
    $this->assertNull($pipelines->openCard((int) $this->session()));
  }

  /**
   * As self::deaths(); last: whether the card is open afterwards.
   */
  public static function cardDeaths(): array {
    return [
      'nothing dies' => [NULL, 'done', TRUE, FALSE],
      'K8 before FlowDrop has it' => ['accepted', 'broke_off', FALSE, TRUE],
      'K9 the work is unfinished' => ['working', 'broke_off', TRUE, FALSE],
    ];
  }

  /**
   * Two questions in one turn: the second is shown, not FlowDrop's own rows for
   * the runs that wait for each other.
   */
  public function testTwoCardsInOneTurn(): void {
    $this->withApproval();
    array_splice(ScriptedReasoner::$script, 1, 0, [new AincientReasonResult('And again.', [
      ['name' => 'capability_studio_tour', 'args' => ['rooms' => ['content']], 'tool_call_id' => 'call_2'],
    ])]);
    $this->say('Tour please', request: $this->request('Tour please'));
    $first = $this->openCard();
    $events = $this->answerCard($first->uuid(), TRUE, request: $this->request('', card: $first->uuid()));
    $this->assertSame(['accepted', 'needs_you'], $this->states($events), json_encode($events));
    $second = $this->openCard();
    $this->assertNotSame($first->uuid(), $second->uuid());
    $this->assertSame($first->get('type')->value, $second->get('type')->value);
    $events = $this->answerCard($second->uuid(), TRUE, request: $this->request('', card: $second->uuid()));
    $this->assertSame([self::ANSWER], $this->texts($events), json_encode($events));
    $this->assertNull($this->container->get('aincient_chat.turn_pipelines')->waiting((int) $this->session()));
  }

  /**
   * The engine at its budget asks nobody anything, and holds up nobody.
   */
  public function testThePauseOfTheEngine(): void {
    // Its rounds are those of the conversation (300 waves): a loop without an end.
    ScriptedReasoner::$script = array_map(static fn(int $n): AincientReasonResult => new AincientReasonResult('Once more.', [
      ['name' => 'capability_studio_tour', 'args' => ['rooms' => ['content']], 'tool_call_id' => "call_$n"],
    ]), range(1, 80));
    $events = $this->say('Tour please', request: $this->request('Tour please'));
    $this->assertSame(['accepted', 'done'], $this->states($events), json_encode($events));
    $this->assertStringContainsString('paused before finishing', $this->texts($events)[0]);
    ScriptedReasoner::$script = [new AincientReasonResult('Hello again.')];
    $this->assertSame(['Hello again.'], $this->texts($this->say('And now?', request: $this->request('And now?'))));
  }

  /**
   * Stop in the step that raises a question takes the question along.
   */
  public function testStopWhenACardComes(): void {
    $this->withApproval();
    $request = $this->request('Tour please');
    ScriptedReasoner::$onRequest = function () use ($request): void {
      $this->door()->stop($request->uid, $request->number, 'thr_x');
    };
    $this->assertSame(['accepted', 'stopped'], $this->states($this->say($request->words, request: $request)));
    $this->assertNull($this->container->get('aincient_chat.turn_pipelines')->waiting((int) $this->session()));
  }

  /**
   * A fault at the door ends the stream in words, and one bad row does not keep
   * cron from the others.
   */
  public function testAFaultAtTheDoor(): void {
    $this->dieAt('working', $this->request('Tour please'));
    $this->container->get('aincient_chat.turn_records')->add(1, 'x', 'thr_lost', 'accepted');
    $this->container->get('database')->query('CREATE FUNCTION no() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION \'no\'; END $$ LANGUAGE plpgsql', [], ['allow_delimiter_in_query' => TRUE]);
    $this->container->get('database')->query("CREATE TRIGGER no BEFORE UPDATE ON {aincient_chat_turns} FOR EACH ROW WHEN (OLD.thread = 'thr_x') EXECUTE FUNCTION no()");
    $events = $this->say('And now?', request: $this->request('And now?'));
    $this->assertSame(['error', 'done'], array_column($events, 'type'));
    $this->door()->sweep();
    $this->assertSame('broke_off', $this->container->get('aincient_chat.turn_records')->find(1, 'x')->state);
    $this->assertCount(1, $this->container->get('aincient_chat.turn_records')->open());
  }

  /**
   * Without a number everything is as before: a new message replaces the card.
   */
  public function testAnOldConsolePage(): void {
    $this->withApproval();
    $this->assertContains('interrupt', array_column($this->say('Tour please'), 'type'));
    ScriptedReasoner::$script = [new AincientReasonResult('Something else then.')];
    $this->assertSame(['Something else then.'], $this->texts($this->say('Something else')));
    $this->assertNull($this->container->get('aincient_chat.turn_pipelines')->openCard((int) $this->session()));
  }

  /* ---------------------------------------------------------------- helpers */

  private function request(string $words, string $thread = 'thr_x', ?string $card = NULL, ?string $insteadOf = NULL, array $refs = []): TurnRequest {
    return new TurnRequest($this->container->get('uuid')->generate(), (int) $this->container->get('current_user')->id(), $thread, $words, $refs, $card, $insteadOf);
  }

  /**
   * The conversation as the console loads it.
   */
  private function history(): array {
    $controller = ChatController::create($this->container);
    return json_decode($controller->threadEvents('thr_x', new Request())->getContent(), TRUE);
  }

  private function openCard(): object {
    return $this->container->get('aincient_chat.turn_pipelines')->openCard((int) $this->session());
  }

  private function door(): object {
    return $this->container->get('aincient_chat.turn_door');
  }

  private function state(TurnRequest $request): string {
    return $this->door()->ask($request->uid, $request->number)['state'];
  }

  private function session(): ?string {
    return $this->container->get('aincient_chat.thread_store')->sessionId('thr_x', (int) $this->container->get('current_user')->id());
  }

  /**
   * The tool asks before it runs.
   */
  private function withApproval(): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('aincient_choice_demo')->delete();
    $this->parent('aincient_choice_demo', ['approval_tools' => 'capability_studio_tour']);
  }

  private function messages(string $role): array {
    if ($this->session() === NULL) {
      return [];
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message');
    $storage->resetCache();
    return array_values($storage->loadByProperties(['session_id' => $this->session(), 'role' => $role]));
  }

  private function roles(): array {
    return array_filter(['user' => count($this->messages('user')), 'assistant' => count($this->messages('assistant'))]);
  }

  /**
   * Cron, long after: ours, then FlowDrop's own with its queue.
   */
  private function cron(): void {
    $database = $this->container->get('database');
    $database->update('flowdrop_session_message')->fields(['timestamp' => time() - 3600])->execute();
    $manager = $this->container->get('entity_type.manager');
    foreach (['flowdrop_session', 'flowdrop_session_message', 'flowdrop_pipeline', 'flowdrop_job', 'flowdrop_interrupt'] as $type) {
      $manager->getStorage($type)->resetCache();
    }
    $order = [];
    $this->container->get('module_handler')->invokeAllWith('cron', static function (callable $hook, string $module) use (&$order): void {
      $order[] = $module;
      if (in_array($module, ['aincient_chat', 'flowdrop_session'], TRUE)) {
        $hook();
      }
    });
    $this->assertLessThan(array_search('flowdrop_session', $order, TRUE), array_search('aincient_chat', $order, TRUE));
    $this->assertSame(0, $this->container->get('queue')->get('flowdrop_session_message')->numberOfItems());
  }

  /**
   * Run something in a process and on a connection of its own.
   */
  private function inAnotherProcess(callable $work): int {
    $pid = pcntl_fork();
    if ($pid !== 0) {
      $this->assertGreaterThan(0, $pid);
      return $pid;
    }
    try {
      // The same Connection object, which every service holds, over a new line.
      // The old one is kept: closing it would end the parent's.
      $connection = $this->container->get('database');
      $line = new \ReflectionProperty(Connection::class, 'connection');
      $GLOBALS['parents_line'] = $line->getValue($connection);
      $line->setValue($connection, $connection::open(Database::getConnectionInfo()['default']));
      $work();
    }
    catch (\Throwable $e) {
      fwrite(STDERR, "The other process failed: $e\n");
    }
    finally {
      // No destructors: they would talk over the parent's line.
      posix_kill(posix_getpid(), SIGKILL);
    }
  }

  /**
   * A turn in another process that is killed at a step of it.
   */
  private function dieAt(string $where, TurnRequest $request, ?string $card = NULL): void {
    $pid = $this->inAnotherProcess(function () use ($where, $request, $card): void {
      $die = static fn() => posix_kill(posix_getpid(), SIGKILL);
      $already = count(ScriptedReasoner::$requests);
      ScriptedReasoner::$onRequest = static fn(int $n) => ($where === 'working' && $n > $already) || ($where === 'tool' && $n === $already + 2) ? $die() : NULL;
      // Right before the record says so: the message (or the answer) is written.
      $this->container->get('database')->enableEvents([StatementExecutionStartEvent::class]);
      $this->container->get('event_dispatcher')->addListener(StatementExecutionStartEvent::class, static function (StatementExecutionStartEvent $event) use ($where, $die): void {
        $fields = ['storing' => '/aincient_chat_turns.* SET "?state.*message_id/s', 'written' => '/aincient_chat_turns.* SET "?state.*step/s'][$where] ?? NULL;
        if ($fields !== NULL && preg_match($fields, $event->queryString)) {
          $die();
        }
      });
      $processor = $this->container->get('aincient_chat.processor');
      $turn = $card === NULL ? $processor->processTurn($request->words, 'thr_x', 'flowdrop', NULL, [], $request) : $processor->resumeInterrupt($card, TRUE, 'thr_x', $request);
      foreach ($turn as $event) {
        if (($where === 'accepted' && $event->type->value === 'turn') || ($where === 'settled' && $event->type->value === 'result')) {
          $die();
        }
      }
      fwrite(STDERR, "The turn went through; it never came to: $where\n");
    });
    pcntl_waitpid($pid, $status);
    $this->until(fn(): bool => !$this->container->get('aincient_chat.turn_control')->isHeld($request->uid, 'thr_x'));
  }

  private function until(callable $is): void {
    for ($i = 0; $i < 300 && !$is(); $i++) {
      usleep(20_000);
    }
    $this->assertLessThan(300, $i, 'Waited too long.');
  }

}
