<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\PageStore;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Repeatable rows keep their identity through chat edits, studio saves and
 * translations (DECISIONS 0568).
 *
 * @group aincient
 * @covers \Drupal\aincient_pages\PageStore
 */
#[RunTestsInSeparateProcesses]
final class RowIdentityPagesTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'node', 'language', 'content_translation',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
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

    NodeType::create(['type' => 'aincient_page', 'name' => 'AIncient page'])->save();
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => 'string_long',
        'translatable' => TRUE,
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => 'aincient_page',
        'label' => $name,
        'translatable' => TRUE,
      ])->save();
    }
    // The per-translation layout-mode flag (Phase 3b).
    FieldStorageConfig::create([
      'field_name' => 'field_layout_mode',
      'entity_type' => 'node',
      'type' => 'string',
      'settings' => ['max_length' => 16, 'is_ascii' => TRUE, 'case_sensitive' => FALSE],
      'translatable' => TRUE,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_layout_mode',
      'entity_type' => 'node',
      'bundle' => 'aincient_page',
      'label' => 'Layout mode',
      'translatable' => TRUE,
    ])->save();

    \Drupal::service('content_translation.manager')->setEnabled('node', 'aincient_page', TRUE);

    // The editorial workflow now governs aincient_page (the store needs it).
    $this->setUpEditorialWorkflow(['aincient_page']);

    // Governance defaults (Phase 3b): divergence permitted, symmetric by default.
    $this->config('aincient_pages.settings')
      ->set('translation', ['default_mode' => 'symmetric', 'allow_divergence' => TRUE])
      ->save();
  }

  private function store(): PageStore {
    return $this->container->get('aincient_pages.store');
  }

  /**
   * The resolved schema of the EDITABLE HEAD (latest revision) — what the studio
   * reads. Under the editorial workflow a save is a draft (forward) revision, so
   * the studio's read is loadLatest, not load() (the published-default/public
   * read). These resolver tests author drafts, so they assert against the head.
   */
  private function resolved(string $id, ?string $langcode = NULL): array {
    return $this->store()->loadLatest($id, $langcode)['schema'];
  }

  /**
   * The stored content layer of one translation, decoded.
   */
  private function storedContent(string $id, string $langcode): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache([$id]);
    $node = $storage->loadRevision($storage->getLatestRevisionId($id))->getTranslation($langcode);
    return json_decode((string) $node->get('field_page_content')->value, TRUE);
  }

  /**
   * A page with one slides section: the first slide set by hand in the studio.
   */
  private function slidesPage(): string {
    return $this->store()->store([
      'type' => 'landing',
      'title' => 'Hello',
      'sections' => [[
        'component' => 'slides',
        'props' => ['slides' => [
          ['image' => '/a.png', 'heading' => 'One', 'body' => 'First', 'fit' => 'whole', 'overlay' => FALSE],
          ['image' => '/b.png', 'heading' => 'Two', 'body' => 'Second'],
        ]],
      ]],
    ]);
  }

  /**
   * A chat edit to one slide keeps the owner's studio-only Fit and Overlay,
   * whether the model kept the row ids or dropped them.
   */
  public function testChatEditKeepsStudioOnlyRowFields(): void {
    $id = $this->slidesPage();
    $draft = $this->resolved($id);
    $rows = $draft['sections'][0]['props']['slides'];
    $this->assertMatchesRegularExpression('/^[a-z0-9]{4,32}$/', $rows[0]['id']);

    // The model resends the list with ids but only the fields it knows.
    $withIds = array_map(static fn(array $r): array => ['id' => $r['id'], 'image' => $r['image'], 'heading' => $r['heading'], 'body' => $r['body']], $rows);
    $withIds[0]['heading'] = 'One, better';
    // ...and again with no ids at all.
    $noIds = array_map(static fn(array $r): array => array_diff_key($r, ['id' => 1]), $withIds);

    foreach (['ids kept' => $withIds, 'ids dropped' => $noIds] as $case => $sent) {
      $out = $this->store()->applyOps($draft, [
        ['op' => 'update_section', 'index' => 0, 'props' => ['slides' => $sent]],
      ], TRUE)['schema']['sections'][0]['props']['slides'];
      $this->assertSame('One, better', $out[0]['heading'], $case);
      $this->assertSame('whole', $out[0]['fit'], $case);
      $this->assertFalse($out[0]['overlay'], $case);
      $this->assertSame(array_column($rows, 'id'), array_column($out, 'id'), $case);
    }
  }

  /**
   * A page stored before row ids reads with derived ids, the same on every
   * read; the first save stores exactly those ids.
   */
  public function testOldPageGetsStableIdsOnReadAndKeepsThemOnSave(): void {
    $id = $this->slidesPage();
    // Strip the ids from storage: a page saved before 0568.
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $node = $storage->loadRevision($storage->getLatestRevisionId($id));
    $content = json_decode((string) $node->get('field_page_content')->value, TRUE);
    foreach ($content['slots'] as $slot => $props) {
      foreach ($props['slides'] as $i => $row) {
        unset($content['slots'][$slot]['slides'][$i]['id']);
      }
    }
    $node->set('field_page_content', json_encode($content));
    $node->setNewRevision(FALSE);
    $node->save();

    $first = array_column($this->resolved($id)['sections'][0]['props']['slides'], 'id');
    $this->assertCount(2, array_filter($first));
    $this->assertSame($first, array_column($this->resolved($id)['sections'][0]['props']['slides'], 'id'));

    $this->store()->update($id, $this->resolved($id));
    $stored = $this->storedContent($id, 'en');
    $this->assertSame($first, array_column(reset($stored['slots'])['slides'], 'id'));
  }

  /**
   * A studio save that dropped every row id (an old draft) takes the stored
   * ids back, so a save never re-mints a row's identity.
   */
  public function testSaveWithoutIdsKeepsStoredIds(): void {
    $id = $this->slidesPage();
    $draft = $this->resolved($id);
    $ids = array_column($draft['sections'][0]['props']['slides'], 'id');
    foreach ($draft['sections'][0]['props']['slides'] as $i => $row) {
      unset($draft['sections'][0]['props']['slides'][$i]['id']);
    }
    $this->store()->update($id, $draft);
    $this->assertSame($ids, array_column($this->resolved($id)['sections'][0]['props']['slides'], 'id'));
  }

  /**
   * A symmetric translation stores only what it changed, and follows the
   * source for everything else: a new picture, a new slide, a new order.
   */
  public function testTranslationLayersOverSourceRows(): void {
    $id = $this->slidesPage();
    $de = $this->resolved($id);
    $de['title'] = 'Hallo';
    $de['sections'][0]['props']['slides'][1]['heading'] = 'Zwei';
    $this->assertTrue($this->store()->update($id, $de, 'de'));

    // Stored: only the changed field of the changed row (plus the title).
    $stored = $this->storedContent($id, 'de');
    $slot = reset($stored['slots']);
    $this->assertSame([['id' => $de['sections'][0]['props']['slides'][1]['id'], 'heading' => 'Zwei']], $slot['slides']);

    // The source changes the second picture, adds a slide and reorders.
    $en = $this->resolved($id);
    $slides = $en['sections'][0]['props']['slides'];
    $slides[1]['image'] = '/b2.png';
    $slides[] = ['id' => 'newrow01', 'image' => '/c.png', 'heading' => 'Three'];
    $en['sections'][0]['props']['slides'] = [$slides[1], $slides[0], $slides[2]];
    $this->store()->update($id, $en);

    $out = $this->resolved($id, 'de')['sections'][0]['props']['slides'];
    $this->assertSame(['Zwei', 'One', 'Three'], array_column($out, 'heading'));
    $this->assertSame('/b2.png', $out[0]['image'], 'the source picture reaches the translation');
    $this->assertSame('whole', $out[1]['fit']);
    $this->assertFalse($out[1]['overlay']);
  }

  /**
   * A translation stored before 0568 (a full copy, no row ids) reads exactly
   * as it did and stays a full copy when saved: it is never re-paired against
   * a source that has changed since.
   */
  public function testOldFullCopyTranslationStaysWhole(): void {
    $id = $this->slidesPage();
    $slot = $this->resolved($id)['sections'][0]['id'];
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $node = $storage->loadRevision($storage->getLatestRevisionId($id));
    $node->addTranslation('de', [
      'title' => 'Hallo',
      'field_page_structure' => '',
      'field_page_content' => json_encode(['title' => 'Hallo', 'slots' => [$slot => ['slides' => [
        ['image' => '/a.png', 'heading' => 'Eins', 'body' => 'First', 'fit' => 'whole', 'overlay' => FALSE],
      ]]]]),
    ]);
    $node->setNewRevision(FALSE);
    $node->save();

    $de = $this->resolved($id, 'de');
    $this->assertSame(['Eins'], array_column($de['sections'][0]['props']['slides'], 'heading'), 'a legacy list wins whole');

    $de['sections'][0]['props']['slides'][0]['body'] = 'Erste';
    $this->store()->update($id, $de, 'de');
    $stored = reset($this->storedContent($id, 'de')['slots']);
    $this->assertSame([['image' => '/a.png', 'heading' => 'Eins', 'body' => 'Erste', 'fit' => 'whole', 'overlay' => FALSE]], $stored['slides']);
    $this->assertSame(['Eins'], array_column($this->resolved($id, 'de')['sections'][0]['props']['slides'], 'heading'));
  }

  /**
   * The source drops a list a translation stored differences for: the
   * translation shows no half rows.
   */
  public function testNoHalfRowsWhenTheSourceDropsTheList(): void {
    $id = $this->slidesPage();
    $de = $this->resolved($id);
    $de['sections'][0]['props']['slides'][1]['heading'] = 'Zwei';
    $this->store()->update($id, $de, 'de');

    $en = $this->resolved($id);
    $en['sections'][0]['props']['slides'] = [];
    $this->store()->update($id, $en);
    $this->assertSame([], $this->resolved($id, 'de')['sections'][0]['props']['slides'] ?? [], 'the source has no slides, so neither has the translation');
  }

  /**
   * A section the chat replaces in place keeps its rows' ids where the new
   * rows match them, so their translations stay on them.
   */
  public function testReplacedSectionKeepsRowIds(): void {
    $id = $this->slidesPage();
    $draft = $this->resolved($id);
    $ids = array_column($draft['sections'][0]['props']['slides'], 'id');
    $out = $this->store()->applyOps($draft, [[
      'op' => 'add_section',
      'replaces' => $draft['sections'][0]['id'],
      'component' => 'slides',
      'props' => ['slides' => [['image' => '/a.png', 'heading' => 'One'], ['image' => '/b.png', 'heading' => 'Two']]],
    ]], TRUE)['schema'];
    $this->assertSame($ids, array_column($out['sections'][0]['props']['slides'], 'id'));
  }

  /**
   * Diverging stores the full copy the translation shows, so its rows stay.
   */
  public function testDivergeKeepsWhatTheTranslationShows(): void {
    $id = $this->slidesPage();
    $de = $this->resolved($id);
    $de['sections'][0]['props']['slides'][1]['heading'] = 'Zwei';
    $this->store()->update($id, $de, 'de');
    $before = $this->resolved($id, 'de')['sections'][0]['props']['slides'];

    $this->assertTrue($this->store()->diverge($id, 'de'));
    $this->assertSame($before, $this->resolved($id, 'de')['sections'][0]['props']['slides']);

    $this->assertTrue($this->store()->converge($id, 'de'));
    $this->assertSame($before, $this->resolved($id, 'de')['sections'][0]['props']['slides']);
  }

}
