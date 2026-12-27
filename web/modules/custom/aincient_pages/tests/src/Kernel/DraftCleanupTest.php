<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftCleanup;
use Drupal\aincient_core\WorkingCopy\Engine\DraftPolicy;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Cron's cleanup (plans/shared-drafts.md m3-2, m3-5, m3-7; 0627, 0629,
 * 0631): nothing else is touched; kept and latest-locked drafts survive;
 * retention off deletes nothing; idle drafts end only when policy says so,
 * never paused ones; versions and pool rows no batch needs are pruned;
 * channels idle 30 days with nothing queued go.
 *
 * Time is moved by writing old timestamps into the rows.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftCleanupTest extends DraftEngineTestBase {

  private const DAY = 86400;

  protected function setUp(): void {
    parent::setUp();
  }

  private function cleanup(): DraftCleanup {
    return $this->container->get('aincient_core.drafts.cleanup');
  }

  private function now(): int {
    return $this->container->get('datetime.time')->getRequestTime();
  }

  /**
   * A locked draft of $node, locked $days ago.
   */
  private function lockedDraft(NodeInterface $node, int $days, string $langcode = 'en', bool $work = TRUE): int {
    $store = $this->container->get('aincient_core.drafts.store');
    $opened = $store->open(new WorkingCopyTarget('page', (string) $node->id(), $langcode), (int) $this->editor('owner' . random_int(1, 999999))->id());
    $draft = $opened['draft'];
    if ($work) {
      // Unrecorded work: the head differs from the base.
      $store->save($draft, 1, ['title' => 'Work ' . $draft] + $opened['document']);
    }
    \Drupal::database()->update('aincient_draft')
      ->fields(['state' => 'locked', 'locked_at' => $this->now() - $days * self::DAY])
      ->condition('id', $draft)
      ->execute();
    \Drupal::database()->update('aincient_draft_document')->fields(['active_draft' => NULL])->condition('active_draft', $draft)->execute();
    return $draft;
  }

  private function exists(int $draft): bool {
    return $this->container->get('aincient_core.drafts.store')->draft($draft) !== NULL;
  }

  private function rows(string $table, string $field, int|string $value): int {
    return (int) \Drupal::database()->select($table)->condition($field, $value)->countQuery()->execute()->fetchField();
  }

  /**
   * Retention: old locked drafts go with their versions and pool rows; the
   * latest locked one of each page, recent ones, active drafts and
   * other pages' rows stay.
   */
  public function testLockedDraftsGoAfterTheRetentionAndNothingElse(): void {
    $page = $this->page();
    $other = $this->page();
    $old = $this->lockedDraft($page, 40);
    $latest = $this->lockedDraft($page, 35);
    $recent = $this->lockedDraft($other, 5);
    $anna = $this->editor('anna');
    $active = $this->open($page, $anna)['draft'];
    \Drupal::database()->insert('aincient_op')->fields(['draft' => $old, 'channel' => 'c-old', 'seq' => 1, 'hash' => 'h', 'changes' => '[]', 'state' => 'done', 'received' => 1])->execute();
    $activeOp = $this->intake($anna, $page, $this->channel($anna), 1, $active, 1, [['op' => 'update_section', 'index' => 0, 'props' => ['heading' => 'Hi']]]);
    $this->process($page);

    $this->assertSame(1, $this->cleanup()->deleteLocked());
    $this->assertFalse($this->exists($old));
    $this->assertSame(0, $this->rows('aincient_draft_version', 'draft', $old));
    $this->assertSame(0, $this->rows('aincient_op', 'draft', $old));
    foreach ([$latest, $recent, $active] as $draft) {
      $this->assertTrue($this->exists($draft));
    }
    $this->assertSame('done', $this->row($activeOp->op)['state'], 'The active draft\'s pool is untouched.');
    $this->assertSame(2, $this->rows('aincient_draft_version', 'draft', $active));

    // Keep-latest off: the latest locked draft goes too.
    $this->config(DraftPolicy::CONFIG)->set('cleanup.keep_latest_locked', FALSE)->save();
    $this->assertSame(1, $this->cleanup()->deleteLocked());
    $this->assertFalse($this->exists($latest));
  }

  /**
   * R3.2 (0627: work pushed aside by Start new can always be read): the
   * draft kept as latest is the latest that holds unrecorded work. A later
   * draft with nothing unrecorded (it ended by idleness) does not displace
   * it, and is not kept itself.
   */
  public function testKeepLatestKeepsTheLatestDraftWithWork(): void {
    $page = $this->page();
    $work = $this->lockedDraft($page, 40);
    $empty = $this->lockedDraft($page, 35, work: FALSE);
    $this->assertSame(1, $this->cleanup()->deleteLocked());
    $this->assertTrue($this->exists($work), 'The locked draft holding work was deleted.');
    $this->assertFalse($this->exists($empty));
    $row = fn(): int => $this->rows('aincient_draft_document', 'name', (string) $page->id());
    $this->assertSame(1, $row());

    // The page's row goes with its last draft, though the page is still there.
    $this->config(DraftPolicy::CONFIG)->set('cleanup.keep_latest_locked', FALSE)->save();
    $this->assertSame(1, $this->cleanup()->deleteLocked());
    $this->assertSame(0, $row());
    $this->assertGreaterThan(0, $this->open($page, $this->editor('anna'))['draft'], 'It gets a new one.');
  }

  public function testRetentionOffDeletesNothing(): void {
    $page = $this->page();
    $this->lockedDraft($page, 400);
    $this->lockedDraft($page, 300);
    $this->config(DraftPolicy::CONFIG)->set('cleanup.delete_locked', FALSE)->save();
    $this->assertSame(0, $this->cleanup()->deleteLocked());
    $this->assertSame(2, (int) \Drupal::database()->select('aincient_draft')->countQuery()->execute()->fetchField());
    // A shorter retention takes the older one only (the newer is the latest).
    $this->config(DraftPolicy::CONFIG)->set('cleanup.delete_locked', TRUE)->set('cleanup.retention_days', 200)->save();
    $this->assertSame(1, $this->cleanup()->deleteLocked());
  }

  /**
   * P3-b (0631): keep-latest holds only while the page exists; once it is
   * deleted, its last locked draft goes after the retention,
   * and so does the page's lock row once nothing is left.
   */
  public function testTheLatestLockedDraftOfADeletedPageGoes(): void {
    $page = $this->page();
    $latest = $this->lockedDraft($page, 40);
    $id = (int) $page->id();
    $page->delete();
    $this->assertSame(1, $this->cleanup()->deleteLocked());
    $this->assertFalse($this->exists($latest));
    $this->assertSame(0, $this->rows('aincient_draft_document', 'name', (string) $id), 'The deleted page\'s lock row went with its last draft.');
  }

  /**
   * Idle active drafts: kept by default; with keeping off, one idle past the
   * limit with nothing unrecorded ends; unrecorded work, a
   * queued batch or a paused language (0628) keeps it.
   */
  public function testIdleActiveDrafts(): void {
    $anna = $this->editor('anna');
    $store = $this->container->get('aincient_core.drafts.store');
    $idle = $this->open($this->page(), $anna)['draft'];
    $busyPage = $this->page();
    $unrecorded = $this->open($busyPage, $anna)['draft'];
    $this->push($anna, $busyPage, $this->channel($anna), 1, $unrecorded, 1, [['op' => 'update_section', 'index' => 0, 'props' => ['heading' => 'Not recorded']]]);
    $german = $this->page();
    $de = new WorkingCopyTarget('page', (string) $german->id(), 'de');
    $this->container->get('aincient_core.drafts.creation')->create($de, new DraftSender($anna), 'person');
    $paused = $store->open($de, (int) $anna->id())['draft'];
    $fresh = $this->open($this->page(), $anna)['draft'];
    $db = \Drupal::database();
    $db->update('aincient_draft')->fields(['changed' => $this->now() - 8 * self::DAY])->condition('id', [$idle, $unrecorded, $paused], 'IN')->execute();

    $this->assertSame(0, $this->cleanup()->endActive(), 'Idle drafts are kept by default.');

    $this->config(DraftPolicy::CONFIG)->set('cleanup.keep_idle_active', FALSE)->save();
    $this->translation(FALSE);
    $this->assertSame(1, $this->cleanup()->endActive());
    $this->assertSame('locked', $this->draftRow($idle)['state']);
    $this->assertStringContainsString('No changes for 7 days', $this->container->get('aincient_core.drafts.people')->locked($this->draftRow($idle))->reason);
    foreach ([$unrecorded, $paused, $fresh] as $draft) {
      $this->assertSame('active', $this->draftRow($draft)['state']);
    }
  }

  /**
   * An active draft whose page went without a hook ends on the next cleanup
   * run: not only after the idle limit, whatever the keep-idle setting.
   */
  public function testADraftOfAPageDeletedByOtherMeansEnds(): void {
    $page = $this->page();
    $other = $this->page();
    $draft = $this->open($page, $this->editor('anna'))['draft'];
    $alive = $this->open($other, $this->editor('ben'))['draft'];
    // Not through Drupal: no hook ended it.
    foreach (['node', 'node_field_data', 'node_revision', 'node_field_revision'] as $table) {
      \Drupal::database()->delete($table)->condition('nid', $page->id())->execute();
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame('active', $this->draftRow($draft)['state']);
    $this->assertSame(1, $this->cleanup()->endActive());
    $this->assertSame('locked', $this->draftRow($draft)['state']);
    $this->assertSame('active', $this->draftRow($alive)['state']);
  }

  /**
   * m3-5: versions beyond the latest 50, older than an hour and below every
   * queued batch's base are pruned; pool rows answered a week ago go, but a
   * channel keeps its last (its next seq must rise past it).
   */
  public function testVersionsAndPoolRowsArePruned(): void {
    $page = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($page, $anna)['draft'];
    $store = $this->container->get('aincient_core.drafts.store');
    $db = \Drupal::database();
    $document = $this->document($draft, 1);
    for ($v = 1; $v < 80; $v++) {
      $store->save($draft, $v, $document);
    }
    $db->update('aincient_draft_version')->fields(['created' => $this->now() - 2 * 3600])->condition('draft', $draft)->condition('version', 70, '<')->execute();
    // A batch typed on version 20 still waits: 20 and everything after stay.
    $channel = $this->channel($anna);
    $db->insert('aincient_op')->fields(['draft' => $draft, 'channel' => $channel, 'seq' => 1, 'hash' => 'h', 'base_version' => 20, 'changes' => '[]', 'state' => 'queued', 'received' => 1])->execute();
    // A draft without a base document (made before update 11017) keeps
    // version 1: it is its base.
    $db->update('aincient_draft')->fields(['base_document' => NULL])->condition('id', $draft)->execute();
    $this->assertSame(18, $this->cleanup()->pruneVersions());
    $this->assertTrue($store->hasVersion($draft, 1));
    $this->assertFalse($store->hasVersion($draft, 19));
    $this->assertTrue($store->hasVersion($draft, 20));

    $db->update('aincient_op')->fields(['state' => 'done', 'outcome' => 'rejected', 'finished' => 1])->condition('draft', $draft)->execute();
    $this->assertSame(10, $this->cleanup()->pruneVersions(), 'Up to the 50 latest (30–80) and the young ones.');
    $this->assertTrue($store->hasVersion($draft, 30));
    $this->assertFalse($store->hasVersion($draft, 29));

    foreach ([2, 3] as $seq) {
      $db->insert('aincient_op')->fields(['draft' => $draft, 'channel' => $channel, 'seq' => $seq, 'hash' => 'h', 'changes' => '[]', 'state' => 'done', 'outcome' => 'applied', 'received' => 1, 'finished' => $seq === 3 ? 1 : $this->now()])->execute();
    }
    // Seq 1 (a week old) goes; seq 3 is old but the channel's last; seq 2 is
    // recent.
    $this->assertSame(1, $this->cleanup()->prunePool());
    $this->assertSame([2, 3], array_map('intval', $db->select('aincient_op', 'o')->fields('o', ['seq'])->condition('draft', $draft)->orderBy('seq')->execute()->fetchCol()));
  }

  /**
   * m3-7 (0629): a channel unused for 31 days goes; one with a batch still
   * queued stays, and so does a recent one.
   */
  public function testIdleChannelsGo(): void {
    $page = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($page, $anna)['draft'];
    $idle = $this->channel($anna);
    $waiting = $this->channel($anna, DraftChannels::MACHINE);
    $recent = $this->channel($anna);
    $db = \Drupal::database();
    $db->update('aincient_channel')->fields(['last_seen' => $this->now() - 31 * self::DAY])->condition('id', [$idle, $waiting], 'IN')->execute();
    $db->insert('aincient_op')->fields(['draft' => $draft, 'channel' => $waiting, 'seq' => 1, 'hash' => 'h', 'base_version' => 1, 'changes' => '[]', 'state' => 'queued', 'received' => 1])->execute();

    $this->assertSame(1, $this->cleanup()->deleteChannels());
    $channels = $this->container->get('aincient_core.drafts.channels');
    $this->assertNull($channels->get($idle));
    $this->assertNotNull($channels->get($waiting));
    $this->assertNotNull($channels->get($recent));
  }

  /**
   * Cron runs the cleanup.
   */
  public function testCronRunsTheCleanup(): void {
    $page = $this->page();
    $this->lockedDraft($page, 40);
    $this->lockedDraft($page, 35);
    $this->container->get('module_handler')->invoke('aincient_core', 'cron');
    $this->assertSame(1, (int) \Drupal::database()->select('aincient_draft')->countQuery()->execute()->fetchField());
  }

}
