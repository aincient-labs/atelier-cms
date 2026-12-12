<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\Attribute\Capability;
use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Every capability's context params are declared on its FlowDrop node type.
 *
 * FlowDrop drops a tool argument the node type's `parameters` map does not
 * declare (ScopedToolInvoker), with no error: the tool runs as if the model
 * had passed nothing. `find_reference` ran that way for months — `query` and
 * `types` never arrived, every call listed the newest 25 of every type
 * (plans/studio-references.md m1). A param the PHP attribute declares but the
 * node type does not is therefore always a bug, and this test names it.
 *
 * No Drupal bootstrap: reads the plugin attributes and config/sync off disk.
 */
#[Group('aincient_core')]
final class CapabilityParamsDeclaredTest extends UnitTestCase {

  /**
   * Each capability's PHP context params appear, connectable, on its node type.
   */
  public function testEveryContextParamIsDeclaredOnTheNodeType(): void {
    $modules = dirname(__DIR__, 5);
    $sync = dirname($modules, 2) . '/config/sync';
    $files = array_merge(
      glob($modules . '/custom/*/src/Plugin/AiCapability/*.php') ?: [],
      glob($modules . '/studio/*/src/Plugin/AiCapability/*.php') ?: [],
    );
    $this->assertNotEmpty($files);

    $gaps = [];
    $checked = 0;
    foreach ($files as $file) {
      $source = (string) file_get_contents($file);
      preg_match('/^namespace ([^;]+);/m', $source, $ns);
      $class = $ns[1] . '\\' . basename($file, '.php');
      $attributes = (new \ReflectionClass($class))->getAttributes(Capability::class);
      if ($attributes === []) {
        continue;
      }
      $args = $attributes[0]->getArguments();
      $params = array_keys($args['context_definitions'] ?? []);
      $name = substr((string) $args['id'], strpos((string) $args['id'], ':') + 1);
      $yml = $sync . '/flowdrop_node_type.flowdrop_node_type.aincient_flows_aincient_capability_' . $name . '.yml';
      if (!is_file($yml)) {
        $gaps[] = sprintf('%s: no node type %s', $args['id'], basename($yml));
        continue;
      }
      $checked++;
      $declared = Yaml::decode((string) file_get_contents($yml))['parameters'] ?? [];
      foreach ($params as $param) {
        if (!isset($declared[$param])) {
          $gaps[] = sprintf('%s: "%s" is not in the node type\'s parameters', $args['id'], $param);
        }
        elseif (empty($declared[$param]['connectable'])) {
          $gaps[] = sprintf('%s: "%s" is declared but not connectable', $args['id'], $param);
        }
      }
    }

    $this->assertGreaterThan(0, $checked);
    $this->assertSame([], $gaps, "FlowDrop silently drops these tool arguments. Declare each one (connectable: true) in the node type's `parameters` map in config/sync, then `drush cim` the single file.");
  }

}
