<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Aincient\PageModel\Catalog\CatalogCompiler;
use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Drupal\aincient_pages\PageSchemaSummariser;
use Drupal\Component\Plugin\Discovery\DiscoveryInterface;
use Drupal\Core\Language\Language;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * The draft revision message: what changed, in the operator's words.
 *
 * Runs over the REAL shipped .component.yml files (component names + image
 * slot titles come from the SDC definitions), like ComponentCatalogTest.
 *
 * @group aincient
 * @coversDefaultClass \Drupal\aincient_pages\PageSchemaSummariser
 */
#[RunTestsInSeparateProcesses]
final class PageSchemaSummariserTest extends UnitTestCase {

  private LoggerInterface $logger;

  private function summariser(): PageSchemaSummariser {
    $definitions = [];
    foreach (glob(dirname(__DIR__, 4) . '/atelier/components/*/*.component.yml') as $file) {
      $name = basename(dirname($file));
      $definitions['atelier:' . $name] = Yaml::parseFile($file) + [
        'provider' => 'atelier',
        'machineName' => $name,
      ];
    }
    $compiled = CatalogCompiler::compile($definitions, NULL);
    $catalog = $this->createMock(ComponentCatalogInterface::class);
    $catalog->method('discovered')->willReturn($compiled);
    $discovery = $this->createMock(DiscoveryInterface::class);
    $discovery->method('getDefinition')->willReturnCallback(static fn (string $id) => $definitions[$id] ?? NULL);
    $languages = $this->createMock(LanguageManagerInterface::class);
    $languages->method('getLanguage')->willReturnCallback(static fn (string $code) => $code === 'de' ? new Language(['id' => 'de', 'name' => 'German']) : NULL);
    $this->logger = $this->createMock(LoggerInterface::class);
    return new PageSchemaSummariser($catalog, $discovery, $languages, $this->logger);
  }

  /**
   * A three-section landing page.
   */
  private function page(): array {
    return [
      'type' => 'landing',
      'title' => 'Atelier',
      'sections' => [
        ['id' => 's1', 'component' => 'hero', 'props' => ['heading' => 'Build by talking', 'image' => 'media:17']],
        ['id' => 's2', 'component' => 'features', 'props' => ['heading' => 'Why teams switch']],
        ['id' => 's3', 'component' => 'cta', 'props' => ['heading' => 'Start now']],
      ],
    ];
  }

  public function testNoOpIsEmpty(): void {
    $this->assertSame('', $this->summariser()->summarise($this->page(), $this->page()));
  }

  public function testFirstRevision(): void {
    $this->assertSame('First version', $this->summariser()->summarise(NULL, $this->page()));
    $this->assertSame('German translation created', $this->summariser()->summarise(NULL, $this->page(), 'de'));
  }

  public function testSectionAddedNamesPositionKindAndHeading(): void {
    $new = $this->page();
    $new['sections'][] = ['id' => 's4', 'component' => 'faq', 'props' => ['heading' => 'Questions']];
    $this->assertSame('Section 4 (FAQ, "Questions") added', $this->summariser()->summarise($this->page(), $new));
  }

  public function testSectionRemoved(): void {
    $new = $this->page();
    unset($new['sections'][1]);
    $this->assertSame('Section 2 (Features, "Why teams switch") removed', $this->summariser()->summarise($this->page(), $new));
  }

  public function testSectionsReordered(): void {
    $new = $this->page();
    [$new['sections'][1], $new['sections'][2]] = [$new['sections'][2], $new['sections'][1]];
    $this->assertSame('Sections reordered', $this->summariser()->summarise($this->page(), $new));
  }

  public function testMediaTokenSwapUsesSlotTitle(): void {
    $new = $this->page();
    $new['sections'][0]['props']['image'] = 'media:42';
    $this->assertSame('Hero image → media:42 (was media:17)', $this->summariser()->summarise($this->page(), $new));
  }

  public function testSectionCopyEdited(): void {
    $new = $this->page();
    $new['sections'][2]['props']['heading'] = 'Start today';
    $this->assertSame('Section 3 (CTA Band, "Start today") edited', $this->summariser()->summarise($this->page(), $new));
  }

  public function testMetaOnly(): void {
    $new = $this->page();
    $new['meta'] = ['description' => 'An AI-first site builder', 'og_image' => 'media:9'];
    $this->assertSame(
      "SEO changed\n- Meta description → \"An AI-first site builder\"\n- Open Graph image → media:9",
      $this->summariser()->summarise($this->page(), $new),
    );
  }

  public function testTwoToThreeChangesGetHeadlineAndBullets(): void {
    $new = $this->page();
    $new['sections'][0]['props']['image'] = 'media:42';
    $new['teaser'] = ['title' => 'Build a site by talking to it'];
    $new['sections'][] = ['id' => 's4', 'component' => 'features', 'props' => []];
    $this->assertSame(
      "Section 4 (Features), Hero image and teaser changed\n"
      . "- Section 4 (Features) added\n"
      . "- Hero image → media:42 (was media:17)\n"
      . "- Teaser title → \"Build a site by talking to it\"",
      $this->summariser()->summarise($this->page(), $new),
    );
  }

