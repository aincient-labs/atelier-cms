<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * Three-way merge of a working copy onto a moved base
 * ("fits with the newer changes?", docs/shared-drafts.md).
 *
 * Inputs are whole documents: the old base, the working copy (old base +
 * "mine") and the new base (old base + "theirs"). The result is the list of the
 * working copy's changes to apply on the new base, plus conflicts. The new base
 * always keeps its value; a conflict lists the working copy's, so nothing is
 * lost.
 *
 * Keyed items (list items with an `id`, see {@see WorkingCopyPatch}) merge as
 * units, because a half-removed item is not an item:
 * - one side removed an item the other changed inside: the item is kept as
 *   the new base has it, or stays removed if the new base removed it; the
 *   working copy's side is listed as one conflict at the item's path;
 * - each list's order merges by item: the new base's order, minus what the
 *   working copy removed, plus what the working copy added (after the item it
 *   followed). When only the working copy reordered the items both sides kept,
 *   the working copy's order stands and the new base's additions keep their
 *   place. A working copy's reorder of items the new base also reordered
 *   differently is a conflict.
 * Other values merge leaf by leaf; a leaf both sides changed differently, or
 * changed inside an object the other side removed, is a conflict.
 *
 * Two things only the kind of document knows, so it says them
 * ({@see WorkingCopyContentInterface}): which values are long texts, which merge
 * by paragraph ({@see WorkingCopyText}), and which value another one is written
 * for: once the new base has something else there, the change is a conflict.
 *
 * The console follows the same rules (`draft-ops.ts`, `rebase()`); both are held
 * to `tests/fixtures/merge-examples.json`.
 */
final class WorkingCopyMerge {

