<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Hook;

use Drupal\aincient_core\Install\Requirements\AincientCoreRequirements;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\MissingDependencyException;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Says so when the site does not run on PostgreSQL.
 */
final class DatabaseRequirement {

  public function __construct(private readonly Connection $database) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    return AincientCoreRequirements::database($this->database->databaseType());
  }

  /**
   * Implements hook_module_preinstall().
   *
   * Drush and recipes never ask for install requirements. This is the first
   * code of ours that runs, and core has listed the module as installed by
   * then: the site is not usable, and its status report says why.
   */
  #[Hook('module_preinstall')]
  public function modulePreinstall(string $module): void {
    $missing = $module === 'aincient_core' ? AincientCoreRequirements::database($this->database->databaseType()) : [];
    if ($missing !== []) {
      throw new MissingDependencyException((string) $missing['aincient_core_database']['description']);
    }
  }

}
