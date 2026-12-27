<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * Documents as `path → value`, the diff of two of them, and applying a diff.
 *
 * docs/shared-drafts.md. An object recurses by key. A list whose items
 * are all objects with a unique, non-empty string `id` is KEYED: each item is
 * the segment `@<id>` and the order is its own value at `#`, so a reorder
 * never shifts the path of a value. Any other list is one value.
 *
 * A change is `['p' => path, 'b' => before, 'a' => after]`; `b` is left out
 * when the path did not exist before, `a` when it no longer exists.
 */
final class WorkingCopyPatch {

  public const ORDER = '#';

  /**
   * Flatten a document to `path → leaf value`.
   *
   * @return array<string, mixed>
   */
  public static function flatten(array $document): array {
    $out = [];
    self::walk($document, '', $out);
    return $out;
  }

  /**
   * Rebuild a document from a flat map ({@see flatten}'s inverse).
   */
  public static function unflatten(array $flat): array {
    $entries = [];
    foreach ($flat as $path => $value) {
      $entries[] = [self::split((string) $path), $value];
    }
    $built = self::build($entries);
    return is_array($built) ? $built : [];
  }

  /**
   * The changes that turn $before into $after.
   *
   * @return list<array{p: string, b?: mixed, a?: mixed}>
   */
  public static function diff(array $before, array $after): array {
    $b = self::flatten($before);
    $a = self::flatten($after);
    $changes = [];
    foreach ($b as $path => $value) {
      $path = (string) $path;
      if (!array_key_exists($path, $a)) {
        $changes[] = ['p' => $path, 'b' => $value];
      }
      elseif (!self::same($value, $a[$path])) {
        $changes[] = ['p' => $path, 'b' => $value, 'a' => $a[$path]];
      }
    }
    foreach ($a as $path => $value) {
      if (!array_key_exists($path, $b)) {
        $changes[] = ['p' => (string) $path, 'a' => $value];
      }
    }
    return $changes;
  }

  /**
   * Apply changes forward (to their `a` side).
   */
  public static function apply(array $document, array $changes): array {
    $flat = self::flatten($document);
    foreach ($changes as $change) {
      self::put($flat, (string) $change['p'], array_key_exists('a', $change), $change['a'] ?? NULL);
    }
    return self::unflatten($flat);
  }

  /**
   * Undo $changes where each path still holds what they wrote.
   *
   * @return array{document: array, conflicts: list<string>}
   *   The conflicting paths; when there is any, the document is unchanged.
   */
  public static function invert(array $document, array $changes): array {
    $flat = self::flatten($document);
    $conflicts = [];
    foreach ($changes as $change) {
      $path = (string) $change['p'];
      $wrote = array_key_exists('a', $change);
      $has = array_key_exists($path, $flat);
      if ($has !== $wrote || ($has && !self::same($flat[$path], $change['a']))) {
        $conflicts[] = $path;
      }
    }
    if ($conflicts !== []) {
      return ['document' => $document, 'conflicts' => $conflicts];
    }
    foreach ($changes as $change) {
      self::put($flat, (string) $change['p'], array_key_exists('b', $change), $change['b'] ?? NULL);
    }
    return ['document' => self::unflatten($flat), 'conflicts' => []];
  }

  /**
   * Encode one key as a path segment.
   */
  public static function segment(string $key): string {
    $s = str_replace(['~', '/'], ['~0', '~1'], $key);
    if (str_starts_with($s, '@')) {
      return '~2' . substr($s, 1);
    }
    if (str_starts_with($s, '#')) {
      return '~3' . substr($s, 1);
    }
    return $s;
  }

  /**
   * Decode one plain path segment back to its key.
   */
  public static function key(string $segment): string {
    if (str_starts_with($segment, '~2')) {
      $segment = '@' . substr($segment, 2);
    }
    elseif (str_starts_with($segment, '~3')) {
      $segment = '#' . substr($segment, 2);
    }
    return str_replace(['~1', '~0'], ['/', '~'], $segment);
  }

