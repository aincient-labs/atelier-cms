<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Catalog;

use Aincient\PageModel\Catalog\EffectiveCatalog;
use Aincient\PageModel\ComponentId;

/**
 * The admitted components of a site with their providers, sorted — the data
 * behind `drush atelier:components` (the Manager reads it to warn about a
 * same-name pair before it pulls an image, D-05).
 */
final class ComponentList {

  /**
   * @return list<array{id: string, provider: string, name: string}>
   *   Every component the admission gate admitted, across all tiers, the
   *   hidden one of a same-name pair included. Virtual components (no SDC
   *   provider, e.g. `block`) are not listed.
   */
  public static function from(EffectiveCatalog $discovered): array {
    $ids = $discovered->hiddenIds();
    $names = array_merge($discovered->placeableNames(), $discovered->chrome(), $discovered->contentAtoms());
    foreach ($names as $name) {
      $id = $discovered->pluginId($name);
      if ($id !== NULL) {
        $ids[] = $id;
      }
    }
    $ids = array_values(array_unique($ids));
    sort($ids, SORT_STRING);
    return array_map(static fn(string $id): array => [
      'id' => $id,
      'provider' => strstr($id, ':', TRUE),
      'name' => ComponentId::short($id),
    ], $ids);
  }

}
