<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\WorkingCopy\WorkingCopyMerge;
use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Every pair of 70 single edits on a page-shaped document, merged both
 * ways round (tests/fixtures/merge_pairs.php; review round R1.8).
 *
 * For each pair that merges without a conflict: the result rebuilds to a
 * well-shaped document (no `@id` or `#` object keys, every order naming
 * exactly the items present), no side's change is lost, nothing neither side
 * touched changes, and two different changes to one value, or two different
 * reorders of one list, are never merged silently.
 */
#[CoversClass(WorkingCopyMerge::class)]
#[Group('aincient_core')]
final class WorkingCopyMergePairsTest extends TestCase {

  public function testEveryPairMergesSoundlyOrConflicts(): void {
    [$base, $ops] = self::fixture();
    $old = self::values($base);
    $issues = [];
    $pairs = 0;
    $conflicted = 0;
    foreach ($ops as $mineName => $mineOp) {
      foreach ($ops as $theirName => $theirOp) {
        $mine = $mineOp($base);
        $theirs = $theirOp($base);
        if ($mine === $base || $theirs === $base) {
          continue;
        }
        $pairs++;
        [$patch, $conflicts] = WorkingCopyMerge::merge($base, $mine, $theirs);
        if ($conflicts !== []) {
          $conflicted++;
          continue;
        }
        $result = WorkingCopyPatch::apply($theirs, $patch);
        foreach (self::check($base, $old, $mine, $theirs, $result) as $problem) {
          $issues[] = "[$mineName] onto [$theirName]: $problem";
        }
      }
    }
    $this->assertSame(4900, $pairs);
    // Pinned (R1.9): a merge that refuses more than it must would pass every
    // check above. A change here needs a reason (a new conflict rule, or a
    // false conflict fixed).
    $this->assertSame(424, $conflicted, 'Conflicts among the pairs.');
    $this->assertSame([], array_slice($issues, 0, 20), count($issues) . ' pair(s) merged wrongly.');
  }

  /**
   * @return list<string>
   */
  private static function check(array $base, array $old, array $mine, array $theirs, array $result): array {
    $problems = self::shape($result);
    $d = self::values($mine);
    $t = self::values($theirs);
    $r = self::values($result);
    $show = static fn(mixed $v): string => (string) json_encode($v);
    foreach (array_unique([...array_keys($old), ...array_keys($d), ...array_keys($t), ...array_keys($r)]) as $p) {
      $p = (string) $p;
      [$ov, $dv, $tv, $rv] = [$old[$p] ?? '<none>', $d[$p] ?? '<none>', $t[$p] ?? '<none>', $r[$p] ?? '<none>'];
      $mineChanged = $show($dv) !== $show($ov);
      $theirChanged = $show($tv) !== $show($ov);
      if ($mineChanged && $theirChanged && $show($dv) !== $show($tv)) {
        $problems[] = "both changed $p differently, no conflict";
      }
      elseif ($mineChanged && $show($rv) !== $show($dv)) {
        $problems[] = "mine lost at $p: " . $show($dv) . ' became ' . $show($rv);
      }
      elseif ($theirChanged && !$mineChanged && $show($rv) !== $show($tv)) {
        $problems[] = "theirs lost at $p: " . $show($tv) . ' became ' . $show($rv);
      }
      elseif (!$mineChanged && !$theirChanged && $show($rv) !== $show($ov)) {
        $problems[] = "untouched $p changed to " . $show($rv);
      }
    }
    [$oo, $do, $to, $ro] = [self::orders($base), self::orders($mine), self::orders($theirs), self::orders($result)];
    $flat = array_map('strval', array_keys(WorkingCopyPatch::flatten($result)));
    foreach ($ro as $list => $ids) {
      $present = [];
      foreach ($flat as $p) {
        if (str_starts_with($p, $list . '/@')) {
          $present[explode('/', substr($p, strlen($list) + 2))[0]] = TRUE;
        }
      }
      if (count($ids) !== count($present)) {
        $problems[] = "order and items differ at $list";
      }
      $before = $oo[$list] ?? [];
      $theirList = $to[$list] ?? $before;
      $mineList = $do[$list] ?? $before;
      $common = array_values(array_intersect($before, $theirList, $mineList, $ids));
      $kept = array_values(array_intersect($ids, $common));
      $theirKept = array_values(array_intersect($theirList, $common));
      $mineKept = array_values(array_intersect($mineList, $common));
      $oldKept = array_values(array_intersect($before, $common));
      if ($kept !== $theirKept && $kept !== $mineKept) {
        $problems[] = "order at $list is neither side's";
      }
      if ($theirKept !== $oldKept && $mineKept !== $oldKept && $theirKept !== $mineKept) {
        $problems[] = "both reordered $list differently, no conflict";
      }
    }
    return $problems;
  }

  /**
   * Object keys that only a mis-merged flat map produces.
   *
   * @return list<string>
   */
  private static function shape(mixed $value, string $at = ''): array {
    $bad = [];
    if (!is_array($value)) {
      return $bad;
    }
    foreach ($value as $key => $child) {
      if (is_string($key) && (str_starts_with($key, '@') || $key === '#')) {
        $bad[] = "object key $at/$key";
      }
      $bad = [...$bad, ...self::shape($child, "$at/$key")];
    }
    return $bad;
  }

  /**
   * Leaf values by path, without empty containers and orders (checked on
   * their own).
   */
  private static function values(array $document): array {
    $out = [];
    foreach (WorkingCopyPatch::flatten($document) as $p => $v) {
      $p = (string) $p;
      if ($v !== [] && $p !== WorkingCopyPatch::ORDER && !str_ends_with($p, '/' . WorkingCopyPatch::ORDER)) {
        $out[$p] = $v;
      }
    }
    return $out;
  }

  /**
   * @return array<string, list<string>>
   */
  private static function orders(array $document): array {
    $out = [];
    foreach (WorkingCopyPatch::flatten($document) as $p => $v) {
      $p = (string) $p;
      if (str_ends_with($p, '/' . WorkingCopyPatch::ORDER)) {
        $out[substr($p, 0, -2)] = $v;
      }
    }
    return $out;
  }

  /**
   * @return array{0: array, 1: array<string, \Closure>}
   */
  private static function fixture(): array {
    static $fixture = NULL;
    return $fixture ??= require __DIR__ . '/../../fixtures/merge_pairs.php';
  }

}
