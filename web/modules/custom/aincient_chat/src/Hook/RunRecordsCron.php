<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Hook;

use Drupal\aincient_chat\Chat\RunRecords;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Deletes the records of assistant runs the owner no longer wants to keep.
 */
final class RunRecordsCron {

  public function __construct(private readonly RunRecords $records) {}

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->records->clean();
  }

}
