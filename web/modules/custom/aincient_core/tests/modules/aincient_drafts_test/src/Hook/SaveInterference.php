<?php

declare(strict_types=1);

namespace Drupal\aincient_drafts_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\node\NodeInterface;

/**
 * TEST ONLY: changes a page just before its save is judged: ordered first, so
 * it runs before the guard's own presave hook.
 */
final class SaveInterference {

  public static ?\Closure $do = NULL;

  #[Hook('node_presave', order: Order::First)]
  public function nodePresave(NodeInterface $node): void {
    if (self::$do !== NULL) {
      (self::$do)($node);
    }
  }

}
