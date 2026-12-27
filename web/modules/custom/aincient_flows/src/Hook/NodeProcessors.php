<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Hook;

use Drupal\aincient_flows\FlowDrop\TolerantJsonToData;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Our versions of FlowDrop's own nodes.
 */
final class NodeProcessors {

  #[Hook('flowdrop_node_processor_info_alter')]
  public function alter(array &$definitions): void {
    foreach ($definitions as $id => &$definition) {
      if ($id === 'json_to_data' || str_ends_with((string) $id, ':json_to_data')) {
        if (is_array($definition)) {
          $definition['class'] = TolerantJsonToData::class;
        }
        else {
          $definition->setClass(TolerantJsonToData::class);
        }
      }
    }
  }

}
