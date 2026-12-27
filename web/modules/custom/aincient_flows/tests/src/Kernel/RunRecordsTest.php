<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Kernel;

use Aincient\Inference\AincientReasonResult;
use Drupal\aincient_chat\Chat\RunRecords;
use Drupal\aincient_chat\Form\RunRecordsForm;
use Drupal\aincient_core\StudioSections;
use Drupal\aincient_deny\Routing\RouteSubscriber;
use Drupal\Core\Form\FormState;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Records of finished runs go when the owner says so; conversations stay (0683).
 *
 * @group aincient_flows
 */
#[RunTestsInSeparateProcesses]
final class RunRecordsTest extends ConsoleTurnTestBase {

  private const DAY = 86400;

  protected function setUp(): void {
    parent::setUp();
    $this->parent('aincient_choice_demo', ['approval_tools' => 'capability_studio_tour']);
  }

  /**
   * A conversation reads the same without the records of its runs.
   */
  public function testAConversationStaysAsItWas(): void {
    $this->answered('thr_x');
    // One that does not name its conversation, as older ones may not.
    $this->container->get('database')->update('flowdrop_interrupt')->fields(['session_id' => NULL])->execute();
    $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->resetCache();
    $before = $this->history('thr_x');
    $this->assertStringContainsString('studio_tour', json_encode($before), 'It has a card.');
    $this->assertStringContainsString('approved', json_encode($before), 'It has an answered question.');
    $this->assertGreaterThan(1, $this->stored('flowdrop_pipeline'), 'It has a run below its own.');
    $this->age(40);

    // Nothing is deleted without the owner's word, however old it is.
    $this->assertNull($this->records()->keepDays());
    $this->assertSame(0, $this->records()->clean());
    $this->assertGreaterThan(1, $this->stored('flowdrop_pipeline'));

    $this->keep(41);
    $this->assertSame(0, $this->records()->clean());
    $this->keep(39);
    $this->assertSame(1, $this->records()->olderThan(39));
    $this->container->get('module_handler')->invoke('aincient_chat', 'cron');
    foreach (['flowdrop_pipeline', 'flowdrop_job'] as $type) {
      $this->assertSame(0, $this->stored($type), $type);
    }
    $this->assertSame(1, $this->stored('flowdrop_interrupt'), 'The question, not what FlowDrop noted about waiting.');
    $lines = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message')->getQuery()->accessCheck(FALSE)->condition('role', 'log')->count()->execute();
    $this->assertSame(0, (int) $lines);
    $this->assertSame($before, $this->history('thr_x'));

    // And it goes on.
    ScriptedReasoner::$requests = [];
    ScriptedReasoner::$script = [new AincientReasonResult('Hello again.')];
    $this->assertSame(['Hello again.'], $this->texts($this->say('And now?')));
    $heard = (string) json_encode(array_map(static fn($m) => $m->getContent(), ScriptedReasoner::$requests[0]->getMessages()));
    $this->assertStringContainsString(self::ANSWER, $heard, 'The assistant still knows what was said.');
  }

  /**
   * What is young, still runs or waits for an answer stays.
   */
  public function testWhatIsNeededStays(): void {
    $this->keep(30);
    // It waits for an answer, for a long time now.
    $this->say('Tour please', 'thr_waits');
    $this->age(400);
    $all = $this->stored('flowdrop_pipeline');
    $this->assertSame(0, $this->records()->clean());
    $this->assertSame($all, $this->stored('flowdrop_pipeline'));
    $this->assertNotNull($this->question());

    // Done above, not yet below.
    $this->script();
    $this->answered('thr_b');
    $this->age(400);
    $child = $this->last();
    $this->assertNotNull($child->get('parent_pipeline_id')->value);
    $this->set($child, ['status' => 'running']);
    $this->assertSame(0, $this->records()->clean());
    // Young below, old above.
    $this->set($child, ['status' => 'completed', 'changed' => time() - 5 * self::DAY]);
    $this->assertSame(0, $this->records()->clean());
    $this->set($child, ['changed' => time() - 31 * self::DAY]);
    $this->assertSame(1, $this->records()->clean());
    $this->assertSame($all, $this->stored('flowdrop_pipeline'), 'The one that waits is still there.');
  }