  /**
   * TRUE when two leaf values are the same JSON value: the order of keys has no
   * meaning. The browser's `sameValue` (draft-ops.ts) is the same rule, both are
   * held to `same-value-examples.json`.
   */
  public static function same(mixed $a, mixed $b): bool {
    return json_encode(self::sorted($a)) === json_encode(self::sorted($b));
  }

  private static function sorted(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if (!array_is_list($value)) {
      ksort($value, SORT_STRING);
    }
    return array_map(self::sorted(...), $value);
  }

  /**
   * The ids of a keyed list, or NULL when $value is not one.
   *
   * @return list<string>|null
   */
  private static function keyedIds(mixed $value): ?array {
    if (!is_array($value) || $value === [] || !array_is_list($value)) {
      return NULL;
    }
    // The ids are kept in a list, never read back from array keys: PHP turns
    // an all-digit key ("40213377") into an int.
    $ids = [];
    $seen = [];
    foreach ($value as $item) {
      $id = is_array($item) ? ($item['id'] ?? NULL) : NULL;
      if (!is_string($id) || $id === '' || isset($seen[$id])) {
        return NULL;
      }
      $seen[$id] = TRUE;
      $ids[] = $id;
    }
    return $ids;
  }

  private static function walk(mixed $value, string $prefix, array &$out): void {
    $join = static fn(string $seg): string => $prefix === '' ? $seg : $prefix . '/' . $seg;
    if (!is_array($value) || $value === []) {
      $out[$prefix] = $value;
      return;
    }
    $ids = self::keyedIds($value);
    if ($ids !== NULL) {
      $out[$join(self::ORDER)] = $ids;
      foreach ($value as $item) {
        self::walk($item, $join('@' . str_replace(['~', '/'], ['~0', '~1'], $item['id'])), $out);
      }
      return;
    }
    if (array_is_list($value)) {
      $out[$prefix] = $value;
      return;
    }
    foreach ($value as $key => $child) {
      self::walk($child, $join(self::segment((string) $key)), $out);
    }
  }

  /**
   * @return list<string>
   */
  private static function split(string $path): array {
    return $path === '' ? [] : explode('/', $path);
  }

  private static function build(array $entries): mixed {
    if (count($entries) === 1 && $entries[0][0] === []) {
      return $entries[0][1];
    }
    $groups = [];
    foreach ($entries as [$segments, $value]) {
      if ($segments === []) {
        // A leaf and a branch at one path: the branch wins (put() avoids it).
        continue;
      }
      $first = array_shift($segments);
      $groups[$first][] = [$segments, $value];
    }
    if (isset($groups[self::ORDER])) {
      $order = self::build($groups[self::ORDER]);
      unset($groups[self::ORDER]);
      $list = [];
      foreach (is_array($order) ? $order : [] as $id) {
        $seg = '@' . str_replace(['~', '/'], ['~0', '~1'], (string) $id);
        if (isset($groups[$seg])) {
          $list[] = self::build($groups[$seg]);
          unset($groups[$seg]);
        }
      }
      // Items no order names are kept at the end rather than dropped.
      foreach ($groups as $seg => $group) {
        if (str_starts_with((string) $seg, '@')) {
          $list[] = self::build($group);
        }
      }
      return $list;
    }
    $out = [];
    foreach ($groups as $seg => $group) {
      $out[self::key((string) $seg)] = self::build($group);
    }
    return $out;
  }

  /**
   * Set or remove one path in a flat map, keeping leaves and branches apart.
   */
  private static function put(array &$flat, string $path, bool $exists, mixed $value): void {
    if ($exists) {
      // A value at $path replaces anything below it and any leaf above it.
      foreach (array_keys($flat) as $other) {
        $other = (string) $other;
        if (str_starts_with($other, $path . '/') || ($other !== '' && str_starts_with($path, $other . '/'))) {
          unset($flat[$other]);
        }
      }
      $flat[$path] = $value;
    }
    else {
      unset($flat[$path]);
    }
  }

}
