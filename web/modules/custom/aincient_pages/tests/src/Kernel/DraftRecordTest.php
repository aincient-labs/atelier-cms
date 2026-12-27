<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftGrants;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\WorkingCopy\VersionAuthors;
use Drupal\Core\Database\Database;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Record and update from page (plans/shared-drafts.md m3-3, m3-8; 0626,
 * 0631): a draft revision, never a publish; never overwriting an edit made
 * outside shared drafts; machines only with an explicit role grant.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftRecordTest extends DraftEngineTestBase {

  private const HERO = 0;

  private const CTA = 1;

  private static function set(int $section, string $prop, string $value): array {
    return ['op' => 'update_section', 'index' => $section, 'props' => [$prop => $value]];
  }

  /**
   * The page as the studio loads it (its latest revision).
   */
  private function studio(NodeInterface $node, ?string $langcode = NULL): array {
    return $this->pages()->loadLatest((string) $node->id(), $langcode)['schema'];
  }

  /**
   * Someone saves the page outside shared drafts, through the studio's own
   * write path (the node form's equivalent): one prop of one section.
   */
  private function outsideSave(NodeInterface $node, int $section, string $prop, string $value, ?string $langcode = NULL): void {
    $current = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->editor('outsider' . random_int(1, 99999)));
    $schema = $this->studio($node, $langcode);
    $schema['sections'][$section]['props'][$prop] = $value;
    $this->assertNotNull($this->pages()->saveDraft($schema, (string) $node->id(), $langcode));
    $this->setCurrentUser($current);
  }

  /**
   * Edit the draft: stored, processed, answered done.
   */
  private function edit(AccountInterface $account, WorkingCopyTarget $target, string $channel, int $seq, int $draft, array $change): void {
    $base = (int) $this->draftRow($draft)['version'];
    $intake = $this->send($account, $target, ['channel' => $channel, 'seq' => $seq, 'draft' => $draft, 'base_version' => $base, 'changes' => [$change]]);
    $this->assertTrue($intake->isStored(), (string) $intake->refusal?->reason);
    $this->container->get('aincient_core.drafts.processor')->process($target);
    $this->assertSame('done', $this->answer($intake->op)['changes'][0]['result'], $this->answer($intake->op)['changes'][0]['reason'] ?? '');
  }

  /**
   * Record writes a draft revision as the batch's owner and never publishes:
   * a published page stays live as it was; the draft goes on, its base
   * moved.
   */
  public function testRecordWritesADraftRevisionAndNeverPublishes(): void {
    $node = $this->page();
    $this->assertNotNull($this->pages()->publish((string) $node->id()));
    $anna = $this->editor('anna');
    $target = $this->target($node);
    $draft = $this->open($node, $anna)['draft'];
    $channel = $this->channel($anna);
    $this->edit($anna, $target, $channel, 1, $draft, self::set(self::HERO, 'heading', 'Hello'));
    $before = $this->draftRow($draft)['base'];

    $answer = $this->act($anna, $target, $channel, 2, $draft, DraftKind::RECORD);
    $this->assertSame([['result' => 'done']], $answer['changes']);
    $this->assertFalse($answer['refetch'], 'Recorded exactly the draft: nothing to fetch.');

    $this->assertSame('Hello', $this->studio($node)['sections'][self::HERO]['props']['heading']);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $default = $storage->load($node->id());
    $this->assertSame('Welcome', $this->pages()->resolve($default)['sections'][self::HERO]['props']['heading'], 'The live page is untouched.');
    $latest = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $this->assertSame('draft', $latest->get('moderation_state')->value);
    $this->assertSame((int) $anna->id(), (int) $latest->getRevisionUserId(), 'The revision is the owner\'s.');

    $row = $this->draftRow($draft);
    $this->assertSame('active', $row['state'], 'Record keeps the draft going.');
    $this->assertNotSame($before, $row['base']);
    $this->assertStringStartsWith('vid:' . $latest->getRevisionId() . ':', $row['base']);
  }

  /**
   * A Record's answer names the page version it saved, and keeps naming it
   * when somebody else saves after it: Publish makes that version live (B1).
   */
  public function testARecordNamesThePageVersionItSaved(): void {
    $node = $this->page();
    $target = $this->target($node);
    $anna = $this->editor('anna');
    $ben = $this->editor('ben');
    $draft = $this->open($node, $anna)['draft'];
    $hers = $this->channel($anna);
    $his = $this->channel($ben);
    $head = fn(): string => $this->container->get('aincient_core.working_copy_kinds')->get('page')->lifecycle->fingerprint($target);

    $this->edit($anna, $target, $hers, 1, $draft, self::set(self::HERO, 'heading', 'Hello'));
    $answer = $this->act($anna, $target, $hers, 2, $draft, DraftKind::RECORD);
    $saved = $head();
    $this->assertSame($saved, $answer['page']);

    $this->edit($ben, $target, $his, 1, $draft, self::set(self::HERO, 'heading', 'Ben'));
    $second = $this->act($ben, $target, $his, 2, $draft, DraftKind::RECORD);
    $this->assertSame($head(), $second['page']);
    $this->assertNotSame($saved, $second['page']);
    $this->assertSame($saved, $this->answer($answer['op'])['page'], 'Read late, the answer still names her version.');

    // Nothing left to save: the version the page already has.
    $this->assertSame($head(), $this->act($anna, $target, $hers, 3, $draft, DraftKind::RECORD)['page']);
    // A refused one names none; an edit has nothing to name.
    $this->outsideSave($node, self::HERO, 'heading', 'Outside');
    $this->edit($anna, $target, $hers, 4, $draft, self::set(self::HERO, 'heading', 'Clash'));
    $refused = $this->act($anna, $target, $hers, 5, $draft, DraftKind::RECORD);
    $this->assertSame('rejected', $refused['changes'][0]['result']);
    $this->assertNull($refused['page']);
  }

  /**
   * An earlier version goes into the draft as an ordinary change (0675): the
   * page stays as it is until Record, colleagues see it, and it is refused
   * when the draft changed since it was looked at.
   */
  public function testAnEarlierVersionGoesIntoTheDraft(): void {
    $node = $this->page();
    $target = $this->target($node);
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $draft = $this->open($node, $anna)['draft'];
    [$hers, $his] = [$this->channel($anna), $this->channel($ben)];
    $lifecycle = $this->container->get('aincient_core.working_copy_kinds')->get('page')->lifecycle;
    $this->setCurrentUser($anna);
    $this->assertSame([], $lifecycle->versions($target), 'The page as it is now is no earlier version.');

    $first = (int) $node->getRevisionId();
    $this->edit($anna, $target, $hers, 1, $draft, self::set(self::HERO, 'heading', 'Wrong'));
    $this->edit($anna, $target, $hers, 2, $draft, ['op' => 'remove_section', 'index' => self::CTA]);
    $this->act($anna, $target, $hers, 3, $draft, DraftKind::RECORD);
    $this->assertNotNull($this->pages()->publish((string) $node->id()));
    $this->setCurrentUser($anna);
    $this->assertSame([$first], array_column($lifecycle->versions($target), 'id'), 'The draft that Publish saved once more is no version of its own.');

    $seen = (int) $this->draftRow($draft)['version'];
    $this->edit($ben, $target, $his, 1, $draft, self::set(self::HERO, 'heading', 'Ben'));
    $stale = $this->act($anna, $target, $hers, 4, $draft, DraftKind::VERSION, ['from' => $first, 'seen' => $seen]);
    $this->assertSame('not_as_shown', $stale['changes'][0]['code']);

    $seen = (int) $this->draftRow($draft)['version'];
    $put = $this->act($anna, $target, $hers, 5, $draft, DraftKind::VERSION, ['from' => $first, 'seen' => $seen]);
    $this->assertSame(['done', TRUE, []], [$put['changes'][0]['result'], $put['refetch'], $put['dropped']], $put['changes'][0]['reason'] ?? '');
    $now = $this->document($draft, (int) $this->draftRow($draft)['version']);
    $this->assertSame('Welcome', $now['sections'][self::HERO]['props']['heading']);
    $this->assertCount(2, $now['sections'], 'The removed section is back.');
    $this->assertSame('Wrong', $this->studio($node)['sections'][self::HERO]['props']['heading'], 'Nothing is saved yet.');

    // Ben typed on the version before: he is asked, not overwritten.
    $this->assertSame('conflict', $this->push($ben, $node, $his, 2, $draft, $seen, [self::set(self::HERO, 'heading', 'Ben again')])['changes'][0]['code']);
    $recorded = $this->act($anna, $target, $hers, 6, $draft, DraftKind::RECORD);
    $this->assertSame('done', $recorded['changes'][0]['result'], $recorded['changes'][0]['reason'] ?? '');
    $this->assertSame('Welcome', $this->studio($node)['sections'][self::HERO]['props']['heading']);
    $this->assertSame('Who we are', $this->studio($node)['sections'][self::CTA]['props']['subheading']);
    $this->assertCount(2, $lifecycle->versions($target));

    // Another page's version, or none, is refused; so is a machine.
    $other = (int) $this->page()->getRevisionId();
    $head = (int) $this->draftRow($draft)['version'];
    $this->assertSame('missing', $this->act($anna, $target, $hers, 7, $draft, DraftKind::VERSION, ['from' => $other, 'seen' => $head])['changes'][0]['code']);
    $machine = $this->send($anna, $target, ['kind' => DraftKind::VERSION, 'channel' => $this->channel($anna, DraftChannels::MACHINE), 'seq' => 1, 'draft' => $draft, 'from' => $first, 'seen' => $head]);
    $this->assertSame([403, 'not_granted'], [$machine->status, $machine->refusal?->code]);
  }

  /**
   * An earlier version of a translation brings back its text, in the page's
   * sections as they are now.
   */
  public function testAnEarlierTranslationKeepsThePagesSections(): void {
    $this->translation(TRUE);
    $node = $this->page();
    $source = $this->studio($node);
    $german = $source;
    $german['sections'][self::HERO]['props']['heading'] = 'Willkommen';
    $anna = $this->editor('anna');
    $this->setCurrentUser($anna);
    $this->assertNotNull($this->pages()->saveDraft($german, (string) $node->id(), 'de'));
    $target = new WorkingCopyTarget('page', (string) $node->id(), 'de');
    $lifecycle = $this->container->get('aincient_core.working_copy_kinds')->get('page')->lifecycle;
    $first = (int) $lifecycle->head($target)->getRevisionId();
    $this->outsideSave($node, self::HERO, 'heading', 'Falsch', 'de');
    // The source gets another order of sections, and another subheading.
    $source['sections'] = array_reverse($source['sections']);
    $source['sections'][0]['props']['subheading'] = 'Who we are now';
    $this->setCurrentUser($anna);
    $this->assertNotNull($this->pages()->saveDraft($source, (string) $node->id()));

    $draft = $this->container->get('aincient_core.drafts.store')->open($target, (int) $anna->id());
    $seen = (int) $this->draftRow($draft['draft'])['version'];
    $put = $this->act($anna, $target, $this->channel($anna), 1, $draft['draft'], DraftKind::VERSION, ['from' => $first, 'seen' => $seen]);
    $this->assertSame('done', $put['changes'][0]['result'], $put['changes'][0]['reason'] ?? '');
    $now = $this->document($draft['draft'], (int) $this->draftRow($draft['draft'])['version']);
    $this->assertSame(array_column($draft['document']['sections'], 'id'), array_column($now['sections'], 'id'));
    $this->assertContains('Willkommen', array_column(array_column($now['sections'], 'props'), 'heading'));
    $this->assertNotContains('Falsch', array_column(array_column($now['sections'], 'props'), 'heading'));
  }

  /**
   * Record over an outside edit: the page is saved outside shared drafts
   * (a node form save) between two Records; the second merges the draft onto the page as it is
   * now, so the outside edit survives, and the draft takes it in (its next
   * version, refetch), so a later Record cannot write it away either.
   */
  public function testRecordOverAnOutsideEdit(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $target = $this->target($node);
    $draft = $this->open($node, $anna)['draft'];
    $channel = $this->channel($anna);
    $this->edit($anna, $target, $channel, 1, $draft, self::set(self::HERO, 'heading', 'Hello'));
    $this->assertSame('done', $this->act($anna, $target, $channel, 2, $draft, DraftKind::RECORD)['changes'][0]['result']);

    // A plain entity save of a new revision, as the node form makes it.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $form = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $schema = $this->pages()->resolve($form);
    $schema['sections'][self::CTA]['props']['heading'] = 'Intro, edited outside';
    $this->pages()->writeSchema($form, $this->pages()->validate($schema));
    $form->setNewRevision();
    $form->save();
    $this->edit($anna, $target, $channel, 3, $draft, self::set(self::HERO, 'heading', 'Hello again'));
    $answer = $this->act($anna, $target, $channel, 4, $draft, DraftKind::RECORD);
    $this->assertSame('done', $answer['changes'][0]['result'], $answer['changes'][0]['reason'] ?? '');
    $this->assertTrue($answer['refetch'], 'The draft took in the outside edit: fetch it.');

    $page = $this->studio($node);
    $this->assertSame('Hello again', $page['sections'][self::HERO]['props']['heading']);
    $this->assertSame('Intro, edited outside', $page['sections'][self::CTA]['props']['heading'], 'Record overwrote an edit made outside shared drafts.');
    $head = $this->document($draft, (int) $this->draftRow($draft)['version']);
    $this->assertSame('Intro, edited outside', $head['sections'][self::CTA]['props']['heading']);

    // Nothing new in the draft: a Record now writes no revision.
    $vid = $storage->getLatestRevisionId($node->id());
    $again = $this->act($anna, $target, $channel, 5, $draft, DraftKind::RECORD);
    $this->assertSame('done', $again['changes'][0]['result']);
    $this->assertSame($vid, $storage->getLatestRevisionId($node->id()), 'An empty Record wrote a revision.');
  }

  /**
   * A Record that conflicts with an outside edit is rejected; update from
   * page lets the draft past it (0631): the page's value wins, the answer
   * lists the draft's value dropped, the base moves, and Record then goes
   * through with the draft's other work.
   */
  public function testAConflictingRecordThenUpdateFromPage(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $target = $this->target($node);
    $draft = $this->open($node, $anna)['draft'];
    $channel = $this->channel($anna);
    $this->outsideSave($node, self::HERO, 'heading', 'Ben\'s hero');
    $this->edit($anna, $target, $channel, 1, $draft, self::set(self::HERO, 'heading', 'Anna\'s hero'));
    $this->edit($anna, $target, $channel, 2, $draft, self::set(self::CTA, 'subheading', 'Anna\'s sub'));

    $rejected = $this->act($anna, $target, $channel, 3, $draft, DraftKind::RECORD);
    $this->assertSame('rejected', $rejected['changes'][0]['result']);
    $hero = self::sectionId($this->document($draft, 1), self::HERO);
    $this->assertSame(['update_first', ['path' => "sections/@$hero/props/heading", 'field' => 'Heading']], [$rejected['changes'][0]['code'], $rejected['changes'][0]['facts']]);
    $this->assertSame('Ben\'s hero', $this->studio($node)['sections'][self::HERO]['props']['heading']);
    $this->assertSame('Who we are', $this->studio($node)['sections'][self::CTA]['props']['subheading'], 'A rejected Record wrote nothing.');

    $updated = $this->act($anna, $target, $channel, 4, $draft, DraftKind::UPDATE);
    $this->assertSame('done', $updated['changes'][0]['result']);
    $this->assertTrue($updated['refetch']);
    $this->assertCount(1, $updated['dropped']);
    $this->assertMatchesRegularExpression('#^sections/@[^/]+/props/heading$#', $updated['dropped'][0]['path']);
    $this->assertSame('Anna\'s hero', $updated['dropped'][0]['value']);
    $head = $this->document($draft, (int) $this->draftRow($draft)['version']);
    $this->assertSame('Ben\'s hero', $head['sections'][self::HERO]['props']['heading'], 'The page wins the conflict.');
    $this->assertSame('Anna\'s sub', $head['sections'][self::CTA]['props']['subheading'], 'The draft keeps what did not conflict.');

    $recorded = $this->act($anna, $target, $channel, 5, $draft, DraftKind::RECORD);
    $this->assertSame('done', $recorded['changes'][0]['result'], $recorded['changes'][0]['reason'] ?? '');
    $page = $this->studio($node);
    $this->assertSame('Ben\'s hero', $page['sections'][self::HERO]['props']['heading']);
    $this->assertSame('Anna\'s sub', $page['sections'][self::CTA]['props']['subheading']);

    // With nothing new on the page, update from page changes nothing.
    $same = $this->act($anna, $target, $channel, 6, $draft, DraftKind::UPDATE);
    $this->assertSame('done', $same['changes'][0]['result']);
    $this->assertSame([], $same['dropped']);
    $this->assertFalse($same['refetch']);
  }

  /**
   * R3.1: a merge the page's rules would change is never written clamped.
   * The draft adds a section anchored #contact; outside shared drafts (the
   * studio's save, as a node form would) the hero takes #contact too.
   * Together the page would rename the draft's anchor (#contact-2): Record
   * is rejected and writes nothing, the draft unchanged; update from page
   * lists the draft's anchor as dropped.
   */
  public function testAMergeThePageWouldClampIsNeverWrittenClamped(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $target = $this->target($node);
    $opened = $this->open($node, $anna);
    $draft = $opened['draft'];
    $channel = $this->channel($anna);
    $this->edit($anna, $target, $channel, 1, $draft, [
      'op' => 'add_section',
      'id' => 'contactsec',
      'component' => 'cta',
      'props' => ['heading' => 'Write to us', 'anchor' => 'contact'],
      'after' => self::sectionId($opened['document'], self::CTA),
    ]);
    $head = $this->document($draft, 2);
    $this->assertSame('contact', $head['sections'][2]['props']['anchor'] ?? NULL);

    $this->outsideSave($node, self::HERO, 'anchor', 'contact');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $vid = $storage->getLatestRevisionId($node->id());

    $rejected = $this->act($anna, $target, $channel, 2, $draft, DraftKind::RECORD);
    $this->assertSame('rejected', $rejected['changes'][0]['result']);
    $this->assertSame('update_first', $rejected['changes'][0]['code']);
    $this->assertArrayNotHasKey('facts', $rejected['changes'][0]);
    $this->assertSame($vid, $storage->getLatestRevisionId($node->id()), 'A rejected Record wrote a revision.');
    $this->assertSame(2, (int) $this->draftRow($draft)['version'], 'The draft is unchanged.');

    $updated = $this->act($anna, $target, $channel, 3, $draft, DraftKind::UPDATE);
    $this->assertSame('done', $updated['changes'][0]['result']);
    $anchors = array_values(array_filter($updated['dropped'], static fn(array $d): bool => str_ends_with($d['path'], '/props/anchor')));
    $this->assertSame([['path' => $anchors[0]['path'] ?? '', 'value' => 'contact']], $anchors, 'The anchor the page renamed is listed as dropped.');
    $head = $this->document($draft, (int) $this->draftRow($draft)['version']);
    $this->assertSame('contact', $head['sections'][self::HERO]['props']['anchor'], 'The page keeps its anchor.');
    $this->assertSame('contact-2', $head['sections'][2]['props']['anchor']);
    $recorded = $this->act($anna, $target, $channel, 4, $draft, DraftKind::RECORD);
    $this->assertSame('done', $recorded['changes'][0]['result'], $recorded['changes'][0]['reason'] ?? '');
  }

  /**
   * R3.2: while the flag is on, every save of a page takes the node row
   * first (with it off nothing can Record and no save waits), so Record's row
   * lock serializes against it. A forward draft revision of a published
   * page writes no {node} row of its own; without the lock two revisions
   * from one parent could both commit (an outside edit missing from the
   * latest revision, or recorded work reverted by the next Record).
   * Connection B holds the node row, as Record does; a draft save on A
   * must wait for it (seen through a short lock_timeout).
   */
  public function testAForwardDraftSaveWaitsForTheNodeRow(): void {
    $node = $this->page();
    $node->set('moderation_state', 'published');
    $node->save();
    $waited = $this->forwardDraftSaveUnderHeldNodeRow($node);
    $this->assertNotNull($waited, 'A forward draft save of a published page did not wait for the node row.');
    $this->assertStringContainsString('55P03', $waited->getMessage());
  }

  /**
   * Connection B holds the page's node row, as Record does; connection A
   * saves a forward draft revision under a short lock_timeout. Returns the
   * lock-timeout error, or NULL when the save went through without waiting.
   */
  private function forwardDraftSaveUnderHeldNodeRow(NodeInterface $node): ?\Throwable {
    $database = \Drupal::database();
    if (Database::getConnectionInfo('drafts_second') === []) {
      Database::addConnectionInfo('drafts_second', 'default', Database::getConnectionInfo('default')['default']);
    }
    $second = Database::getConnection('default', 'drafts_second');
    $held = $second->startTransaction();
    $this->assertNotFalse($second->query('SELECT [nid] FROM {node} WHERE [nid] = :nid FOR UPDATE', [':nid' => (int) $node->id()])->fetchField());

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $form = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $form->set('moderation_state', 'draft');
    $form->setNewRevision();
    $database->query("SET lock_timeout = '300ms'");
    $waited = NULL;
    try {
      $form->save();
    }
    catch (\Throwable $e) {
      $waited = $e;
    }
    finally {
      $database->query('SET lock_timeout = 0');
      $held->rollBack();
    }
    return $waited;
  }

  /**
   * C-17: a machine records (or updates from page) only with the explicit
   * role grant. An administrator role passes every hasPermission(), so it
   * must not count; the grant is checked again when processed.
   */
  public function testAMachineRecordsOnlyWithAnExplicitRoleGrant(): void {
    $node = $this->page();
    $target = $this->target($node);

    $admin = $this->editor('admin');
    Role::create(['id' => 'drafts_admin', 'label' => 'Drafts admin', 'is_admin' => TRUE])->save();
    $admin->addRole('drafts_admin');
    $admin->save();
    $this->assertTrue($admin->hasPermission(DraftGrants::MACHINE_RECORD), 'The admin role passes hasPermission().');
    $draft = $this->open($node, $admin)['draft'];
    foreach ([DraftKind::RECORD, DraftKind::UPDATE] as $i => $kind) {
      $refused = $this->send($admin, $target, ['kind' => $kind, 'channel' => $this->channel($admin, DraftChannels::MACHINE), 'seq' => 1 + $i, 'draft' => $draft]);
      $this->assertSame(403, $refused->status, "$kind by an admin's machine without the grant.");
      $this->assertStringStartsWith('This machine may not ' . ($kind === DraftKind::RECORD ? 'record:' : 'update the draft'), $refused->refusal?->reason);
    }
    // The same admin as a person records.
    $this->edit($admin, $target, $person = $this->channel($admin), 1, $draft, self::set(self::HERO, 'heading', 'By the admin'));
    $this->assertSame('done', $this->act($admin, $target, $person, 2, $draft, DraftKind::RECORD)['changes'][0]['result']);

    $bot = $this->createUser([...self::PERMS, DraftGrants::MACHINE_RECORD], 'bot');
    $agent = $this->channel($bot, DraftChannels::MACHINE, 'mcp');
    $this->edit($bot, $target, $agent, 1, $draft, self::set(self::HERO, 'heading', 'By the agent'));
    $answer = $this->act($bot, $target, $agent, 2, $draft, DraftKind::RECORD);
    $this->assertSame('done', $answer['changes'][0]['result'], $answer['changes'][0]['reason'] ?? '');
    $this->assertSame('By the agent', $this->studio($node)['sections'][self::HERO]['props']['heading']);

    // Granted at the door, revoked before it is judged.
    $this->edit($bot, $target, $agent, 3, $draft, self::set(self::HERO, 'heading', 'Not recorded'));
    $stored = $this->send($bot, $target, ['kind' => DraftKind::RECORD, 'channel' => $agent, 'seq' => 4, 'draft' => $draft]);
    $this->assertTrue($stored->isStored(), (string) $stored->refusal?->reason);
    foreach (Role::loadMultiple($bot->getRoles(TRUE)) as $role) {
      $role->revokePermission(DraftGrants::MACHINE_RECORD)->save();
    }
    $this->container->get('aincient_core.drafts.processor')->process($target);
    $this->assertSame('rejected', $this->answer($stored->op)['changes'][0]['result']);
    $this->assertSame('By the agent', $this->studio($node)['sections'][self::HERO]['props']['heading']);
  }

  /**
   * The translation checklist (spike, rewritten): recording the German
   * draft writes only the translation's own layer, so a later source save
   * to the untranslated call to action still reaches the German page; and a
   * source save between the German draft's base and its Record is merged,
   * not written away.
   */
  public function testARecordedTranslationFollowsTheSource(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $schema = $this->studio($node, 'de');
    $schema['title'] = 'Über uns';
    $schema['sections'][self::HERO]['props']['heading'] = 'Willkommen';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de'));
    $this->assertSame('Intro', $this->studio($node, 'de')['sections'][self::CTA]['props']['heading'], 'The German page inherits the call to action.');

    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $draft = $this->container->get('aincient_core.drafts.store')->open($de, (int) $anna->id())['draft'];
    $channel = $this->channel($anna);
    $this->edit($anna, $de, $channel, 1, $draft, self::set(self::HERO, 'heading', 'Hallo Welt'));
    $this->outsideSave($node, self::CTA, 'heading', 'Join us today');

    $answer = $this->act($anna, $de, $channel, 2, $draft, DraftKind::RECORD);
    $this->assertSame('done', $answer['changes'][0]['result'], $answer['changes'][0]['reason'] ?? '');
    $german = $this->studio($node, 'de');
    $this->assertSame('Hallo Welt', $german['sections'][self::HERO]['props']['heading']);
    $this->assertSame('Join us today', $german['sections'][self::CTA]['props']['heading'], 'The German Record wrote the older source text.');
    $this->assertSame('Welcome', $this->studio($node)['sections'][self::HERO]['props']['heading'], 'The German Record wrote into the source.');

    // What Drupal stores for German holds no call to action of its own.
    $this->outsideSave($node, self::CTA, 'heading', 'Join us now');
    $this->assertSame('Join us now', $this->studio($node, 'de')['sections'][self::CTA]['props']['heading'], 'The German Record froze the source text.');
    $this->assertSame('Hallo Welt', $this->studio($node, 'de')['sections'][self::HERO]['props']['heading']);
    $this->assertTrue(Node::load($id)->hasTranslation('de'));
  }

  /**
   * A first translation typed while somebody changed the source's text stays,
   * and the answer has the new source text (0666); a text the translation had
   * already is the other person's change as before.
   */
  public function testAFirstTranslationStaysWhenTheSourceChanges(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $schema = $this->studio($node, 'de');
    $schema['title'] = 'Über uns';
    $schema['sections'][self::HERO]['props']['heading'] = 'Willkommen';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de'));
    $cta = $schema['sections'][self::CTA]['id'];

    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', $id, 'de');
    $channel = $this->channel($anna);
    $seq = 0;
    foreach ([DraftKind::RECORD, DraftKind::UPDATE] as $round => $kind) {
      $draft = $this->container->get('aincient_core.drafts.store')->open($de, (int) $anna->id())['draft'];
      $prop = ['heading', 'cta_label'][$round];
      $this->edit($anna, $de, $channel, ++$seq, $draft, self::set(self::CTA, $prop, 'Einleitung'));
      $this->outsideSave($node, self::CTA, $prop, 'Join us today');
      $answer = $this->act($anna, $de, $channel, ++$seq, $draft, $kind);
      $this->assertSame('done', $answer['changes'][0]['result'], $answer['changes'][0]['reason'] ?? '');
      $this->assertSame([['path' => "sections/@$cta/props/$prop", 'value' => 'Join us today']], $answer['borrowed'] ?? NULL);
      $this->assertSame([], $answer['dropped'] ?? []);
      $document = $this->document($draft, (int) $this->draftRow($draft)['version']);
      $this->assertSame('Einleitung', $document['sections'][self::CTA]['props'][$prop]);
      if ($kind === DraftKind::RECORD) {
        $this->assertSame('Einleitung', $this->studio($node, 'de')['sections'][self::CTA]['props'][$prop]);
      }
    }
    $this->assertSame('Join us today', $this->studio($node)['sections'][self::CTA]['props']['heading']);

    // The German text itself, changed by somebody else too: Update first.
    $this->edit($anna, $de, $channel, ++$seq, $draft, self::set(self::HERO, 'heading', 'Hallo'));
    $this->outsideSave($node, self::HERO, 'heading', 'Servus', 'de');
    $this->assertSame('update_first', $this->act($anna, $de, $channel, ++$seq, $draft, DraftKind::RECORD)['changes'][0]['code'] ?? NULL);
  }

  /**
   * A version made from an agent's edits names them (0641); a field a person
   * changed after the agent is not the agent's, and the next version starts
   * afresh.
   */
  public function testARecordNamesWhatAnAgentChanged(): void {
    $this->coauthorField();
    $node = $this->page();
    $target = $this->target($node);
    $anna = $this->editor('anna');
    $person = $this->channel($anna);
    $agent = $this->channel($anna, DraftChannels::MACHINE, 'chat');
    $draft = $this->open($node, $anna);
    [$hero, $cta] = array_column($draft['document']['sections'], 'id');
    $edit = static fn(string $id, string $value): array => ['op' => 'update_section', 'id' => $id, 'props' => ['heading' => $value]];

    $this->edit($anna, $target, $agent, 1, $draft['draft'], ['op' => 'set_meta', 'title' => 'By the agent']);
    $this->edit($anna, $target, $agent, 2, $draft['draft'], $edit($hero, 'Agent'));
    $this->edit($anna, $target, $agent, 3, $draft['draft'], $edit($cta, 'Agent'));
    $this->edit($anna, $target, $person, 1, $draft['draft'], $edit($cta, 'Anna'));
    $record = function (int $seq) use ($anna, $target, $person, $draft, $node): NodeInterface {
      $intake = $this->send($anna, $target, ['channel' => $person, 'seq' => $seq, 'draft' => $draft['draft'], 'kind' => DraftKind::RECORD]);
      $this->container->get('aincient_core.drafts.processor')->process($target);
      $this->assertSame('done', $this->answer($intake->op)['changes'][0]['result']);
      $storage = $this->container->get('entity_type.manager')->getStorage('node');
      return $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    };

    $saved = $record(2);
    $line = array_slice(explode("\n", (string) $saved->getRevisionLogMessage()), -1)[0];
    $this->assertStringStartsWith('Atelier: Page title, ', $line);
    $this->assertStringContainsString('Section 1', $line);
    $this->assertStringNotContainsString('Section 2', $line, 'Anna wrote over the agent there.');
    $this->assertStringNotContainsString('You:', $line);
    $uid = (string) $anna->id();
    $entries = array_map(static fn(array $v): array => array_diff_key(json_decode($v['value'], TRUE), ['at' => 0]), $saved->get('field_revision_coauthors')->getValue());
    $this->assertSame([['actor' => 'agent', 'id' => 'chat', 'for' => $uid], ['actor' => 'person', 'id' => $uid]], $entries, 'By account, never by channel: those are cleaned up.');
    $this->assertSame((int) $anna->id(), (int) $saved->getRevisionUserId(), 'Saved by the person.');

    $this->edit($anna, $target, $person, 3, $draft['draft'], $edit($hero, 'Anna'));
    $saved = $record(4);
    $this->assertStringNotContainsString('Atelier:', (string) $saved->getRevisionLogMessage());
    $this->assertSame([['sender' => (int) $anna->id(), 'machine' => FALSE, 'type' => '']], VersionAuthors::of($saved));
    $this->assertSame('anna', $this->savedBy($node)[0]);
  }

  /**
   * The version list names everyone with an edit in the version, also when it
   * was changed again; nobody who was only refused, and nobody of the version
   * before (0650).
   */
  public function testTheVersionListNamesEveryoneWhoTookPart(): void {
    $this->coauthorField();
    $node = $this->page();
    $target = $this->target($node);
    [$anna, $ben, $cleo, $dora] = array_map($this->editor(...), ['anna', 'ben', 'cleo', 'dora']);
    $draft = $this->open($node, $anna)['draft'];
    $hers = $this->channel($anna);
    $his = $this->channel($ben);
    $cleos = $this->channel($cleo);

    $this->edit($ben, $target, $his, 1, $draft, self::set(self::HERO, 'heading', 'Ben'));
    $this->edit($cleo, $target, $this->channel($cleo, DraftChannels::MACHINE, 'mcp'), 1, $draft, self::set(self::CTA, 'heading', 'Agent'));
    $this->edit($cleo, $target, $cleos, 1, $draft, self::set(self::CTA, 'subheading', 'Cleo'));
    $this->edit($anna, $target, $this->channel($anna, DraftChannels::MACHINE, 'chat'), 1, $draft, self::set(self::HERO, 'cta_label', 'Chat'));
    $this->edit($anna, $target, $hers, 1, $draft, self::set(self::HERO, 'heading', 'Anna'));
    // Dora's change clashes with Anna's and is refused.
    $late = $this->send($dora, $target, ['channel' => $this->channel($dora), 'seq' => 1, 'draft' => $draft, 'base_version' => 1, 'changes' => [self::set(self::HERO, 'heading', 'Dora')]]);
    $this->container->get('aincient_core.drafts.processor')->process($target);
    $this->assertSame('rejected', $this->answer($late->op)['changes'][0]['result']);

    $this->assertSame('done', $this->act($anna, $target, $hers, 2, $draft, DraftKind::RECORD)['changes'][0]['result']);
    $this->assertSame('anna, with ben, cleo, cleo’s assistant and the assistant', $this->savedBy($node)[0]);

    // The next version starts afresh; its saver need not have changed anything.
    $this->edit($ben, $target, $his, 2, $draft, self::set(self::HERO, 'heading', 'Ben again'));
    $this->act($anna, $target, $hers, 3, $draft, DraftKind::RECORD);
    $this->assertSame('anna, with ben', $this->savedBy($node)[0]);

    // Another save copies the field; those people had no part in it.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $head = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $this->setDate($head, 1000);
    $head = $storage->loadRevisionUnchanged($head->getRevisionId());
    $next = $storage->createRevision($head, FALSE);
    $next->set('title', 'By a script');
    $next->setRevisionUserId((int) $anna->id());
    $next->save();
    $this->assertFalse($next->get('field_revision_coauthors')->isEmpty(), 'Drupal copied it.');
    $this->assertSame('anna', $this->savedBy($node)[0]);

    // Names are looked up, so a deleted account leaves none behind.
    $ben->delete();
    $this->assertSame('anna, with a deleted account, cleo, cleo’s assistant and the assistant', $this->savedBy($node)[2]);
    $this->assertStringNotContainsString('ben', implode(' ', $this->savedBy($node)));
  }

  /**
   * A translation going back to the source's layout is a version of its own:
   * who took part in the one before did not, also in the same second.
   */
  public function testALayoutChangeNamesOnlyWhoMadeIt(): void {
    $this->coauthorField();
    FieldStorageConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'type' => 'string', 'translatable' => TRUE])->save();
    FieldConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Layout', 'translatable' => TRUE])->save();
    $node = $this->page();
    $id = (string) $node->id();
    $schema = $this->studio($node, 'de');
    $schema['title'] = 'Über uns';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de'));
    [$anna, $ben] = array_map($this->editor(...), ['anna', 'ben']);
    $de = new WorkingCopyTarget('page', $id, 'de');
    $draft = $this->container->get('aincient_core.drafts.store')->open($de, (int) $anna->id())['draft'];
    $this->edit($ben, $de, $this->channel($ben), 1, $draft, self::set(self::HERO, 'heading', 'Hallo'));
    $this->assertSame('done', $this->act($anna, $de, $this->channel($anna), 1, $draft, DraftKind::RECORD)['changes'][0]['result']);
    $this->assertSame('anna, with ben', $this->savedBy($node)[0]);

    $this->container->get('config.factory')->getEditable('aincient_pages.settings')->set('translation.allow_divergence', TRUE)->save();
    $this->setCurrentUser($anna);
    foreach (['diverge', 'converge'] as $change) {
      $this->assertTrue($this->pages()->{$change}($id, 'de'));
      $this->assertSame('anna', $this->savedBy($node)[0], $change);
    }
  }

  /**
   * Every version has the date it was saved, not the first one's.
   */
  public function testAVersionHasTheDateItWasSaved(): void {
    $node = $this->page();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->setDate($node, 1000);
    $now = $this->container->get('datetime.time')->getRequestTime();
    $latest = static fn(): NodeInterface => $storage->loadRevisionUnchanged($storage->getLatestRevisionId($node->id()));

    $this->outsideSave($node, self::HERO, 'heading', 'Saved in the studio');
    $this->assertSame($now, (int) $latest()->getRevisionCreationTime());

    $this->setDate($latest(), 1000);
    $next = $storage->createRevision($latest());
    $next->set('title', 'By a script')->save();
    $this->assertSame($now, (int) $latest()->getRevisionCreationTime());

    $next = $storage->createRevision($latest());
    $next->setRevisionCreationTime(2000);
    $next->set('title', 'Imported')->save();
    $this->assertSame(2000, (int) $latest()->getRevisionCreationTime(), 'A date somebody set stays.');

    // The same on the version itself, which storage hands out again.
    $same = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $same->setNewRevision(TRUE);
    $same->setRevisionCreationTime(3000);
    $same->set('title', 'Imported again')->save();
    $this->assertSame(3000, (int) $latest()->getRevisionCreationTime(), 'Also on a version that was not copied first.');
  }

  /**
   * The saved-by column of the version list, newest first.
   *
   * @return list<string>
   */
  private function savedBy(NodeInterface $node): array {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $commits = $this->container->get('revision_graph.builder')->build(Node::load($node->id()), 0, 50)->toArray()['commits'];
    usort($commits, static fn(array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
    return array_column($commits, 'author');
  }

  /**
   * As if a version had been saved at another time.
   */
  private function setDate(NodeInterface $version, int $time): void {
    $database = $this->container->get('database');
    $old = '"at":"' . $version->getRevisionCreationTime() . '"';
    $database->update('node_revision')->fields(['revision_timestamp' => $time])->condition('vid', $version->getRevisionId())->execute();
    if ($version->hasField('field_revision_coauthors')) {
      $database->query('UPDATE {node_revision__field_revision_coauthors} SET [field_revision_coauthors_value] = REPLACE([field_revision_coauthors_value], :old, :new) WHERE [revision_id] = :vid', [':old' => $old, ':new' => '"at":"' . $time . '"', ':vid' => $version->getRevisionId()]);
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
  }

  private function coauthorField(): void {
    FieldStorageConfig::create(['field_name' => 'field_revision_coauthors', 'entity_type' => 'node', 'type' => 'string_long', 'cardinality' => -1, 'translatable' => FALSE])->save();
    FieldConfig::create(['field_name' => 'field_revision_coauthors', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Co-authors', 'translatable' => FALSE])->save();
  }

}
