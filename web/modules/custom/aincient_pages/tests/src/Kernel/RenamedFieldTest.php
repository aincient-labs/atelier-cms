<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Text in a field its component no longer has stays in the page: a pack that
 * renames a field must not empty every page at the next save (B11).
 *
 * @group aincient_pages
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class RenamedFieldTest extends DraftEngineTestBase {

  /**
   * The About page after the intro's `subheading` was renamed by its pack: the
   * text is stored under a name the component does not know.
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: string, 2: string}
   *   The page, the hero's id and the intro's id.
   */
  private function renamed(?NodeInterface $node = NULL): array {
    $node ??= $this->page();
    foreach (['node__field_page_content', 'node_revision__field_page_content'] as $table) {
      $this->container->get('database')->query('UPDATE {' . $table . '} SET [field_page_content_value] = REPLACE([field_page_content_value], :old, :new)', [':old' => '"subheading"', ':new' => '"old_text"']);
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    [$hero, $intro] = array_column($this->pages()->loadLatest((string) $node->id())['schema']['sections'], 'id');
    $this->assertSame('Who we are', $this->stored($node, $intro)['old_text'] ?? NULL);
    return [$node, $hero, $intro];
  }

  private function stored(NodeInterface $node, string $id, string $langcode = 'en'): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $vid = $storage->getLatestTranslationAffectedRevisionId($node->id(), $langcode);
    return json_decode((string) $storage->loadRevision($vid)->getTranslation($langcode)->get('field_page_content')->value, TRUE)['slots'][$id] ?? [];
  }

  public function testASaveKeepsIt(): void {
    [$node, $hero, $intro] = $this->renamed();
    $id = (string) $node->id();
    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][0]['props']['heading'] = 'Hello';
    $schema['sections'][1]['props']['heading'] = 'New intro';
    // Nothing can check it, so what a sender says it holds is not taken, nor
    // is a field nobody ever had.
    $schema['sections'][1]['props']['old_text'] = '<script>';
    $schema['sections'][1]['props']['made_up'] = 'x';
    $schema['sections'][0]['props']['made_up'] = 'x';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id));
    $this->assertSame('Hello', $this->stored($node, $hero)['heading']);
    $this->assertArrayNotHasKey('made_up', $this->stored($node, $hero));
    $this->assertEquals(['heading' => 'New intro', 'old_text' => 'Who we are'], $this->stored($node, $intro));

    // A sender that leaves it out does not remove it either.
    unset($schema['sections'][1]['props']['old_text'], $schema['sections'][1]['props']['made_up']);
    $this->assertNotNull($this->pages()->saveDraft($schema, $id));
    $this->assertSame('Who we are', $this->stored($node, $intro)['old_text'] ?? NULL);
  }

  public function testASharedDraftKeepsIt(): void {
    [$node, $hero, $intro] = $this->renamed();
    $anna = $this->editor('anna');
    $channel = $this->channel($anna);
    $opened = $this->open($node, $anna);
    $draft = $opened['draft'];
    $this->assertSame('Who we are', $opened['document']['sections'][1]['props']['old_text']);
    $this->assertSame('done', $this->push($anna, $node, $channel, 1, $draft, 1, [
      ['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Hello']],
      ['op' => 'update_section', 'id' => $intro, 'props' => ['heading' => 'New intro']],
    ])['changes'][0]['result']);
    $this->push($anna, $node, $channel, 2, $draft, 2, [['op' => 'update_section', 'id' => $intro, 'props' => ['old_text' => '<script>', 'made_up' => 'x']]]);
    $this->assertNotNull($this->act($anna, $this->target($node), $channel, 3, $draft, DraftKind::RECORD)['page']);
    $this->assertEquals(['heading' => 'New intro', 'old_text' => 'Who we are'], $this->stored($node, $intro));
  }

  public function testATranslationKeepsItsOwn(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id)['schema']));
    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][1]['props']['subheading'] = 'Wer wir sind';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de', NULL, NULL, NULL, TRUE));
    [, $hero, $intro] = $this->renamed($node);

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
    $this->assertSame('Wer wir sind', $this->stored($node, $intro, 'de')['old_text'] ?? NULL);
    $this->assertSame('Who we are', $this->stored($node, $intro)['old_text'] ?? NULL);
  }

  /**
   * Another component in its place is another section: its fields go.
   */
  public function testAnotherComponentDoesNotInheritIt(): void {
    [$node, , $intro] = $this->renamed();
    $schema = $this->pages()->loadLatest((string) $node->id())['schema'];
    $after = $this->pages()->applyOps($schema, [['op' => 'update_section', 'id' => $intro, 'component' => 'hero', 'props' => ['heading' => 'Hi']]], TRUE)['schema'];
    $this->assertSame('hero', $after['sections'][1]['component']);
    $this->assertArrayNotHasKey('old_text', $after['sections'][1]['props']);
  }

  /**
   * Once the source's section is another component, a following translation's
   * words for the old one go too.
   */
  public function testAFollowingTranslationDropsItWithTheSource(): void {
    $node = $this->page();
    $id = (string) $node->id();
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id)['schema']));
    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][1]['props']['subheading'] = 'Wer wir sind';
    $this->assertNotNull($this->pages()->publish($id, $schema, 'de'));
    [, , $intro] = $this->renamed($node);

    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][1] = ['id' => $intro, 'component' => 'hero', 'props' => ['heading' => 'Hi']];
    $this->assertNotNull($this->pages()->publish($id, $schema));
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id, 'de')['schema'], 'de'));
    $this->assertArrayNotHasKey('old_text', $this->stored($node, $intro, 'de'));
  }

  /**
   * Typed in a draft before the pack renamed the field: the draft's words are
   * saved, not the page's older ones, and they can be removed.
   */
  public function testWhatADraftSaysOfItIsSaved(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $channel = $this->channel($anna);
    [, , $intro] = $this->renamed($node);
    $draft = $this->open($node, $anna)['draft'];
    $this->container->get('database')->query('UPDATE {aincient_draft_version} SET [document] = REPLACE([document], :old, :new) WHERE [draft] = :id', [':old' => 'Who we are', ':new' => 'Typed in the draft', ':id' => $draft]);
    // Another edit, so there is something to save.
    $this->push($anna, $node, $channel, 1, $draft, 1, [['op' => 'update_section', 'id' => $intro, 'props' => ['heading' => 'New intro']]]);
    $saved = $this->act($anna, $this->target($node), $channel, 2, $draft, DraftKind::RECORD);
    $this->assertNotNull($saved['page'] ?? NULL, (string) json_encode($saved));
    $this->assertSame('Typed in the draft', $this->stored($node, $intro)['old_text'] ?? NULL);

    $this->push($anna, $node, $channel, 3, $draft, 2, [['op' => 'update_section', 'id' => $intro, 'props' => ['old_text' => NULL]]]);
    $this->assertNotNull($this->act($anna, $this->target($node), $channel, 4, $draft, DraftKind::RECORD)['page'] ?? NULL);
    $this->assertArrayNotHasKey('old_text', $this->stored($node, $intro));
  }

  /**
   * An edit made while somebody else made the section another component: it
   * does not fit, and its text is not put away unseen in the new one.
   */
  public function testAnEditForTheComponentBeforeDoesNotFit(): void {
    $node = $this->page();
    $intro = $this->pages()->loadLatest((string) $node->id())['schema']['sections'][1]['id'];
    $anna = $this->editor('anna');
    $channel = $this->channel($anna);
    $draft = $this->open($node, $anna)['draft'];
    $this->push($anna, $node, $channel, 1, $draft, 1, [['op' => 'update_section', 'id' => $intro, 'component' => 'testimonials']]);
    $late = $this->push($anna, $node, $channel, 2, $draft, 1, [['op' => 'update_section', 'id' => $intro, 'props' => ['cta_label' => 'Late']]]);
    $this->assertSame(['rejected', 'conflict', 'sections/@' . $intro . '/props/cta_label'], [$late['changes'][0]['result'], $late['changes'][0]['code'], $late['changes'][0]['facts']['path']]);
  }

  /**
   * A translation's draft holds text for a field the source leaves empty; then
   * the field is renamed, or the source's section becomes another component.
   * The draft can still be saved.
   */
  #[DataProvider('changes')]
  public function testATranslationsDraftIsNeverStuck(string $change): void {
    $node = $this->page();
    $id = (string) $node->id();
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id)['schema']));
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id)['schema'], 'de'));
    [$hero, $intro] = array_column($this->pages()->loadLatest($id)['schema']['sections'], 'id');

    $anna = $this->editor('anna');
    $channel = $this->channel($anna);
    $target = new WorkingCopyTarget('page', $id, 'de');
    $draft = $this->container->get('aincient_core.drafts.store')->open($target, (int) $anna->id())['draft'];
    $seq = 0;
    $edit = function (string $slot, array $props) use (&$seq, $anna, $target, $channel, $draft): array {
      $version = (int) $this->draftRow($draft)['version'];
      $intake = $this->send($anna, $target, ['channel' => $channel, 'seq' => ++$seq, 'draft' => $draft, 'base_version' => $version, 'changes' => [['op' => 'update_section', 'id' => $slot, 'props' => $props]]]);
      $this->assertTrue($intake->isStored(), (string) $intake->refusal?->reason);
      $this->setCurrentUser($anna);
      $this->container->get('aincient_core.drafts.processor')->process($target);
      return $this->answer($intake->op);
    };
    $edit($intro, ['cta_label' => 'Los']);
    if ($change === 'renamed') {
      $this->container->get('database')->query('UPDATE {aincient_draft_version} SET [document] = REPLACE([document], :old, :new) WHERE [draft] = :id', [':old' => '"cta_label":"Los"', ':new' => '"old_label":"Los"', ':id' => $draft]);
      $edit($hero, ['heading' => 'Hallo']);
    }
    else {
      $source = $this->pages()->loadLatest($id)['schema'];
      $source['sections'][1] = ['id' => $intro, 'component' => 'testimonials', 'props' => ['heading' => 'Kind words']];
      $this->assertNotNull($this->pages()->publish($id, $source));
      $update = $this->act($anna, $target, $channel, ++$seq, $draft, DraftKind::UPDATE);
      $this->assertStringContainsString('Los', (string) json_encode($update), 'What is dropped is named.');
      $edit($hero, ['heading' => 'Hallo']);
    }
    $saved = $this->act($anna, $target, $channel, ++$seq, $draft, DraftKind::RECORD);
    $this->assertNotNull($saved['page'] ?? NULL, (string) json_encode($saved));
    $this->assertSame('Hallo', $this->stored($node, $hero, 'de')['heading']);
    $this->assertStringNotContainsString('Los', (string) json_encode($this->stored($node, $intro, 'de')));
  }

  public static function changes(): iterable {
    yield 'field renamed' => ['renamed'];
    yield 'source section converted' => ['converted'];
  }

  /**
   * A translation with a layout of its own shows another component where the
   * source has the intro: it does not take in the source's text.
   */
  public function testAnOwnLayoutDoesNotTakeTheSourcesText(): void {
    FieldStorageConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'type' => 'string', 'translatable' => TRUE])->save();
    FieldConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Layout', 'translatable' => TRUE])->save();
    $this->config('aincient_pages.settings')->set('translation.allow_divergence', TRUE)->save();
    $node = $this->page();
    $id = (string) $node->id();
    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][1]['props']['cta_label'] = 'English label';
    $this->assertNotNull($this->pages()->publish($id, $schema));
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id)['schema'], 'de'));
    $this->assertTrue($this->pages()->diverge($id, 'de'));
    $german = $this->pages()->loadLatest($id, 'de')['schema'];
    $intro = $german['sections'][1]['id'];
    $german['sections'][1] = ['id' => $intro, 'component' => 'testimonials', 'props' => ['heading' => 'Worte']];
    $this->assertNotNull($this->pages()->publish($id, $german, 'de'));
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id, 'de')['schema'], 'de'));
    $this->assertArrayNotHasKey('cta_label', $this->stored($node, $intro, 'de'));
  }

  /**
   * The page still holds the older of two components of one name, which the
   * site no longer offers.
   */
  public function testTheOlderOfAPairKeepsIt(): void {
    $id = $this->pages()->store(['type' => 'landing', 'title' => 'Proof', 'sections' => [
      ['id' => 'quote01', 'component' => 'testimonials', 'props' => ['heading' => 'Kind words']],
    ]]);
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id);
    $held = json_decode((string) $node->get('field_page_structure')->value, TRUE)['slots'][0]['component'];
    $this->enableModules(['atelier_test_pair_pack']);
    $this->container->get('cache_tags.invalidator')->invalidateTags(['config:core.extension', 'config:aincient_pages.site_constraint']);
    $this->container->get('aincient_pages.catalog')->reset();
    $this->assertSame('atelier:testimonials', $held);
    $this->assertNull($this->container->get('aincient_pages.catalog')->for('landing')->placeable($held), 'The pack offers its own.');
    foreach (['node__field_page_content', 'node_revision__field_page_content'] as $table) {
      $this->container->get('database')->query('UPDATE {' . $table . '} SET [field_page_content_value] = REPLACE([field_page_content_value], :old, :new)', [':old' => '"heading":"Kind words"', ':new' => '"heading":"Kind words","old_text":"Kept"']);
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $schema = $this->pages()->loadLatest($id)['schema'];
    $schema['sections'][0]['props'] = ['heading' => 'Kinder words', 'made_up' => 'x'];
    $this->assertNotNull($this->pages()->saveDraft($schema, $id));
    $this->assertEquals(['heading' => 'Kinder words', 'old_text' => 'Kept'], $this->stored($node, 'quote01'));
  }

  /**
   * It is not shown, so it must not turn up in what search engines read.
   */
  public function testReadersDoNotGetIt(): void {
    [$node] = $this->renamed();
    $shown = $this->pages()->installed($this->pages()->resolve($node = $this->container->get('entity_type.manager')->getStorage('node')->load($node->id())));
    $this->assertSame(['heading' => 'Intro'], array_intersect_key($shown['sections'][1]['props'], ['heading' => 1, 'old_text' => 1]));
    $html = (string) $this->container->get('class_resolver')->getInstanceFromDefinition(PageSpikeController::class)->renderSchema($this->pages()->resolve($node))->getContent();
    $this->assertStringContainsString('Intro', $html);
    $this->assertStringNotContainsString('Who we are', $html);
  }

}
