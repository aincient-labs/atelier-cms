<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Catalog\ComponentList;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * D-05: a pack component sharing a built-in's short name is warned about, never
 * rejected; and `atelier:components` lists both of the pair.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PackPairWarningTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'atelier_test_pair_pack',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  public function testSameNamePairWarnsAndStillValidates(): void {
    $report = $this->container->get('aincient_pages.pack_validator')->validate('atelier_test_pair_pack');
    $this->assertSame(0, $report['rejected']);
    $this->assertCount(1, $report['rows']);
    $row = $report['rows'][0];
    $this->assertSame('WARN', $row['status']);
    $this->assertSame(
      '"testimonials" has the same name as Atelier\'s built-in testimonials. Sites choose which one pages get in the Components studio (Site → Components → Same-name components).',
      $row['messages'],
    );
  }

  public function testBuiltInsDoNotWarn(): void {
    $report = $this->container->get('aincient_pages.pack_validator')->validate();
    foreach ($report['rows'] as $row) {
      if ($row['provider'] === 'atelier') {
        $this->assertStringNotContainsString('same name', $row['messages'], $row['component']);
      }
    }
  }

  public function testComponentListHasBothOfThePair(): void {
    $list = ComponentList::from($this->container->get('aincient_pages.catalog')->discovered());
    $ids = array_column($list, 'id');
    $this->assertContains('atelier:testimonials', $ids);
    $this->assertContains('atelier_test_pair_pack:testimonials', $ids);
    $sorted = $ids;
    sort($sorted, SORT_STRING);
    $this->assertSame($sorted, $ids);
    $this->assertSame(count($ids), count(array_unique($ids)));
    $pack = $list[array_search('atelier_test_pair_pack:testimonials', $ids, TRUE)];
    $this->assertSame(['id' => 'atelier_test_pair_pack:testimonials', 'provider' => 'atelier_test_pair_pack', 'name' => 'testimonials'], $pack);
  }

}