  public function testMoreThanThreeCollapsesToCountsPerArea(): void {
    $new = $this->page();
    foreach ([0, 1, 2] as $i) {
      $new['sections'][$i]['props']['heading'] .= '!';
    }
    $new['sections'][] = ['id' => 's4', 'component' => 'faq', 'props' => []];
    $new['meta'] = ['og_title' => 'Atelier'];
    $this->assertSame('4 sections and SEO changed', $this->summariser()->summarise($this->page(), $new));
  }

  public function testTranslationNamesTheLanguage(): void {
    $new = $this->page();
    $new['sections'][1]['props']['heading'] = 'Warum Teams wechseln';
    $this->assertSame(
      'German: Section 2 (Features, "Warum Teams wechseln") edited',
      $this->summariser()->summarise($this->page(), $new, 'de'),
    );
  }

  public function testBlogPostFields(): void {
    $old = ['type' => 'blog', 'title' => 'Post', 'body_md' => 'One', 'cover' => 'media:1'];
    $new = ['type' => 'blog', 'title' => 'Post', 'body_md' => 'Two', 'cover' => 'media:2'];
    $this->assertSame(
      "Cover image and Body changed\n- Cover image → media:2 (was media:1)\n- Body edited",
      $this->summariser()->summarise($old, $new),
    );
  }

  public function testRevisionLogFallsBackAndNeverThrows(): void {
    $summariser = $this->summariser();
    $this->logger->expects($this->once())->method('warning');
    // Empty diff → the caller's constant.
    $this->assertSame('Saved draft.', $summariser->revisionLog(['schema' => $this->page()], fn () => $this->page(), NULL, 'Saved draft.'));
    // A failing read → the constant, logged.
    $this->assertSame('Saved draft.', $summariser->revisionLog(['schema' => $this->page()], static fn () => throw new \RuntimeException('boom'), NULL, 'Saved draft.'));
  }


  /**
   * DECISIONS 0453: the studio's origin map becomes one labelled line.
   *
   * @covers ::originLine
   */
  public function testOriginLineLabelsWhoChangedWhat(): void {
    $line = $this->summariser()->originLine([
      'agent' => ['meta.description', 'meta.og_title', 'sections.s2.props.heading', 'sections.s2.props.body'],
      'user' => ['title', 'lead', 'sections', 'sections.gone1', 'bogus.path', 42],
    ], $this->page());
    $this->assertSame(
      'Atelier: Meta description, Open Graph title, Section 2 (Features, "Why teams switch") · You: Page title, Lead, Section order, A removed section',
      $line,
    );
    $this->assertSame('', $this->summariser()->originLine(['agent' => 'nope'], $this->page()));
    $this->assertSame('You: Teaser title', $this->summariser()->originLine(['user' => ['teaser.title']], $this->page()));
  }

  /**
   * The origin line is appended to the summary — or to the fallback when
   * nothing itemisable changed.
   *
   * @covers ::revisionLog
   */
  public function testRevisionLogAppendsTheOriginLine(): void {
    $summariser = $this->summariser();
    $new = $this->page();
    $new['meta'] = ['description' => 'Fresh'];
    $this->assertSame(
      "Meta description → \"Fresh\"\nAtelier: Meta description",
      $summariser->revisionLog(['schema' => $this->page()], fn () => $new, NULL, 'Saved draft.', ['agent' => ['meta.description']]),
    );
    $this->assertSame(
      "Saved draft.\nYou: Page title",
      $summariser->revisionLog(['schema' => $this->page()], fn () => $this->page(), NULL, 'Saved draft.', ['user' => ['title']]),
    );
  }

  /**
   * The full text of what changed, to copy out of a locked draft: never cut,
   * never what was there before.
   *
   * @covers ::written
   */
  public function testWrittenGivesTheWholeText(): void {
    $new = $this->page();
    $long = str_repeat('A long title. ', 20);
    $new['title'] = $long;
    $new['sections'][0]['props']['heading'] = 'Build by asking';
    unset($new['sections'][1]);
    $new['sections'][] = ['id' => 's4', 'component' => 'faq', 'props' => ['items' => [['id' => 'q1', 'question' => 'Why?', 'answer' => 'Because.']]]];
    $new['sections'] = array_values($new['sections']);
    $new['meta'] = ['description' => 'Fresh'];
    $written = array_column($this->summariser()->written($this->page(), $new), 'text', 'label');
    $this->assertSame($long, $written['Page title']);
    $this->assertSame('Fresh', $written['Meta description']);
    $this->assertSame('', $written['A removed section']);
    $this->assertSame('', $written['Section order']);
    $texts = implode("\n", $written);
    foreach (['Build by asking', 'Why?', 'Because.'] as $text) {
      $this->assertStringContainsString($text, $texts);
    }
    foreach (['Start now', 'Why teams switch', 'faq', 'q1', 's4'] as $text) {
      $this->assertStringNotContainsString($text, $texts);
    }
    $this->assertSame([], $this->summariser()->written($this->page(), $this->page()));
  }

