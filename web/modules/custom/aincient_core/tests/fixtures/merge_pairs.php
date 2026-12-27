<?php

/**
 * @file
 * A page-shaped document and 70 single edits for WorkingCopyMergePairsTest
 * (review round R1.8 of plans/shared-drafts.md M1). Loaded once.
 */
declare(strict_types=1);
namespace Drupal\Tests\aincient_core\Unit\MergePairs;

$base = [
  'title' => 'T',
  'meta' => ['title' => 'M', 'description' => 'D', 'robots' => ['index', 'follow']],
  'teaser' => ['title' => 'TT', 'image' => 'media:1'],
  'tags' => ['a', 'b'],
  'sections' => [
    ['id' => 'hero', 'component' => 'hero', 'props' => ['heading' => 'H', 'sub' => 'S', 'cta' => ['label' => 'L', 'url' => '/x'], 'bg' => []]],
    ['id' => 'faq', 'component' => 'faq', 'props' => ['heading' => 'F', 'items' => [
      ['id' => 'q1', 'q' => 'Q1', 'a' => 'A1'], ['id' => 'q2', 'q' => 'Q2', 'a' => 'A2'], ['id' => 'q3', 'q' => 'Q3', 'a' => 'A3']]]],
    ['id' => 'acc', 'component' => 'accordion', 'props' => ['panels' => [
      ['id' => 'p1', 'title' => 'P1', 'children' => [['id' => 'c1', 'text' => 'C1'], ['id' => 'c2', 'text' => 'C2']]],
      ['id' => 'p2', 'title' => 'P2', 'children' => []]]]],
    ['id' => 'logos', 'component' => 'logos', 'props' => ['images' => ['media:1', 'media:2'], 'rows' => []]],
  ],
];

// Navigate: segments are keys or '@id'.
function &ref(array &$doc, array $path) {
  $cur = &$doc;
  foreach ($path as $seg) {
    if (is_string($seg) && str_starts_with($seg, '@')) {
      $id = substr($seg, 1); $found = FALSE;
      foreach ($cur as $i => &$item) { if (($item['id'] ?? NULL) === $id) { $cur = &$item; $found = TRUE; break; } }
      unset($item);
      if (!$found) { $n = NULL; return $n; }
    } else {
      if (!is_array($cur) || !array_key_exists($seg, $cur)) { $n = NULL; return $n; }
      $cur = &$cur[$seg];
    }
  }
  return $cur;
}
function setp(array $doc, array $path, $v): array { $last = array_pop($path); $p = &ref($doc, $path); if ($p === NULL) return $doc; $p[$last] = $v; return $doc; }
function unsetp(array $doc, array $path): array { $last = array_pop($path); $p = &ref($doc, $path); if ($p === NULL) return $doc;
  if (str_starts_with($last, '@')) { $id = substr($last, 1); $p = array_values(array_filter($p, fn($x) => ($x['id'] ?? NULL) !== $id)); }
  else unset($p[$last]); return $doc; }
function addp(array $doc, array $path, $item, ?string $after = NULL): array { $p = &ref($doc, $path); if ($p === NULL) return $doc;
  if ($after === NULL) { $p[] = $item; return $doc; }
  $out = []; foreach ($p as $x) { $out[] = $x; if (($x['id'] ?? NULL) === $after) $out[] = $item; } $p = $out; return $doc; }
function rev(array $doc, array $path): array { $p = &ref($doc, $path); if ($p === NULL) return $doc; $p = array_reverse($p); return $doc; }
function rot(array $doc, array $path): array { $p = &ref($doc, $path); if ($p === NULL || count($p) < 2) return $doc; $f = array_shift($p); $p[] = $f; return $doc; }

