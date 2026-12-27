<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_chat\Kernel;

use Drupal\aincient_chat\Controller\ChatController;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * A thread opens on its newest turns, or whole when the caller needs a widget.
 *
 * The console builds a page nobody saved from the page edits in its
 * conversation: a part of them would build another page.
 */
#[RunTestsInSeparateProcesses]
final class ThreadWindowTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'options', 'filter', 'key',
    'flowdrop_ui_components', 'flowdrop', 'flowdrop_node_category',
    'flowdrop_node_type', 'flowdrop_node_processor', 'flowdrop_workflow',
    'flowdrop_orchestration', 'flowdrop_runtime', 'flowdrop_pipeline',
    'flowdrop_job', 'flowdrop_session', 'flowdrop_interrupt', 'flowdrop_memory',
    'aincient_core', 'aincient_chat',
  ];

  private const OWNER = 2;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('aincient_chat', ['aincient_chat_turns']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installEntitySchema('flowdrop_interrupt');
    $this->installConfig(['system', 'flowdrop_node_processor', 'flowdrop_job', 'flowdrop_pipeline']);
    $this->createUser([], NULL, FALSE, ['uid' => 1]);
    $this->createUser([], NULL, FALSE, ['uid' => self::OWNER]);
    $this->setCurrentUser($this->container->get('entity_type.manager')->getStorage('user')->load(self::OWNER));
  }

  /**
   * A thread of five turns by the acting user; the first may carry a widget.
   */
  private function thread(string $id, ?string $widget): void {
    $storage = $this->container->get('entity_type.manager');
    $session = $storage->getStorage('flowdrop_session')->create(['name' => 'console:' . $id, 'uid' => self::OWNER]);
    if ($widget !== NULL) {
      $session->setMetadata(['ain_widgets' => ['1' => [['widget' => $widget, 'payload' => ['ops' => []]]]]]);
    }
    $session->save();
    foreach (range(1, 5) as $n) {
      $storage->getStorage('flowdrop_session_message')->create([
        'session_id' => $session->id(),
        'role' => 'assistant',
        'content' => "Turn $n",
        'sequence_number' => $n,
      ])->save();
    }
  }

  /**
   * The turn ids a request gets, and whether older ones remain.
   *
   * @return array{0: list<int>, 1: bool}
   */
  private function window(string $id, array $query): array {
    $response = ChatController::create($this->container)->threadEvents($id, Request::create('/', 'GET', $query));
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertNull($data['turn'], 'Nothing runs there.');
    return [array_column($data['turns'], 'id'), $data['has_more']];
  }

  public function testWholeThreadWhenItHoldsTheWidget(): void {
    $this->thread('thr_page', 'page_preview');
    $this->thread('thr_talk', 'data_table');

    // The widget is older than the window.
    $this->assertSame([[1, 2, 3, 4, 5], FALSE], $this->window('thr_page', ['limit' => 2, 'whole_with' => 'page_preview']));
    $this->assertSame([[1, 2], FALSE], $this->window('thr_page', ['before' => 3]));
    // Not asked for, or not there: the newest turns.
    $this->assertSame([[4, 5], TRUE], $this->window('thr_page', ['limit' => 2]));
    $this->assertSame([[4, 5], TRUE], $this->window('thr_talk', ['limit' => 2, 'whole_with' => 'page_preview']));
  }

}
