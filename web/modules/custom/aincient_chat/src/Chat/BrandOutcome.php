<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

/**
 * What became of a brand turn, said by code.
 *
 * The brand assistant writes its reply before its changes are applied, on
 * purpose (seeing the result made it try again and again). So where something
 * did not get into the draft, its reply claims what is not true: this one
 * takes its place.
 */
final class BrandOutcome {

  /**
   * The reply to show instead, or NULL when everything went in.
   *
   * @param array<int, array{widget: string, payload: array}> $widgets
   *   The cards of the turn.
   */
  public static function reply(array $widgets): ?string {
    $written = NULL;
    foreach ($widgets as $widget) {
      if (($widget['widget'] ?? '') === 'brand_preview' && is_array($widget['payload']['written'] ?? NULL)) {
        $written = $widget['payload']['written'];
      }
    }
    if ($written === NULL) {
      return NULL;
    }
    $changed = self::labels($written['changes'] ?? []);
    $refused = self::labels(array_column(is_array($written['refused'] ?? NULL) ? $written['refused'] : [], 'label'));
    $kept = self::labels($written['kept'] ?? []);
    $stopped = !empty($written['stopped']);
    if (!$stopped && $refused === [] && $kept === []) {
      return NULL;
    }
    if ($changed === []) {
      return 'Nothing was changed. The card above says why.';
    }
    $left = array_values(array_unique([...$refused, ...$kept]));
    return sprintf('Changed in the draft: %s. %s The card above says why.',
      implode(', ', $changed),
      $left === [] ? 'The rest was not changed.' : sprintf('Not changed: %s.', implode(', ', $left)),
    );
  }

  /**
   * @return list<string>
   */
  private static function labels(mixed $labels): array {
    return array_values(array_unique(array_filter(is_array($labels) ? $labels : [], 'is_string')));
  }

}