  /**
   * Nobody can answer any more: a question that was passed over, and one of a
   * deleted conversation.
   */
  public function testWhatNobodyCanAnswerGoes(): void {
    $this->keep(30);
    $this->say('Tour please', 'thr_waits');
    $this->container->get('aincient_chat.stale_turn_recovery')->cancelCards((int) $this->container->get('aincient_chat.thread_store')->sessionId('thr_waits', (int) $this->container->get('current_user')->id()));
    $before = $this->history('thr_waits');
    $this->age(31);
    $this->assertSame(1, $this->records()->clean());
    $this->assertSame([0, 0], [$this->stored('flowdrop_pipeline'), $this->stored('flowdrop_job')]);
    $this->assertSame($before, $this->history('thr_waits'));

    // Its question and answer go with the records of a deleted conversation.
    $this->script();
    $this->answered('thr_x');
    $this->script();
    $this->say('Tour please', 'thr_gone');
    $uid = (int) $this->container->get('current_user')->id();
    $this->container->get('aincient_chat.thread_store')->delete('thr_x', $uid);
    $this->container->get('aincient_chat.thread_store')->delete('thr_gone', $uid);
    $this->age(31);
    $this->assertSame(2, $this->records()->clean());
    $this->assertSame([0, 0], [$this->stored('flowdrop_pipeline'), $this->stored('flowdrop_job')]);
    $this->assertSame(1, $this->stored('flowdrop_interrupt'), 'Only the question of the conversation that is there.');
  }

  /**
   * The owner's page: for ever until they choose, and the days are remembered.
   */
  public function testTheSetting(): void {
    $this->installConfig(['system']);
    $size = $this->records()->size();
    $this->assertSame([0, NULL], [$size['runs'], $size['since']]);
    $this->answered('thr_x');
    $size = $this->records()->size();
    $this->assertSame(1, $size['runs']);
    $this->assertEqualsWithDelta(time(), $size['since'], 60);
    $this->assertGreaterThan(8192, $size['bytes']);
    $this->age(40);

    $this->submit(['limited' => 0]);
    $this->assertNull($this->records()->keepDays());
    $this->assertSame([], $this->warnings());
    $this->assertNotSame([], $this->submit(['limited' => 1, 'days' => ''])->getErrors());
    $this->assertNull($this->records()->keepDays());
    $this->assertSame([], $this->submit(['limited' => 1, 'days' => 30])->getErrors());
    $this->assertSame(30, $this->records()->keepDays());
    $this->assertStringContainsString('1 run is older than that', implode($this->warnings()));
    $this->submit(['limited' => 0]);
    $this->assertNull($this->records()->keepDays());
    $this->assertSame(30, $this->config(RunRecords::CONFIG)->get('days'));
  }

  /**
   * A paused run that a timer or another system will wake stays; one that hit
   * its budget goes, with the signal nobody answers in a chat.
   */
  public function testWhatWillBeWokenStays(): void {
    $this->keep(30);
    $this->answered('thr_x');
    $run = $this->last();
    $this->set($run, ['status' => 'paused']);
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    foreach (['timer', 'external_call'] as $type) {
      $wait = $storage->create(['type' => $type, 'status' => 'pending', 'direction' => 'outward', 'message' => 'Later', 'pipeline_id' => $run->id()]);
      $wait->save();
      $this->age(31);
      $this->assertSame(0, $this->records()->clean(), $type);
      $wait->set('status', 'resolved')->save();
      $this->assertSame(0, $this->records()->clean(), 'It was woken just now and may be about to go on.');
      $wait->delete();
    }
    $storage->create(['type' => 'pause', 'status' => 'pending', 'direction' => 'inward', 'message' => 'Budget', 'target_pipeline_id' => $run->id()])->save();
    $this->age(31);
    $this->assertSame(1, $this->records()->clean());
    $this->assertSame(1, $this->stored('flowdrop_interrupt'), 'Only the question.');
  }

