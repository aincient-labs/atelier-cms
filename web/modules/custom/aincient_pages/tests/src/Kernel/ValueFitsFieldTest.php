<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Controller\PageSpikeController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A value must fit its field: a new one that does not is refused in words, one
 * that is there already stays, and neither breaks the page or the draft.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class ValueFitsFieldTest extends DraftEngineTestBase {

  protected static $modules = ['atelier_test_typed_pack'];

  /**
   * [outcome, sentence] of one change on a page's first section or the page.
   */
  private function change(array $op): array {
    $anna = $this->editor('anna');
    $page = $this->page();
    $opened = $this->open($page, $anna);
    $op += $op['op'] === 'update_section' ? ['id' => self::sectionId($opened['document'], 0)] : [];
    $intake = $this->intake($anna, $page, $this->channel($anna), 1, $opened['draft'], $opened['version'], [$op]);
    $this->process($page);
    $row = $this->row((int) $intake->op);
    return [$row['outcome'], json_decode((string) $row['reason'], TRUE)[0]['reason'] ?? ''];
  }

  public static function misfits(): array {
    $set = static fn(array $props): array => ['op' => 'update_section', 'props' => $props];
    return [
      'object as text' => [$set(['heading' => ['x' => [1]]]), '(heading) must be text'],
      'true as text' => [$set(['heading' => TRUE]), '(heading) must be text'],
      'script link' => [$set(['cta_url' => 'javascript:alert(1)']), '(cta_url) must be a link'],
      'hidden script link' => [$set(['secondary_url' => " java\nscript:alert(1)"]), '(secondary_url) must be a link'],
      'new section' => [['op' => 'add_section', 'id' => 'stat0001', 'component' => 'stats', 'props' => ['items' => 'many']], '(items) must be a list of rows'],
      'inside a row' => [['op' => 'add_section', 'id' => 'logo0001', 'component' => 'logos', 'props' => ['logos' => [['name' => 'A', 'url' => 'data:text/html,x']]]], '(logos.url) must be a link'],
      'object inside a row' => [['op' => 'add_section', 'id' => 'stat0001', 'component' => 'stats', 'props' => ['items' => [['value' => ['a' => 1]]]]], '(items.value) must be text'],
      'inside a panel' => [['op' => 'add_section', 'id' => 'acco0001', 'component' => 'accordion', 'props' => ['panels' => [['label' => 'A', 'blocks' => [['component' => 'markdown', 'props' => ['markdown' => ['a']]]]]]]], '(markdown) must be text'],
      'pack number' => [['op' => 'add_section', 'id' => 'time0001', 'component' => 'timetable', 'props' => ['seats' => 'about 20']], '“Free seats” (seats) must be a number'],
      'pack link' => [['op' => 'add_section', 'id' => 'time0001', 'component' => 'timetable', 'props' => ['page' => 'vbscript:x']], '(page) must be a link'],
      'blank title' => [['op' => 'set_meta', 'title' => ' '], 'needs a title'],
      'title as a list' => [['op' => 'set_meta', 'title' => ['a']], 'must be text'],
      'teaser as an object' => [['op' => 'set_teaser', 'title' => ['a' => 1]], 'must be text'],
    ];
  }

  #[DataProvider('misfits')]
  public function testAValueThatDoesNotFitIsRefusedInWords(array $op, string $says): void {
    [$outcome, $reason] = $this->change($op);
    $this->assertSame('rejected', $outcome);
    $this->assertStringContainsString($says, $reason);
  }

  public static function fits(): array {
    return array_map(static fn(array $props): array => [$props], [
      'number as text' => ['heading' => 2026],
      'path' => ['cta_url' => '/contact?a=b:c'],
      'place' => ['cta_url' => '#prices'],
      'mail' => ['cta_url' => 'mailto:a@example.com'],
      'half typed' => ['cta_url' => 'https:'],
      'page token' => ['cta_url' => 'entity:node:1'],
      'emptied' => ['cta_url' => '', 'heading' => NULL],
    ]);
  }

  #[DataProvider('fits')]
  public function testWhatFitsIsTaken(array $props): void {
    $this->assertNotSame('rejected', $this->change(['op' => 'update_section', 'props' => $props])[0]);
  }

  /**
   * One invisible character locked everybody out for five minutes.
   */
  public function testAnInvisibleCharacterDoesNoHarm(): void {
    $anna = $this->editor('anna');
    $page = $this->page();
    $opened = $this->open($page, $anna);
    $intake = $this->intake($anna, $page, $this->channel($anna), 1, $opened['draft'], $opened['version'], [['op' => 'set_meta', 'title' => "x\0y"]]);
    $this->process($page);
    $row = $this->row((int) $intake->op);
    $this->assertSame('xy', $this->document($opened['draft'], (int) $row['result_version'])['title']);
    // One stored before this was removed at the door.
    $this->container->get('database')->update('aincient_op')->fields(['changes' => '[{"op":"update_section","id":"abcd","props":{"heading":"\u0000"}}]'])->condition('id', $row['id'])->execute();
    $who = $this->container->get('aincient_core.drafts.pens')->describe($this->draftRow($opened['draft']), (int) $anna->id(), 'person');
    $this->assertSame('abcd', $who['actors'][0]['section']);
  }

  /**
   * An edit elsewhere takes nothing from a section nobody touched.
   */
  public function testAnUntouchedPackSectionKeepsWhatDoesNotFit(): void {
    $props = [
      'heading' => 'Hours',
      'seats' => 'about 20',
      'size' => '3',
      'height' => '40 cm',
      'fit' => 'loose',
      'stops' => [['id' => 'abcd', 'place' => 'Kiel', 'day' => 'Monday'], ['id' => 'efgh', 'place' => 'Bonn', 'day' => 2]],
    ];
    $schema = ['type' => 'landing', 'title' => 'T', 'sections' => [
      ['id' => 'hero0001', 'component' => 'hero', 'props' => ['variant' => 'centered', 'heading' => 'A']],
      ['id' => 'time0001', 'component' => 'timetable', 'props' => $props],
    ]];
    $content = $this->container->get('aincient_pages.store');
    $edited = $content->applyOps($schema, [['op' => 'update_section', 'id' => 'hero0001', 'props' => ['heading' => 'B']]]);
    $this->assertSame($props, $edited['schema']['sections'][1]['props']);

    // An edit of one row leaves the other; "3" and the pack's own choices fit.
    $stops = $props['stops'];
    $stops[1]['day'] = '4';
    $edited = $content->applyOps($schema, [['op' => 'update_section', 'id' => 'time0001', 'rows' => 'replace', 'props' => ['stops' => $stops, 'size' => '2', 'fit' => 'tight']]]);
    $this->assertSame([], $edited['rejected']);
    $now = $edited['schema']['sections'][1]['props'];
    $this->assertSame(['Monday', 4, '2', 'tight', 'about 20'], [$now['stops'][0]['day'], $now['stops'][1]['day'], $now['size'], $now['fit'], $now['seats']]);

    $new = $content->applyOps($schema, [['op' => 'add_section', 'component' => 'timetable', 'props' => []]]);
    $this->assertArrayNotHasKey('fit', $new['schema']['sections'][2]['props']);
  }

  private function html(array $sections, bool $preview = FALSE): string {
    $controller = PageSpikeController::create($this->container);
    $compose = new \ReflectionMethod($controller, 'composeLanding');
    $render = new \ReflectionMethod($controller, 'renderPage');
    return $render->invoke($controller, static fn(array $inner): array => ['content' => $inner], $compose->invoke($controller, ['type' => 'landing', 'sections' => $sections], NULL, $preview), $preview);
  }

  /**
   * What is stored already neither breaks the page nor runs in a browser.
   */
  public function testAStoredMisfitDoesNotBreakThePage(): void {
    $html = $this->html([
      ['id' => 'hero0001', 'component' => 'hero', 'props' => ['heading' => ['x' => [1]], 'subheading' => 'Still here', 'cta_label' => 'Go', 'cta_url' => "java\tscript:alert(1)"]],
      ['id' => 'time0001', 'component' => 'timetable', 'props' => ['heading' => 'Hours', 'seats' => 'about 20', 'booking' => TRUE]],
    ]);
    $this->assertStringContainsString('Still here', $html);
    $this->assertStringContainsString('Hours', $html);
    $this->assertStringNotContainsString('script:', $html);
  }

  /**
   * A section that cannot be shown is left out; the editor is told.
   */
  public function testABrokenSectionIsLeftOut(): void {
    $sections = [
      ['id' => 'hero0001', 'component' => 'hero', 'props' => ['heading' => 'First']],
      ['id' => 'time0001', 'component' => 'timetable', 'props' => ['heading' => 'BREAK']],
      ['id' => 'hero0002', 'component' => 'hero', 'props' => ['heading' => 'Last']],
    ];
    $html = $this->html($sections);
    $this->assertStringContainsString('First', $html);
    $this->assertStringContainsString('Last', $html);
    $this->assertStringNotContainsString('BREAK', $html);
    $this->assertStringNotContainsString('cannot be shown', $html);
    $this->assertStringContainsString('This section (timetable) cannot be shown', $this->html($sections, TRUE));
  }

}
