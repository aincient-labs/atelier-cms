<?php

declare(strict_types=1);

namespace Aincient\PageModel\Tests;

use Aincient\PageModel\ComponentCatalog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Typed row fields: pricing tiers' `features` list + `featured` bool (#47).
 */
#[CoversClass(ComponentCatalog::class)]
#[Group('aincient')]
final class NormalizeRowsTest extends TestCase {

  public function testStringFeaturesBecomeAList(): void {
    $out = ComponentCatalog::normalizeRows(['tiers' => [
      ['name' => 'Starter', 'features' => "Up to 3 clients\r\n\n  Bank export  \n"],
    ]]);
    $this->assertSame(['Up to 3 clients', 'Bank export'], $out['tiers'][0]['features']);
  }

  public function testListFeaturesAreTrimmedAndEmptiesDropped(): void {
    $out = ComponentCatalog::normalizeRows(['tiers' => [
      ['features' => ['A', '', ' B ', NULL, ['nested']]],
    ]]);
    $this->assertSame(['A', 'B'], $out['tiers'][0]['features']);
  }

  public function testFeaturedIsCoercedToBool(): void {
    $out = ComponentCatalog::normalizeRows(['tiers' => [
      ['featured' => 'no'],
      ['featured' => 'true'],
      ['featured' => ''],
      ['featured' => TRUE],
      ['name' => 'no flag'],
    ]]);
    $this->assertSame([FALSE, TRUE, FALSE, TRUE], array_column(array_slice($out['tiers'], 0, 4), 'featured'));
    $this->assertArrayNotHasKey('featured', $out['tiers'][4]);
  }

  public function testOtherPropsAndRowsPassThrough(): void {
    $props = [
      'heading' => 'Plans',
      'features' => [['icon' => 'x', 'title' => 'Fast', 'body' => 'Quick']],
      'tone' => 'muted',
      'map' => ['features' => 'not a row list'],
    ];
    $this->assertSame($props, ComponentCatalog::normalizeRows($props));
  }

}