  /**
   * What is taken away without anything in its place is said.
   *
   * @covers ::comparison
   */
  public function testComparisonSaysWhatIsGone(): void {
    $row = static fn(string $id, string $q): array => ['id' => $id, 'question' => $q, 'answer' => "About $q"];
    $old = $this->page();
    $old['meta'] = ['description' => 'What we do.'];
    $old['sections'][] = ['id' => 's4', 'component' => 'faq', 'props' => ['heading' => 'Questions', 'items' => [$row('q1', 'Why?'), $row('q2', 'Who?')]]];
    $new = $old;
    $new['meta'] = [];
    $new['title'] = 'Atelier CMS';
    $new['sections'][3]['props']['items'] = [$row('q2', 'Who?')];
    $new['sections'][0]['props']['image'] = 'media:18';
    $gone = array_filter(array_column($this->summariser()->comparison($old, $new), 'gone', 'label'));
    $this->assertSame('What we do.', $gone['Meta description'] ?? NULL);
    unset($gone['Meta description']);
    $this->assertSame(["Why?\n\nAbout Why?"], array_values($gone), 'Not a text or picture that was replaced.');
    // Moved about, nothing is gone.
    $new = $old;
    $new['sections'][3]['props']['items'] = array_reverse($old['sections'][3]['props']['items']);
    $this->assertSame([], array_filter(array_column($this->summariser()->comparison($old, $new), 'gone')));
  }

  /**
   * The list speaks the words of the form, from top to bottom (0653).
   *
   * @covers ::comparison
   */
  public function testComparisonUsesTheWordsOfTheForm(): void {
    $tier = static fn(string $id, string $name, bool $featured = FALSE): array => ['id' => $id, 'name' => $name, 'featured' => $featured];
    $old = $this->page();
    $old['sections'] = [
      ['id' => 's1', 'component' => 'hero', 'props' => ['variant' => 'centered', 'heading' => 'Hello', 'cta_label' => 'Go', 'tone' => 'muted']],
      ['id' => 's2', 'component' => 'pricing', 'props' => ['tiers' => [$tier('t001', 'Small'), $tier('t002', 'Large')], 'columns' => 2]],
      ['id' => 's3', 'component' => 'gallery', 'props' => ['lightbox' => FALSE]],
    ];
    $new = $old;
    $new['meta'] = ['description' => 'New'];
    $new['title'] = 'Changed';
    $new['sections'][0]['props'] = ['variant' => 'split', 'heading' => 'Hello', 'cta_label' => 'Order bread', 'tone' => 'inverted'];
    $new['sections'][1]['props'] = ['tiers' => [$tier('t002', 'Large', TRUE), $tier('t001', 'Small')], 'columns' => 3];
    $new['sections'][2]['props']['lightbox'] = TRUE;
    $list = $this->summariser()->comparison($old, $new);
    $said = array_combine(
      array_map(static fn(array $c): string => (string) preg_replace('/^Section (\d) \(.*\)/', '$1', $c['label']), $list),
      array_map(static fn(array $c): string => $c['text'] . '|' . $c['gone'], $list),
    );
    $this->assertSame('Page title', array_key_first($said));
    $this->assertSame('Meta description', array_key_last($said));
    unset($said['Page title'], $said['Meta description']);
    ksort($said);
    $this->assertSame([
      '1: Background' => 'Contrast|',
      '1: Button text' => 'Order bread|',
      '1: Layout' => 'Text and image|',
      '2: Columns' => '3|',
      '2: Plans' => "New order\nHighlight this plan: On|",
      '3: Open images full size on click' => 'On|',
    ], $said);

    // Taken back to what the page works out itself.
    unset($new['sections'][1]['props']['columns']);
    $this->assertContains('Automatic', array_column($this->summariser()->comparison($old, $new), 'text'));
    // Moved sections: the order as it is now.
    $new = $old;
    $new['sections'] = array_reverse($old['sections']);
    $order = array_column($this->summariser()->comparison($old, $new), 'text', 'label')['Section order'];
    $this->assertCount(3, explode("\n", $order));
    $this->assertStringEndsWith("Hero, \"Hello\"", $order);
    // A new plan is said by its words, not by its switches.
    $new = $old;
    $new['sections'][1]['props']['tiers'][] = $tier('t003', 'Huge');
    $this->assertSame(['Huge'], array_column($this->summariser()->comparison($old, $new), 'text'));
  }

}
