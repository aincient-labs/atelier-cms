<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Traits;

use Drupal\Core\Config\ConfigImporter;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Config\StorageComparer;
use Drupal\Core\Config\StorageCopyTrait;

/**
 * Imports a release's configuration as an update does.
 */
trait UpdateImportTrait {

  use StorageCopyTrait;

  private MemoryStorage $shipped;

  private function shipWhatIsThere(): void {
    $this->shipped = new MemoryStorage();
    self::replaceStorageContents($this->container->get('config.storage'), $this->shipped);
  }

  private function shipWithout(string $module): void {
    $extension = $this->shipped->read('core.extension');
    unset($extension['module'][$module]);
    $this->shipped->write('core.extension', $extension);
    foreach ($this->shipped->listAll("$module.") as $name) {
      $this->shipped->delete($name);
    }
  }

  /**
   * As `drush config:import` does it: transformed, compared, imported.
   */
  private function update(): void {
    $comparer = new StorageComparer($this->container->get('config.import_transformer')->transform($this->shipped), $this->container->get('config.storage'));
    $importer = new ConfigImporter(
      $comparer->createChangelist(),
      $this->container->get('event_dispatcher'),
      $this->container->get('config.manager'),
      $this->container->get('lock'),
      $this->container->get('config.typed'),
      $this->container->get('module_handler'),
      $this->container->get('module_installer'),
      $this->container->get('theme_handler'),
      $this->container->get('string_translation'),
      $this->container->get('extension.list.module'),
      $this->container->get('extension.list.theme'),
    );
    $importer->import();
    $this->assertSame([], $importer->getErrors());
    $this->container = \Drupal::getContainer();
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
  }

}
