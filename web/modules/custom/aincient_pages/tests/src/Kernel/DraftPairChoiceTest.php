<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\Core\Cache\Cache;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Shared drafts on a site where two components have one name (0539): which of
 * them a section holds does not change with the owner's choice.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftPairChoiceTest extends DraftEngineTestBase {

  protected static $modules = ['atelier_test_pair_pack', 'aincient_pages_swap_fail_test'];

  /**
   * A page with a hero and a quote, and Grace in its draft.
   */
  private function proof(): array {
    $id = $this->pages()->store(['type' => 'landing', 'title' => 'Proof', 'sections' => [
      ['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'Hi']],
      ['id' => 'quote01', 'component' => 'testimonials', 'props' => ['heading' => 'Kind words', 'quote' => 'It just works.', 'author' => 'Ada']],
    ]]);
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id);
    $grace = $this->editor('grace');
    $opened = $this->open($node, $grace);
    $channel = $this->channel($grace);
    return [$node, $grace, $opened, $channel];
  }

  private function pick(string $use): void {
    $this->config('aincient_pages.site_constraint')->set('pairs', ['testimonials' => ['use' => $use, 'per_kind' => FALSE]])->save();
    Cache::invalidateTags(['config:aincient_pages.site_constraint']);
    $this->container->get('aincient_pages.catalog')->reset();
  }

  /**
   * A draft with a quote, then the owner offers the other testimonials.
   */
  public function testAChoiceMadeMeanwhileTakesNoText(): void {
    [$node, $grace, $opened, $channel] = $this->proof();
    $id = (string) $node->id();
    $target = $this->target($node);
    $hero = fn(string $heading): array => [['op' => 'update_section', 'id' => 'hero01', 'props' => ['heading' => $heading]]];
    $this->push($grace, $node, $channel, 1, $opened['draft'], 1, $hero('Hello'));
    $type = $this->container->get('aincient_core.working_copy_kinds')->get('page');
    $before = $type->lifecycle->fingerprint($target);
    $this->assertSame('testimonials', $type->content->present($opened['document'])['sections'][1]['component']);

    $this->pick('atelier:testimonials');

    $this->assertSame($before, $type->lifecycle->fingerprint($target), 'The page itself did not change.');
    $this->assertSame('atelier_test_pair_pack:testimonials', $type->content->present($opened['document'])['sections'][1]['component']);

    $answer = $this->push($grace, $node, $channel, 2, $opened['draft'], 2, $hero('Hello again'));
    $this->assertSame('done', $answer['changes'][0]['result'], json_encode($answer));
    $this->push($grace, $node, $channel, 3, $opened['draft'], 3, [['op' => 'update_section', 'id' => 'quote01', 'props' => ['quote' => 'It works.']]]);
    $quote = ['heading' => 'Kind words', 'quote' => 'It works.', 'author' => 'Ada'];
    $this->assertEquals($quote, array_intersect_key($this->document($opened['draft'], 4)['sections'][1]['props'], $quote));

    $swap = $this->container->get('aincient_pages.component_swap');
    $this->container->get('current_user')->setAccount($grace);
    $blocker = $swap->preview('testimonials')['pages'][0]['blockers'][0] ?? NULL;
    $this->assertSame('locked', $blocker['code'] ?? NULL, json_encode($blocker));

    $this->act($grace, $target, $channel, 4, $opened['draft'], DraftKind::RECORD);
    $page = $this->pages()->loadLatest($id)['schema'];
    $this->assertSame('Hello again', $page['sections'][0]['props']['heading']);
    $this->assertSame('atelier_test_pair_pack:testimonials', $page['sections'][1]['component']);
    $this->assertEquals($quote, array_intersect_key($page['sections'][1]['props'], $quote));
  }

  /**
   * A switch made in the draft is what the page has after Record.
   */
  public function testASwitchInTheDraftIsRecorded(): void {
    [$node, $grace, $opened, $channel] = $this->proof();
    $this->pick('atelier:testimonials');
    $id = (string) $node->id();
    $this->push($grace, $node, $channel, 1, $opened['draft'], 1, [['op' => 'switch_components']]);
    $answer = $this->push($grace, $node, $channel, 2, $opened['draft'], 2, [['op' => 'update_section', 'id' => 'quote01', 'props' => ['subheading' => 'New sub']]]);
    $this->assertSame('done', $answer['changes'][0]['result'], json_encode($answer));
    $this->act($grace, $this->target($node), $channel, 3, $opened['draft'], DraftKind::RECORD);
    $page = $this->pages()->loadLatest($id)['schema']['sections'][1];
    $this->assertSame(['testimonials', 'New sub'], [$page['component'], $page['props']['subheading']]);
    $this->assertStringContainsString('atelier:testimonials', (string) $this->container->get('entity_type.manager')->getStorage('node')->loadRevision($this->container->get('aincient_pages.moderation')->latestVid($id))->get('field_page_structure')->value);
  }

  /**
   * A section only the draft has, whose component is no longer offered: the
   * Record is refused by name, and neither page nor draft loses it.
   */
  public function testASectionThePageCannotTakeIsNotDropped(): void {
    [$node, $grace, $opened, $channel] = $this->proof();
    $id = (string) $node->id();
    $vid = $this->container->get('aincient_pages.moderation')->latestVid($id);
    $this->push($grace, $node, $channel, 1, $opened['draft'], 1, [['op' => 'remove_section', 'id' => 'quote01'], ['op' => 'add_section', 'id' => 'quote02', 'component' => 'testimonials', 'props' => ['heading' => 'More words', 'quote' => 'Solid.']]]);
    $this->pick('atelier:testimonials');
    $answer = $this->act($grace, $this->target($node), $channel, 2, $opened['draft'], DraftKind::RECORD);
    $this->assertStringContainsString('The page cannot take this part of the draft: ', json_encode($answer));
    $this->assertSame($vid, $this->container->get('aincient_pages.moderation')->latestVid($id), 'Nothing was saved.');
    $this->assertSame('Kind words', $this->pages()->loadLatest($id)['schema']['sections'][1]['props']['heading']);
    $draft = $this->draftRow($opened['draft']);
    $this->assertSame('Solid.', $this->document($opened['draft'], (int) $draft['version'])['sections'][1]['props']['quote']);
    // Without it the rest is saved.
    $this->push($grace, $node, $channel, 3, $opened['draft'], (int) $draft['version'], [['op' => 'remove_section', 'id' => 'quote02']]);
    $this->act($grace, $this->target($node), $channel, 4, $opened['draft'], DraftKind::RECORD);
    $this->assertCount(1, $this->pages()->loadLatest($id)['schema']['sections']);
  }

  /**
   * S3.4: somebody begins to work in the draft between the preview and the
   * save. Looked at again right before the save: the page is left alone.
   */
  public function testWorkBegunMidSwapIsLeftAlone(): void {
    [$node, $grace, $opened, $channel] = $this->proof();
    $this->pick('atelier:testimonials');
    $this->container->get('current_user')->setAccount($grace);
    $swap = $this->container->get('aincient_pages.component_swap');
    $page = $swap->preview('testimonials')['pages'][0];
    $this->assertTrue($page['can_apply'], json_encode($page['blockers']));
    $GLOBALS['aincient_pages_swap_race'] = fn() => $this->push($grace, $node, $channel, 1, $opened['draft'], 1, [['op' => 'set_meta', 'title' => 'Typed meanwhile']]);
    $result = $swap->apply('testimonials', [(int) $node->id() => $page['vid']]);
    $this->assertSame([[], 'locked'], [$result['done'], $result['skipped'][0]['reason'] ?? NULL], json_encode($result));
    $this->assertSame('Being edited by grace.', $result['skipped'][0]['message']);
    $this->assertSame($page['vid'], $this->container->get('aincient_pages.moderation')->latestVid((string) $node->id()));
  }

}
