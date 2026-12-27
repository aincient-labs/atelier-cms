<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_content\Kernel;

use Aincient\PageModel\FieldTable;
use Drupal\aincient_studio_content\Controller\PageController;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The per-kind studio manifest (plans/byo-components.md W6): the single source
 * the TS studio editors render from is kind-parameterized, carries the kind
 * list for the create-page picker, and stamps each entry with its icon, tier
 * and PROVENANCE (which module contributed it).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PageManifestTest extends KernelTestBase {

  protected static $modules = [
    'system',
    'user',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
    'atelier_test_pack',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function manifest(array $query = []): array {
    $response = PageController::create($this->container)->manifest(new Request($query));
    return json_decode((string) $response->getContent(), TRUE);
  }

  /**
   * The default (no kind) manifest is the landing palette with kind metadata.
   */
  public function testDefaultManifestIsLandingWithKindList(): void {
    $manifest = $this->manifest();
    $this->assertSame('landing', $manifest['kind']);
    $this->assertSame(['blog', 'landing'], array_keys($manifest['kinds']));
    $this->assertSame('Landing page', $manifest['kinds']['landing']['label']);
    $this->assertSame('recipe', $manifest['kinds']['blog']['mode']);
  }

  /**
   * Entries carry icon + tier + provider — the studio's glyphs and the
   * picker's provenance grouping come from here, not a hardcoded map.
   */
  public function testEntriesCarryIconTierAndProvenance(): void {
    $manifest = $this->manifest();
    $byName = array_column($manifest['sections'], NULL, 'component');
    $this->assertSame('◆', $byName['hero']['icon']);
    $this->assertSame('CTA Band', $byName['cta']['title'], 'The name Going live uses.');
    $this->assertSame('section', $byName['hero']['tier']);
    $this->assertSame('atelier', $byName['hero']['provider']);
    $this->assertSame('atelier_test_pack', $byName['spotlight']['provider'], 'A pack component declares its provenance.');
  }

  /**
   * The studio's Slides height control offers the real heights (0567): the
   * agent's `omit` hint ("leave it out unless asked") is never a choice.
   */
  public function testSlidesHeightOffersEveryHeightAndNeverOmit(): void {
    $byName = array_column($this->manifest()['sections'], NULL, 'component');
    $props = array_column($byName['slides']['props'], NULL, 'name');
    $this->assertSame(['medium', 'tall', 'full'], $props['height']['enum']);
  }

  /**
   * Our icons are picked from a grid; the word alone does not ask for it, as a
   * pack's `icon` may be a name.
   */
  public function testOnlyAComponentThatAsksGetsTheSymbolGrid(): void {
    $features = array_column($this->manifest()['sections'], NULL, 'component')['features'];
    $this->assertSame('icon', array_column($features['props'], NULL, 'name')['features']['fields']['icon']['control']);
    $this->assertSame('raw', FieldTable::field('icon')['control']);
    $this->assertSame('icon', FieldTable::field('icon', NULL, ['control' => 'icon'])['control']);
  }

  /**
   * The background swatches show the site's own colours, a brand change included.
   */
  public function testSwatchesShowTheSitesColours(): void {
    $this->container->get('aincient_pages.brand')->update(['brand_primary' => '#123456']);
    $colors = $this->manifest()['tone_colors'];
    $this->assertSame('#123456', $colors['tone']['brand']);
    foreach (['tone', 'card_tone'] as $prop) {
      $this->assertSame(['default', 'muted', 'brand', 'inverted'], array_keys($colors[$prop]));
      foreach ($colors[$prop] as $color) {
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $color);
      }
    }
  }

  /**
   * Card tone is a select of the site's tones on all four card grids, the
   * same choices as the section's own Tone.
   */
  public function testCardToneIsASelectOfTheTones(): void {
    $byName = array_column($this->manifest()['sections'], NULL, 'component');
    foreach (['pricing', 'features', 'testimonials', 'team'] as $component) {
      $props = array_column($byName[$component]['props'], NULL, 'name');
      $this->assertSame($props['tone']['enum'], $props['card_tone']['enum'] ?? NULL, $component);
      $this->assertNotEmpty($props['card_tone']['enum'], $component);
      $this->assertSame('Automatic', $props['card_tone']['empty_label'] ?? NULL, $component);
    }
  }

  /**
   * A menu says what an unset value comes out as (0667): the default is one of
   * its choices, or an empty choice explains itself. Never "(default)".
   */
  public function testEveryMenuNamesItsDefault(): void {
    $manifest = $this->manifest();
    $menus = 0;
    foreach (array_merge($manifest['sections'], $manifest['reference']) as $entry) {
      foreach ($entry['props'] as $prop) {
        if (!isset($prop['enum'])) {
          continue;
        }
        $menus++;
        $where = $entry['component'] . '.' . $prop['name'];
        isset($prop['empty_label'])
          ? $this->assertStringStartsWith('Automatic', $prop['empty_label'], $where)
          : $this->assertContains($prop['default'] ?? NULL, $prop['enum'], $where);
      }
    }
    $this->assertGreaterThan(20, $menus);

    $of = function (string $component, string $prop) use ($manifest): array {
      $entries = array_column(array_merge($manifest['sections'], $manifest['reference']), NULL, 'component');
      return array_column($entries[$component]['props'], NULL, 'name')[$prop];
    };
    $this->assertSame('brand', $of('cta', 'tone')['default']);
    $this->assertSame('muted', $of('logos', 'tone')['default']);
    $this->assertSame('Automatic (Plain and Soft in turn)', $of('stats', 'tone')['empty_label']);
    $this->assertSame('Automatic', $of('pricing', 'columns')['empty_label']);
    $this->assertSame(['crop', 'whole'], [$of('hero', 'fit')['default'], $of('hero', 'fit')['initial']]);
    $this->assertSame(['blog' => 'Blog post'], $of('collection', 'source')['options']);
    $this->assertSame(['number', 1, 48], array_map(static fn(string $key) => $of('collection', 'limit')[$key], ['control', 'min', 'max']));
    $this->assertSame(['number', 1, 48], array_map(static fn(string $key) => $of('collection', 'per_page')[$key], ['control', 'min', 'max']));
  }

  /**
   * A tone the site took away is still what an unset section comes out as.
   */
  public function testDefaultTheSiteTookAwayIsNamed(): void {
    $this->config('aincient_pages.site_constraint')->set('tones', ['default'])->save();
    $this->container->get('aincient_pages.catalog')->reset();
    $byName = array_column($this->manifest()['sections'], NULL, 'component');
    $tone = array_column($byName['hero']['props'], NULL, 'name')['tone'];
    $this->assertNotContains('default', $tone['enum']);
    $this->assertSame('Automatic (Plain)', $tone['empty_label']);
  }

  /**
   * Conditions name real props and real choices, or a field is hidden for good.
   */
  public function testShowWhenNamesRealChoices(): void {
    $manifest = $this->manifest();
    $rules = [];
    foreach (array_merge($manifest['sections'], $manifest['reference']) as $entry) {
      $props = array_column($entry['props'], NULL, 'name');
      foreach ($props as $name => $prop) {
        foreach ($prop['show_when'] ?? [] as $other => $values) {
          $rules[] = $entry['component'] . '.' . $name;
          $this->assertNotEmpty($values);
          $this->assertSame([], array_diff($values, $props[$other]['enum'] ?? []), $entry['component'] . '.' . $name);
        }
      }
    }
    sort($rules);
    $this->assertSame([
      'collection.cta_label', 'collection.cta_url', 'collection.limit', 'collection.per_page',
      'content.fit', 'content.image', 'divider.label', 'gallery.columns', 'gallery.fit',
      'hero.fit', 'hero.image',
    ], $rules);
  }

  /**
   * An unknown kind degrades to landing — never a 500, never an empty editor.
   */
  public function testUnknownKindDegradesToLanding(): void {
    $manifest = $this->manifest(['kind' => 'nonsense']);
    $this->assertSame('landing', $manifest['kind']);
    $this->assertNotEmpty($manifest['sections']);
  }

  /**
   * A kind's narrowing reaches the manifest: the studio only offers what the
   * kind's effective palette holds.
   */
  public function testKindNarrowingReachesTheManifest(): void {
    $this->container->get('entity_type.manager')->getStorage('page_kind')
      ->load('landing')
      ->set('components', ['hero' => [], 'cta' => []])
      ->save();
    $this->container->get('aincient_pages.catalog')->reset();
    $manifest = $this->manifest(['kind' => 'landing']);
    $this->assertSame(['hero', 'cta'], array_column($manifest['sections'], 'component'));
    $this->assertSame([], $manifest['layout']);
  }

}
