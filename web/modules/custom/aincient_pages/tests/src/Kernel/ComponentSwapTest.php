<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\ComponentSwap;
use Drupal\aincient_pages\Entity\PageKind;
use Drupal\aincient_pages\PageStore;
use Drupal\Core\Cache\Cache;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Swap-all for a same-name pair (D-07, plan B S3 items 1–13).
 *
 * atelier_test_pair_pack makes `testimonials` a pair. Pages are written while
 * every kind offers the pack's (the default); the owner then picks the
 * built-in, so those pages hold the other member — kept slots — until
 * swap-all moves them, through PageStore: one new revision per language that
 * changes. {@see ComponentSwapSharedDraftsTest} runs all of this again with
 * shared drafts on.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
class ComponentSwapTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;
  use UserCreationTrait;

  private const BUILTIN = 'atelier:testimonials';
  private const PACK = 'atelier_test_pair_pack:testimonials';

  private const PERMISSIONS = [
    'access content',
    'view any unpublished content',
    'view latest version',
    'edit any aincient_page content',
    'create aincient_page content',
    'use aincient_editorial transition create_new_draft',
    'use aincient_editorial transition publish',
  ];

  protected static $modules = [
    'system', 'user', 'field', 'text', 'node', 'language', 'content_translation',
    'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'atelier_test_pair_pack',
    'aincient_pages_swap_fail_test',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('configurable_language');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('aincient_core', ['aincient_draft_document', 'aincient_draft', 'aincient_draft_version', 'aincient_channel', 'aincient_op', 'aincient_draft_actor']);
    $this->installConfig(['system', 'language', 'content_translation']);
    ConfigurableLanguage::createFromLangcode('de')->save();

    NodeType::create(['type' => 'aincient_page', 'name' => 'Page', 'new_revision' => TRUE])->save();
    $fields = [
      'field_page_structure' => ['string_long', TRUE],
      'field_page_content' => ['string_long', TRUE],
      'field_layout_mode' => ['string', TRUE],
      'field_page_type' => ['string', FALSE],
    ];
    foreach ($fields as $name => [$type, $translatable]) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type, 'translatable' => $translatable])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name, 'translatable' => $translatable])->save();
    }
    \Drupal::service('content_translation.manager')->setEnabled('node', 'aincient_page', TRUE);
    $this->setUpEditorialWorkflow(['aincient_page']);
    $this->config('aincient_pages.settings')
      ->set('translation', ['default_mode' => 'symmetric', 'allow_divergence' => TRUE])
      ->save();
    $this->setUpCurrentUser(['uid' => 2, 'name' => 'Owner'], self::PERMISSIONS);
  }

  private function store(): PageStore {
    return $this->container->get('aincient_pages.store');
  }

  private function swap(): ComponentSwap {
    return $this->container->get('aincient_pages.component_swap');
  }

  /**
   * The owner's pair choice (D-03), as the constraint save stores it.
   */
  private function pick(string $use, bool $perKind = FALSE): void {
    $this->config('aincient_pages.site_constraint')->set('pairs', ['testimonials' => ['use' => $use, 'per_kind' => $perKind]])->save();
    // The first save of a config does not invalidate its tag; the constraint
    // save endpoint does that by hand, so do it here too.
    Cache::invalidateTags(['config:aincient_pages.site_constraint']);
    $this->container->get('aincient_pages.catalog')->reset();
  }

  /**
   * A published page with a hero and the given testimonials sections.
   */
  private function page(string $title, array $quotes = ['quote01'], string $type = 'landing', bool $publish = TRUE): string {
    $sections = [['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => $title]]];
    foreach ($quotes as $slot) {
      $sections[] = ['id' => $slot, 'component' => 'testimonials', 'props' => ['heading' => 'Kind words', 'quote' => 'It just works.', 'author' => 'Ada']];
    }
    $id = $this->store()->store(['type' => $type, 'title' => $title, 'sections' => $sections]);
    if ($publish) {
      $this->store()->publish($id);
    }
    return $id;
  }

  /**
   * Stored top-level component ids of a page's latest source revision.
   */
  private function storedIds(string $id): array {
    $node = $this->container->get('aincient_pages.moderation')->loadHead($id, 'aincient_page');
    return array_column(json_decode((string) $node->getUntranslated()->get('field_page_structure')->value, TRUE)['slots'] ?? [], 'component');
  }

  private function revisionCount(string $id): int {
    return (int) $this->container->get('database')->select('node_revision', 'r')->condition('nid', $id)->countQuery()->execute()->fetchField();
  }

  /**
   * Preview → nid => vid, the apply payload.
   */
  private function fingerprints(): array {
    return array_column($this->swap()->preview('testimonials')['pages'], 'vid', 'nid');
  }

  private function reset(): void {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
  }

  /**
   * S3.1 — the count is read from structure and equals the pages changed.
   * S3.13 — a call never takes more than a batch.
   */
  public function testCountEqualsPagesChanged(): void {
    $a = $this->page('A');
    $b = $this->page('B', ['quote01', 'quote02']);
    $c = $this->page('C');
    $this->store()->store(['type' => 'landing', 'title' => 'No quotes', 'sections' => [['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'x']]]]);

    $before = $this->swap()->usage('testimonials');
    $this->assertSame([self::BUILTIN, self::PACK], $before['pair']);
    $this->assertSame(['pages' => 3, 'to_switch' => 0], $before['members'][self::PACK], 'Nothing to switch while the kind offers what the pages hold.');

    $this->pick(self::BUILTIN);
    $this->assertSame([self::PACK, self::PACK], array_slice($this->storedIds($b), 1), 'A choice alone changes no stored page (B2).');
    $usage = $this->swap()->usage('testimonials');
    $this->assertSame(3, $usage['to_switch']);
    $this->assertSame(['pages' => 3, 'to_switch' => 3], $usage['members'][self::PACK]);
    $this->assertSame(['pages' => 0, 'to_switch' => 0], $usage['members'][self::BUILTIN]);
    $this->assertSame(self::BUILTIN, $usage['kinds']['landing']);

    $preview = $this->swap()->preview('testimonials');
    $this->assertSame(3, $preview['total']);
    $this->assertSame([(int) $a, (int) $b, (int) $c], array_column($preview['pages'], 'nid'));
    $this->assertSame(['quote01', 'quote02'], array_column($preview['pages'][1]['sections'], 'id'));
    $this->assertSame(['en' => ['quote01' => ['author', 'quote'], 'quote02' => ['author', 'quote']]], $preview['pages'][1]['dropped']);
    $this->assertTrue($preview['pages'][0]['can_apply']);

    $result = $this->swap()->apply('testimonials', $this->fingerprints());
    $this->assertCount($usage['to_switch'], $result['done'], 'Count == pages changed.');
    $this->assertSame([], $result['skipped']);
    $this->assertSame([], $result['failed']);
    $this->reset();
    $this->assertSame(['atelier:hero', self::BUILTIN, self::BUILTIN], $this->storedIds($b));
    $after = $this->swap()->usage('testimonials');
    $this->assertSame(0, $after['to_switch']);
    $this->assertSame(['pages' => 3, 'to_switch' => 0], $after['members'][self::BUILTIN]);

    // Batching: the preview pages, apply refuses more than a batch.
    $this->assertSame(1, $this->swap()->preview('testimonials', 1)['limit']);
    $this->assertSame(ComponentSwap::BATCH, $this->swap()->preview('testimonials', 500)['limit']);
    $this->expectException(\InvalidArgumentException::class);
    $this->swap()->apply('testimonials', array_fill_keys(range(1, ComponentSwap::BATCH + 1), 1));
  }

  /**
   * S3.2 — two kinds side by side: only the kind whose offer changed.
   */
  public function testOnlyTheKindThatSwitchedIsInScope(): void {
    PageKind::create([
      'id' => 'pressroom', 'label' => 'Press room', 'mode' => 'composition', 'include_new' => FALSE,
      'components' => ['atelier:hero' => [], self::BUILTIN => []],
    ])->save();
    $this->container->get('aincient_pages.catalog')->reset();
    $landing = $this->page('Landing');
    $press = $this->page('Press', ['quote01'], 'pressroom');
    $this->assertSame(['atelier:hero', self::BUILTIN], $this->storedIds($press));

    // Per kind: landing (names neither) gets the choice; pressroom keeps the
    // one it names.
    $this->pick(self::BUILTIN, TRUE);
    $usage = $this->swap()->usage('testimonials');
    $this->assertSame(1, $usage['to_switch']);
    $this->assertSame(['pages' => 1, 'to_switch' => 1], $usage['members'][self::PACK]);
    $this->assertSame(['pages' => 1, 'to_switch' => 0], $usage['members'][self::BUILTIN]);
    $this->assertSame([(int) $landing], array_column($this->swap()->preview('testimonials')['pages'], 'nid'));

    // Now the reverse pick: pressroom still names the built-in exactly, so
    // only landing changes.
    $this->pick(self::PACK, TRUE);
    $this->assertSame(0, $this->swap()->usage('testimonials')['to_switch']);

    $this->pick(self::BUILTIN, TRUE);
    $vids = $this->fingerprints();
    $vids[$press] = $this->container->get('aincient_pages.moderation')->latestVid($press);
    $before = $this->revisionCount($press);
    $result = $this->swap()->apply('testimonials', $vids);
    $this->assertSame([(int) $landing], array_column($result['done'], 'nid'));
    $this->assertSame([['nid' => (int) $press, 'reason' => 'nothing_to_switch', 'message' => 'Nothing to switch: the page holds no older "testimonials".']], $result['skipped']);
    $this->assertSame($before, $this->revisionCount($press), 'A page of a kind that keeps its member is never saved.');
  }

  /**
   * S3.3 — a page changed after the preview is skipped, not overwritten.
   */
  public function testChangedSincePreviewIsSkipped(): void {
    $id = $this->page('A');
    $this->pick(self::BUILTIN);
    $vids = $this->fingerprints();

    $schema = $this->store()->load($id);
    $schema['title'] = 'Edited meanwhile';
    $this->store()->publish($id, $schema);
    $before = $this->revisionCount($id);

    $result = $this->swap()->apply('testimonials', $vids);
    $this->assertSame([], $result['done']);
    $this->assertSame([['nid' => (int) $id, 'reason' => 'changed', 'message' => 'Changed since preview.']], $result['skipped']);
    $this->assertSame($before, $this->revisionCount($id));
    $this->assertSame(['atelier:hero', self::PACK], $this->storedIds($id));
  }

  /**
   * S3.5 — a pending draft: the draft is swapped, the published revision is
   * untouched, and the page says so.
   */
  public function testPendingDraftSwapsTheDraftOnly(): void {
    $id = $this->page('A');
    $draft = $this->store()->load($id);
    $draft['title'] = 'Draft title';
    $this->store()->saveDraft($draft, $id);
    $publishedVid = (int) $this->container->get('entity_type.manager')->getStorage('node')->load($id)->getRevisionId();

    $this->pick(self::BUILTIN);
    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertTrue($page['pending_draft']);
    $this->assertSame('pending_draft', $page['notes'][0]['code']);
    $this->assertSame('Draft swapped; the published version changes when you publish.', $page['notes'][0]['message']);

    $result = $this->swap()->apply('testimonials', [$id => $page['vid']]);
    $this->assertCount(1, $result['done']);
    $this->assertTrue($result['done'][0]['pending_draft']);
    $this->assertSame('draft', $result['done'][0]['state']);
    $this->reset();

    $default = $this->container->get('entity_type.manager')->getStorage('node')->load($id);
    $this->assertSame($publishedVid, (int) $default->getRevisionId(), 'The published revision is still the default.');
    $this->assertSame('published', $default->get('moderation_state')->value);
    $this->assertSame([self::PACK], array_values(array_filter(array_column($this->store()->load($id)['sections'], 'component'), static fn($c) => str_contains($c, 'testimonials'))));
    $latest = $this->store()->loadLatest($id);
    $this->assertSame('draft', $latest['moderation_state']);
    $this->assertSame('Draft title', $latest['schema']['title']);
    $this->assertSame(['hero', 'testimonials'], array_column($latest['schema']['sections'], 'component'));
    $this->assertSame(['atelier:hero', self::BUILTIN], $this->storedIds($id));
  }

  /**
   * S3.6 — a translated page: each language's content converted in a revision
   * of its own (0633); dropped props named per language.
   */
  public function testTranslatedPageConvertsEachLanguage(): void {
    $id = $this->page('Proof');
    $de = $this->store()->load($id);
    $de['title'] = 'Beweis';
    $de['sections'][1]['props'] = ['heading' => 'Freundliche Worte', 'quote' => 'Es funktioniert.', 'author' => 'Ada L.'];
    $this->store()->publish($id, $de, 'de');
    $this->assertSame('Es funktioniert.', $this->store()->load($id, 'de')['sections'][1]['props']['quote']);

    $this->pick(self::BUILTIN);
    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertSame(['en', 'de'], $page['langcodes']);
    $this->assertSame(['en' => ['quote01' => ['author', 'quote']], 'de' => ['quote01' => ['author', 'quote']]], $page['dropped']);
    $this->assertSame([], $page['notes']);

    $before = $this->revisionCount($id);
    $result = $this->swap()->apply('testimonials', [$id => $page['vid']]);
    $this->assertSame(['de'], $result['done'][0]['translations']);
    $this->assertSame([], $result['done'][0]['left']);
    $this->assertSame($before + 2, $this->revisionCount($id), 'One revision per language.');
    $this->reset();
    $moderation = $this->container->get('aincient_pages.moderation');
    $this->assertSame($result['done'][0]['vid'], (int) $moderation->latestVid($id), 'The answer names the source\'s new revision.');
    $this->assertGreaterThan((int) $moderation->latestVid($id), (int) $moderation->latestVid($id, 'node', 'de'));

    foreach (['en' => 'Kind words', 'de' => 'Freundliche Worte'] as $langcode => $heading) {
      $section = $this->store()->load($id, $langcode)['sections'][1];
      $this->assertSame('testimonials', $section['component']);
      $this->assertSame($heading, $section['props']['heading'], "$langcode keeps its own copy.");
      $this->assertArrayNotHasKey('quote', $section['props'], "$langcode dropped the props the built-in does not declare.");
    }
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id);
    $this->assertStringNotContainsString('Es funktioniert', (string) $node->getTranslation('de')->get('field_page_content')->value);
    $this->assertSame('published', $node->getTranslation('de')->get('moderation_state')->value);
    $this->assertSame('Beweis', $node->getTranslation('de')->label());
  }

  /**
   * A German draft stays a draft with its own text, also when English was
   * published after it was saved: German is left as it is, and said so.
   */
  #[DataProvider('layouts')]
  public function testADraftOlderThanTheLivePageIsLeft(bool $owned): void {
    $id = $this->page('Proof');
    $de = $this->store()->load($id);
    $de['title'] = 'Beweis';
    $this->store()->publish($id, $de, 'de');
    if ($owned) {
      $this->assertTrue($this->store()->diverge($id, 'de'));
      $this->store()->publish($id, NULL, 'de');
    }
    $this->reset();
    $de = $this->store()->loadLatest($id, 'de')['schema'];
    $de['sections'][1]['props']['quote'] = 'Nur im Entwurf.';
    $this->store()->saveDraft($de, $id, 'de');
    $en = $this->store()->loadLatest($id)['schema'];
    $en['title'] = 'Proof 2';
    $this->store()->publish($id, $en);
    $this->reset();
    $moderation = $this->container->get('aincient_pages.moderation');
    $draft = $moderation->latestVid($id, 'node', 'de');

    $this->pick(self::BUILTIN);
    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertStringContainsString('de', implode(' ', array_map(json_encode(...), $page['notes'])));
    $result = $this->swap()->apply('testimonials', [$id => $page['vid']]);
    $this->assertSame([[], ['de']], [$result['done'][0]['translations'], $result['done'][0]['left']]);
    $this->reset();
    $this->assertSame($draft, $moderation->latestVid($id, 'node', 'de'));
    $this->assertSame('Nur im Entwurf.', $this->store()->loadLatest($id, 'de')['schema']['sections'][1]['props']['quote'] ?? NULL);
  }

  /**
   * A translation that was never live is named too; a deleted one is not.
   */
  public function testATranslationThatIsOnlyADraftIsNamed(): void {
    $id = $this->page('Proof');
    $de = $this->store()->load($id);
    $de['title'] = 'Beweis';
    $this->store()->saveDraft($de, $id, 'de');
    $this->reset();
    $draft = $this->container->get('aincient_pages.moderation')->latestVid($id, 'node', 'de');
    $this->pick(self::BUILTIN);
    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertStringContainsString('de', implode(' ', array_map(json_encode(...), $page['notes'])));
    $this->assertSame(['de'], $this->swap()->apply('testimonials', [$id => $page['vid']])['done'][0]['left']);
    $this->reset();
    $this->assertSame($draft, $this->container->get('aincient_pages.moderation')->latestVid($id, 'node', 'de'));

    // Not once the site no longer has that language.
    ConfigurableLanguage::createFromLangcode('it')->save();
    $language = ConfigurableLanguage::load('de');
    // As a config import does: a person is refused while the draft waits (0638).
    $language->setSyncing(TRUE);
    $language->delete();
    $this->reset();
    $this->assertSame([], $this->container->get('aincient_pages.moderation')->draftOnlyTranslations($id));
  }

  public function testADeletedTranslationIsNotNamed(): void {
    $id = $this->page('Proof');
    $de = $this->store()->load($id);
    $de['title'] = 'Beweis';
    $this->store()->publish($id, $de, 'de');
    $this->reset();
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id);
    $node->removeTranslation('de');
    $node->setNewRevision();
    $node->save();
    $this->reset();
    $this->pick(self::BUILTIN);
    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertSame([['en'], []], [$page['langcodes'], $page['notes']]);
    $this->assertSame([], $this->swap()->apply('testimonials', [$id => $page['vid']])['done'][0]['left']);
  }

  public static function layouts(): array {
    return ['shared layout' => [FALSE], 'own layout' => [TRUE]];
  }

  /**
   * All languages or none: when one cannot be saved, the page stays as it was.
   */
  public function testAFailedLanguageUndoesThePage(): void {
    $id = $this->page('Proof');
    $de = $this->store()->load($id);
    $de['sections'][1]['props']['quote'] = 'Es funktioniert.';
    $this->store()->publish($id, $de, 'de');
    $this->pick(self::BUILTIN);
    $vids = $this->fingerprints();
    $before = $this->revisionCount($id);
    $this->container->get('state')->set('aincient_pages_swap_fail_test.langcode', 'de');
    $result = $this->swap()->apply('testimonials', $vids);
    $this->container->get('state')->delete('aincient_pages_swap_fail_test.langcode');
    $this->assertSame([], $result['done']);
    $this->assertCount(1, $result['failed']);
    $this->assertSame($before, $this->revisionCount($id));
    // Without a reset: nothing undone may be left in a cache either.
    $this->assertSame([$id => $vids[$id]], $this->fingerprints());
    $this->assertCount(1, $this->swap()->apply('testimonials', $vids)['done'], 'The same preview still applies.');
  }

  /**
   * S3.7 — one new revision, slot ids equal, log names the swap, the old
   * revision is still there to restore; the state is kept.
   */
  public function testOneRevisionSameSlotIdsOldRevisionLoadable(): void {
    $id = $this->page('A', ['quote01', 'quote02']);
    $oldVid = (int) $this->container->get('aincient_pages.moderation')->latestVid($id);
    $ids = array_column($this->store()->load($id)['sections'], 'id');
    $before = $this->revisionCount($id);

    $this->pick(self::BUILTIN);
    $result = $this->swap()->apply('testimonials', $this->fingerprints());
    $this->assertSame('published', $result['done'][0]['state']);
    $this->assertSame(2, $result['done'][0]['sections']);
    $this->reset();

    $this->assertSame($before + 1, $this->revisionCount($id));
    $this->assertSame($ids, array_column($this->store()->load($id)['sections'], 'id'));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $storage->load($id);
    $this->assertSame($result['done'][0]['vid'], (int) $node->getRevisionId());
    $this->assertSame('published', $node->get('moderation_state')->value);
    $this->assertSame('Switched 2 "testimonials" sections to atelier:testimonials (swap-all, Components studio).', $node->getRevisionLogMessage());

    $old = $storage->loadRevision($oldVid);
    $this->assertSame(['hero', self::PACK, self::PACK], array_column($this->store()->resolve($old)['sections'], 'component'), 'The old revision still holds the pack\'s, ready to restore.');
    $this->assertSame('It just works.', $this->store()->resolve($old)['sections'][1]['props']['quote']);
  }

  /**
   * S3.8 — accordion children. The switch walks top-level sections only, and
   * the gate keeps accordion-child names (markdown, image) out of pairs. A
   * page's accordion survives the swap untouched; a stored child holding a
   * pair member (only reachable by stored data) is counted and the page is
   * reported, never saved half.
   */
  public function testAccordionChildren(): void {
    $accordion = ['id' => 'faq01', 'component' => 'accordion', 'props' => ['panels' => [
      ['label' => 'Q', 'open' => FALSE, 'blocks' => [['component' => 'markdown', 'props' => ['markdown' => 'Answer']]]],
    ]]];
    $id = (string) $this->store()->store(['type' => 'landing', 'title' => 'Mixed', 'sections' => [
      ['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'Mixed']],
      ['id' => 'quote01', 'component' => 'testimonials', 'props' => ['heading' => 'Kind words', 'quote' => 'Q']],
      $accordion,
    ]]);
    $this->store()->publish($id);

    // A second page whose accordion child holds the pack's testimonials.
    $odd = (string) $this->store()->store(['type' => 'landing', 'title' => 'Odd', 'sections' => [$accordion]]);
    $db = $this->container->get('database');
    foreach (['node__field_page_content', 'node_revision__field_page_content'] as $table) {
      $json = (string) $db->select($table, 'f')->fields('f', ['field_page_content_value'])->condition('entity_id', $odd)->execute()->fetchField();
      $content = json_decode($json, TRUE);
      $content['slots']['faq01']['panels'][0]['blocks'][] = ['component' => self::PACK, 'props' => ['quote' => 'Hidden']];
      $db->update($table)->fields(['field_page_content_value' => json_encode($content)])->condition('entity_id', $odd)->execute();
    }
    $this->reset();

    $this->pick(self::BUILTIN);
    $usage = $this->swap()->usage('testimonials');
    $this->assertSame(['pages' => 2, 'to_switch' => 2], $usage['members'][self::PACK], 'The accordion child counts.');
    $pages = array_column($this->swap()->preview('testimonials')['pages'], NULL, 'nid');
    $this->assertTrue($pages[(int) $id]['can_apply']);
    $this->assertSame(['nothing_to_switch', 'accordion'], array_column($pages[(int) $odd]['blockers'], 'code'));

    $before = $this->revisionCount($odd);
    $result = $this->swap()->apply('testimonials', $this->fingerprints());
    $this->assertSame([(int) $id], array_column($result['done'], 'nid'));
    $this->assertSame((int) $odd, $result['skipped'][0]['nid']);
    $this->assertSame('nothing_to_switch', $result['skipped'][0]['reason']);
    $this->assertSame($before, $this->revisionCount($odd));
    $this->reset();

    $faq = $this->store()->load($id)['sections'][2];
    $this->assertSame('accordion', $faq['component']);
    $this->assertSame('markdown', $faq['props']['panels'][0]['blocks'][0]['component']);
    $this->assertSame('Answer', $faq['props']['panels'][0]['blocks'][0]['props']['markdown']);
  }

  /**
   * S3.9 — a required prop of the target the section cannot fill: listed in
   * the preview, skipped on apply, never saved half.
   */
  public function testRequiredPropUnfillableIsSkipped(): void {
    $this->installSchema('user', ['users_data']);
    $installer = $this->container->get('module_installer');
    $installer->uninstall(['atelier_test_pair_pack']);
    $installer->install(['atelier_test_pair_strict_pack']);
    $strict = 'atelier_test_pair_strict_pack:testimonials';

    $this->pick(self::BUILTIN);
    $id = $this->store()->store(['type' => 'landing', 'title' => 'Old', 'sections' => [
      ['id' => 'quote01', 'component' => 'testimonials', 'props' => ['heading' => 'Kind words', 'quotes' => [['quote' => 'Solid.', 'author' => 'Grace']]]],
    ]]);
    $this->assertSame([self::BUILTIN], $this->storedIds($id));

    $this->pick($strict);
    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertSame(['en' => ['quote01' => ['quotes']]], $page['dropped']);
    $this->assertFalse($page['can_apply']);
    $this->assertSame('required', $page['blockers'][0]['code']);
    $this->assertStringContainsString('"quote"', $page['blockers'][0]['message']);

    $before = $this->revisionCount($id);
    $result = $this->swap()->apply('testimonials', [$id => $page['vid']]);
    $this->assertSame('required', $result['skipped'][0]['reason']);
    $this->assertSame($before, $this->revisionCount($id));
    $this->assertSame([self::BUILTIN], $this->storedIds($id));
  }

  /**
   * S3.10 — a failure on one page stops nothing; a re-run swaps only it.
   */
  public function testPartialFailureThenRerun(): void {
    $one = $this->page('One');
    $two = $this->page('Two');
    $three = $this->page('Three');
    $this->pick(self::BUILTIN);

    \Drupal::state()->set('aincient_pages_swap_fail_test.nid', (int) $two);
    $result = $this->swap()->apply('testimonials', $this->fingerprints());
    $this->assertSame([(int) $one, (int) $three], array_column($result['done'], 'nid'));
    $this->assertSame([['nid' => (int) $two, 'error' => "Couldn't save this page; the error is in the site log."]], $result['failed'], 'The owner gets a plain sentence; the exception goes to the log.');
    $this->reset();
    $this->assertSame(['atelier:hero', self::PACK], $this->storedIds($two), 'The failed page is untouched.');

    \Drupal::state()->delete('aincient_pages_swap_fail_test.nid');
    $vids = $this->fingerprints();
    $this->assertSame([(int) $two], array_keys($vids), 'Done pages no longer hold the other member.');
    $before = [$one => $this->revisionCount($one), $three => $this->revisionCount($three)];
    $result = $this->swap()->apply('testimonials', $vids);
    $this->assertSame([(int) $two], array_column($result['done'], 'nid'));
    $this->assertSame($before, [$one => $this->revisionCount($one), $three => $this->revisionCount($three)]);
    $this->reset();
    $this->assertSame(['atelier:hero', self::BUILTIN], $this->storedIds($two));
  }

  /**
   * S3.11 — `unresolved:` sections are kept, and never counted.
   */
  public function testUnresolvedSectionsUntouched(): void {
    $id = $this->store()->store(['type' => 'landing', 'title' => 'Gone pack', 'sections' => [
      ['id' => 'quote01', 'component' => 'testimonials', 'props' => ['heading' => 'Kind words', 'quote' => 'Q']],
      ['id' => 'spot01', 'component' => 'cta', 'props' => ['heading' => 'Spotlight']],
    ]]);
    $only = $this->store()->store(['type' => 'landing', 'title' => 'Only unresolved', 'sections' => [
      ['id' => 'quote01', 'component' => 'cta', 'props' => ['heading' => 'x']],
    ]]);
    $db = $this->container->get('database');
    foreach (['node__field_page_structure', 'node_revision__field_page_structure'] as $table) {
      foreach ([$id => 'unresolved:spotlight', $only => 'unresolved:testimonials'] as $nid => $ref) {
        $json = (string) $db->select($table, 'f')->fields('f', ['field_page_structure_value'])->condition('entity_id', $nid)->execute()->fetchField();
        $db->update($table)->fields(['field_page_structure_value' => str_replace('"atelier:cta"', json_encode($ref), $json)])->condition('entity_id', $nid)->execute();
      }
    }
    $this->reset();
    $this->assertSame([self::PACK, 'unresolved:spotlight'], $this->storedIds($id));

    $this->pick(self::BUILTIN);
    $usage = $this->swap()->usage('testimonials');
    $this->assertSame(['pages' => 1, 'to_switch' => 1], $usage['members'][self::PACK]);
    $this->assertSame(['pages' => 0, 'to_switch' => 0], $usage['members'][self::BUILTIN], 'unresolved:testimonials is no member.');

    // Saving the page keeps it (0645), so it does not stop the switch.
    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertSame((int) $id, $page['nid']);
    $this->assertSame([], $page['blockers']);
    $result = $this->swap()->apply('testimonials', [$id => $page['vid']]);
    $this->assertSame([], $result['skipped']);
    $this->reset();
    $this->assertSame([self::BUILTIN, 'unresolved:spotlight'], $this->storedIds($id));
    $this->assertSame(['unresolved:testimonials'], $this->storedIds($only));
  }

  /**
   * S3.12 — pages the user cannot update are reported, not swapped.
   */
  public function testNoUpdateAccessIsReported(): void {
    $id = $this->page('A');
    $this->pick(self::BUILTIN);
    $this->setCurrentUser($this->createUser(['access content', 'view any unpublished content', 'view latest version']));

    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertSame('no_access', $page['blockers'][0]['code']);
    $result = $this->swap()->apply('testimonials', [$id => $page['vid']]);
    $this->assertSame([['nid' => (int) $id, 'reason' => 'no_access', 'message' => 'You cannot edit this page.']], $result['skipped']);
    $this->assertSame(['atelier:hero', self::PACK], $this->storedIds($id));
  }

  /**
   * A published EN page with a DE translation that owns its layout (diverged
   * to asymmetric), both published.
   */
  private function divergedPage(string $title, array $sections): string {
    $id = $this->store()->store(['type' => 'landing', 'title' => $title, 'sections' => $sections]);
    $this->store()->publish($id);
    $de = $this->store()->load($id);
    $de['title'] = $title . ' (de)';
    $this->store()->publish($id, $de, 'de');
    $this->assertTrue($this->store()->diverge($id, 'de'));
    $this->store()->publish($id, NULL, 'de');
    $this->assertSame(PageStore::MODE_ASYMMETRIC, $this->store()->layoutMode($id, 'de'));
    $this->reset();
    return $id;
  }

  /**
   * Replace a component id in one language's stored structure, every revision.
   */
  private function rewriteStructure(string $id, string $langcode, string $from, string $to): void {
    $db = $this->container->get('database');
    foreach (['node__field_page_structure', 'node_revision__field_page_structure'] as $table) {
      $rows = $db->select($table, 'f')->fields('f', ['revision_id', 'field_page_structure_value'])->condition('entity_id', $id)->condition('langcode', $langcode)->execute()->fetchAllKeyed();
      foreach ($rows as $vid => $json) {
        $db->update($table)->fields(['field_page_structure_value' => str_replace(json_encode($from), json_encode($to), (string) $json)])
          ->condition('entity_id', $id)->condition('langcode', $langcode)->condition('revision_id', $vid)->execute();
      }
    }
    $this->reset();
  }

  /**
   * Stored top-level component ids of one translation's OWN structure.
   */
  private function storedTranslationIds(string $id, string $langcode): array {
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id)->getTranslation($langcode);
    return array_column(json_decode((string) $node->get('field_page_structure')->value, TRUE)['slots'] ?? [], 'component');
  }

  /**
   * S3.11 — an `unresolved:` section in a translation that owns its layout is
   * kept by the switch too (0645).
   */
  public function testUnresolvedInOwnedTranslationIsKept(): void {
    $id = $this->divergedPage('Proof', [
      ['id' => 'quote01', 'component' => 'testimonials', 'props' => ['heading' => 'Kind words', 'quote' => 'Q']],
      ['id' => 'spot01', 'component' => 'cta', 'props' => ['heading' => 'Spotlight']],
    ]);
    $this->rewriteStructure($id, 'de', 'atelier:cta', 'unresolved:spotlight');
    $this->assertSame([self::PACK, 'unresolved:spotlight'], $this->storedTranslationIds($id, 'de'));

    $this->pick(self::BUILTIN);
    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertSame([], $page['blockers']);
    $result = $this->swap()->apply('testimonials', [$id => $page['vid']]);
    $this->assertSame([], $result['skipped']);
    $this->reset();
    $this->assertSame([self::BUILTIN, 'unresolved:spotlight'], $this->storedTranslationIds($id, 'de'));
  }

  /**
   * S3.1 — a page where only a translation's OWN layout holds the other
   * member is counted, previewed and switched; count == pages changed.
   */
  public function testTranslationOnlyOutdatedIsCountedAndSwitched(): void {
    $plain = $this->page('Plain');
    $id = $this->divergedPage('Proof', [
      ['id' => 'quote01', 'component' => 'testimonials', 'props' => ['heading' => 'Kind words', 'quote' => 'Q']],
    ]);
    // The source already holds the built-in; DE's own layout still the pack's.
    $this->rewriteStructure($id, 'en', self::PACK, self::BUILTIN);
    $this->assertSame([self::BUILTIN], $this->storedIds($id));
    $this->assertSame([self::PACK], $this->storedTranslationIds($id, 'de'));

    $this->pick(self::BUILTIN);
    $usage = $this->swap()->usage('testimonials');
    $this->assertSame(2, $usage['to_switch']);
    $preview = $this->swap()->preview('testimonials');
    $this->assertSame(2, $preview['total']);
    $pages = array_column($preview['pages'], NULL, 'nid');
    $this->assertTrue($pages[(int) $id]['can_apply'], json_encode($pages[(int) $id]['blockers']));
    $this->assertSame(['quote01'], array_column($pages[(int) $id]['sections'], 'id'));

    $before = $this->revisionCount($id);
    $result = $this->swap()->apply('testimonials', $this->fingerprints());
    $this->assertSame([], $result['skipped']);
    $this->assertSame([], $result['failed']);
    $this->assertCount($usage['to_switch'], $result['done'], 'Count == pages changed.');
    $this->assertSame([(int) $plain, (int) $id], array_column($result['done'], 'nid'));
    $this->assertSame($before + 1, $this->revisionCount($id));
    $this->reset();
    $this->assertSame([self::BUILTIN], $this->storedTranslationIds($id, 'de'));
    $this->assertSame([self::BUILTIN], $this->storedIds($id));
    $this->assertSame(0, $this->swap()->usage('testimonials')['to_switch']);
  }

  /**
   * The source head older than the default (DE saved since) is no pending
   * draft: the result says so.
   */
  public function testIsolatedTranslationHeadIsNoPendingDraft(): void {
    $id = $this->page('Proof');
    $de = $this->store()->load($id);
    $de['title'] = 'Beweis';
    $this->store()->publish($id, $de, 'de');
    $moderation = $this->container->get('aincient_pages.moderation');
    $default = (int) $this->container->get('entity_type.manager')->getStorage('node')->load($id)->getRevisionId();
    $this->assertLessThan($default, (int) $moderation->latestVid($id), 'The EN head is older than the default revision.');

    $this->pick(self::BUILTIN);
    $page = $this->swap()->preview('testimonials')['pages'][0];
    $this->assertFalse($page['pending_draft']);
    $result = $this->swap()->apply('testimonials', [$id => $page['vid']]);
    $this->assertCount(1, $result['done']);
    $this->assertFalse($result['done'][0]['pending_draft'], 'A fully published page has no pending draft.');
  }

  /**
   * The batch read of each page's editable head equals latestVid() — across
   * a published page, a pending draft, a translation saved since and an
   * untranslated page.
   */
  public function testLatestVidsMatchesLatestVid(): void {
    $published = $this->page('Published');
    $draft = $this->page('Draft');
    $schema = $this->store()->load($draft);
    $schema['title'] = 'Draft title';
    $this->store()->saveDraft($schema, $draft);
    $translated = $this->page('Translated');
    $de = $this->store()->load($translated);
    $de['title'] = 'Übersetzt';
    $this->store()->publish($translated, $de, 'de');
    $unpublished = $this->page('Unpublished', ['quote01'], 'landing', FALSE);

    $moderation = $this->container->get('aincient_pages.moderation');
    $nids = [(int) $published, (int) $draft, (int) $translated, (int) $unpublished];
    $expected = [];
    foreach ($nids as $nid) {
      $expected[$nid] = $moderation->latestVid((string) $nid);
    }
    $this->assertSame($expected, $moderation->latestNodeVids($nids));
  }

}
