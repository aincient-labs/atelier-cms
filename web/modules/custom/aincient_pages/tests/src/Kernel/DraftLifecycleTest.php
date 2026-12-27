<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftGrants;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\Engine\DraftNotWrittenException;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * One draft per page over its life (plans/shared-drafts.md M3): Start new,
 * the page or a translation deleted (S7, m3-4), a
 * language turned off (pause, 0628).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftLifecycleTest extends DraftEngineTestBase {

  protected function setUp(): void {
    parent::setUp();
  }

  private static function hero(string $heading): array {
    return ['op' => 'update_section', 'index' => 0, 'props' => ['heading' => $heading]];
  }

  private function lead(string $name): AccountInterface {
    return $this->createUser([...self::PERMS, DraftGrants::START_NEW], $name);
  }

  /**
   * R3.3 nit: locking a channel that no longer exists (cleanup deleted it
   * after the front door looked) is not "held": NULL, and the front door
   * answers 404 "No such channel." instead of storing a batch for it.
   */
  public function testLockingAChannelThatIsGone(): void {
    $channels = $this->container->get('aincient_core.drafts.channels');
    $database = \Drupal::database();
    $transaction = $database->startTransaction();
    try {
      $this->assertNull($channels->lock('no-such-channel'), 'A missing channel was locked.');
      $anna = $this->editor('anna');
      $live = $this->channel($anna);
      $this->assertTrue($channels->lock($live));
    }
    finally {
      $transaction->rollBack();
    }
  }

  /**
   * Start new while an agent works: its batches queued after the lock are
   * rejected "Locked by <name>, <time>: <reason>"; the ones that arrived
   * before still land; its next push is refused at the front door (409);
   * the page's next open() is a new draft from the page.
   */
  public function testStartNewWhileAnAgentWorks(): void {
    $node = $this->page();
    $anna = $this->lead('anna');
    $bot = $this->editor('bot');
    $target = $this->target($node);
    $draft = $this->open($node, $anna)['draft'];
    $agent = $this->channel($bot, DraftChannels::MACHINE, 'mcp');
    $mine = $this->channel($anna);

    $before = $this->intake($bot, $node, $agent, 1, $draft, 1, [self::hero('Agent one')]);
    $lock = $this->send($anna, $target, ['kind' => DraftKind::START_NEW, 'channel' => $mine, 'seq' => 1, 'draft' => $draft, 'reason' => 'Starting over']);
    $this->assertTrue($lock->isStored(), (string) $lock->refusal?->reason);
    $this->process($node);
    $this->assertSame('applied', $this->row($before->op)['outcome'], 'A batch that arrived before Start new still lands.');
    $this->assertSame('done', $this->answer($lock->op)['state']);
    $this->assertTrue($this->answer($lock->op)['refetch'], 'The locked draft must be opened again.');

    $row = $this->draftRow($draft);
    $this->assertSame('locked', $row['state']);
    $this->assertSame((int) $anna->id(), (int) $row['locked_by']);
    $this->assertSame('Starting over', $row['lock_reason']);

    // The agent's next batch: refused at the front door, nothing stored.
    $refused = $this->intake($bot, $node, $agent, 2, $draft, 2, [self::hero('Agent two')]);
    $this->assertSame(409, $refused->status);
    $this->assertMatchesRegularExpression('/^Locked by anna, .+: Starting over$/', $refused->refusal?->reason);

    // A new draft from the page, which has none of the locked draft's work.
    $fresh = $this->open($node, $bot);
    $this->assertNotSame($draft, $fresh['draft']);
    $this->assertSame('Welcome', $fresh['document']['sections'][0]['props']['heading']);
  }

  /**
   * A batch that was queued before Start new but picked after it is
   * rejected with who locked it and why.
   */
  public function testABatchQueuedAfterStartNewIsRejectedLocked(): void {
    $node = $this->page();
    $anna = $this->lead('anna');
    $bot = $this->editor('bot');
    $target = $this->target($node);
    $draft = $this->open($node, $anna)['draft'];
    $lock = $this->send($anna, $target, ['kind' => DraftKind::START_NEW, 'channel' => $this->channel($anna), 'seq' => 1, 'draft' => $draft]);
    $late = $this->intake($bot, $node, $this->channel($bot, DraftChannels::MACHINE), 1, $draft, 1, [self::hero('Too late')]);
    $this->assertTrue($lock->isStored() && $late->isStored());
    $this->process($node);
    $answer = $this->answer($late->op);
    $this->assertSame('rejected', $answer['changes'][0]['result']);
    $this->assertMatchesRegularExpression('/^Locked by anna, \d+ \w+ \d{4}, \d\d:\d\d\.$/', $answer['changes'][0]['reason'], 'No reason given: none shown.');
    $this->assertSame(1, (int) $this->draftRow($draft)['version'], 'Nothing landed on the locked draft.');
  }

  /**
   * Start new needs the permission, and machines never may (0626); checked
   * at the front door and again when processed.
   */
  public function testStartNewNeedsThePermissionAndAPerson(): void {
    $node = $this->page();
    $target = $this->target($node);
    $ben = $this->editor('ben');
    $lead = $this->lead('lead');
    $draft = $this->open($node, $ben)['draft'];

    $refused = $this->send($ben, $target, ['kind' => DraftKind::START_NEW, 'channel' => $this->channel($ben), 'seq' => 1, 'draft' => $draft]);
    $this->assertSame(403, $refused->status);
    $machine = $this->send($lead, $target, ['kind' => DraftKind::START_NEW, 'channel' => $this->channel($lead, DraftChannels::MACHINE), 'seq' => 1, 'draft' => $draft]);
    $this->assertSame(403, $machine->status);
    $this->assertSame('A machine may not start a new draft.', $machine->refusal?->reason);
    $tooLong = $this->send($lead, $target, ['kind' => DraftKind::START_NEW, 'channel' => $this->channel($lead), 'seq' => 1, 'draft' => $draft, 'reason' => str_repeat('x', 256)]);
    $this->assertSame(400, $tooLong->status);
    $system = $this->send($lead, $target, ['kind' => DraftKind::DELETED, 'channel' => $this->channel($lead), 'seq' => 1, 'draft' => $draft]);
    $this->assertSame(400, $system->status, 'No client sends a deletion.');

    // Allowed at the door, the permission gone by the time it is judged.
    $stored = $this->send($lead, $target, ['kind' => DraftKind::START_NEW, 'channel' => $this->channel($lead), 'seq' => 1, 'draft' => $draft]);
    $this->assertTrue($stored->isStored(), (string) $stored->refusal?->reason);
    foreach (Role::loadMultiple($lead->getRoles(TRUE)) as $role) {
      $role->revokePermission(DraftGrants::START_NEW)->save();
    }
    $this->process($node);
    $this->assertSame('rejected', $this->answer($stored->op)['changes'][0]['result']);
    $this->assertSame('active', $this->draftRow($draft)['state']);
  }

  /**
   * S7: the page is deleted while a batch waits (and while another request
   * holds the page lock): the "page deleted" batch goes first, ends the
   * draft and rejects what is left; nothing lands on a deleted page.
   */
  public function testS7ThePageIsDeletedWhileABatchWaits(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna)['draft'];
    $waiting = $this->intake($anna, $node, $this->channel($anna), 1, $draft, 1, [self::hero('Lost')]);
    $this->assertTrue($waiting->isStored());

    $this->holdLock($node);
    $id = (int) $node->id();
    Node::load($id)->delete();
    $this->assertSame('queued', $this->row($waiting->op)['state'], 'Busy page: the deletion only queued its batch.');
    $deleted = \Drupal::database()->select('aincient_op', 'o')->fields('o')->condition('kind', DraftKind::DELETED)->execute()->fetchAssoc();
    $this->assertSame(DraftKind::SYSTEM_CHANNEL, $deleted['channel']);
    $this->release();

    $this->container->get('aincient_core.drafts.processor')->process(new WorkingCopyTarget('page', (string) $id, 'en'));
    $this->assertSame('applied', $this->row((int) $deleted['id'])['outcome']);
    $answer = $this->answer($waiting->op);
    $this->assertSame('rejected', $answer['changes'][0]['result']);
    $this->assertStringContainsString($this->container->get('aincient_pages.draft_lifecycle')->explain('deleted'), $answer['changes'][0]['reason']);
    $row = $this->draftRow($draft);
    $this->assertSame('locked', $row['state']);
    $this->assertNull($row['locked_by']);
    $this->assertSame(1, (int) $row['version'], 'Nothing landed on the deleted page.');
  }

  /**
   * A page deleted when nobody holds the lock: its draft ends at once, in
   * the deletion's own transaction.
   */
  public function testDeletingThePageEndsItsDraftAtOnce(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna)['draft'];
    $node->delete();
    $this->assertSame('locked', $this->draftRow($draft)['state']);
    $this->assertStringStartsWith('Ended ', $this->container->get('aincient_core.drafts.people')->locked($this->draftRow($draft))->reason);
  }

  /**
   * The translation checklist (from the spike, rewritten): a deleted
   * translation ends its draft; no draft opens on it until it is created anew,
   * from the source, with none of the deleted translation's text (0633).
   */
  public function testADeletedTranslationEndsItsDraftAndANewOneStartsFromTheSource(): void {
    [$node, $de] = $this->germanPage();
    $anna = $this->editor('anna');
    $old = $this->container->get('aincient_core.drafts.store')->open($de, (int) $anna->id());
    $this->assertSame('Hallo', $old['document']['sections'][0]['props']['heading']);

    $node = Node::load($node->id());
    $node->removeTranslation('de');
    $node->save();
    $this->assertSame('locked', $this->draftRow($old['draft'])['state'], 'The translation delete ended its draft.');

    $this->assertNotWritten($de, $anna);
    $this->assertSame(['created' => TRUE, 'refusal' => NULL], $this->container->get('aincient_core.drafts.creation')->create($de, new DraftSender($anna), 'person'));
    $fresh = $this->container->get('aincient_core.drafts.store')->open($de, (int) $anna->id());
    $this->assertNotSame($old['draft'], $fresh['draft']);
    $this->assertSame('Welcome', $fresh['document']['sections'][0]['props']['heading'], 'The new translation starts from the source.');

    $channel = $this->channel($anna);
    $this->send($anna, $de, ['channel' => $channel, 'seq' => 1, 'draft' => $fresh['draft'], 'base_version' => 1, 'changes' => [['op' => 'update_section', 'index' => 1, 'props' => ['heading' => 'Neu']]]]);
    $this->container->get('aincient_core.drafts.processor')->process($de);
    $recorded = $this->act($anna, $de, $channel, 2, $fresh['draft'], DraftKind::RECORD);
    $this->assertSame('done', $recorded['changes'][0]['result'], $recorded['changes'][0]['reason'] ?? '');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $latest = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $this->assertTrue($latest->hasTranslation('de'), 'A draft revision holds the new translation: the live page has none.');
    $this->assertFalse(Node::load($node->id())->hasTranslation('de'), 'Record never publishes.');
    $studio = $this->pages()->loadLatest((string) $node->id(), 'de')['schema'];
    $this->assertSame('Neu', $studio['sections'][1]['props']['heading']);
    $this->assertSame('Welcome', $studio['sections'][0]['props']['heading'], 'Nothing of the deleted translation came back.');
  }

  /**
   * Creating a translation is an operation of its own (0633): before it no
   * draft opens in that language; it writes one draft revision, leaves the
   * source, its pending draft and its shared draft alone, and asked again it
   * writes nothing.
   */
  public function testATranslationIsCreatedBeforeItsFirstDraft(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $this->assertNotNull($this->pages()->publish($id));
    $anna = $this->editor('anna');
    $source = $this->open($node, $anna);
    $pending = $this->pages()->loadLatest($id)['schema'];
    $pending['sections'][0]['props']['heading'] = 'Not live yet';
    $this->assertNotNull($this->pages()->saveDraft($pending, $id));
    $de = new WorkingCopyTarget('page', $id, 'de');
    $moderation = $this->container->get('aincient_pages.moderation');
    $english = $moderation->latestVid($id);
    $live = (int) Node::load($id)->getRevisionId();

    $this->assertNotWritten($de, $anna);
    $this->assertSame(['created' => TRUE, 'refusal' => NULL], $this->container->get('aincient_core.drafts.creation')->create($de, new DraftSender($anna), 'person'));
    $german = $moderation->loadHead($id, 'aincient_page', 'de');
    $this->assertSame('de', $german->language()->getId());
    $this->assertSame('draft', $german->get('moderation_state')->value);
    $this->assertSame((int) $anna->id(), (int) $german->getRevisionUserId());
    $this->assertSame('Welcome', $this->pages()->resolve($german)['sections'][0]['props']['heading'], 'It follows the live source, not the pending one.');
    $this->assertSame($english, $moderation->latestVid($id), 'The pending English draft is still the English head.');
    $this->assertSame($live, (int) Node::load($id)->getRevisionId(), 'Nothing went live.');
    $this->assertSame('active', $this->draftRow($source['draft'])['state']);

    $vid = (int) $german->getRevisionId();
    $this->assertSame(['created' => FALSE, 'refusal' => NULL], $this->container->get('aincient_core.drafts.creation')->create($de, new DraftSender($anna), 'person'));
    $this->assertSame($vid, $moderation->latestVid($id, 'node', 'de'), 'Asked again, it writes nothing.');

    $draft = $this->container->get('aincient_core.drafts.store')->open($de, (int) $anna->id());
    $this->assertSame('Welcome', $draft['document']['sections'][0]['props']['heading']);
    $channel = $this->channel($anna);
    $this->send($anna, $de, ['channel' => $channel, 'seq' => 1, 'draft' => $draft['draft'], 'base_version' => 1, 'changes' => [self::hero('Willkommen')]]);
    $this->container->get('aincient_core.drafts.processor')->process($de);
    $recorded = $this->act($anna, $de, $channel, 2, $draft['draft'], DraftKind::RECORD);
    $this->assertSame('done', $recorded['changes'][0]['result'], $recorded['changes'][0]['reason'] ?? '');
    $this->assertSame('Willkommen', $this->pages()->loadLatest($id, 'de')['schema']['sections'][0]['props']['heading']);
    $this->assertSame('Not live yet', $this->pages()->loadLatest($id)['schema']['sections'][0]['props']['heading']);
  }

  private function assertNotWritten(WorkingCopyTarget $target, AccountInterface $account): void {
    try {
      $this->container->get('aincient_core.drafts.store')->open($target, (int) $account->id());
      $this->fail('A draft opened in a language the page does not have.');
    }
    catch (DraftNotWrittenException) {
      $this->addToAssertionCount(1);
    }
  }

  /**
   * Pause (0628): turning translation off refuses the German draft's
   * changes at the front door (409 "this language is off"), rejects the
   * ones already queued the same way, keeps the draft; once translation is
   * back, it takes changes again.
   */
  public function testALanguageTurnedOffPausesTheDraft(): void {
    [$node, $de] = $this->germanPage();
    $anna = $this->editor('anna');
    $draft = $this->container->get('aincient_core.drafts.store')->open($de, (int) $anna->id());
    $channel = $this->channel($anna);
    $batch = fn(int $seq, int $base, string $heading): array => ['channel' => $channel, 'seq' => $seq, 'draft' => $draft['draft'], 'base_version' => $base, 'changes' => [self::hero($heading)]];
    $queued = $this->send($anna, $de, $batch(1, 1, 'Queued'));
    $this->assertTrue($queued->isStored());

    $this->translation(FALSE);
    $this->container->get('aincient_core.drafts.processor')->process($de);
    $this->assertSame($this->container->get('aincient_pages.draft_lifecycle')->explain('paused'), $this->answer($queued->op)['changes'][0]['reason']);
    $refused = $this->send($anna, $de, $batch(2, 1, 'Refused'));
    $this->assertSame(409, $refused->status);
    $this->assertSame($this->container->get('aincient_pages.draft_lifecycle')->explain('paused'), $refused->refusal?->reason);
    $this->assertSame('active', $this->draftRow($draft['draft'])['state'], 'A paused draft is kept.');
    $stranger = $this->createUser(['access content'], 'stranger');
    $this->assertSame(403, $this->send($stranger, $de, $batch(3, 1, 'x'))->status);

    $this->translation(TRUE);
    $back = $this->send($anna, $de, $batch(4, 1, 'Wieder da'));
    $this->assertTrue($back->isStored(), (string) $back->refusal?->reason);
    $this->container->get('aincient_core.drafts.processor')->process($de);
    $this->assertSame('done', $this->answer($back->op)['changes'][0]['result']);
    $this->assertSame('Wieder da', $this->document($draft['draft'], 2)['sections'][0]['props']['heading']);
  }

  /**
   * The About page with a German translation ("Hallo" in the hero).
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: \Drupal\aincient_core\WorkingCopy\WorkingCopyTarget}
   */
  private function germanPage(): array {
    $node = $this->page();
    $id = (string) $node->id();
    $this->assertNotNull($this->pages()->publish($id));
    $schema = $this->pages()->loadLatest($id, 'de')['schema'];
    $schema['sections'][0]['props']['heading'] = 'Hallo';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de'));
    $this->assertNotNull($this->pages()->publish($id, NULL, 'de'));
    $node = Node::load($id);
    $this->assertInstanceOf(NodeInterface::class, $node);
    $this->assertTrue($node->hasTranslation('de'));
    return [$node, new WorkingCopyTarget('page', $id, 'de')];
  }

}
