<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Kernel;

use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 11016 adds the shared drafts tables (0623–0627), 11017 their M3
 * columns and index; the flag is off.
 *
 * @group aincient_core
 */
#[RunTestsInSeparateProcesses]
final class DraftTablesUpdateTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'aincient_core'];

  private const TABLES = ['aincient_draft_document', 'aincient_draft', 'aincient_draft_version', 'aincient_channel', 'aincient_op', 'aincient_draft_actor'];

  /**
   * The tables as 11020 left them, when a draft was a page's. Written out, not
   * made from today's: a later column must not slip into the old site here.
   */
  private static function pageTables(): array {
    return [
      'aincient_draft_page' => [
        'fields' => [
          'nid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'langcode' => ['type' => 'varchar_ascii', 'length' => 12, 'not null' => TRUE, 'default' => ''],
          'active_draft' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => FALSE],
        ],
        'primary key' => ['nid', 'langcode'],
      ],
      'aincient_draft' => [
        'fields' => [
          'id' => ['type' => 'serial', 'unsigned' => TRUE, 'not null' => TRUE],
          'nid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'langcode' => ['type' => 'varchar_ascii', 'length' => 12, 'not null' => TRUE, 'default' => ''],
          'state' => ['type' => 'varchar_ascii', 'length' => 8, 'not null' => TRUE, 'default' => 'active'],
          'base' => ['type' => 'varchar_ascii', 'length' => 128, 'not null' => TRUE, 'default' => ''],
          'base_document' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'version' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'recorded_version' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'tied_uid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'tied_kind' => ['type' => 'varchar_ascii', 'length' => 8, 'not null' => TRUE, 'default' => ''],
          'tied_until' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'tied_version' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'created_by' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'created' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'changed' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'locked_by' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => FALSE],
          'locked_at' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => FALSE],
          'lock_reason' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE, 'default' => ''],
        ],
        'primary key' => ['id'],
        'indexes' => ['page_state' => ['nid', 'langcode', 'state'], 'state_locked' => ['state', 'locked_at'], 'state_changed' => ['state', 'changed']],
      ],
      'aincient_draft_version' => [
        'fields' => [
          'draft' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'version' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'document' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'created' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
        ],
        'primary key' => ['draft', 'version'],
      ],
      'aincient_channel' => [
        'fields' => [
          'id' => ['type' => 'varchar_ascii', 'length' => 36, 'not null' => TRUE, 'default' => ''],
          'uid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'kind' => ['type' => 'varchar_ascii', 'length' => 8, 'not null' => TRUE, 'default' => 'person'],
          'type' => ['type' => 'varchar_ascii', 'length' => 32, 'not null' => TRUE, 'default' => ''],
          'opened' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'last_seen' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
        ],
        'primary key' => ['id'],
        'indexes' => ['uid' => ['uid']],
      ],
      'aincient_op' => [
        'fields' => [
          'id' => ['type' => 'serial', 'unsigned' => TRUE, 'not null' => TRUE],
          'draft' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'kind' => ['type' => 'varchar_ascii', 'length' => 16, 'not null' => TRUE, 'default' => 'edit'],
          'channel' => ['type' => 'varchar_ascii', 'length' => 36, 'not null' => TRUE, 'default' => ''],
          'seq' => ['type' => 'int', 'size' => 'big', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'hash' => ['type' => 'varchar_ascii', 'length' => 64, 'not null' => TRUE, 'default' => ''],
          'base_version' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'changes' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'state' => ['type' => 'varchar_ascii', 'length' => 8, 'not null' => TRUE, 'default' => 'queued'],
          'outcome' => ['type' => 'varchar_ascii', 'length' => 16, 'not null' => TRUE, 'default' => ''],
          'reason' => ['type' => 'text', 'not null' => FALSE],
          'result_version' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => FALSE],
          'result_page' => ['type' => 'varchar_ascii', 'length' => 128, 'not null' => FALSE],
          'received' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'finished' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => FALSE],
        ],
        'primary key' => ['id'],
        'unique keys' => ['channel_seq' => ['channel', 'seq']],
        'indexes' => ['draft_state' => ['draft', 'state', 'id'], 'state_draft' => ['state', 'draft']],
      ],
      'aincient_draft_actor' => [
        'fields' => [
          'draft' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'uid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'kind' => ['type' => 'varchar_ascii', 'length' => 8, 'not null' => TRUE, 'default' => 'person'],
          'seen' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'watch' => ['type' => 'int', 'size' => 'tiny', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
          'asked' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
        ],
        'primary key' => ['draft', 'uid', 'kind'],
      ],
    ];
  }

  public function testUpdateCreatesTheTablesOnceAndMatchesAFreshInstall(): void {
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    $schema = $this->container->get('database')->schema();
    $this->assertSame(self::TABLES, array_keys(aincient_core_draft_tables()));
    foreach (self::TABLES as $table) {
      $this->assertFalse($schema->tableExists($table), "$table exists before the update.");
    }
    // A site that already has one of them (a partial earlier run).
    $schema->createTable('aincient_channel', aincient_core_draft_tables()['aincient_channel']);

    aincient_core_update_11016();
    aincient_core_update_11016();
    // The later ones find everything in place on a site 11016 just made: the
    // way of every released site.
    aincient_core_update_11017();
    aincient_core_update_11018();
    aincient_core_update_11019();
    aincient_core_update_11020();
    aincient_core_update_11021();
    aincient_core_update_11022();

    // An updated site has every column and index a fresh install declares.
    foreach (aincient_core_draft_tables() as $table => $definition) {
      $this->assertTrue($schema->tableExists($table), "$table is missing after the update.");
      foreach (array_keys($definition['fields']) as $field) {
        $this->assertTrue($schema->fieldExists($table, $field), "$table.$field is missing after the update.");
      }
      // Unique keys are constraints, which indexExists() does not see on
      // PostgreSQL; testOneRowPerChannelAndSeq() proves them by behaviour.
      foreach (array_keys($definition['indexes'] ?? []) as $index) {
        $this->assertTrue($schema->indexExists($table, $index), "$table index $index is missing after the update.");
      }
    }
    // A fresh install declares exactly these tables, so the two cannot drift
    // until a later update changes one (which then needs its own hook).
    $this->assertSame(aincient_core_draft_tables(), array_intersect_key(aincient_core_schema(), aincient_core_draft_tables()));
    // The optional Start new reason (0627).
    $this->assertArrayHasKey('lock_reason', aincient_core_draft_tables()['aincient_draft']['fields']);
  }

  /**
   * Update 11020 (0658) on a site with drafts from before it: whose pen is
   * tied and who has a draft open come in, the old pen and Keep go. Run twice.
   */
  public function testUpdate11020ReplacesThePenAndKeep(): void {
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    $schema = $this->container->get('database')->schema();
    $old = self::pageTables();
    unset($old['aincient_draft_actor']);
    $old['aincient_draft']['fields'] = array_diff_key($old['aincient_draft']['fields'], array_flip(['tied_uid', 'tied_kind', 'tied_until', 'tied_version']));
    $old['aincient_draft']['fields'] += [
      'pen' => ['type' => 'varchar_ascii', 'length' => 36, 'not null' => TRUE, 'default' => ''],
      'keep' => ['type' => 'int', 'size' => 'tiny', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
    ];
    foreach ($old as $name => $table) {
      $schema->createTable($name, $table);
    }
    $db = $this->container->get('database');
    $db->insert('aincient_draft')->fields(['id' => 1, 'nid' => 4, 'langcode' => 'en', 'version' => 2, 'pen' => 'c-1', 'keep' => 1])->execute();
    $this->container->get('config.storage')->write('aincient_core.shared_drafts', ['pen_first' => FALSE, 'limits' => ['changes' => 50]]);

    aincient_core_update_11020();
    aincient_core_update_11020();

    $this->assertTrue($schema->tableExists('aincient_draft_actor'));
    $this->assertFalse($schema->fieldExists('aincient_draft', 'pen'));
    $this->assertFalse($schema->fieldExists('aincient_draft', 'keep'));
    $this->assertSame(['version' => '2', 'tied_until' => '0'], $db->query('SELECT [version], [tied_until] FROM {aincient_draft} WHERE [id] = 1')->fetchAssoc(), 'The draft stays, untied.');
    $this->assertSame(['limits' => ['changes' => 50]], $this->config('aincient_core.shared_drafts')->getRawData());
  }

  /**
   * Update 11022 (0649): the drafts and changes a site has are in the first
   * format of their kind; a second run touches nothing.
   */
  public function testUpdate11022NamesTheFormat(): void {
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    $db = $this->container->get('database');
    foreach (aincient_core_draft_tables() as $name => $table) {
      unset($table['fields']['format']);
      $db->schema()->createTable($name, $table);
    }
    foreach ([1 => 'page', 2 => 'brand'] as $id => $kind) {
      $db->insert('aincient_draft_document')->fields(['id' => $id, 'kind' => $kind, 'name' => '4', 'variant' => '', 'active_draft' => $id])->execute();
      $db->insert('aincient_draft')->fields(['id' => $id, 'document' => $id, 'version' => 1])->execute();
      $db->insert('aincient_op')->fields(['draft' => $id, 'channel' => 'c-1', 'seq' => $id, 'hash' => 'a', 'changes' => '[]', 'received' => 1])->execute();
    }
    aincient_core_update_11022();
    $formats = fn(): array => [$db->query('SELECT [id], [format] FROM {aincient_draft} ORDER BY [id]')->fetchAllKeyed(), $db->query('SELECT [draft], [format] FROM {aincient_op} ORDER BY [draft]')->fetchAllKeyed()];
    $this->assertEquals([[1 => 'page/1', 2 => 'brand/1'], [1 => 'page/1', 2 => 'brand/1']], $formats());
    $db->update('aincient_draft')->fields(['format' => 'page/2'])->condition('id', 1)->execute();
    aincient_core_update_11022();
    $this->assertEquals([[1 => 'page/2', 2 => 'brand/1'], [1 => 'page/1', 2 => 'brand/1']], $formats());
  }

  /**
   * Update 11017 on a site that ran 11016 before M3: a batch's kind (every
   * existing row is an edit), the draft's base document, and the index
   * leading with the pool's state. Run twice.
   */
  public function testUpdate11017AddsTheM3ColumnsToTablesFrom11016(): void {
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    $schema = $this->container->get('database')->schema();
    $old = self::pageTables();
    unset($old['aincient_op']['fields']['kind'], $old['aincient_op']['indexes']['state_draft'], $old['aincient_draft']['fields']['base_document']);
    foreach ($old as $name => $table) {
      $schema->createTable($name, $table);
    }
    $db = $this->container->get('database');
    $db->insert('aincient_op')->fields(['draft' => 1, 'channel' => 'c-1', 'seq' => 1, 'hash' => 'a', 'changes' => '[]', 'received' => 1])->execute();
    // A draft from before M3: its base is its version 1.
    $db->insert('aincient_draft')->fields(['id' => 1, 'nid' => 4, 'langcode' => 'en', 'version' => 2])->execute();
    $db->insert('aincient_draft_version')->fields(['draft' => 1, 'version' => 1, 'document' => '{"title":"v1"}'])->execute();
    $db->insert('aincient_draft_version')->fields(['draft' => 1, 'version' => 2, 'document' => '{"title":"v2"}'])->execute();

    aincient_core_update_11017();
    aincient_core_update_11017();

    $this->assertTrue($schema->fieldExists('aincient_op', 'kind'));
    $this->assertTrue($schema->fieldExists('aincient_draft', 'base_document'));
    $this->assertTrue($schema->indexExists('aincient_op', 'state_draft'));
    $this->assertSame('edit', $db->query('SELECT [kind] FROM {aincient_op}')->fetchField());
    $this->assertSame('{"title":"v1"}', $db->query('SELECT [base_document] FROM {aincient_draft} WHERE [id] = 1')->fetchField(), 'The base document is backfilled from version 1.');
  }

  /**
   * Update 11018 on M3's tables: drafts say up to where the page holds them.
   */
  public function testUpdate11018AddsTheRecordedVersion(): void {
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    $schema = $this->container->get('database')->schema();
    $old = self::pageTables()['aincient_draft'];
    unset($old['fields']['recorded_version']);
    $schema->createTable('aincient_draft', $old);
    $this->container->get('database')->insert('aincient_draft')->fields(['id' => 1, 'nid' => 4, 'langcode' => 'en', 'version' => 2])->execute();
    aincient_core_update_11018();
    aincient_core_update_11018();
    $this->assertSame('0', (string) $this->container->get('database')->query('SELECT [recorded_version] FROM {aincient_draft}')->fetchField());
  }

  /**
   * Update 11019: a batch says which version of the page it saved.
   */
  public function testUpdate11019AddsTheSavedPage(): void {
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    $schema = $this->container->get('database')->schema();
    $old = self::pageTables()['aincient_op'];
    unset($old['fields']['result_page']);
    $schema->createTable('aincient_op', $old);
    aincient_core_update_11019();
    aincient_core_update_11019();
    $this->assertTrue($schema->fieldExists('aincient_op', 'result_page'));
  }

  /**
   * A channel's seq is its idempotency key: the database refuses a second
   * row with the same (channel, seq), whatever the request racing it does.
   */
  public function testOneRowPerChannelAndSeq(): void {
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    aincient_core_update_11016();
    $db = $this->container->get('database');
    $row = ['draft' => 1, 'channel' => 'c-1', 'seq' => 7, 'hash' => 'a', 'changes' => '[]', 'received' => 1];
    $db->insert('aincient_op')->fields($row)->execute();
    $db->insert('aincient_op')->fields(['seq' => 8] + $row)->execute();
    $db->insert('aincient_op')->fields(['channel' => 'c-2'] + $row)->execute();
    $this->expectException(IntegrityConstraintViolationException::class);
    $db->insert('aincient_op')->fields(['hash' => 'b'] + $row)->execute();
  }

  /**
   * One row per kind, name and variant: it names the one active draft.
   */
  public function testOneRowPerDocument(): void {
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    aincient_core_update_11016();
    $db = $this->container->get('database');
    $row = ['kind' => 'page', 'name' => '4', 'variant' => 'en'];
    foreach ([$row, ['variant' => 'de'] + $row, ['name' => '5'] + $row, ['kind' => 'block'] + $row] as $other) {
      $db->insert('aincient_draft_document')->fields($other)->execute();
    }
    $this->expectException(IntegrityConstraintViolationException::class);
    $db->insert('aincient_draft_document')->fields($row)->execute();
  }

  /**
   * The tables of a site with drafts from before 11021: page 4 has an active
   * draft and a locked one, its German none any more; page 7 only a locked one
   * and no row of its own.
   */
  private function siteWithPageDrafts(): void {
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    foreach (self::pageTables() as $name => $table) {
      $this->container->get('database')->schema()->createTable($name, $table);
    }
    $db = $this->container->get('database');
    foreach ([[1, 4, 'locked'], [2, 4, 'active'], [3, 7, 'locked']] as [$id, $nid, $state]) {
      $db->insert('aincient_draft')->fields(['id' => $id, 'nid' => $nid, 'langcode' => 'en', 'state' => $state, 'version' => $id])->execute();
      $db->insert('aincient_draft_version')->fields(['draft' => $id, 'version' => $id, 'document' => '{"title":"' . $id . '"}'])->execute();
    }
    $db->insert('aincient_op')->fields(['draft' => 2, 'channel' => 'c-1', 'seq' => 1, 'changes' => '[]', 'received' => 1])->execute();
    $db->insert('aincient_draft_page')->fields(['nid' => 4, 'langcode' => 'en', 'active_draft' => 2])->execute();
    $db->insert('aincient_draft_page')->fields(['nid' => 4, 'langcode' => 'de', 'active_draft' => NULL])->execute();
  }

  /**
   * Update 11021 (0648): every draft belongs to a document of kind page now,
   * with its versions and what waits. Run twice.
   */
  public function testUpdate11021CarriesDraftsOver(): void {
    $this->siteWithPageDrafts();

    $this->assertSame('Shared drafts: 3 drafts carried over, 1 of them open.', aincient_core_update_11021());
    $this->assertSame('Shared drafts: nothing to carry over.', aincient_core_update_11021());

    $db = $this->container->get('database');
    $schema = $db->schema();
    $this->assertFalse($schema->tableExists('aincient_draft_page'));
    foreach (['nid', 'langcode'] as $gone) {
      $this->assertFalse($schema->fieldExists('aincient_draft', $gone));
    }
    $this->assertTrue($schema->indexExists('aincient_draft', 'document_state'));
    $this->assertFalse($schema->indexExists('aincient_draft', 'page_state'));
    $this->assertSame(['1:page:4:en:locked', '2:page:4:en:active', '3:page:7:en:locked'], $db->query("SELECT CONCAT_WS(':', d.[id], t.[kind], t.[name], t.[variant], d.[state]) FROM {aincient_draft} d INNER JOIN {aincient_draft_document} t ON t.[id] = d.[document] ORDER BY d.[id]")->fetchCol());
    $this->assertSame(['4:de:', '4:en:2', '7:en:'], $db->query("SELECT CONCAT([name], ':', [variant], ':', [active_draft]) AS row FROM {aincient_draft_document} ORDER BY row")->fetchCol());
    $this->assertSame('{"title":"2"}', $db->query('SELECT [document] FROM {aincient_draft_version} WHERE [draft] = 2')->fetchField());

    // The engine finds them.
    $store = $this->container->get('aincient_core.drafts.store');
    $target = new WorkingCopyTarget('page', '4', 'en');
    $this->assertSame('2', (string) $store->activeDraft($target)['id']);
    $this->assertSame([1], $store->lockedDrafts($target));
    $this->assertTrue($store->waits($target));
  }

  /**
   * Update 11021 changes nothing when it could not carry everything over: here
   * page 4 names a draft of page 7 as its open one.
   */
  public function testUpdate11021ChangesNothingWhenADraftWouldBeLost(): void {
    $this->siteWithPageDrafts();
    $db = $this->container->get('database');
    $db->update('aincient_draft_page')->fields(['active_draft' => 3])->condition('langcode', 'en')->execute();
    try {
      aincient_core_update_11021();
      $this->fail('It went on.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('0 of 1 open ones', $e->getMessage());
    }
    $this->assertFalse($db->schema()->tableExists('aincient_draft_document'));
    $this->assertFalse($db->schema()->fieldExists('aincient_draft', 'document'));
    $this->assertSame(['4', '4', '7'], $db->query('SELECT [nid] FROM {aincient_draft} ORDER BY [id]')->fetchCol());
    $this->assertSame('2', $db->query('SELECT COUNT(*) FROM {aincient_draft_page}')->fetchField());
  }

}
