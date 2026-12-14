<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Aincient\PageModel\Catalog\CatalogCompiler;
use Aincient\PageModel\Catalog\EffectiveCatalog;
use Aincient\PageModel\SchemaLinter;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * The structural "ally" for the page agent — advisory lint of section props.
 *
 * The lint reasons from the compiled EffectiveCatalog now, so the tests build
 * it from the REAL shipped .component.yml files — the same palette the site
 * compiles — and hand it to lint().
 *
 * @group aincient
 * @coversDefaultClass \Aincient\PageModel\SchemaLinter
 */
#[RunTestsInSeparateProcesses]
final class SchemaLinterTest extends UnitTestCase {

  /**
   * The compiled bare landing palette (memoized per process).
   */
  private static ?EffectiveCatalog $catalog = NULL;

  /**
   * Compile the REAL .component.yml files on disk into the effective catalog,
   * synthesizing the provider + machineName keys discovery would add.
   */
  private static function catalog(): EffectiveCatalog {
    if (self::$catalog === NULL) {
      $definitions = [];
      foreach (glob(dirname(__DIR__, 4) . '/atelier/components/*/*.component.yml') as $file) {
        $name = basename(dirname($file));
        $definitions['atelier:' . $name] = Yaml::parseFile($file) + [
          'provider' => 'atelier',
          'machineName' => $name,
        ];
      }
      self::assertNotEmpty($definitions, 'No .component.yml files found on disk.');
      self::$catalog = CatalogCompiler::compile($definitions, NULL);
    }
    return self::$catalog;
  }

  /**
   * The reported bug: quote rows under `testimonials` (the component name) with
   * `title` for the role. The lint must catch BOTH and point at the right prop.
   */
  public function testCatchesMisplacedTestimonialData(): void {
    $issues = SchemaLinter::lint(self::catalog(), 'testimonials', [
      'heading' => 'Loved by cooks',
      'testimonials' => [
        ['quote' => 'Great!', 'author' => 'Sam', 'title' => 'Chef'],
      ],
    ]);
    $joined = implode("\n", $issues);
    // Unknown top-level prop, redirected to the real one.
    $this->assertStringContainsString('has no prop "testimonials"', $joined);
    $this->assertStringContainsString('Did you mean "quotes"', $joined);
    // The misplaced rows still aren't validated as `quotes` (they're ignored),
    // so the linter flags that quotes is the empty content prop is suppressed
    // because we redirected — assert we didn't ALSO double-nag.
    $this->assertStringNotContainsString('has no "quotes" yet', $joined);
  }

  /**
   * A correctly-shaped section produces no advisories.
   */
  public function testCleanSectionHasNoIssues(): void {
    $issues = SchemaLinter::lint(self::catalog(), 'testimonials', [
      'tone' => 'muted',
      'heading' => 'Loved by cooks',
      'quotes' => [
        ['quote' => 'Great!', 'author' => 'Sam', 'role' => 'Chef'],
      ],
    ]);
    $this->assertSame([], $issues);
  }

  /**
   * A bad row field is flagged with the allowed field list.
   */
  public function testFlagsUnknownRowField(): void {
    $issues = SchemaLinter::lint(self::catalog(), 'testimonials', [
      'quotes' => [
        ['quote' => 'Great!', 'author' => 'Sam', 'title' => 'Chef'],
      ],
    ]);
    $joined = implode("\n", $issues);
    $this->assertStringContainsString('rows take {quote,author,role,avatar}', $joined);
    $this->assertStringContainsString('title', $joined);
  }

  /**
   * A new section missing its content array renders empty — flagged for a full
   * section (add_section), suppressed for a partial edit (update_section).
   */
  /**
   * A row's `id` (0568), a slide's studio-only fields and an accordion panel's
   * own fields are known, never "unknown field" noise.
   */
  public function testRowIdsAndStudioFieldsAreKnown(): void {
    $this->assertSame([], SchemaLinter::lint(self::catalog(), 'slides', [
      'slides' => [['id' => 'ab12cd34', 'image' => 'media:1', 'heading' => 'Hi', 'overlay' => FALSE, 'fit' => 'whole']],
    ]));
    $this->assertSame([], SchemaLinter::lint(self::catalog(), 'accordion', [
      'panels' => [['id' => 'ab12cd34', 'label' => 'Q', 'open' => FALSE, 'blocks' => []]],
    ], FALSE));
  }

  /**
   * `anchor` is accepted on every top-level section without being declared,
   * so it is no "unknown prop": a warning there made the agent strip a valid
   * jump target (0570 eval: 6–11 false warnings in 21 runs).
   */
  public function testAnchorIsKnownOnEverySection(): void {
    $catalog = self::catalog();
    foreach ($catalog->placeableNames() as $name) {
      foreach (SchemaLinter::lint($catalog, $name, ['anchor' => 'pricing'], FALSE) as $issue) {
        $this->assertStringNotContainsString('"anchor"', $issue, sprintf('"%s" flags a valid anchor.', $name));
      }
    }
    // A genuinely unknown prop is still flagged.
    $this->assertNotSame([], SchemaLinter::lint($catalog, 'cta', ['anchr' => 'pricing'], FALSE));
  }

