<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Grid and gallery cells pick a Rift mode per columns and fit (DECISIONS 0555).
 *
 * Reads the shipped component metadata and rift.settings, so a renamed mode or
 * a columns count without sizes fails here instead of rendering a cell at the
 * old full-width mode.
 */
final class GridCellViewModesTest extends UnitTestCase {

  private function rows(string $component): array {
    $file = $this->root . "/modules/custom/atelier/components/$component/$component.component.yml";
    $rows = Yaml::decode((string) file_get_contents($file))['thirdPartySettings']['atelier']['rows'] ?? [];
    return (array) reset($rows);
  }

  private static function pick(array $tuning, string $fit, array $props): string {
    $columns = (new \ReflectionMethod(PageSpikeController::class, 'columnsOf'))->invoke(NULL, $props);
    return (new \ReflectionMethod(PageSpikeController::class, 'viewModeFor'))->invoke(NULL, $tuning, $fit, $columns);
  }

  public function testEveryColumnsAndFitHasItsOwnMode(): void {
    $modes = Yaml::decode((string) file_get_contents($this->root . '/../config/sync/rift.settings.yml'))['view_modes'];
    $cases = [
      'gallery' => ['crop' => 'gallery_c%d', 'whole' => 'gallery_whole_c%d'],
      'grid' => ['crop' => 'grid_c%d', 'whole' => 'grid_c%d'],
    ];
    foreach ($cases as $component => $byFit) {
      $rows = $this->rows($component);
      foreach ($byFit as $fit => $pattern) {
        foreach ([2, 3, 4] as $columns) {
          $mode = self::pick($rows, $fit, ['columns' => $columns]);
          $this->assertSame(sprintf($pattern, $columns), $mode, "$component, $columns columns, $fit");
          $this->assertArrayHasKey($mode, $modes, "$mode is not a Rift view mode");
        }
      }
    }
  }

  public function testAbsentOrUnknownColumnsUseTheDefaultThree(): void {
    $rows = $this->rows('gallery');
    $this->assertSame('gallery_c3', self::pick($rows, 'crop', []));
    $this->assertSame('gallery_c3', self::pick($rows, 'crop', ['columns' => 7]));
    $this->assertSame('gallery_whole_c2', self::pick($rows, 'whole', ['columns' => '2']));
  }

  public function testTuningWithoutColumnsKeepsItsModes(): void {
    $tuning = ['view_mode' => 'image', 'view_modes' => ['whole' => 'image_whole']];
    $this->assertSame('image_whole', self::pick($tuning, 'whole', ['columns' => 2]));
    $this->assertSame('image', self::pick($tuning, 'crop', []));
  }

}
