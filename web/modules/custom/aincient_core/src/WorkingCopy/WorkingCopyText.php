<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * Three-way merge of one long text, paragraph by paragraph (0651).
 *
 * The same rule as `draft-text.ts` in the console; both are held to
 * `tests/fixtures/merge-examples.json`. A paragraph ends at an empty line.
 * Different paragraphs go together; new ones at the same place both stay,
 * theirs first. Where both sides changed one paragraph, or one changed what the
 * other removed, theirs stays and mine is a clash.
 */
final class WorkingCopyText {

  /**
   * Compared paragraph by paragraph up to this many pairs; past it the text is
   * one value again.
   */
  private const PAIRS = 1_000_000;

  /**
   * Which paragraph became which is looked at up to this many pairs of changed
   * ones; past it they go together in the order they stand in.
   */
  private const LIKENESS_PAIRS = 2_500;

  /**
   * @return array{text: string, clashes: list<string>}|null
   *   The merged text and my paragraphs that are not in it ('' for one I
   *   removed); NULL when the text cannot be taken apart.
   */
  public static function merge(string $old, string $mine, string $theirs): ?array {
    [$o] = self::split($old);
    [$m, $end] = self::split($mine);
    [$t] = self::split($theirs);
    if ($o === []) {
      return NULL;
    }
    $a = self::changes($o, $m);
    $b = self::changes($o, $t);
    if ($a === NULL || $b === NULL) {
      return NULL;
    }
    $out = [];
    $clashes = [];
    for ($i = 0; $i <= count($o); $i++) {
      $new = array_column($b['new'][$i] ?? [], 0);
      array_push($out, ...($b['new'][$i] ?? []), ...array_values(array_filter($a['new'][$i] ?? [], static fn(array $p): bool => !in_array($p[0], $new, TRUE))));
      if ($i === count($o)) {
        break;
      }
      [$was, $my, $their] = [$o[$i], $a['old'][$i], $b['old'][$i]];
      $mineSame = $my !== NULL && $my[0] === $was[0];
      $theirsSame = $their !== NULL && $their[0] === $was[0];
      $pick = $their;
      if ($theirsSame) {
        $pick = $my;
        if ($mineSame && $my[1] === $was[1]) {
          $pick = $their;
        }
      }
      elseif (!$mineSame && ($my[0] ?? NULL) !== ($their[0] ?? NULL)) {
        $clashes[] = $my[0] ?? '';
      }
      if ($pick !== NULL) {
        $out[] = $pick;
      }
    }
    $text = '';
    foreach ($out as $i => [$paragraph, $before]) {
      $text .= ($i === 0 ? '' : ($before === '' ? "\n\n" : $before)) . $paragraph;
    }
    return ['text' => $text . $end, 'clashes' => $clashes];
  }

  /**
   * The paragraphs of $old that nothing in $new stands for: not there, and not
   * changed into another one.
   *
   * @return list<string>
   */
  public static function removed(string $old, string $new): array {
    [[$o], [$n]] = [self::split($old), self::split($new)];
    $there = array_column($n, 0);
    $became = self::changes($o, $n)['old'] ?? array_fill(0, count($o), NULL);
    $gone = [];
    foreach ($o as $i => [$paragraph]) {
      if ($became[$i] === NULL && !in_array($paragraph, $there, TRUE)) {
        $gone[] = $paragraph;
      }
    }
    return $gone;
  }

