<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pricing columns (atelier-cms#53): absent keeps the tier-count layout every
 * stored section already has; 1-4 sets it; the grammar coerces and clamps.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PricingColumnsTest extends KernelTestBase {

  protected static $modules = [
    'system',
    'user',
    'link',
    'menu_link_content',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function grid(int $tiers, mixed $columns = NULL): string {
    $props = ['heading' => 'Plans', 'tiers' => array_map(fn(int $n) => ['name' => "Tier $n", 'price' => '€1'], range(1, $tiers))];
    if ($columns !== NULL) {
      $props['columns'] = $columns;
    }
    $catalog = $this->container->get('aincient_pages.catalog')->for('landing');
    $build = [
      '#type' => 'component',
      '#component' => $catalog->pluginId('pricing'),
      '#props' => $props,
    ];
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertSame(1, preg_match('/<div class="mx-auto grid ([^"]*)"/', $html, $m));
    return trim(preg_replace('/\s+/', ' ', $m[1]));
  }

  public function testAbsentKeepsTheTierCountLayout(): void {
    $this->assertSame('max-w-5xl gap-8', $this->grid(1));
    $this->assertSame('max-w-5xl gap-8 sm:grid-cols-2', $this->grid(2));
    $this->assertSame('max-w-5xl gap-8 lg:grid-cols-3', $this->grid(3));
    $this->assertSame('max-w-5xl gap-8 lg:grid-cols-3', $this->grid(4));
  }

  public function testColumnsSetsTheGrid(): void {
    $this->assertSame('max-w-7xl gap-8 sm:grid-cols-2 lg:grid-cols-4', $this->grid(4, 4));
    $this->assertSame('max-w-7xl gap-8 sm:grid-cols-2 lg:grid-cols-4', $this->grid(8, 4));
    $this->assertSame('max-w-5xl gap-8 sm:grid-cols-2', $this->grid(6, 2));
    $this->assertSame('max-w-5xl gap-8 sm:grid-cols-2 lg:grid-cols-3', $this->grid(6, 3));
    $this->assertSame('max-w-5xl gap-8', $this->grid(2, 1));
  }

  public function testGrammarCoercesClampsAndTreatsEmptyAsUnset(): void {
    $store = $this->container->get('aincient_pages.store');
    $columns = fn(mixed $c) => $store->validate([
      'type' => 'landing',
      'title' => 'T',
      'sections' => [['component' => 'pricing', 'props' => ['columns' => $c, 'tiers' => [['name' => 'A']]]]],
    ])['sections'][0]['props']['columns'] ?? 'unset';

    $this->assertSame(4, $columns('4'));
    $this->assertSame(4, $columns(9));
    $this->assertSame(1, $columns(0));
    $this->assertSame('unset', $columns(''), 'The editor\'s "(default)" leaves the layout to the tier count.');
  }

}
