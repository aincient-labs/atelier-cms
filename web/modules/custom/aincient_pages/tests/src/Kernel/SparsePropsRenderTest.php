<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Every built-in placeable renders while it is still sparse.
 *
 * BuiltinExamplesTest renders the full, story-shaped examples. A real section
 * spends most of its life half-filled: just added in the Content studio (no
 * props), a prop cleared, a list item missing a key. A template that assumes
 * a prop is present (`tiers|filter(...)` on a just-added pricing section, a
 * 500 in the 0.36.0 studio preview) passes every example and still crashes
 * there. This renders, through the real page pipeline after validate():
 *  - the component with no props at all;
 *  - each example with one top-level prop removed, and with each list prop
 *    emptied;
 *  - each example with one key removed from the first item of each list.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class SparsePropsRenderTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'file', 'image', 'media', 'link', 'menu_link_content', 'node', 'field', 'text',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installConfig(['system', 'workflows', 'content_moderation', 'aincient_pages']);
    // The collection component queries aincient_page nodes by field_page_type.
    if (!NodeType::load('aincient_page')) {
      NodeType::create(['type' => 'aincient_page', 'name' => 'Page'])->save();
    }
    FieldStorageConfig::create(['field_name' => 'field_page_type', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_page_type', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Type'])->save();
  }

  public function testEveryBuiltinRendersWithSparseProps(): void {
    $discovered = $this->container->get('aincient_pages.catalog')->discovered();
    $examples = $this->container->get('aincient_pages.example_renderer');
    $store = $this->container->get('aincient_pages.store');
    $page = $this->container->get('class_resolver')->getInstanceFromDefinition(PageSpikeController::class);

    $builtins = array_values(array_filter(
      $discovered->placeableNames(),
      static fn(string $n): bool => ($discovered->placeable($n)['provider'] ?? '') === 'atelier',
    ));
    $this->assertNotEmpty($builtins);

    $failures = [];
    $rendered = 0;
    foreach ($builtins as $name) {
      foreach ($this->shapes($name, $examples->examples($name)) as $label => $props) {
        $clean = $store->validate(['type' => 'landing', 'title' => 'x', 'sections' => [['component' => $name, 'props' => $props]]]);
        $sections = $clean['sections'] ?? [];
        if ($sections === []) {
          // The grammar refuses this shape outright; it never reaches a render.
          continue;
        }
        try {
          $page->renderFragment($sections, 'x');
          $rendered++;
        }
        catch (\Throwable $e) {
          $failures[] = "$name, $label: " . get_class($e) . ': ' . strtok($e->getMessage(), "\n");
        }
      }
    }
    $this->assertSame([], $failures, "Sparse sections that crash the render:\n" . implode("\n", $failures));
    $this->assertGreaterThan(count($builtins), $rendered, 'Too few sparse shapes reached the renderer.');
  }

  /**
   * The sparse shapes of one component, keyed by a readable label.
   *
   * @return array<string, array>
   */
  private function shapes(string $name, array $examples): array {
    $shapes = ['no props' => []];
    foreach ($examples as $i => $example) {
      $props = is_array($example['props'] ?? NULL) ? $example['props'] : [];
      foreach ($props as $key => $value) {
        $without = $props;
        unset($without[$key]);
        $shapes["example #$i without $key"] = $without;
        if (is_array($value) && array_is_list($value)) {
          $shapes["example #$i with $key empty"] = [$key => []] + $props;
          $first = $value[0] ?? NULL;
          if (is_array($first) && !array_is_list($first)) {
            foreach (array_keys($first) as $itemKey) {
              $item = $first;
              unset($item[$itemKey]);
              $shapes["example #$i, $key item without $itemKey"] = [$key => [$item]] + $props;
            }
          }
        }
      }
    }
    return $shapes;
  }

}