  /**
   * The paragraphs of a text, each with the empty lines before it, and the
   * blank end of the text.
   *
   * @return array{0: list<array{0: string, 1: string}>, 1: string}
   */
  private static function split(string $text): array {
    $body = rtrim($text, " \t\r\n");
    $parts = $body === '' ? [] : preg_split('/(\r?\n(?:[ \t]*\r?\n)+)/', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
    $out = [];
    for ($i = 0; $i < count($parts); $i += 2) {
      $out[] = [$parts[$i], $i === 0 ? '' : $parts[$i - 1]];
    }
    return [$out, substr($text, strlen($body))];
  }

  /**
   * What became of each old paragraph (NULL: removed), and the new ones by the
   * old paragraph they stand before.
   *
   * @return array{old: list<array{0: string, 1: string}|null>, new: array<int, list<array{0: string, 1: string}>>}|null
   */
  private static function changes(array $o, array $n): ?array {
    [$from, $endO, $endN] = [0, count($o), count($n)];
    while ($from < $endO && $from < $endN && $o[$from][0] === $n[$from][0]) {
      $from++;
    }
    while ($endO > $from && $endN > $from && $o[$endO - 1][0] === $n[$endN - 1][0]) {
      $endO--;
      $endN--;
    }
    if (($endO - $from) * ($endN - $from) > self::PAIRS) {
      return NULL;
    }
    // How many paragraphs two ends have in common, from each pair on.
    $common = array_fill($from, $endO - $from + 1, array_fill($from, $endN - $from + 1, 0));
    for ($i = $endO - 1; $i >= $from; $i--) {
      for ($j = $endN - 1; $j >= $from; $j--) {
        $common[$i][$j] = $o[$i][0] === $n[$j][0] ? $common[$i + 1][$j + 1] + 1 : max($common[$i + 1][$j], $common[$i][$j + 1]);
      }
    }
    $old = array_slice($n, 0, $from);
    $new = [];
    [$i, $j] = [$from, $from];
    while ($i < $endO || $j < $endN) {
      if ($i < $endO && $j < $endN && $o[$i][0] === $n[$j][0]) {
        $old[$i++] = $n[$j++];
        continue;
      }
      // Up to the next paragraph both have: as many as there are on both sides
      // were changed, the rest was removed or is new.
      [$i0, $j0] = [$i, $j];
      while (($i < $endO || $j < $endN) && !($i < $endO && $j < $endN && $o[$i][0] === $n[$j][0])) {
        if ($j >= $endN || ($i < $endO && $common[$i + 1][$j] >= $common[$i][$j + 1])) {
          $i++;
        }
        else {
          $j++;
        }
      }
      $like = static fn(int $x, int $y): int => self::likeness($o[$i0 + $x][0], $n[$j0 + $y][0]);
      if ($i - $i0 > $j - $j0) {
        $kept = array_flip(self::partners($j - $j0, $i - $i0, static fn(int $f, int $m): int => $like($m, $f)));
        for ($k = 0; $k < $i - $i0; $k++) {
          $old[$i0 + $k] = isset($kept[$k]) ? $n[$j0 + $kept[$k]] : NULL;
        }
        continue;
      }
      $next = $j0;
      foreach (self::partners($i - $i0, $j - $j0, $like) as $k => $m) {
        if ($j0 + $m > $next) {
          $new[$i0 + $k] = array_slice($n, $next, $j0 + $m - $next);
        }
        $old[$i0 + $k] = $n[$j0 + $m];
        $next = $j0 + $m + 1;
      }
      if ($j > $next) {
        $new[$i] = array_slice($n, $next, $j - $next);
      }
    }
    return ['old' => [...$old, ...array_slice($n, $endN)], 'new' => $new];
  }

  /**
   * Which of the more ($many) paragraphs each of the fewer ($few) belongs to,
   * in order, so that most is alike; the first ones where nothing decides.
   *
   * @return list<int>
   */
  private static function partners(int $few, int $many, \Closure $like): array {
    if ($few === $many || $few * $many > self::LIKENESS_PAIRS) {
      return $few === 0 ? [] : range(0, $few - 1);
    }
    // The most that the rest can have alike, from each pair on; -1: no room.
    $best = array_fill(0, $few, array_fill(0, $many + 1, -1));
    $best[$few] = array_fill(0, $many + 1, 0);
    $taking = array_fill(0, $few, array_fill(0, $many, -1));
    for ($f = $few - 1; $f >= 0; $f--) {
      for ($m = $many - 1; $m >= 0; $m--) {
        if ($best[$f + 1][$m + 1] >= 0) {
          $taking[$f][$m] = $like($f, $m) + $best[$f + 1][$m + 1];
        }
        $best[$f][$m] = max($taking[$f][$m], $best[$f][$m + 1]);
      }
    }
    $out = [];
    for ($m = 0; count($out) < $few; $m++) {
      $f = count($out);
      if ($taking[$f][$m] >= 0 && $taking[$f][$m] === $best[$f][$m]) {
        $out[] = $m;
      }
    }
    return $out;
  }

  /**
   * How much of a paragraph is in another: what they start and end with alike,
   * and the words they share, counted in characters.
   */
  private static function likeness(string $a, string $b): int {
    [$x, $y] = [mb_str_split($a, 1, 'UTF-8'), mb_str_split($b, 1, 'UTF-8')];
    [$countX, $countY] = [count($x), count($y)];
    $most = min($countX, $countY);
    $head = 0;
    while ($head < $most && $x[$head] === $y[$head]) {
      $head++;
    }
    $tail = 0;
    while ($tail < $most - $head && $x[$countX - 1 - $tail] === $y[$countY - 1 - $tail]) {
      $tail++;
    }
    $words = static fn(string $text): array => preg_split('/[ \t\r\n]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
    $left = array_count_values($words($b));
    $shared = 0;
    foreach ($words($a) as $word) {
      if (($left[$word] ?? 0) > 0) {
        $left[$word]--;
        $shared += mb_strlen($word, 'UTF-8');
      }
    }
    return $head + $tail + $shared;
  }

}
