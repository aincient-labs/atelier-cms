<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A section whose component is not installed stays on the page, as it was
 * stored, until somebody removes or replaces it (0645).
 *
 * @group aincient_pages
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class MissingComponentTest extends DraftEngineTestBase {

  protected static $modules = ['atelier_test_pack', 'atelier_test_pair_pack'];

  private const TEXT = ['heading' => 'Intro', 'subheading' => 'Who we are'];

  /**
   * How a missing component is stored: its pack is gone, or was never known.
   */
  public static function ids(): iterable {
    yield 'pack removed' => ['gone_pack:promo'];
    yield 'never resolved' => ['unresolved:promo'];
  }

  /**
   * The About page after the pack of its second section was removed.
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: string, 2: string}
   *   The page, the hero's id and the missing section's id.
   */
  private function gone(string $id = 'gone_pack:promo', ?NodeInterface $node = NULL): array {
    $node ??= $this->page();
    foreach (['node__field_page_structure', 'node_revision__field_page_structure'] as $table) {
      $this->container->get('database')->query("UPDATE {" . $table . "} SET [field_page_structure_value] = REPLACE([field_page_structure_value], '\"atelier:cta\"', :id)", [':id' => json_encode($id)]);
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $slots = $this->slots($node);
    $this->assertSame(['atelier:hero', $id], array_column($slots, 'component'));
    return [$node, $slots[0]['id'], $slots[1]['id']];
  }

  private function head(NodeInterface $node, string $langcode = 'en'): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $vid = $langcode === 'en' ? $storage->getLatestRevisionId($node->id()) : $storage->getLatestTranslationAffectedRevisionId($node->id(), $langcode);
    return $storage->loadRevision($vid)->getTranslation($langcode);
  }

  private function slots(NodeInterface $node): array {
    return json_decode((string) $this->head($node)->get('field_page_structure')->value, TRUE)['slots'];
  }

  private function stored(NodeInterface $node, string $id, string $langcode = 'en'): ?array {
    return json_decode((string) $this->head($node, $langcode)->get('field_page_content')->value, TRUE)['slots'][$id] ?? NULL;
  }

  #[DataProvider('ids')]
  public function testASaveKeepsItAsItWas(string $id): void {
    [$node, $hero, $promo] = $this->gone($id);
    $schema = $this->pages()->loadLatest((string) $node->id())['schema'];
    $schema['sections'][0]['props']['heading'] = 'Hello';
    // Nothing checks the fields of a component nobody has: what a browser
    // sends for them is not taken.
    $schema['sections'][1]['props'] = ['heading' => '<script>', 'other' => 'x'];
    // Nor may a save bring in another one.
    $schema['sections'][] = ['id' => 'fake0001', 'component' => 'gone_pack:other', 'props' => ['heading' => 'New']];
    $this->assertNotNull($this->pages()->saveDraft($schema, (string) $node->id()));

    $this->assertSame([[$hero, 'atelier:hero'], [$promo, $id]], array_map(static fn(array $slot): array => [$slot['id'], $slot['component']], $this->slots($node)));
    $this->assertSame('Hello', $this->stored($node, $hero)['heading']);
    $this->assertEquals(self::TEXT, $this->stored($node, $promo));
  }

  #[DataProvider('ids')]
  public function testASharedDraftKeepsIt(string $id): void {
    [$node, $hero, $promo] = $this->gone($id);
    $target = $this->target($node);
    $anna = $this->editor('anna');
    $channel = $this->channel($anna);
    $draft = $this->open($node, $anna)['draft'];

    $this->assertSame('done', $this->push($anna, $node, $channel, 1, $draft, 1, [['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Hello']]])['changes'][0]['result']);
    // It can be moved, not edited.
    $moved = $this->push($anna, $node, $channel, 2, $draft, 2, [['op' => 'reorder', 'order' => [$promo, $hero]]]);
    $this->assertSame('done', $moved['changes'][0]['result']);
    $refused = $this->push($anna, $node, $channel, 3, $draft, 3, [['op' => 'update_section', 'id' => $promo, 'props' => ['heading' => 'x']]]);
    $this->assertSame('rejected', $refused['changes'][0]['result']);
    $this->assertStringContainsString('"promo" is not installed', $refused['changes'][0]['reason']);

    $this->assertNotNull($this->act($anna, $target, $channel, 4, $draft, DraftKind::RECORD)['page']);
    $this->assertSame([$id, 'atelier:hero'], array_column($this->slots($node), 'component'));
    $this->assertEquals(self::TEXT, $this->stored($node, $promo));
    $this->assertSame('Hello', $this->stored($node, $hero)['heading']);

    // Removed when somebody says so.
    $this->assertSame('done', $this->push($anna, $node, $channel, 5, $draft, 3, [['op' => 'remove_section', 'id' => $promo]])['changes'][0]['result']);
    $this->assertNotNull($this->act($anna, $target, $channel, 6, $draft, DraftKind::RECORD)['page']);
    $this->assertSame(['atelier:hero'], array_column($this->slots($node), 'component'));
  }

  public function testItCanBeReplaced(): void {
    [$node, , $promo] = $this->gone();
    $anna = $this->editor('anna');
    $channel = $this->channel($anna);
    $draft = $this->open($node, $anna)['draft'];
    $answer = $this->push($anna, $node, $channel, 1, $draft, 1, [['op' => 'update_section', 'id' => $promo, 'component' => 'cta', 'props' => ['heading' => 'Again']]]);
    $this->assertNotSame('rejected', $answer['changes'][0]['result'], (string) ($answer['changes'][0]['reason'] ?? ''));
    $this->assertNotNull($this->act($anna, $this->target($node), $channel, 2, $draft, DraftKind::RECORD)['page']);
    $this->assertSame(['atelier:hero', 'atelier:cta'], array_column($this->slots($node), 'component'));
    $this->assertEquals(['heading' => 'Again'] + self::TEXT, $this->stored($node, $promo));
  }

  public function testTheAgentWorksAroundIt(): void {
    [$node, $hero, $promo] = $this->gone();
    $anna = $this->editor('anna');
    $channel = $this->channel($anna, DraftChannels::MACHINE, 'chat');
    $draft = $this->open($node, $anna)['draft'];
    $this->assertSame('done', $this->push($anna, $node, $channel, 1, $draft, 1, [['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Hello']]])['changes'][0]['result']);
    $this->assertSame('rejected', $this->push($anna, $node, $channel, 2, $draft, 2, [['op' => 'update_section', 'id' => $promo, 'props' => ['heading' => 'x']]])['changes'][0]['result']);
    $this->assertNotSame('rejected', $this->push($anna, $node, $channel, 3, $draft, 2, [['op' => 'add_section', 'id' => 'added001', 'component' => 'cta', 'props' => ['heading' => 'New']]])['changes'][0]['result']);
  }

  /**
   * The site's own component of the same name can stand next to it.
   */
  public function testItHoldsUpNothingOfTheSameName(): void {
    [$node, , $gone] = $this->gone('gone_pack:cta');
    $anna = $this->editor('anna');
    $channel = $this->channel($anna, DraftChannels::MACHINE, 'chat');
    $draft = $this->open($node, $anna)['draft'];
    $answer = $this->push($anna, $node, $channel, 1, $draft, 1, [['op' => 'add_section', 'id' => 'added001', 'component' => 'cta', 'props' => ['heading' => 'New']]]);
    $this->assertNotSame('rejected', $answer['changes'][0]['result'], (string) ($answer['changes'][0]['reason'] ?? ''));
    $this->assertNotNull($this->act($anna, $this->target($node), $this->channel($anna), 1, $draft, DraftKind::RECORD)['page']);
    $this->assertSame(['atelier:hero', 'gone_pack:cta', 'atelier:cta'], array_column($this->slots($node), 'component'));
    $this->assertEquals(self::TEXT, $this->stored($node, $gone));
  }

  /**
   * A translation keeps its own words of it.
   */
  public function testATranslationKeepsIt(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $schema = $this->pages()->loadLatest($id)['schema'];
    $this->assertNotNull($this->pages()->publish($id, $schema));
    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][1]['props']['heading'] = 'Einleitung';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de', NULL, NULL, NULL, TRUE));
    [, $hero, $promo] = $this->gone('gone_pack:promo', $node);

    $anna = $this->editor('anna');
    $channel = $this->channel($anna);
    $target = new WorkingCopyTarget('page', $id, 'de');
    $draft = $this->container->get('aincient_core.drafts.store')->open($target, (int) $anna->id())['draft'];
    $intake = $this->send($anna, $target, ['channel' => $channel, 'seq' => 1, 'draft' => $draft, 'base_version' => 1, 'changes' => [['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Hallo']]]]);
    $this->setCurrentUser($anna);
    $this->container->get('aincient_core.drafts.processor')->process($target);
    $this->assertSame('done', $this->answer($intake->op)['changes'][0]['result']);
    $this->assertNotNull($this->act($anna, $target, $channel, 2, $draft, DraftKind::RECORD)['page']);
    $this->assertSame('Hallo', $this->stored($node, $hero, 'de')['heading']);
    $this->assertSame('Einleitung', $this->stored($node, $promo, 'de')['heading']);
    $this->assertSame(['atelier:hero', 'gone_pack:promo'], array_column($this->slots($node), 'component'));
  }

  /**
   * A page with a pack's section, then packs come and go.
   */
  private function packed(string $component, array $props): NodeInterface {
    $id = $this->pages()->store(['type' => 'landing', 'title' => 'Packed', 'sections' => [
      ['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'Hi']],
      ['id' => 'pack01', 'component' => $component, 'props' => $props],
    ]]);
    return $this->container->get('entity_type.manager')->getStorage('node')->load($id);
  }

  private function pack(string $module, bool $on): void {
    $on ? $this->enableModules([$module]) : $this->disableModules([$module]);
    $this->container->get('cache_tags.invalidator')->invalidateTags(['config:core.extension', 'config:aincient_pages.site_constraint']);
    $this->container->get('aincient_pages.catalog')->reset();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
  }

  /**
   * In the one-person editor: the site's own component of the same name takes
   * its place when somebody chose that, not because a tab is old.
   */
  public function testReplacingItByItsNamesake(): void {
    $node = $this->packed('testimonials', ['heading' => 'Kind words', 'quote' => 'Q']);
    $id = (string) $node->id();
    $gone = 'atelier_test_pair_pack:testimonials';
    $this->assertSame(['atelier:hero', $gone], array_column($this->slots($node), 'component'));
    $old = $this->pages()->loadLatest($id)['schema'];
    $this->assertSame('testimonials', $old['sections'][1]['component']);
    $this->pack('atelier_test_pair_pack', FALSE);

    // Opened before the pack was removed.
    $this->assertNotNull($this->pages()->saveDraft($old, $id));
    $this->assertSame(['atelier:hero', $gone], array_column($this->slots($node), 'component'));

    $now = $this->pages()->loadLatest($id)['schema'];
    $this->assertSame($gone, $now['sections'][1]['component']);
    $now['sections'][1] = ['id' => 'pack01', 'component' => 'testimonials', 'from' => $gone, 'props' => ['heading' => 'New words', 'quote' => 'N']];
    $this->assertNotNull($this->pages()->saveDraft($now, $id));
    $this->assertSame(['atelier:hero', 'atelier:testimonials'], array_column($this->slots($node), 'component'));
    $this->assertSame('New words', $this->stored($node, 'pack01')['heading']);
  }

  /**
   * A tab opened while the pack was away, saved after it came back.
   */
  public function testATabFromWhenItWasMissingKeepsIt(): void {
    $node = $this->packed('spotlight', ['heading' => 'Shine', 'variant' => 'left']);
    $id = (string) $node->id();
    $this->pack('atelier_test_pack', FALSE);
    $tab = $this->pages()->loadLatest($id)['schema'];
    $this->assertSame('atelier_test_pack:spotlight', $tab['sections'][1]['component']);
    $this->pack('atelier_test_pack', TRUE);
    foreach ([[], ['atelier_test_pack:spotlight']] as $removed) {
      $this->config('aincient_pages.site_constraint')->set('components', $removed)->save();
      $this->pack('atelier_test_pack', TRUE);
      $this->assertSame($removed !== [], $this->container->get('aincient_pages.catalog')->for('landing')->placeable('spotlight') === NULL);
      $this->assertNotNull($this->pages()->saveDraft($tab, $id));
      $this->assertSame(['atelier:hero', 'atelier_test_pack:spotlight'], array_column($this->slots($node), 'component'));
      $this->assertSame('Shine', $this->stored($node, 'pack01')['heading']);
    }
    $this->assertSame('spotlight', $this->pages()->loadLatest($id)['schema']['sections'][1]['component']);
  }

  /**
   * What the draft changed in it before the pack went is saved, not lost and
   * not in the way.
   */
  public function testADraftKeepsWhatItChangedBefore(): void {
    $node = $this->packed('spotlight', ['heading' => 'Shine', 'variant' => 'left']);
    $anna = $this->editor('anna');
    $channel = $this->channel($anna);
    $draft = $this->open($node, $anna)['draft'];
    $this->push($anna, $node, $channel, 1, $draft, 1, [
      ['op' => 'update_section', 'id' => 'pack01', 'props' => ['heading' => 'Bright']],
      ['op' => 'add_section', 'id' => 'pack0002', 'component' => 'spotlight', 'props' => ['heading' => 'Second', 'variant' => 'right']],
    ]);
    $this->pack('atelier_test_pack', FALSE);
    $this->setCurrentUser($anna);
    $answer = $this->act($anna, $this->target($node), $channel, 2, $draft, DraftKind::RECORD);
    $this->assertNotNull($answer['page'], json_encode($answer));
    $this->assertSame(['atelier:hero', 'atelier_test_pack:spotlight', 'atelier_test_pack:spotlight'], array_column($this->slots($node), 'component'));
    $this->assertSame('Bright', $this->stored($node, 'pack01')['heading']);
    $this->assertSame('Second', $this->stored($node, 'pack0002')['heading']);
  }

}
