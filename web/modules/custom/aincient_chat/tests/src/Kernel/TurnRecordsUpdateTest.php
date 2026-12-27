<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_chat\Kernel;

use Drupal\aincient_chat\Chat\TurnRecords;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 10004: the record of turns, and the end of those that died before.
 *
 * @group aincient_chat
 */
#[RunTestsInSeparateProcesses]
final class TurnRecordsUpdateTest extends WorkflowExecutionTestBase {

  /**
   * The table is the one a new site gets, and a leftover message is ended.
   */
  public function testTheUpdate(): void {
    $manager = $this->container->get('entity_type.manager');
    $messages = $sessions = [];
    foreach (['console:thr_1' => 'failed', 'A playground' => 'processing'] as $name => $expected) {
      $session = $manager->getStorage('flowdrop_session')->create(['name' => $name, 'status' => 'running']);
      $session->save();
      $message = $manager->getStorage('flowdrop_session_message')->create(['session_id' => $session->id(), 'role' => 'user', 'content' => 'x', 'status' => 'processing']);
      $message->save();
      $messages[$message->id()] = $expected;
      $sessions[$session->id()] = $expected === 'failed' ? 'idle' : 'running';
    }
    $marks = $this->container->get('keyvalue')->get('aincient_chat.turn_running');
    $marks->set('7', time());

    require_once dirname(__DIR__, 3) . '/aincient_chat.install';
    aincient_chat_update_10004();
    // An update that broke off is run again.
    aincient_chat_update_10004();

    $this->assertSame([], $marks->getAll());
    foreach ($messages as $id => $expected) {
      $this->assertSame($expected, $manager->getStorage('flowdrop_session_message')->loadUnchanged($id)->get('status')->value);
    }
    // Its next message is let in at once.
    foreach ($sessions as $id => $expected) {
      $this->assertSame($expected, $manager->getStorage('flowdrop_session')->loadUnchanged($id)->get('status')->value);
    }
    $this->assertSame($this->columns(), $this->freshColumns());
  }

  private function freshColumns(): array {
    $schema = $this->container->get('database')->schema();
    $schema->dropTable(TurnRecords::TABLE);
    $schema->createTable(TurnRecords::TABLE, TurnRecords::schema());
    return $this->columns();
  }

  /**
   * Every column and index as the database has it.
   */
  private function columns(): array {
    $database = $this->container->get('database');
    $table = $database->getPrefix() . TurnRecords::TABLE;
    return [
      $database->query('SELECT column_name, data_type, character_maximum_length, is_nullable FROM information_schema.columns WHERE table_name = :t ORDER BY ordinal_position', [':t' => $table])->fetchAll(\PDO::FETCH_ASSOC),
      $database->query('SELECT indexdef FROM pg_indexes WHERE tablename = :t ORDER BY indexname', [':t' => $table])->fetchCol(),
    ];
  }

}
