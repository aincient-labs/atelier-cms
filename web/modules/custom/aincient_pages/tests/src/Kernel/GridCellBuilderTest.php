<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\KernelTests\KernelTestBase;
use Drupal\rift\DTO\PictureConfig;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Grid and gallery cells render through our picture builder (DECISIONS 0555).
 *
 * Our builder and rift's container-query builder once shared priority 10, so
 * plugin discovery order decided which one drew a cell (cms 84aaf4c2 → 0.34.0:
 * ours, by luck). Cells are plain <picture>s now; this names the builder that
 * renders one, so a contrib update or a re-added container-query flag can't
 * flip it silently.
 */
#[RunTestsInSeparateProcesses]
final class GridCellBuilderTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'file', 'image', 'media', 'field',
    'rift', 'rift_container_query',
    'link', 'menu_link_content', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages',
  ];

  public function testNoOtherBuilderSharesOurPriority(): void {
    $definitions = $this->container->get('plugin.manager.rift_builder')->getDefinitions();
    $ours = $definitions['aincient_img_attributes']['priority'] ?? NULL;
    $this->assertNotNull($ours);
    foreach ($definitions as $id => $definition) {
      if ($id !== 'aincient_img_attributes') {
        $this->assertNotSame($ours, $definition['priority'] ?? 0, "Rift builder '$id' ties our priority: discovery order would pick the cell builder.");
      }
    }
  }

  public function testCellsAreDrawnByOurBuilder(): void {
    $config = new PictureConfig();
    $config->thirdPartySettings = PageSpikeController::ROW_PICTURE_SETTINGS;
    $this->assertSame('aincient_img_attributes', $this->winner($config));

    // A slot that opts into container queries still gets rift's builder.
    $config->thirdPartySettings = ['rift_container_query' => ['enable_container_queries' => TRUE]];
    $this->assertSame('rift_container_query', $this->winner($config));
  }

  /** The builder rift's manager would build with: highest priority applicable. */
  private function winner(PictureConfig $config): string {
    $manager = $this->container->get('plugin.manager.rift_builder');
    $definitions = $manager->getDefinitions();
    uasort($definitions, static fn(array $a, array $b) => ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0));
    foreach (array_keys($definitions) as $id) {
      if ($manager->createInstance($id)->isApplicable($config, NULL)) {
        return $id;
      }
    }
    return 'default';
  }

}