  /**
   * @return array{0: list<array{p: string, b?: mixed, a?: mixed}>, 1: list<array{p: string, mine?: mixed, theirs?: mixed}>}
   *   The changes and the conflicts. A long text can be in both: what fits goes
   *   in, and `mine` holds the paragraphs that did not.
   */
  public static function merge(array $old, array $copy, array $theirs, ?WorkingCopyContentInterface $kind = NULL): array {
    $o = WorkingCopyPatch::flatten($old);
    $d = WorkingCopyPatch::flatten($copy);
    $t = WorkingCopyPatch::flatten($theirs);
    // An empty list is one leaf (`x => []`), a keyed list an order and items
    // (`x/#`, `x/@id/…`). Where any side has `x` keyed, an empty `x` on
    // another side is the empty keyed list (`x/# => []`), so emptying or
    // filling a list merges as items and order, never as a leaf clashing
    // with everything under it. `x/# => []` rebuilds as [], and writing
    // `x/#` drops a leaf `x` (WorkingCopyPatch::put), so the patch applies
    // as is.
    $keyed = [];
    foreach ([$o, $d, $t] as $flat) {
      foreach (array_keys($flat) as $path) {
        $path = (string) $path;
        if (str_ends_with($path, '/' . WorkingCopyPatch::ORDER)) {
          $keyed[substr($path, 0, -2)] = TRUE;
        }
      }
    }
    foreach ([&$o, &$d, &$t] as &$flat) {
      foreach (array_keys($keyed) as $list) {
        if (array_key_exists($list, $flat) && $flat[$list] === []) {
          unset($flat[$list]);
          $flat[$list . '/' . WorkingCopyPatch::ORDER] = [];
        }
      }
    }
    unset($flat);
    // A path one side holds as a keyed list and another as an object: the
    // two cannot be rebuilt as one (the list would drop the object's keys),
    // so the working copy's changes under it are one conflict.
    $mixed = [];
    foreach (array_keys($keyed) as $list) {
      foreach ([$o, $d, $t] as $flat) {
        foreach (array_keys($flat) as $path) {
          $path = (string) $path;
          if (str_starts_with($path, $list . '/')) {
            $seg = explode('/', substr($path, strlen($list) + 1), 2)[0];
            if ($seg !== WorkingCopyPatch::ORDER && !str_starts_with($seg, '@')) {
              $mixed[$list] = TRUE;
            }
          }
        }
      }
    }
    $mine = self::byPath(self::diffFlat($o, $d));
    $their = self::byPath(self::diffFlat($o, $t));

    $oldItems = self::items($o);
    $copyItems = self::items($d);
    $theirItems = self::items($t);
    $conflicts = [];
    // Items whose working-copy-side changes are not applied, and items the
    // working copy removed that must stay (the new base changed inside them).
    $skip = [];
    $restore = [];
    foreach ($oldItems as $item => $_) {
      $mineRemoved = !isset($copyItems[$item]);
      $theirRemoved = !isset($theirItems[$item]);
      if ($mineRemoved && !$theirRemoved && self::touches($their, $item)) {
        $skip[$item] = TRUE;
        $restore[$item] = TRUE;
        $conflicts[] = ['p' => $item];
      }
      elseif (!$mineRemoved && $theirRemoved && self::touches($mine, $item)) {
        $skip[$item] = TRUE;
        $conflicts[] = ['p' => $item, 'mine' => self::subtree($d, $item)];
      }
    }

    // The new base dropped a keyed list (its prop unset, or an object above
    // it removed) while the working copy adds or changes items in it: kept
    // without the order, the items would rebuild as an object keyed `@id`.
    // One conflict; a working copy that only removed or reordered is fine.
    foreach ($their as $tp => $tc) {
      $tp = (string) $tp;
      if (!str_ends_with($tp, '/' . WorkingCopyPatch::ORDER) || array_key_exists('a', $tc)) {
        continue;
      }
      $list = substr($tp, 0, -2);
      if (isset($skip[$list]) || self::under($list, $skip)) {
        continue;
      }
      foreach ($mine as $p => $m) {
        $p = (string) $p;
        if ($p !== $tp && str_starts_with($p, $list . '/') && array_key_exists('a', $m)) {
          $skip[$list] = TRUE;
          $conflicts[] = ['p' => $list];
          break;
        }
      }
    }
    foreach (array_keys($mixed) as $list) {
      // Only when the new base changed it too: a shape change on one side
      // alone merges like any other change.
      if (self::touches($mine, $list) && (self::touches($their, $list) || isset($their[$list]))) {
        $skip[$list] = TRUE;
        $conflicts[] = ['p' => $list];
      }
    }

    $keep = [];
    foreach ($mine as $p => $m) {
      if (self::under($p, $skip) || self::under($p, $restore)) {
        continue;
      }
      // Written for something the new base replaced.
      $for = $kind?->writtenFor((string) $p);
      if ($for !== NULL && isset($their[$for]['b'], $their[$for]['a']) && !WorkingCopyPatch::same($their[$for]['a'], $d[$for] ?? NULL) && !(isset($their[$p]) && self::sameChange($m, $their[$p]))) {
        $conflicts[] = ['p' => $p] + (array_key_exists('a', $m) ? ['mine' => $m['a']] : []) + (array_key_exists('a', $their[$p] ?? []) ? ['theirs' => $their[$p]['a']] : []);
        continue;
      }
      if (self::isOrder($p)) {
        [$change, $conflict] = self::mergeOrder($p, $m, $their[$p] ?? NULL, $restore, $skip);
        if ($change !== NULL) {
          $keep[] = $change;
        }
        if ($conflict !== NULL) {
          $conflicts[] = $conflict;
        }
        continue;
      }
      $clash = NULL;
      if (isset($their[$p])) {
        if (self::sameChange($m, $their[$p])) {
          continue;
        }
        $clash = $their[$p];
        [$was, $my, $new] = [$clash['b'] ?? NULL, $m['a'] ?? NULL, $clash['a'] ?? NULL];
        $text = is_string($was) && is_string($my) && is_string($new) && $kind?->isLongText((string) $p) ? WorkingCopyText::merge($was, $my, $new) : NULL;
        if ($text !== NULL) {
          if ($text['text'] !== $new) {
            $keep[] = ['p' => $p, 'b' => $new, 'a' => $text['text']];
          }
          if ($text['clashes'] !== []) {
            $conflicts[] = ['p' => $p, 'mine' => implode("\n\n", array_filter($text['clashes'], static fn(string $s): bool => $s !== '')), 'theirs' => $new];
          }
          continue;
        }
      }
      else {
        foreach ($their as $tp => $tc) {
          $tp = (string) $tp;
          // An empty object is one value at its own path: the new base
          // filling it (its empty value gone, values below it) is no clash
          // with what the working copy adds inside it. Only when the new
          // base really filled it, as an object (lists are keyed above).
          if (($tc['b'] ?? NULL) === [] && !array_key_exists('a', $tc) && str_starts_with($p, $tp . '/') && self::filledAsObject($t, $tp)) {
            continue;
          }
          if (!self::isOrder($tp) && (str_starts_with($tp, $p . '/') || str_starts_with($p, $tp . '/'))) {
            $clash = $tc;
            break;
          }
        }
      }
      if ($clash === NULL) {
        $keep[] = $m;
        continue;
      }
      $conflict = ['p' => $p];
      if (array_key_exists('a', $m)) {
        $conflict['mine'] = $m['a'];
      }
      if ($clash['p'] === $p && array_key_exists('a', $clash)) {
        $conflict['theirs'] = $clash['a'];
      }
      $conflicts[] = $conflict;
    }
    return [$keep, $conflicts];
  }

