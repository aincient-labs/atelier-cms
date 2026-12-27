<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Kernel;

use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\WorkingCopyAccessInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyBase;
use Drupal\aincient_core\WorkingCopy\WorkingCopyContentInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormat;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormats;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKinds;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drafts belong to documents of any kind (0648): a kind, a name and a variant
 * together say which, and each has its own draft and its own lock.
 *
 * @group aincient_core
 */
#[RunTestsInSeparateProcesses]
final class DraftDocumentsTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'aincient_core'];

  private DraftStore $store;

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('aincient_core', ['aincient_draft_document', 'aincient_draft', 'aincient_draft_version', 'aincient_channel', 'aincient_op', 'aincient_draft_actor']);
    $this->container->get('database')->query("SET lock_timeout = '5s'");
    $kinds = [];
    foreach (['page', 'block', 'brand'] as $name) {
      $lifecycle = $this->createStub(WorkingCopyLifecycleInterface::class);
      $lifecycle->method('written')->willReturn(TRUE);
      $lifecycle->method('fingerprint')->willReturn('v1');
      $lifecycle->method('loadBase')->willReturnCallback(static fn(WorkingCopyTarget $target): WorkingCopyBase => new WorkingCopyBase(['title' => $target->label()], 'v1'));
      $content = $this->createStub(WorkingCopyContentInterface::class);
      $content->method('formats')->willReturn(new WorkingCopyFormats($name, [new WorkingCopyFormat("$name/1", '1', 'The first.')]));
      $kinds[] = new WorkingCopyKind($name, $content, $lifecycle, $this->createStub(WorkingCopyAccessInterface::class));
    }
    $this->store = new DraftStore($this->container->get('database'), new WorkingCopyKinds($kinds), $this->container->get('datetime.time'));
  }

  /**
   * Block 9 is not page 9, and a kind may name its documents as it likes and
   * have no variants.
   */
  public function testEveryDocumentHasItsOwnDraft(): void {
    $targets = [
      new WorkingCopyTarget('page', '9', 'en'),
      new WorkingCopyTarget('page', '9', 'de'),
      new WorkingCopyTarget('block', '9', 'en'),
      new WorkingCopyTarget('brand', 'default'),
    ];
    $drafts = [];
    foreach ($targets as $target) {
      $opened = $this->store->open($target, 1);
      $this->assertSame(['title' => $target->label()], $opened['document']);
      $drafts[] = $opened['draft'];
    }
    $this->assertCount(4, array_unique($drafts));
    foreach ($targets as $i => $target) {
      $active = $this->store->activeDraft($target);
      $this->assertSame($drafts[$i], (int) $active['id']);
      $this->assertEquals($target, $this->store->target($active));
      foreach ($targets as $j => $other) {
        $this->assertSame($i === $j, $this->store->isOf($active, $other));
      }
      $this->assertSame($drafts[$i], $this->store->open($target, 2)['draft'], 'Opened again, not twice.');
    }

    // Questions about many documents are asked of one kind.
    foreach ($drafts as $draft) {
      $this->store->save($draft, 1, ['title' => 'Changed']);
    }
    $this->assertSame(['de', 'en'], array_keys($this->store->unrecordedOf('page', '9')));
    $this->assertSame(['en'], array_keys($this->store->unrecordedOf('block', '9')));
    $this->assertSame(['9'], $this->store->unrecordedIn('page', 'en'));
    $this->assertSame([], $this->store->unrecordedIn('brand', 'en'));
    $this->assertSame([['default', '{"title":"Changed"}', '']], iterator_to_array($this->store->mentioning('brand', 'Changed'), FALSE));
    $this->assertEquals([$targets[2]], $this->store->queueDeleted('block', '9', NULL));
    $this->assertEquals([$targets[2]], $this->store->queuedTargets(10));
    $this->assertCount(1, $this->store->queued($targets[2]));
    $this->assertSame([], $this->store->queued($targets[0]));
  }

  /**
   * One document being processed does not hold up the one beside it.
   */
  public function testEveryDocumentHasItsOwnLock(): void {
    $page = new WorkingCopyTarget('page', '9', 'en');
    $block = new WorkingCopyTarget('block', '9', 'en');
    $this->store->open($page, 1);
    $this->store->open($block, 1);

    Database::addConnectionInfo('drafts_second', 'default', Database::getConnectionInfo('default')['default']);
    $second = Database::getConnection('default', 'drafts_second');
    $held = $second->startTransaction();
    $second->query("SELECT [id] FROM {aincient_draft_document} WHERE [kind] = 'page' AND [name] = '9' FOR UPDATE")->fetchField();
    $mine = $this->container->get('database')->startTransaction();
    try {
      $this->assertIsInt($this->store->lock($block, TRUE));
      $this->assertFalse($this->store->lock($page, TRUE), 'Busy.');
    }
    finally {
      $mine->rollBack();
      $held->rollBack();
    }
    $this->assertNull($this->store->lock(new WorkingCopyTarget('brand', 'default')), 'Never had a draft.');
  }

  /**
   * The row goes with the last draft of a document, never before.
   */
  public function testTheRowGoesWithTheLastDraft(): void {
    $target = new WorkingCopyTarget('brand', 'default');
    $draft = $this->store->open($target, 1)['draft'];
    $this->store->dropDocument($target);
    $this->assertNotNull($this->store->activeDraft($target), 'Its active draft keeps it.');
    $this->store->end($draft, NULL, '');
    $this->store->dropDocument($target);
    $this->assertSame([$draft], $this->store->lockedDrafts($target), 'A locked one too.');
    $this->store->delete($draft);
    $this->store->dropDocument($target);
    $this->assertNull($this->store->lock($target));
  }

  /**
   * Cleanup takes the row away while an open waits for its lock: the open
   * makes a new one, its draft never points to a row that is gone.
   */
  public function testAnOpenOutlivesTheCleanupOfItsRow(): void {
    $target = new WorkingCopyTarget('brand', 'default');
    $database = $this->container->get('database');
    $old = $this->store->hold($target);
    $info = Database::getConnectionInfo('default')['default'];
    $script = <<<'PHP'
      [, $dsn, $user, $password, $table] = $argv;
      $db = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
      $db->beginTransaction();
      echo $db->exec("DELETE FROM $table"), "\n";
      flush();
      usleep(500000);
      $db->commit();
      PHP;
    $child = proc_open([
      PHP_BINARY, '-r', $script, '--',
      sprintf('pgsql:host=%s;port=%s;dbname=%s', $info['host'], $info['port'] ?? 5432, $info['database']), $info['username'], $info['password'],
      $database->prefixTables('{aincient_draft_document}'),
    ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $this->assertSame("1\n", fgets($pipes[1]), 'Another process holds the row and is about to drop it.' . (feof($pipes[1]) ? stream_get_contents($pipes[2]) : ''));
    $started = microtime(TRUE);
    $draft = $this->store->open($target, 1)['draft'];
    $this->assertGreaterThan(0.2, microtime(TRUE) - $started, 'It waited for the lock.');
    proc_close($child);

    $active = $this->store->activeDraft($target);
    $this->assertSame($draft, (int) $active['id']);
    $this->assertNotSame($old, (int) $active['document']);
  }

}
