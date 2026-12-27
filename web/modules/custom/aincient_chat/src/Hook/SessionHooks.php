<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Hook;

use Drupal\aincient_chat\Chat\SessionThreadStore;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Guards the console's part of a FlowDrop session.
 */
final class SessionHooks {

  /**
   * Implements hook_ENTITY_TYPE_presave() for flowdrop_session.
   */
  #[Hook('flowdrop_session_presave')]
  public function presave(FlowDropSessionInterface $session): void {
    SessionThreadStore::keepConsoleKeys($session);
  }

}