$S = ['sections']; $FAQ = ['sections', '@faq', 'props', 'items']; $ACC = ['sections', '@acc', 'props', 'panels'];
$C1 = [...$ACC, '@p1', 'children']; $C2 = [...$ACC, '@p2', 'children'];
$ops = [
  'title=X' => fn($d) => setp($d, ['title'], 'X'),
  'meta.title=X' => fn($d) => setp($d, ['meta', 'title'], 'X'),
  'meta.desc unset' => fn($d) => unsetp($d, ['meta', 'description']),
  'meta.kw add' => fn($d) => setp($d, ['meta', 'keywords'], 'K'),
  'meta.robots=[noindex]' => fn($d) => setp($d, ['meta', 'robots'], ['noindex']),
  'meta.robots=[]' => fn($d) => setp($d, ['meta', 'robots'], []),
  'meta unset' => fn($d) => unsetp($d, ['meta']),
  'meta={}' => fn($d) => setp($d, ['meta'], []),
  'teaser=str' => fn($d) => setp($d, ['teaser'], 'str'),
  'teaser.title=X' => fn($d) => setp($d, ['teaser', 'title'], 'X'),
  'tags+c' => fn($d) => setp($d, ['tags'], ['a', 'b', 'c']),
  'tags rev' => fn($d) => setp($d, ['tags'], ['b', 'a']),
  'tags=[]' => fn($d) => setp($d, ['tags'], []),
  'tags=obj' => fn($d) => setp($d, ['tags'], ['k' => 'v']),
  'hero.heading=X' => fn($d) => setp($d, ['sections', '@hero', 'props', 'heading'], 'X'),
  'hero.sub unset' => fn($d) => unsetp($d, ['sections', '@hero', 'props', 'sub']),
  'hero.cta.label=X' => fn($d) => setp($d, ['sections', '@hero', 'props', 'cta', 'label'], 'X'),
  'hero.cta unset' => fn($d) => unsetp($d, ['sections', '@hero', 'props', 'cta']),
  'hero.cta=str' => fn($d) => setp($d, ['sections', '@hero', 'props', 'cta'], 'str'),
  'hero.cta=list' => fn($d) => setp($d, ['sections', '@hero', 'props', 'cta'], ['x', 'y']),
  'hero.cta.target add' => fn($d) => setp($d, ['sections', '@hero', 'props', 'cta', 'target'], '_b'),
  'hero.bg fill obj' => fn($d) => setp($d, ['sections', '@hero', 'props', 'bg'], ['color' => 'red']),
  'hero.bg fill obj2' => fn($d) => setp($d, ['sections', '@hero', 'props', 'bg'], ['image' => 'media:3']),
  'hero.bg fill keyed' => fn($d) => setp($d, ['sections', '@hero', 'props', 'bg'], [['id' => 'b1', 'v' => 1]]),
  'hero.bg fill scalars' => fn($d) => setp($d, ['sections', '@hero', 'props', 'bg'], ['x']),
  'hero.props={}' => fn($d) => setp($d, ['sections', '@hero', 'props'], []),
  'hero.component=banner' => fn($d) => setp($d, ['sections', '@hero', 'component'], 'banner'),
  'sec add new@end' => fn($d) => addp($d, $S, ['id' => 'new', 'component' => 'cta', 'props' => ['heading' => 'N']]),
  'sec add new2 after hero' => fn($d) => addp($d, $S, ['id' => 'new2', 'component' => 'cta', 'props' => ['heading' => 'N2']], 'hero'),
  'sec add new (other content)' => fn($d) => addp($d, $S, ['id' => 'new', 'component' => 'cta', 'props' => ['heading' => 'Other']]),
  'sec remove faq' => fn($d) => unsetp($d, ['sections', '@faq']),
  'sec remove hero' => fn($d) => unsetp($d, ['sections', '@hero']),
  'sec rev' => fn($d) => rev($d, $S),
  'sec rot' => fn($d) => rot($d, $S),
  'sections=[]' => fn($d) => setp($d, $S, []),
  'faq.heading=X' => fn($d) => setp($d, ['sections', '@faq', 'props', 'heading'], 'X'),
  'faq q2.a=X' => fn($d) => setp($d, [...$FAQ, '@q2', 'a'], 'X'),
  'faq q2.a=Y' => fn($d) => setp($d, [...$FAQ, '@q2', 'a'], 'Y'),
  'faq +q4' => fn($d) => addp($d, $FAQ, ['id' => 'q4', 'q' => 'Q4', 'a' => 'A4']),
  'faq +q5 after q1' => fn($d) => addp($d, $FAQ, ['id' => 'q5', 'q' => 'Q5', 'a' => 'A5'], 'q1'),
  'faq -q2' => fn($d) => unsetp($d, [...$FAQ, '@q2']),
  'faq -q1' => fn($d) => unsetp($d, [...$FAQ, '@q1']),
  'faq rev' => fn($d) => rev($d, $FAQ),
  'faq rot' => fn($d) => rot($d, $FAQ),
  'faq items=[]' => fn($d) => setp($d, $FAQ, []),
  'faq items unset' => fn($d) => unsetp($d, $FAQ),
  'faq items=str' => fn($d) => setp($d, $FAQ, 'str'),
  'faq items=plain' => fn($d) => setp($d, $FAQ, ['x', 'y']),
  'faq items no-id row' => fn($d) => addp($d, $FAQ, ['q' => 'Qn', 'a' => 'An']),
  'faq items=obj' => fn($d) => setp($d, $FAQ, ['k' => 'v']),
  'faq q2.extra add' => fn($d) => setp($d, [...$FAQ, '@q2', 'extra'], 'E'),
  'faq q2.a unset' => fn($d) => unsetp($d, [...$FAQ, '@q2', 'a']),
  'acc c1.text=X' => fn($d) => setp($d, [...$C1, '@c1', 'text'], 'X'),
  'acc p1 +c3' => fn($d) => addp($d, $C1, ['id' => 'c3', 'text' => 'C3']),
  'acc p1 -c1' => fn($d) => unsetp($d, [...$C1, '@c1']),
  'acc p1 rev' => fn($d) => rev($d, $C1),
  'acc p1 children=[]' => fn($d) => setp($d, $C1, []),
  'acc p1 children unset' => fn($d) => unsetp($d, $C1),
  'acc p2 +c9' => fn($d) => setp($d, $C2, [['id' => 'c9', 'text' => 'C9']]),
  'acc p2 +c8' => fn($d) => setp($d, $C2, [['id' => 'c8', 'text' => 'C8']]),
  'acc move c1 p1->p2' => fn($d) => setp(unsetp($d, [...$C1, '@c1']), $C2, [['id' => 'c1', 'text' => 'C1']]),
  'acc -p1' => fn($d) => unsetp($d, [...$ACC, '@p1']),
  'acc p1.title=X' => fn($d) => setp($d, [...$ACC, '@p1', 'title'], 'X'),
  'acc panels rev' => fn($d) => rev($d, $ACC),
  'acc panels=[]' => fn($d) => setp($d, $ACC, []),
  'logos images+3' => fn($d) => setp($d, ['sections', '@logos', 'props', 'images'], ['media:1', 'media:2', 'media:3']),
  'logos images=[]' => fn($d) => setp($d, ['sections', '@logos', 'props', 'images'], []),
  'logos rows +r1' => fn($d) => setp($d, ['sections', '@logos', 'props', 'rows'], [['id' => 'r1', 'v' => 1]]),
  'logos rows +r2' => fn($d) => setp($d, ['sections', '@logos', 'props', 'rows'], [['id' => 'r2', 'v' => 2]]),
  'logos rows obj' => fn($d) => setp($d, ['sections', '@logos', 'props', 'rows'], ['k' => 'v']),
];
return [$base, $ops];