  /**
   * Every page the short menu offers stays open when aincient_deny closes the
   * rest of the administration.
   */
  public function testTheMenuLeadsNowhereClosed(): void {
    // The module itself may be off.
    $this->container->get('class_loader')->addPsr4('Drupal\\aincient_deny\\', $this->root . '/modules/custom/aincient_deny/src');
    $sections = StudioSections::sections();
    $this->assertArrayHasKey('run_records', $sections);
    $paths = [];
    foreach ($this->container->get('router.route_provider')->getRoutesByNames(array_column($sections, 'route')) as $name => $route) {
      $paths[$name] = $route->getPath();
      $this->assertFalse(RouteSubscriber::isDeniedPath($route->getPath()), $name . ' ' . $route->getPath());
    }
    $this->assertArrayHasKey('aincient_chat.run_records', $paths);
  }

  private function records(): RunRecords {
    return $this->container->get('aincient_chat.run_records');
  }

  private function keep(int $days): void {
    $this->config(RunRecords::CONFIG)->setData(['limited' => TRUE, 'days' => $days])->save();
  }

  private function script(): void {
    ScriptedReasoner::$requests = [];
    ScriptedReasoner::$script = [
      new AincientReasonResult('Let me look.', [
        ['name' => 'capability_studio_tour', 'args' => ['rooms' => ['content']], 'tool_call_id' => 'call_1'],
      ]),
      new AincientReasonResult(self::ANSWER),
    ];
  }

  /**
   * A turn whose question, asked by the engine below it, got a yes.
   */
  private function answered(string $thread): void {
    $this->say('Tour please', $thread);
    $session = $this->container->get('aincient_chat.thread_store')->sessionId($thread, (int) $this->container->get('current_user')->id());
    $question = $this->container->get('aincient_chat.turn_pipelines')->openCard((int) $session);
    $this->assertNotNull($question);
    $this->assertStringContainsString(self::ANSWER, implode($this->texts($this->answerCard($question->uuid(), TRUE, $thread))));
  }

  private function question(): ?object {
    $session = $this->container->get('aincient_chat.thread_store')->sessionId('thr_waits', (int) $this->container->get('current_user')->id());
    return $this->container->get('aincient_chat.turn_pipelines')->openCard((int) $session);
  }

  private function history(string $thread): array {
    return json_decode((string) json_encode($this->container->get('aincient_chat.thread_store')->threadTurns($thread, (int) $this->container->get('current_user')->id())), TRUE);
  }

  private function stored(string $type): int {
    return (int) $this->container->get('entity_type.manager')->getStorage($type)->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  private function last(): FlowDropPipelineInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('id', 'DESC')->range(0, 1)->execute();
    return $storage->load(reset($ids));
  }

  /**
   * As if every run had ended so many days ago.
   */
  private function age(int $days): void {
    foreach (['flowdrop_pipeline', 'flowdrop_interrupt'] as $table) {
      $this->container->get('database')->update($table)->fields(['changed' => time() - $days * self::DAY])->execute();
      $this->container->get('entity_type.manager')->getStorage($table)->resetCache();
    }
  }

  private function set(FlowDropPipelineInterface $run, array $fields): void {
    $this->container->get('database')->update('flowdrop_pipeline')->fields($fields)->condition('id', $run->id())->execute();
    $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->resetCache();
  }

  private function submit(array $values): FormState {
    $this->container->get('messenger')->deleteAll();
    $state = (new FormState())->setValues($values);
    $this->container->get('form_builder')->submitForm(RunRecordsForm::class, $state);
    return $state;
  }

  private function warnings(): array {
    return array_map('strval', $this->container->get('messenger')->messagesByType('warning'));
  }

}