  /**
   * Whether $flat holds values below $path and $path is no keyed list there.
   */
  private static function filledAsObject(array $flat, string $path): bool {
    if (array_key_exists($path . '/' . WorkingCopyPatch::ORDER, $flat)) {
      return FALSE;
    }
    foreach (array_keys($flat) as $other) {
      if (str_starts_with((string) $other, $path . '/')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@see WorkingCopyPatch::diff()} on flat maps.
   *
   * @return list<array{p: string, b?: mixed, a?: mixed}>
   */
  private static function diffFlat(array $b, array $a): array {
    $changes = [];
    foreach ($b as $path => $value) {
      $path = (string) $path;
      if (!array_key_exists($path, $a)) {
        $changes[] = ['p' => $path, 'b' => $value];
      }
      elseif (!WorkingCopyPatch::same($value, $a[$path])) {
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
   * Merge one list's order.
   *
   * @return array{0: ?array, 1: ?array}
   *   The change to apply on the new base (or NULL), and a conflict (or NULL).
   */
  private static function mergeOrder(string $p, array $mine, ?array $their, array $restore, array $skip): array {
    if (!array_key_exists('a', $mine)) {
      if ($their === NULL) {
        // The working copy dropped the whole list (its container went):
        // the order leaf goes too, or the removed item would come back as
        // an empty ghost holding `[]`.
        return [$mine, NULL];
      }
      if (array_key_exists('a', $their)) {
        // Dropped here, reordered or changed in the new base: one conflict.
        return [NULL, ['p' => substr($p, 0, -2)]];
      }
      // Both dropped it.
      return [NULL, NULL];
    }
    $old = is_array($mine['b'] ?? NULL) ? $mine['b'] : [];
    $copy = is_array($mine['a'] ?? NULL) ? $mine['a'] : [];
    $base = $their === NULL ? $old : (is_array($their['a'] ?? NULL) ? $their['a'] : []);
    if ($their !== NULL && !array_key_exists('a', $their)) {
      // The new base removed the whole list (its parent went): nothing to
      // order; the parent's own merge decided.
      return [NULL, NULL];
    }
    $list = substr($p, 0, -1);
    $removed = array_values(array_filter(
      array_diff($old, $copy),
      static fn(string $id): bool => !isset($restore[$list . '@' . self::seg($id)]),
    ));
    $added = array_values(array_filter(
      array_diff($copy, $old),
      static fn(string $id): bool => !isset($skip[$list . '@' . self::seg($id)]),
    ));
    $conflict = NULL;
    if ($their === NULL) {
      // Only the working copy changed this list's order: take it, putting back
      // what must stay after the nearest item that preceded it in the old
      // order.
      $merged = array_values($copy);
      foreach ($old as $i => $id) {
        if (!in_array($id, $merged, TRUE) && !in_array($id, $removed, TRUE)) {
          $merged = self::insertAfter($merged, $id, self::preceding($old, $i, $merged));
        }
      }
    }
    else {
      $common = array_values(array_intersect($old, $copy, $base));
      $mineOrder = array_values(array_intersect($copy, $common));
      $baseOrder = array_values(array_intersect($base, $common));
      $mineMoved = $mineOrder !== $common;
      $baseMoved = $baseOrder !== $common;
      if ($mineMoved && !$baseMoved) {
        // Only the working copy reordered the items both sides kept: its order
        // stands. What the new base added (or must keep) goes after the item
        // it followed there, or at the end when nothing kept follows it.
        $merged = $mineOrder;
        foreach ($base as $i => $id) {
          if (in_array($id, $merged, TRUE) || in_array($id, $removed, TRUE)) {
            continue;
          }
          $merged = self::following($base, $i, $merged)
            ? self::insertAfter($merged, $id, self::preceding($base, $i, $merged))
            : [...$merged, $id];
        }
      }
      else {
        $merged = array_values(array_diff($base, $removed));
        if ($mineMoved && $mineOrder !== $baseOrder) {
          $conflict = ['p' => $p, 'mine' => $copy, 'theirs' => $base];
        }
      }
      foreach ($added as $id) {
        if (!in_array($id, $merged, TRUE)) {
          $merged = self::insertAfter($merged, $id, self::preceding($copy, (int) array_search($id, $copy, TRUE), $merged));
        }
      }
    }
    if ($merged === $base) {
      return [NULL, $conflict];
    }
    return [['p' => $p, 'b' => $base, 'a' => $merged], $conflict];
  }

  /**
   * Every keyed item path in a flat document (`sections/@a`, nested too).
   *
   * @return array<string, true>
   */
  private static function items(array $flat): array {
    $items = [];
    foreach (array_keys($flat) as $path) {
      $segments = explode('/', (string) $path);
      $prefix = '';
      foreach ($segments as $segment) {
        $prefix = $prefix === '' ? $segment : $prefix . '/' . $segment;
        if (str_starts_with($segment, '@')) {
          $items[$prefix] = TRUE;
        }
      }
    }
    return $items;
  }

  private static function touches(array $changes, string $item): bool {
    foreach (array_keys($changes) as $p) {
      if (str_starts_with((string) $p, $item . '/')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * @param array<string, true> $items
   */
  private static function under(string $p, array $items): bool {
    foreach (array_keys($items) as $item) {
      if (str_starts_with($p, $item . '/')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The item at $item, rebuilt from a flat map (the working copy's).
   */
  public static function subtree(array $flat, string $item): mixed {
    $sub = [];
    foreach ($flat as $path => $value) {
      if (str_starts_with((string) $path, $item . '/')) {
        $sub[substr((string) $path, strlen($item) + 1)] = $value;
      }
    }
    return WorkingCopyPatch::unflatten($sub);
  }

  private static function isOrder(string $p): bool {
    return $p === WorkingCopyPatch::ORDER || str_ends_with($p, '/' . WorkingCopyPatch::ORDER);
  }

  private static function sameChange(array $m, array $t): bool {
    return array_key_exists('a', $m) === array_key_exists('a', $t)
      && (!array_key_exists('a', $m) || WorkingCopyPatch::same($m['a'], $t['a']));
  }

  /**
   * The nearest item before position $at in $order that $in holds.
   */
  private static function preceding(array $order, int $at, array $in): ?string {
    for ($i = $at - 1; $i >= 0; $i--) {
      if (in_array($order[$i], $in, TRUE)) {
        return $order[$i];
      }
    }
    return NULL;
  }

  /**
   * TRUE when an item after position $at in $order is in $in.
   */
  private static function following(array $order, int $at, array $in): bool {
    for ($i = $at + 1, $n = count($order); $i < $n; $i++) {
      if (in_array($order[$i], $in, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private static function insertAfter(array $list, string $id, ?string $after): array {
    $at = $after === NULL ? FALSE : array_search($after, $list, TRUE);
    array_splice($list, $at === FALSE ? 0 : $at + 1, 0, [$id]);
    return $list;
  }

  private static function seg(string $id): string {
    return str_replace(['~', '/'], ['~0', '~1'], $id);
  }

  /**
   * @return array<string, array>
   */
  private static function byPath(array $changes): array {
    $out = [];
    foreach ($changes as $c) {
      $out[(string) $c['p']] = $c;
    }
    return $out;
  }

}
