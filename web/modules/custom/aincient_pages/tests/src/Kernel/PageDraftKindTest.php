<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\WorkingCopyKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\PageStore;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pages as a kind of document: the drafts engine's only way into pages
 * (docs/shared-drafts.md).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PageDraftKindTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;
  use UserCreationTrait;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'language', 'content_translation',
    'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages',
    'key', 'file', 'image', 'media', 'aincient_chat', 'aincient_studio_content',
  ];

  private const PERMS = [
    'use aincient studio content', 'use aincient operator console', 'access content',
    'create aincient_page content', 'edit any aincient_page content', 'view any unpublished content',
    'translate any entity',
    'use aincient_editorial transition create_new_draft',
    'use aincient_editorial transition publish',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('configurable_language');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['language', 'content_translation']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    NodeType::create(['type' => 'aincient_page', 'name' => 'AIncient page', 'new_revision' => TRUE])->save();
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string_long', 'translatable' => TRUE])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name, 'translatable' => TRUE])->save();
    }
    $this->container->get('content_translation.manager')->setEnabled('node', 'aincient_page', TRUE);
    $this->setUpEditorialWorkflow(['aincient_page']);
    $this->createUser();
    // PageStore's writes run as the current user (editorial transitions).
    $this->setCurrentUser($this->createUser(self::PERMS, 'writer'));
  }

  private function kind(): WorkingCopyKind {
    $type = $this->container->get('aincient_core.working_copy_kinds')->get('page');
    $this->assertNotNull($type, 'aincient_pages serves the page kind.');
    return $type;
  }

  private function pages(): PageStore {
    return $this->container->get('aincient_pages.store');
  }

  private function page(): NodeInterface {
    $node = Node::create(['type' => 'aincient_page', 'title' => 'Lumen', 'uid' => 1, 'moderation_state' => 'draft']);
    $this->pages()->writeSchema($node, $this->pages()->validate([
      'type' => 'landing',
      'title' => 'Lumen',
      'sections' => [
        ['component' => 'hero', 'props' => ['heading' => 'Hello', 'variant' => 'centered']],
        ['component' => 'cta', 'props' => ['heading' => 'Join us']],
      ],
    ]));
    $node->save();
    return $node;
  }

  public function testBaseAndFingerprintFollowTheLatestRevision(): void {
    $node = $this->page();
    $target = new WorkingCopyTarget('page', (string) $node->id(), 'en');
    $base = $this->kind()->lifecycle->loadBase($target);
    $this->assertSame('Hello', $base->document['sections'][0]['props']['heading']);
    $this->assertStringStartsWith('vid:' . $node->getRevisionId() . ':', $base->fingerprint);
    $this->assertSame($base->fingerprint, $this->kind()->lifecycle->fingerprint($target));

    // A save outside shared drafts moves the fingerprint (Record merges first).
    $node = Node::load($node->id());
    $schema = $this->pages()->resolve($node);
    $schema['sections'][0]['props']['heading'] = 'Changed';
    $this->pages()->writeSchema($node, $this->pages()->validate($schema));
    $node->setNewRevision();
    $node->save();
    $this->assertNotSame($base->fingerprint, $this->kind()->lifecycle->fingerprint($target));
  }

  public function testADeletedPageIsGone(): void {
    $node = $this->page();
    $target = new WorkingCopyTarget('page', (string) $node->id(), 'en');
    $this->assertFalse($this->kind()->lifecycle->gone($target));
    $node->delete();
    $this->assertTrue($this->kind()->lifecycle->gone($target));
    $this->assertSame(WorkingCopyLifecycleInterface::GONE, $this->kind()->lifecycle->fingerprint($target));
    $this->expectException(\InvalidArgumentException::class);
    $this->kind()->lifecycle->loadBase($target);
  }

  /**
   * Access is asked for the account named, never the current user (0624):
   * processing checks a batch as its owner, whoever runs the request.
   */
  public function testAccessIsCheckedForTheAccountGivenNotTheCurrentUser(): void {
    $node = $this->page();
    $target = new WorkingCopyTarget('page', (string) $node->id(), 'en');
    $editor = $this->createUser(self::PERMS, 'editor');
    $reader = $this->createUser(['access content'], 'reader');

    $this->setCurrentUser($editor);
    $this->assertFalse($this->kind()->access->access($target, $reader, 'update')->isAllowed());
    $this->setCurrentUser($reader);
    $this->assertTrue($this->kind()->access->access($target, $editor, 'update')->isAllowed());
    $this->assertFalse($this->kind()->access->access(new WorkingCopyTarget('page', 'nope'), $editor, 'update')->isAllowed());
  }

  public function testApplyIsAllOrNothingAndNamesTheRefusedOp(): void {
    $node = $this->page();
    $target = new WorkingCopyTarget('page', (string) $node->id(), 'en');
    $document = $this->kind()->lifecycle->loadBase($target)->document;

    $ok = $this->kind()->content->apply($target, $document, [
      ['op' => 'update_section', 'index' => 0, 'props' => ['heading' => 'Hi']],
    ]);
    $this->assertSame([], $ok->refused);
    $this->assertSame('Hi', $ok->document['sections'][0]['props']['heading']);

    $bad = $this->kind()->content->apply($target, $document, [
      ['op' => 'update_section', 'index' => 0, 'props' => ['heading' => 'Hi']],
      ['op' => 'update_section', 'index' => 9, 'props' => ['heading' => 'Nowhere']],
    ]);
    $this->assertSame([1], array_keys($bad->refused));
  }

  /**
   * One page, one name: the page lock is one row per (node, language), so
   * every way of naming the same page must come out the same (R0.1 #1).
   */
  public function testEveryNameOfAPageIsOneCanonicalTarget(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $expected = new WorkingCopyTarget('page', $id, 'en');
    $this->assertEquals($expected, $this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', $id)));
    $this->assertEquals($expected, $this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', $id, 'en')));
    $this->assertEquals($expected, $this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', '000' . $id)));
    $this->assertEquals($expected, $this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', '0000000000' . $id)));
    // A language the page has no translation in yet is a target of its own.
    $this->assertEquals(new WorkingCopyTarget('page', $id, 'de'), $this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', $id, 'de')));
    // Not targets: a language the site lacks, the locked languages every site
    // has (R0.2 #1), a missing page, another kind.
    $this->assertNull($this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', $id, 'fr')));
    $this->assertNull($this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', $id, 'und')));
    $this->assertNull($this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', $id, 'zxx')));
    $this->assertNull($this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', '999')));
    $this->assertNull($this->kind()->lifecycle->canonical(new WorkingCopyTarget('menu', $id)));
  }

  /**
   * A page that cannot be translated has one draft, in its source language:
   * another language would lock the same revision under a second row (R0.2
   * #2).
   */
  public function testAnUntranslatablePageHasOnlyItsSourceLanguage(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $this->container->get('content_translation.manager')->setEnabled('node', 'aincient_page', FALSE);
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
    $this->assertFalse(Node::load($id)->isTranslatable());
    $this->assertEquals(new WorkingCopyTarget('page', $id, 'en'), $this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', $id)));
    $this->assertNull($this->kind()->lifecycle->canonical(new WorkingCopyTarget('page', $id, 'de')));
  }

  /**
   * An id past the `nid` column's range is no page, never a database error
   * (PostgreSQL refuses an out-of-range integer, R0.1 #2).
   */
  public function testAHugeIdIsNoPageNotAnError(): void {
    foreach (['3000000000', '99999999999999999999'] as $id) {
      $target = new WorkingCopyTarget('page', $id);
      $this->assertNull($this->kind()->lifecycle->canonical($target));
      $this->assertTrue($this->kind()->lifecycle->gone($target));
      $this->assertSame(WorkingCopyLifecycleInterface::GONE, $this->kind()->lifecycle->fingerprint($target));
      $this->assertFalse($this->kind()->access->access($target, $this->container->get('current_user'), 'update')->isAllowed());
    }
  }

  /**
   * The page is deleted while create() waits for its row: refused, no crash.
   */
  public function testCreateOnAPageDeletedMeanwhile(): void {
    $node = Node::create(['type' => 'aincient_page', 'title' => 'Hello']);
    $node->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->load($node->id());
    foreach (['node', 'node_field_data', 'node_revision', 'node_field_revision'] as $table) {
      $this->container->get('database')->delete($table)->condition('nid', $node->id())->execute();
    }
    $target = new WorkingCopyTarget('page', (string) $node->id(), 'de');
    $this->assertFalse($this->kind()->lifecycle->create($target)->isRecorded());
  }

  /**
   * A translation never written is not gone, and would start from the source.
   */
  public function testATranslationNeverWrittenStartsFromTheSource(): void {
    $node = $this->page();
    $de = new WorkingCopyTarget('page', (string) $node->id(), 'de');
    $this->assertFalse($this->kind()->lifecycle->gone($de));
    $this->assertFalse($this->kind()->lifecycle->written($de));
    $this->assertTrue($this->kind()->lifecycle->written(new WorkingCopyTarget('page', (string) $node->id(), 'en')));
    $this->assertFalse($this->kind()->lifecycle->record($de, $this->kind()->lifecycle->loadBase($de)->document, $this->kind()->lifecycle->fingerprint($de))->isRecorded(), 'Record never starts a language.');
    $this->assertSame('Hello', $this->kind()->lifecycle->loadBase($de)->document['sections'][0]['props']['heading']);
  }

  /**
   * A translation deleted after a draft's base is gone for that draft; a
   * draft started after the delete is not, and starts from the source
   * (never from the deleted translation's own older revision).
   */
  public function testADeletedTranslationIsGoneOnlyForDraftsBeforeTheDelete(): void {
    $node = $this->page();
    $id = (string) $node->id();
    // Published, so the translation delete makes a new default revision (on
    // a draft-only page it would only make a pending one).
    $this->assertNotNull($this->pages()->publish($id));
    $schema = $this->pages()->resolve(Node::load($id));
    $schema['sections'][0]['props']['heading'] = 'Hallo';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de'));
    $this->assertNotNull($this->pages()->publish($id, NULL, 'de'));
    $this->assertTrue(Node::load($id)->hasTranslation('de'));
    $de = new WorkingCopyTarget('page', $id, 'de');
    $before = $this->kind()->lifecycle->loadBase($de);
    $this->assertSame('Hallo', $before->document['sections'][0]['props']['heading']);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $latest = (int) $storage->getLatestRevisionId($id);
    $node = Node::load($id);
    $node->removeTranslation('de');
    $node->save();
    $this->assertFalse(Node::load($id)->hasTranslation('de'));
    $this->assertGreaterThan($latest, (int) $node->getRevisionId(), 'The delete made a new Drupal revision.');

    $this->assertTrue($this->kind()->lifecycle->gone($de, $before->fingerprint), 'Gone for the draft started before the delete.');
    $this->assertFalse($this->kind()->lifecycle->written($de));
    $after = $this->kind()->lifecycle->loadBase($de);
    $this->assertFalse($this->kind()->lifecycle->gone($de, $after->fingerprint), 'Not gone for a draft started after it.');
    $this->assertSame('Hello', $after->document['sections'][0]['props']['heading'], 'A new draft starts from the source.');
  }

  /**
   * A refused op names itself; the ops after it are replayed without it, so
   * one that depended on it is refused too, and one that did not is not.
   */
  public function testARefusedFirstOpIsNamedAndItsDependentsToo(): void {
    $node = $this->page();
    $target = new WorkingCopyTarget('page', (string) $node->id(), 'en');
    $document = $this->kind()->lifecycle->loadBase($target)->document;
    $result = $this->kind()->content->apply($target, $document, [
      ['op' => 'add_section', 'component' => 'no-such-component', 'props' => []],
      ['op' => 'update_section', 'index' => 2, 'props' => ['heading' => 'On the new one']],
      ['op' => 'update_section', 'index' => 0, 'props' => ['heading' => 'Fine alone']],
    ]);
    $this->assertSame([0, 1], array_keys($result->refused));
    $this->assertSame($document, $result->document, 'Nothing of the batch applies.');
  }

  /**
   * Defence in depth (P1): a name that is not canonical is no page for
   * loadBase, fingerprint and access, so nothing reads or locks a second name
   * of the same page.
   */
  public function testANonCanonicalNameIsRefused(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $editor = $this->createUser(self::PERMS, 'editor');
    $this->assertTrue($this->kind()->access->access(new WorkingCopyTarget('page', $id, 'en'), $editor, 'update')->isAllowed());
    foreach ([new WorkingCopyTarget('page', $id), new WorkingCopyTarget('page', '0' . $id, 'en')] as $target) {
      try {
        $this->kind()->lifecycle->fingerprint($target);
        $this->fail('fingerprint refuses a second name of a live page (never "gone").');
      }
      catch (\InvalidArgumentException) {
      }
      $this->assertFalse($this->kind()->access->access($target, $editor, 'update')->isAllowed());
      try {
        $this->kind()->lifecycle->loadBase($target);
        $this->fail('loadBase refuses a non-canonical name.');
      }
      catch (\InvalidArgumentException) {
      }
    }
  }

  /**
   * A name that was canonical but can no longer have a draft (translation
   * turned off) fingerprints as GONE, never an exception (R1.2 #2): cron and
   * Record walk old drafts by their stored names. It is paused, not gone
   * (0628): its draft is kept, and works again once translation is back.
   */
  public function testANameThatCanNoLongerHaveADraftIsPausedNotGone(): void {
    $node = $this->page();
    $de = new WorkingCopyTarget('page', (string) $node->id(), 'de');
    $this->assertNotSame(WorkingCopyLifecycleInterface::GONE, $this->kind()->lifecycle->fingerprint($de));
    $this->assertFalse($this->kind()->lifecycle->paused($de));
    $this->container->get('content_translation.manager')->setEnabled('node', 'aincient_page', FALSE);
    \Drupal::entityTypeManager()->getStorage('node')->resetCache();
    $this->assertSame(WorkingCopyLifecycleInterface::GONE, $this->kind()->lifecycle->fingerprint($de));
    $this->assertFalse($this->kind()->lifecycle->gone($de), 'A language that is off is not deleted.');
    $this->assertTrue($this->kind()->lifecycle->paused($de));
    $this->assertFalse($this->kind()->lifecycle->paused(new WorkingCopyTarget('page', (string) $node->id(), 'en')), 'The source language is never paused.');

    $this->container->get('content_translation.manager')->setEnabled('node', 'aincient_page', TRUE);
    \Drupal::entityTypeManager()->getStorage('node')->resetCache();
    $this->assertFalse($this->kind()->lifecycle->paused($de));
    $this->assertNotSame(WorkingCopyLifecycleInterface::GONE, $this->kind()->lifecycle->fingerprint($de));
  }

  /**
   * A removed language pauses too; a deleted page is gone, never paused.
   */
  public function testARemovedLanguagePausesAndADeletedPageIsGone(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $de = new WorkingCopyTarget('page', $id, 'de');
    ConfigurableLanguage::load('de')->delete();
    $this->assertTrue($this->kind()->lifecycle->paused($de));
    $this->assertFalse($this->kind()->lifecycle->gone($de));
    $node->delete();
    $this->assertFalse($this->kind()->lifecycle->paused($de));
    $this->assertTrue($this->kind()->lifecycle->gone($de));
    $this->assertTrue($this->kind()->lifecycle->gone(new WorkingCopyTarget('page', $id, 'en')));
  }

  public function testATargetNeedsAnId(): void {
    $this->expectException(\InvalidArgumentException::class);
    new WorkingCopyTarget('page', '');
  }

}