  public function testEmptyContentArrayFlaggedOnlyForFullSection(): void {
    $full = SchemaLinter::lint(self::catalog(), 'testimonials', ['heading' => 'Loved by cooks'], TRUE);
    $this->assertStringContainsString('renders empty', implode("\n", $full));

    $partial = SchemaLinter::lint(self::catalog(), 'testimonials', ['heading' => 'Loved by cooks'], FALSE);
    $this->assertSame([], $partial);
  }

  /**
   * An unknown component isn't this layer's job (the allow-list handles it).
   */
  public function testUnknownComponentIsSilent(): void {
    $this->assertSame([], SchemaLinter::lint(self::catalog(), 'nope', ['foo' => 'bar']));
  }

  /**
   * Image + link reference lint, rows included (0563 m4).
   */
  public function testNormalizeLinks(): void {
    $seen = [];
    $toToken = static function (string $v) use (&$seen): ?string {
      $seen[] = $v;
      return match ($v) {
        '/node/4', 'entity:node/4', '4', '/about' => 'entity:node:4',
        '/broken' => 'not a token',
        default => NULL,
      };
    };
    $out = SchemaLinter::normalizeLinks([
      'title' => '/about',
      'cta_url' => '/about',
      'secondary_url' => 'https://example.com/about',
      'cards' => [
        ['url' => '/node/4', 'image' => '/node/4'],
        ['url' => 'entity:node/4'],
        ['url' => '4'],
        ['url' => 'entity:node:9'],
        ['url' => '#faq'],
        ['url' => 'mailto:hi@example.com'],
        ['url' => '/pricing'],
        ['url' => '/broken'],
      ],
    ], $toToken);
    $this->assertSame('/about', $out['title'], 'Only link props are touched.');
    $this->assertSame('entity:node:4', $out['cta_url']);
    $this->assertSame('https://example.com/about', $out['secondary_url']);
    $this->assertSame(['entity:node:4', '/node/4'], [$out['cards'][0]['url'], $out['cards'][0]['image']]);
    $this->assertSame('entity:node:4', $out['cards'][1]['url']);
    $this->assertSame('entity:node:4', $out['cards'][2]['url']);
    $this->assertSame('entity:node:9', $out['cards'][3]['url']);
    $this->assertSame(['#faq', 'mailto:hi@example.com', '/pricing', '/broken'], array_column(array_slice($out['cards'], 4), 'url'));
    $this->assertNotContains('https://example.com/about', $seen, 'External URLs never reach the resolver.');
    $this->assertNotContains('entity:node:9', $seen, 'A token is left as is.');
  }

  public function testLintReferences(): void {
    $describe = static fn(string $token): ?array => match ($token) {
      'media:1' => ['status' => 'published'],
      'entity:node:2' => ['status' => 'unpublished', 'label' => 'Launch'],
      'entity:node:3' => ['status' => 'published', 'label' => 'Pricing'],
      default => NULL,
    };
    $out = SchemaLinter::lintReferences('cards_grid', [
      'image' => 'media:1',
      'cta_url' => '/pricing',
      'secondary_url' => 'https://example.com',
      'cards' => [
        ['title' => 'A', 'image' => '/sites/default/files/a.jpg', 'cta_url' => 'entity:node:3'],
        ['title' => 'B', 'image' => 'team photo', 'cta_url' => 'entity:node:2'],
        ['title' => 'C', 'image' => 'media:77', 'cta_url' => 'contact us'],
        ['title' => 'D', 'cta_url' => '#faq'],
      ],
    ], $describe);
    $this->assertSame([
      '"cards_grid.cards[0].image" is a raw image URL (/sites/default/files/a.jpg) — images must be media:<id> tokens. Find one with find_reference (types "image"), or ask the user to upload it.',
      '"cards_grid.cards[1].image" = "team photo" is not a media:<id> token, so no image renders. Find one with find_reference (types "image").',
      '"cards_grid.cards[2].image" = media:77 points at no image (deleted or never existed), so nothing renders. Find a real one with find_reference — do not invent ids.',
      '"cards_grid.cards[2].cta_url" = "contact us" is not a link target — use an entity:node:<id> token (find_reference), a site path like /pricing, or a full https:// URL.',
    ], $out['warnings']);
    $this->assertSame([
      '"cards_grid.cards[1].cta_url" links to the draft page "Launch" (entity:node:2): the link stays hidden from visitors until that page is published. Tell the user.',
    ], $out['notices']);

    // Without a resolver only the shape is checked.
    $shapeOnly = SchemaLinter::lintReferences('hero', ['image' => 'media:77', 'cta_url' => 'entity:node:2']);
    $this->assertSame(['warnings' => [], 'notices' => []], $shapeOnly);
  }

}
