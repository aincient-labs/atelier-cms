<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_pages\Exception\RevisionConflictException;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\Form\NodeRevisionRevertForm;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * 0632: while the flag is on, a save of a page built from an older revision
 * than its language's current one is refused under the node row lock, on
 * every path (studio, node form, Record); the studio takes the row before
 * its pin check, so its users get the usual 409. Saves that are not stale
 * (new pages, new translations, a translation written anew, Record's own,
 * moderation transitions, in-place saves, the studio's
 * other writes) pass.
 *
 * The concurrent cases use a second process (tests/fixtures/node-row-holder.php)
 * that holds the node row while this connection waits for it.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftStaleSaveTest extends DraftEngineTestBase {

  protected function setUp(): void {
    parent::setUp();
  }

  private function storage() {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return $storage;
  }

  private function latest(NodeInterface $node): int {
    return (int) $this->storage()->getLatestRevisionId($node->id());
  }

  private function studio(NodeInterface $node): array {
    return $this->pages()->loadLatest((string) $node->id())['schema'];
  }

  /**
   * Edit the draft through the pool and expect it applied.
   */
  private function edit(AccountInterface $account, NodeInterface $node, string $channel, int $seq, int $draft, string $heading): void {
    $target = $this->target($node);
    $base = (int) $this->draftRow($draft)['version'];
    $intake = $this->send($account, $target, ['channel' => $channel, 'seq' => $seq, 'draft' => $draft, 'base_version' => $base, 'changes' => [['op' => 'update_section', 'index' => 0, 'props' => ['heading' => $heading]]]]);
    $this->assertTrue($intake->isStored(), (string) $intake->refusal?->reason);
    $this->container->get('aincient_core.drafts.processor')->process($target);
    $this->assertSame('done', $this->answer($intake->op)['changes'][0]['result']);
  }

  /**
   * Start the second process: it takes the node row, waits $waitMs, runs
   * $then and commits. Returns once it holds the row.
   *
   * @return array{0: resource, 1: array}
   *   The process and its pipes, for {@see finish()}.
   */
  private function holder(NodeInterface $node, array $then, int $waitMs = 1000): array {
    $info = Database::getConnectionInfo('default')['default'];
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $info['host'], $info['port'] ?? 5432, $info['database']);
    $job = [
      'dsn' => $dsn,
      'user' => $info['username'],
      'pass' => $info['password'],
      'lock' => 'SELECT nid FROM ' . $this->table('node') . ' WHERE nid = ' . (int) $node->id() . ' FOR UPDATE',
      'then' => $then,
      'wait_ms' => $waitMs,
    ];
    $script = dirname(__DIR__, 2) . '/fixtures/node-row-holder.php';
    $process = proc_open([PHP_BINARY, $script, json_encode($job)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $this->assertIsResource($process);
    $line = fgets($pipes[1]);
    if ($line !== "locked\n") {
      // Only now: reading its stderr waits for the process to end.
      $this->fail('The second process did not take the node row: ' . $line . stream_get_contents($pipes[2]));
    }
    return [$process, $pipes];
  }

  private function finish(array $holder): void {
    [$process, $pipes] = $holder;
    $rest = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    $this->assertSame(0, proc_close($process), 'The second process failed: ' . $errors);
    $this->assertStringContainsString('committed', $rest);
  }

  /**
   * A table's real (prefixed, quoted) name.
   */
  private function table(string $name): string {
    return \Drupal::database()->prefixTables('{' . $name . '}');
  }

  /**
   * SQL that commits a new revision of the page from the second process: a
   * copy of revision $from as the next revision id.
   *
   * @return array{0: list<string>, 1: int}
   *   The statements, and the revision id they write.
   */
  private function copyRevision(int $from): array {
    $database = \Drupal::database();
    $prefix = (string) (Database::getConnectionInfo('default')['default']['prefix'] ?? '');
    $next = (int) $database->query("SELECT nextval(pg_get_serial_sequence('" . $prefix . "node_revision', 'vid'))")->fetchField();
    $tables = ['node_revision' => 'vid', 'node_field_revision' => 'vid'];
    $fields = $database->query("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name LIKE :like", [':like' => $database->escapeLike($prefix . 'node_revision__') . '%'])->fetchCol();
    foreach ($fields as $table) {
      $tables[substr($table, strlen($prefix))] = 'revision_id';
    }
    $sql = [];
    $i = 0;
    foreach ($tables as $table => $column) {
      $tmp = 'r33_copy_' . $i++;
      $sql[] = "CREATE TEMP TABLE $tmp AS SELECT * FROM " . $this->table($table) . " WHERE $column = $from";
      $sql[] = "UPDATE $tmp SET $column = $next";
      $sql[] = 'INSERT INTO ' . $this->table($table) . " SELECT * FROM $tmp";
    }
    return [$sql, $next];
  }

  /**
   * (a) A studio save pinned to the head waits for the node row while
   * another save holds it and commits a new revision: the studio save gets
   * the usual 409, because it pins only once it holds the row.
   */
  public function testAPinnedStudioSaveWaitingForTheRowIsRefused(): void {
    $node = $this->page();
    $vid = $this->latest($node);
    $schema = $this->studio($node);
    $schema['sections'][0]['props']['heading'] = 'Studio';
    [$copy] = $this->copyRevision($vid);
    $holder = $this->holder($node, $copy);
    $refused = NULL;
    try {
      $this->pages()->saveDraft($schema, (string) $node->id(), NULL, $vid);
    }
    catch (RevisionConflictException $e) {
      $refused = $e;
    }
    $this->finish($holder);
    $this->assertNotNull($refused, 'A studio save pinned to a revision that was no longer the head went through.');
  }

  /**
   * (b) A node form save: the entity is built from the head, another save
   * commits a new revision, then the form saves. Refused while the flag is
   * on; with it off core's "last save wins" holds.
   */
  public function testANodeFormStyleSaveBuiltBeforeAnotherSaveIsRefused(): void {
    $node = $this->page();
    $stale = $this->storage()->loadRevision($this->latest($node));
    $stale->setTitle('Form edit');
    $stale->setNewRevision();
    $schema = $this->studio($node);
    $schema['sections'][0]['props']['heading'] = 'Saved meanwhile';
    $this->assertNotNull($this->pages()->saveDraft($schema, (string) $node->id()));

    $refused = NULL;
    try {
      $stale->save();
    }
    catch (EntityStorageException $e) {
      $refused = $e->getPrevious();
    }
    $this->assertInstanceOf(RevisionConflictException::class, $refused, 'A save built from an older revision than the head went through.');
    $this->assertSame('Saved meanwhile', $this->studio($node)['sections'][0]['props']['heading']);
  }

  /**
   * (c) The reviewer's scenario: a studio publish read the page (revision
   * 10), a Record commits the draft's work W (11), then the publish saves:
   * refused, so W stays on the page; the next Record keeps W too.
   */
  public function testAStalePublishAfterARecordIsRefusedAndTheNextRecordKeepsTheWork(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $target = $this->target($node);
    $draft = $this->open($node, $anna)['draft'];
    $channel = $this->channel($anna);
    $this->edit($anna, $node, $channel, 1, $draft, 'W');

    // The publish has read revision 10 and built its revision from it.
    $storage = $this->storage();
    $publish = $storage->createRevision($storage->loadRevision($this->latest($node)), TRUE);
    $publish->set('moderation_state', 'published');

    $recorded = $this->act($anna, $target, $channel, 2, $draft, DraftKind::RECORD);
    $this->assertSame('done', $recorded['changes'][0]['result'], $recorded['changes'][0]['reason'] ?? '');
    $this->assertSame('W', $this->studio($node)['sections'][0]['props']['heading']);

    $refused = NULL;
    try {
      $publish->save();
    }
    catch (EntityStorageException $e) {
      $refused = $e->getPrevious();
    }
    $this->assertInstanceOf(RevisionConflictException::class, $refused, 'A publish built before the Record overwrote the recorded work.');
    $this->assertSame('W', $this->studio($node)['sections'][0]['props']['heading']);

    $base = (int) $this->draftRow($draft)['version'];
    $intake = $this->send($anna, $target, ['channel' => $channel, 'seq' => 3, 'draft' => $draft, 'base_version' => $base, 'changes' => [['op' => 'update_section', 'index' => 1, 'props' => ['heading' => 'E']]]]);
    $this->assertTrue($intake->isStored(), (string) $intake->refusal?->reason);
    $this->container->get('aincient_core.drafts.processor')->process($target);
    $again = $this->act($anna, $target, $channel, 4, $draft, DraftKind::RECORD);
    $this->assertSame('done', $again['changes'][0]['result'], $again['changes'][0]['reason'] ?? '');
    $page = $this->studio($node);
    $this->assertSame('W', $page['sections'][0]['props']['heading'], 'The next Record dropped the recorded work.');
    $this->assertSame('E', $page['sections'][1]['props']['heading']);
  }

  /**
   * R3.3 nit: a save that commits while Record waits for the node row makes
   * Record refuse ("saved by someone else in between"), never write over it.
   */
  public function testRecordRefusesASaveThatCommitsWhileItWaitsForTheRow(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $target = $this->target($node);
    $draft = $this->open($node, $anna)['draft'];
    $channel = $this->channel($anna);
    $this->edit($anna, $node, $channel, 1, $draft, 'Mine');

    // Another save commits a new revision while Record waits for the row.
    [$copy, $saved] = $this->copyRevision($this->latest($node));
    $holder = $this->holder($node, $copy);
    $answer = $this->act($anna, $target, $channel, 2, $draft, DraftKind::RECORD);
    $this->finish($holder);
    $this->assertSame('rejected', $answer['changes'][0]['result']);
    $this->assertStringContainsString('saved by someone else in between', $answer['changes'][0]['reason']);
    $this->assertSame($saved, $this->latest($node), 'Record wrote over a save that committed while it waited.');
  }

  /**
   * Saves that are not stale pass with the flag on: a new page, a new
   * translation, a translation written anew after its deletion, the
   * studio's writes (update, publish transition), an
   * in-place save of an older revision (update hooks), and Record's own.
   */
  public function testSavesThatAreNotStalePass(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $pages = $this->pages();
    $schema = $this->studio($node);

    // A new translation, then the studio's other writes on it.
    $this->assertNotNull($pages->saveDraft($schema, $id, 'de'));
    $this->assertTrue($pages->update($id, $schema, 'de'));

    // A publish (content moderation makes the forward revision the default),
    // then a forward draft over the published page.
    $moderation = $this->container->get('aincient_pages.moderation');
    $this->assertNotNull($pages->transition($id, 'publish', $moderation->latestVid($id), NULL, 'en'));
    $schema['sections'][0]['props']['heading'] = 'Forward';
    $this->assertNotNull($pages->saveDraft($schema, $id, NULL, $moderation->latestVid($id)));

    // An update hook's in-place save of the default revision, older than the
    // forward draft: no new revision, nothing overwritten.
    $default = $this->storage()->load($id);
    $this->assertLessThan($this->latest($node), (int) $default->getRevisionId());
    $default->setNewRevision(FALSE);
    $default->setSyncing(TRUE);
    $default->save();

    // The translation deleted, then created anew (from the source).
    $default = $this->storage()->load($id);
    $default->removeTranslation('de');
    $default->save();
    $anna = $this->editor('anna');
    $de = new \Drupal\aincient_core\WorkingCopy\WorkingCopyTarget('page', $id, 'de');
    $this->assertTrue($this->container->get('aincient_core.drafts.creation')->create($de, new DraftSender($anna), 'person')['created']);
    $draft = $this->container->get('aincient_core.drafts.store')->open($de, (int) $anna->id())['draft'];
    $channel = $this->channel($anna);
    $intake = $this->send($anna, $de, ['channel' => $channel, 'seq' => 1, 'draft' => $draft, 'base_version' => 1, 'changes' => [['op' => 'update_section', 'index' => 0, 'props' => ['heading' => 'Neu']]]]);
    $this->assertTrue($intake->isStored(), (string) $intake->refusal?->reason);
    $this->container->get('aincient_core.drafts.processor')->process($de);
    $recorded = $this->act($anna, $de, $channel, 2, $draft, DraftKind::RECORD);
    $this->assertSame('done', $recorded['changes'][0]['result'], $recorded['changes'][0]['reason'] ?? '');

    // Record's own save on the source.
    $en = $this->target($node);
    $draft = $this->open($node, $anna)['draft'];
    $this->edit($anna, $node, $channel, 3, $draft, 'Recorded');
    $recorded = $this->act($anna, $en, $channel, 4, $draft, DraftKind::RECORD);
    $this->assertSame('done', $recorded['changes'][0]['result'], $recorded['changes'][0]['reason'] ?? '');
  }

  /**
   * A revision revert (core's form) builds on an older revision on purpose:
   * refused with a message (0634).
   */
  public function testARevisionRevertIsRefused(): void {
    $this->installConfig(['system']);
    $node = $this->page();
    $first = $this->latest($node);
    $schema = $this->studio($node);
    $schema['sections'][0]['props']['heading'] = 'Later';
    $this->assertNotNull($this->pages()->saveDraft($schema, (string) $node->id(), NULL, $first));
    $later = $this->latest($node);

    $form_state = (new FormState())->addBuildInfo('args', [$this->storage()->loadRevision($first)]);
    $this->container->get('form_builder')->submitForm(NodeRevisionRevertForm::class, $form_state);
    $this->assertStringContainsString('Pages cannot be reverted.', (string) current($form_state->getErrors()));
    $this->assertSame($later, $this->latest($node));

    // Past the form too (another module, drush).
    $revert = $this->storage()->createRevision($this->storage()->loadRevision($first));
    try {
      $revert->save();
      $this->fail('A revert went through.');
    }
    catch (EntityStorageException $e) {
      $this->assertInstanceOf(RevisionConflictException::class, $e->getPrevious());
    }
  }

}
