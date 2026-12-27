<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\PageNodeStorage;
use Drupal\Core\Database\Database;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Form\FormState;
use Drupal\node\Form\NodeRevisionDeleteForm;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorage;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What shared drafts take for granted about Drupal's insides, where no other
 * test would notice a change (0664): a red test here after a core upgrade
 * means pages are no longer protected as docs/shared-drafts.md says.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class CoreAssumptionsTest extends DraftEngineTestBase {

  private function storage(): NodeStorage {
    return $this->container->get('entity_type.manager')->getStorage('node');
  }

  /**
   * The statements a write sends about pages and their workflow states.
   *
   * @return list<array{0: string, 1: array}>
   */
  private function statements(\Closure $write): array {
    Database::startLog('assumptions');
    try {
      $write();
    }
    finally {
      $log = Database::getLog('assumptions');
    }
    $about = array_filter($log, static fn (array $entry): bool => (bool) preg_match('/\b(node|content_moderation)/', preg_replace('/test\d+/', '', $entry['query'])));
    return array_values(array_map(static fn (array $entry): array => [$entry['query'], array_values($entry['args'])], $about));
  }

  private function assertTakesRow(NodeInterface $node, array $statement, string $message): void {
    $this->assertStringContainsString('FOR UPDATE', $statement[0], $message);
    $this->assertEquals([$node->id()], $statement[1], $message);
  }

  /**
   * Two saves at the same moment: each takes the page's row before core reads
   * the page, or the second is compared with a page that is out of date.
   */
  public function testASaveTakesTheRowBeforeItReadsThePage(): void {
    $node = $this->page();
    $this->storage()->resetCache();
    $save = $this->storage()->load($node->id());
    $save->setNewRevision();
    $save->setTitle('Later');
    $statements = $this->statements(fn () => $save->save());
    $this->assertTakesRow($node, $statements[0], 'A save read or wrote the page before it took its row.');
  }

  /**
   * Two deletes of several pages at the same moment: each takes all rows
   * first, in one order, or they wait for each other.
   */
  public function testADeleteTakesAllRowsFirstInOneOrder(): void {
    $first = $this->page();
    $second = $this->page();
    $this->storage()->resetCache();
    $pages = [$this->storage()->load($second->id()), $this->storage()->load($first->id())];
    $statements = $this->statements(fn () => $this->storage()->delete($pages));
    $this->assertTakesRow($first, $statements[0], 'The page with the lower number comes first, whatever the order asked for.');
    $this->assertTakesRow($second, $statements[1], 'A delete did something before it held every row.');
    $this->assertNull($this->storage()->load($first->id()));
  }

  /**
   * A reader can put an old copy of a page and of its workflow state in the
   * cache just after a save cleared it. A save takes the other languages from
   * that copy, so it would be refused, again and again.
   */
  public function testAnOldCachedCopyDoesNotBlockSaves(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $this->assertNotNull($this->pages()->publish($id));
    $german = $this->pages()->loadLatest($id)['schema'];
    $this->assertNotNull($this->pages()->publish($id, $german, 'de'));
    $states = $this->container->get('entity_type.manager')->getStorage('content_moderation_state');
    $state = current($states->getQuery()->accessCheck(FALSE)->condition('content_entity_id', $id)->execute());
    $cache = $this->container->get('cache.entity');
    $old = [];
    foreach ([[$this->storage(), "values:node:$id", $id], [$states, "values:content_moderation_state:$state", $state]] as [$storage, $cid, $entity]) {
      $storage->resetCache([$entity]);
      $storage->load($entity);
      $old[$cid] = $cache->get($cid);
      $this->assertNotFalse($old[$cid], "Core no longer keeps $cid in cache.entity: look for the new place.");
    }

    $german['sections'][0]['props']['heading'] = 'Neu';
    $this->assertNotNull($this->pages()->publish($id, $german, 'de'));
    $live = (int) $this->storage()->loadUnchanged($id)->getRevisionId();

    foreach ($old as $cid => $item) {
      $cache->set($cid, $item->data, $item->expire, $item->tags);
    }
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->assertNotSame($live, (int) $this->storage()->load($id)->getRevisionId(), 'The old copy is what a reader gets.');

    $english = $this->pages()->loadLatest($id, 'en')['schema'];
    $english['sections'][0]['props']['heading'] = 'New';
    $this->assertNotNull($this->pages()->publish($id, $english, 'en'));
    $this->assertSame('New', $this->pages()->loadLatest($id, 'en')['schema']['sections'][0]['props']['heading']);
    $this->assertSame('Neu', $this->pages()->loadLatest($id, 'de')['schema']['sections'][0]['props']['heading']);
  }

  /**
   * The form for deleting a version says why it cannot, before it tries.
   */
  public function testTheVersionDeleteFormSaysWhyItRefuses(): void {
    $this->installConfig(['system']);
    $node = $this->page();
    $id = (string) $node->id();
    $this->assertNotNull($this->pages()->publish($id));
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id)['schema'], 'de'));
    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][0]['props']['heading'] = 'Live';
    $this->assertNotNull($this->pages()->publish($id, $schema));
    $live = (int) $this->storage()->loadUnchanged($id)->getRevisionId();
    // A newer German version: the English one is live, but no longer the
    // version core itself would refuse to delete.
    $german = $this->pages()->loadLatest($id, 'de')['schema'];
    $german['sections'][0]['props']['heading'] = 'Neu';
    $this->assertNotNull($this->pages()->publish($id, $german, 'de'));
    $this->assertNotSame($live, (int) $this->storage()->loadUnchanged($id)->getRevisionId());

    $form_state = (new FormState())->addBuildInfo('args', [$this->storage()->loadRevision($live)]);
    $this->container->get('form_builder')->submitForm(NodeRevisionDeleteForm::class, $form_state);
    $this->assertStringContainsString('This version wrote the text that is live now', (string) current($form_state->getErrors()));
    $this->assertNotNull($this->storage()->loadRevision($live));
  }

  /**
   * Our check runs after the workflow module has decided what a save is, and
   * before revision_graph records it.
   */
  public function testTheCheckRunsBetweenTheWorkflowAndTheHistory(): void {
    $order = [];
    $this->container->get('module_handler')->invokeAllWith('entity_presave', function (callable $hook, string $module) use (&$order): void {
      $order[] = $module;
    });
    // Ours twice: the check, and the version's date (VersionDateHooks).
    $this->assertSame(['content_moderation', 'aincient_pages', 'aincient_pages', 'revision_graph'], array_values(array_intersect($order, ['content_moderation', 'aincient_pages', 'revision_graph'])));
  }

  /**
   * Another module's node storage switches ours off: the status report says so.
   */
  public function testTheStatusReportSaysWhenPagesAreNotProtected(): void {
    $report = fn (): array => $this->container->get('module_handler')->invoke('aincient_pages', 'runtime_requirements') ?? [];
    $this->assertInstanceOf(PageNodeStorage::class, $this->storage());
    $this->assertArrayNotHasKey('aincient_pages_save_guard', $report());

    $type = $this->container->get('entity_type.manager')->getDefinition('node');
    $type->setStorageClass(NodeStorage::class);
    $row = $report()['aincient_pages_save_guard'] ?? NULL;
    $this->assertNotNull($row, 'The status report did not say that pages are unprotected.');
    $this->assertSame(RequirementSeverity::Warning, $row['severity']);
    $this->assertStringContainsString(NodeStorage::class, (string) $row['description']);
  }

}
