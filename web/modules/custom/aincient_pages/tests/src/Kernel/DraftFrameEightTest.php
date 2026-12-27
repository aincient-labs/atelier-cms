<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The drawing's frame 8, end to end: the About page from its first version
 * to its eighth (the drawing's v12 to v19), batch by batch in arrival order,
 * with the drawing's outcomes and reasons
 * (studies/shared-page-drafts/architecture.excalidraw).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftFrameEightTest extends DraftEngineTestBase {

  public function testTheAboutPage(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('Anna'), $this->editor('Ben')];
    $draft = $this->open($node, $anna)['draft'];
    $tab = $this->channel($anna);
    $form = $this->channel($ben, DraftChannels::PERSON, 'form');
    $agent = $this->channel($ben, DraftChannels::MACHINE, 'chat');
    $mcp = $this->channel($anna, DraftChannels::MACHINE, 'mcp');
    $v1 = $this->document($draft, 1);
    $hero = self::sectionId($v1, 0);
    $intro = self::sectionId($v1, 1);
    $set = static fn(string $id, array $props): array => ['op' => 'update_section', 'id' => $id, 'props' => $props];

    // #123 Anna · tab: set hero heading, typed on v1 → applied, v2.
    $a = $this->push($anna, $node, $tab, 1, $draft, 1, [$set($hero, ['heading' => 'About us'])]);
    $this->assertOutcome($a, 'applied', 2);

    // #124 Anna · tab: add a section, on v2 → applied, v3. The editor names
    // the new section itself, so its copy is exact (no refetch).
    $added = 'visit01';
    $a = $this->push($anna, $node, $tab, 2, $draft, 2, [['op' => 'add_section', 'id' => $added, 'component' => 'cta', 'props' => ['heading' => 'New']]]);
    $this->assertOutcome($a, 'applied', 3);

    // #125 Ben · form: set intro text, typed on v1 → merged, v4 (fits with
    // the changes in v2 and v3).
    $b = $this->push($ben, $node, $form, 1, $draft, 1, [$set($intro, ['heading' => 'Our story'])]);
    $this->assertOutcome($b, 'merged', 4);

    // #126 Anna · tab: edit the section, on v4 → applied, v5.
    $a = $this->push($anna, $node, $tab, 3, $draft, 4, [$set($added, ['heading' => 'Visit us'])]);
    $this->assertOutcome($a, 'applied', 5);

    // #127 Ben · form: set hero heading, typed on v1 → rejected: Anna
    // changed the hero heading in v2.
    $b = $this->push($ben, $node, $form, 2, $draft, 1, [$set($hero, ['heading' => 'Hello from Ben'])]);
    $this->assertSame('rejected', $this->row($b['op'])['outcome']);
    $this->assertMatchesRegularExpression('#^Anna changed this in version 2 \(sections/@.+/props/heading\)\.$#', $b['changes'][0]['reason']);
    $this->assertSame(5, $b['version']);

    // #128 Ben's agent: rewrite intro, on v5 → applied, v6.
    $g = $this->push($ben, $node, $agent, 1, $draft, 5, [$set($intro, ['subheading' => 'Since 1998, by hand'])]);
    $this->assertOutcome($g, 'applied', 6);

    // #129 Anna · tab: set button label, on v5 → merged, v7 (fits with the
    // agent's v6).
    $a = $this->push($anna, $node, $tab, 4, $draft, 5, [$set($hero, ['cta_label' => 'Get in touch'])]);
    $this->assertOutcome($a, 'merged', 7);

    // #130 Anna's MCP: add a FAQ item, on v5 → merged, v8 (fits with v6
    // and v7).
    $m = $this->push($anna, $node, $mcp, 1, $draft, 5, [['op' => 'add_section', 'component' => 'faq', 'props' => ['heading' => 'Questions']]]);
    $this->assertOutcome($m, 'merged', 8);

    // #131 Ben · form: add a carousel, typed on v1 → rejected: not a
    // component this page may use.
    $b = $this->push($ben, $node, $form, 3, $draft, 1, [['op' => 'add_section', 'component' => 'carousel', 'props' => []]]);
    $this->assertSame('rejected', $this->row($b['op'])['outcome']);
    $this->assertStringContainsString('unknown component "carousel"', $b['changes'][0]['reason']);

    // The draft at v8 holds every accepted change and none of the rejected.
    $final = $this->document($draft, 8);
    $sections = array_column($final['sections'], NULL, 'id');
    $this->assertSame('About us', $sections[$hero]['props']['heading']);
    $this->assertSame('Get in touch', $sections[$hero]['props']['cta_label']);
    $this->assertSame('Our story', $sections[$intro]['props']['heading']);
    $this->assertSame('Since 1998, by hand', $sections[$intro]['props']['subheading']);
    $this->assertSame('Visit us', $sections[$added]['props']['heading']);
    $this->assertSame(['atelier:hero', 'atelier:cta', 'atelier:cta', 'atelier:faq'], array_column($final['sections'], 'component'));
    $this->assertSame(8, (int) \Drupal::database()->select('aincient_draft', 'd')->fields('d', ['version'])->condition('id', $draft)->execute()->fetchField());
  }

  private function assertOutcome(array $answer, string $outcome, int $version): void {
    $row = $this->row($answer['op']);
    $this->assertSame($outcome, $row['outcome'], 'Batch ' . $answer['op'] . ': ' . ($row['reason'] ?? ''));
    $this->assertSame($version, (int) $row['result_version']);
    $this->assertSame('done', $answer['changes'][0]['result']);
    $this->assertSame($version, $answer['version']);
    $this->assertSame($outcome !== 'applied', $answer['refetch']);
  }

}
