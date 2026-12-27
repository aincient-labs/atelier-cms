<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;

/**
 * Changes a part of a config object without taking back what another request
 * saved in it meanwhile.
 *
 * Drupal saves a config object whole, as this request read it. While a brand
 * draft is published, a save that read the brand before and writes after would
 * undo that Publish. So: lock first, then read, past the caches.
 */
final class LockedConfig {

  public function __construct(
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly CacheBackendInterface $configCache,
  ) {}

  /**
   * @template T
   *
   * @param string $name
   *   The config object.
   * @param callable(\Drupal\Core\Config\Config): T $change
   *   Changes it as it is now, and saves it.
   *
   * @return T
   *   What $change returned.
   */
  public function change(string $name, callable $change): mixed {
    $transaction = $this->database->startTransaction();
    try {
      $this->lock([$name]);
      $done = $change($this->configFactory->getEditable($name));
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $this->forget([$name]);
      throw $e;
    }
    unset($transaction);
    return $done;
  }

  /**
   * Hold these objects until the transaction ends, and read them afresh.
   *
   * @param list<string> $names
   */
  public function lock(array $names): void {
    $this->database->query('SELECT [name] FROM {config} WHERE [collection] = :c AND [name] IN (:names[]) ORDER BY [name] FOR UPDATE', [':c' => '', ':names[]' => $names])->fetchCol();
    $this->forget($names);
  }

  /**
   * Drop what this request and the config cache hold of them. Neither knows
   * when a transaction is rolled back.
   *
   * @param list<string> $names
   */
  public function forget(array $names): void {
    $this->configCache->deleteMultiple($names);
    foreach ($names as $name) {
      $this->configFactory->reset($name);
    }
  }

}
