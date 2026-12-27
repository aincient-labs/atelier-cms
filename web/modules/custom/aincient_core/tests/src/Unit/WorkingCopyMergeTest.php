<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\WorkingCopy\WorkingCopyMerge;
use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The three-way merge keeps keyed items whole (hardening pass, 0598).
 */
#[CoversClass(WorkingCopyMerge::class)]
#[Group('aincient')]
final class WorkingCopyMergeTest extends TestCase {

  private const OLD = [
    'title' => 'Home',
    'sections' => [
      ['id' => 'a', 'component' => 'hero', 'props' => ['heading' => 'A']],
      ['id' => 'b', 'component' => 'cta', 'props' => ['heading' => 'B']],
    ],
  ];

  /**
   * @return array{0: array, 1: list<array>}
   */
  private static function mergeOnto(array $copy, array $theirs): array {
    [$keep, $conflicts] = WorkingCopyMerge::merge(self::OLD, $copy, $theirs);
    return [WorkingCopyPatch::apply($theirs, $keep), $conflicts];
  }

  private static function with(callable $change): array {
    $doc = self::OLD;
    $change($doc);
    return $doc;
  }

  private static function ids(array $doc): array {
    return array_column($doc['sections'], 'id');
  }

  public function testEditsToDifferentValuesBothStand(): void {
    $copy = self::with(fn(&$d) => $d['sections'][0]['props']['heading'] = 'Mine');
    $theirs = self::with(fn(&$d) => $d['sections'][1]['props']['heading'] = 'Theirs');
    [$merged, $conflicts] = self::mergeOnto($copy, $theirs);
    $this->assertSame('Mine', $merged['sections'][0]['props']['heading']);
    $this->assertSame('Theirs', $merged['sections'][1]['props']['heading']);
    $this->assertSame([], $conflicts);
  }

  /**
   * Both sides give an empty list or object its first item: no conflict
   * (R1.5 #2; an empty container is one value at its own path).
   */
  public function testBothFillAnEmptyContainer(): void {
    $old = ['title' => 'T', 'sections' => []];
    $copy = ['title' => 'T', 'sections' => [['id' => 'c', 'component' => 'cta', 'props' => []]]];
    $theirs = ['title' => 'T', 'sections' => [['id' => 'b', 'component' => 'hero', 'props' => []]]];
    [$patch, $conflicts] = WorkingCopyMerge::merge($old, $copy, $theirs);
    $this->assertSame([], $conflicts);
    // The working copy's section followed nothing, so it goes first (the
    // order rule: added after the item it followed).
    $this->assertSame(['c', 'b'], array_column(WorkingCopyPatch::apply($theirs, $patch)['sections'], 'id'));

    $old = ['sections' => [['id' => 's', 'component' => 'cta', 'props' => []]]];
    $copy = ['sections' => [['id' => 's', 'component' => 'cta', 'props' => ['heading' => 'H']]]];
    $theirs = ['sections' => [['id' => 's', 'component' => 'cta', 'props' => ['subheading' => 'S']]]];
    [$patch, $conflicts] = WorkingCopyMerge::merge($old, $copy, $theirs);
    $this->assertSame([], $conflicts);
    $props = WorkingCopyPatch::apply($theirs, $patch)['sections'][0]['props'];
    ksort($props);
    $this->assertSame(['heading' => 'H', 'subheading' => 'S'], $props);
  }

  /**
   * One side empties a list while the other adds to it (R1.6 #1): items and
   * order, no false conflict; an edit inside a removed item still is one.
   */
  public function testAListEmptiedOnOneSide(): void {
    $s = static fn(string $id, string $h = ''): array => ['id' => $id, 'component' => 'cta', 'props' => ['heading' => $h ?: $id]];
    $ids = static fn(array $doc): array => array_column($doc['sections'], 'id');

    [$patch, $conflicts] = WorkingCopyMerge::merge(['sections' => [$s('a')]], ['sections' => [$s('a'), $s('c')]], ['sections' => []]);
    $this->assertSame([], $conflicts, 'Theirs emptied it, mine added c.');
    $this->assertSame(['c'], $ids(WorkingCopyPatch::apply(['sections' => []], $patch)));

    $theirs = ['sections' => [$s('a'), $s('b')]];
    [$patch, $conflicts] = WorkingCopyMerge::merge(['sections' => [$s('a')]], ['sections' => []], $theirs);
    $this->assertSame([], $conflicts, 'Mine emptied it, theirs added b.');
    $this->assertSame(['b'], $ids(WorkingCopyPatch::apply($theirs, $patch)), 'b stays; a goes.');

    [$patch, $conflicts] = WorkingCopyMerge::merge(['sections' => [$s('a')]], ['sections' => [$s('a', 'X')]], ['sections' => []]);
    $this->assertSame(['sections/@a'], array_column($conflicts, 'p'), 'An edit inside the item theirs removed.');
    $this->assertSame([], WorkingCopyPatch::apply(['sections' => []], $patch)['sections']);
  }

  /**
   * The new base dropped a row list (its prop unset) while the working copy
   * added a row (R1.7 #1): one conflict, never rows saved as an object.
   */
  public function testRowsAddedToAListTheNewBaseDropped(): void {
    $row = static fn(string $id): array => ['id' => $id, 'q' => 'Q ' . $id];
    foreach ([[], [$row('a')]] as $oldRows) {
      $old = ['sections' => [['id' => 's', 'component' => 'faq', 'props' => ['heading' => 'H', 'items' => $oldRows]]]];
      $copy = $old;
      $copy['sections'][0]['props']['items'][] = $row('c');
      $theirs = $old;
      unset($theirs['sections'][0]['props']['items']);
      [$patch, $conflicts] = WorkingCopyMerge::merge($old, $copy, $theirs);
      $this->assertSame(['sections/@s/props/items'], array_column($conflicts, 'p'), count($oldRows) . ' old rows');
      $this->assertArrayNotHasKey('items', WorkingCopyPatch::apply($theirs, $patch)['sections'][0]['props']);
    }
    // Only removing rows from a list the new base dropped: no conflict.
    $old = ['sections' => [['id' => 's', 'component' => 'faq', 'props' => ['items' => [$row('a'), $row('b')]]]]];
    $copy = $old;
    array_pop($copy['sections'][0]['props']['items']);
    $theirs = $old;
    unset($theirs['sections'][0]['props']['items']);
    [, $conflicts] = WorkingCopyMerge::merge($old, $copy, $theirs);
    $this->assertSame([], $conflicts);
  }

  /**
   * The empty-object skip only applies when the other side really filled
   * the object (R1.6 #2), and a path held as a list on one side and an
   * object on the other is a conflict, never a silent drop.
   */
  public function testEmptyContainersOfOtherShapes(): void {
    [$patch, $conflicts] = WorkingCopyMerge::merge(
      ['p' => ['link' => ['label' => 'L', 'extra' => []]]],
      ['p' => ['link' => ['label' => 'L', 'extra' => ['k' => 'v']]]],
      ['p' => []],
    );
    $this->assertNotSame([], $conflicts, 'Changed inside an object the other side removed.');

    $theirs = ['x' => [['id' => 'b', 'v' => 1]]];
    [$patch, $conflicts] = WorkingCopyMerge::merge(['x' => []], ['x' => ['k' => 'v']], $theirs);
    $this->assertSame(['x'], array_column($conflicts, 'p'));
    $this->assertSame($theirs, WorkingCopyPatch::apply($theirs, $patch));
  }

  public function testOneValueChangedTwiceKeepsTheirsAndListsMine(): void {
    $copy = self::with(fn(&$d) => $d['title'] = 'Mine');
    $theirs = self::with(fn(&$d) => $d['title'] = 'Theirs');
    [$merged, $conflicts] = self::mergeOnto($copy, $theirs);
    $this->assertSame('Theirs', $merged['title']);
    $this->assertSame([['p' => 'title', 'mine' => 'Mine', 'theirs' => 'Theirs']], $conflicts);
  }

  public function testWorkingCopyRemovedASectionTheNewBaseEditedSoTheSectionStaysWhole(): void {
    $copy = self::with(fn(&$d) => array_shift($d['sections']));
    $theirs = self::with(fn(&$d) => $d['sections'][0]['props']['heading'] = 'Edited');
    [$merged, $conflicts] = self::mergeOnto($copy, $theirs);
    $this->assertSame(['a', 'b'], self::ids($merged));
    $this->assertSame(['id' => 'a', 'component' => 'hero', 'props' => ['heading' => 'Edited']], $merged['sections'][0]);
    $this->assertSame([['p' => 'sections/@a']], $conflicts);
  }

  public function testNewBaseRemovedASectionTheWorkingCopyEditedSoItStaysGoneAndTheWorkingCopiesCopyIsListed(): void {
    $copy = self::with(function (&$d) {
      $d['sections'][0]['props']['heading'] = 'Mine';
      $d['sections'][0]['props']['subheading'] = 'New';
    });
    $theirs = self::with(fn(&$d) => array_shift($d['sections']));
    [$merged, $conflicts] = self::mergeOnto($copy, $theirs);
    $this->assertSame(['b'], self::ids($merged));
    $this->assertSame(self::OLD['sections'][1], $merged['sections'][0]);
    $this->assertSame('sections/@a', $conflicts[0]['p']);
    $this->assertSame(['heading' => 'Mine', 'subheading' => 'New'], $conflicts[0]['mine']['props']);
  }

  public function testBothSidesAddingSectionsIsNoConflict(): void {
    $copy = self::with(fn(&$d) => array_splice($d['sections'], 1, 0, [['id' => 'm', 'component' => 'prose', 'props' => []]]));
    $theirs = self::with(fn(&$d) => $d['sections'][] = ['id' => 't', 'component' => 'faq', 'props' => []]);
    [$merged, $conflicts] = self::mergeOnto($copy, $theirs);
    $this->assertSame(['a', 'm', 'b', 't'], self::ids($merged));
    $this->assertSame([], $conflicts);
  }

  public function testWorkingCopyRemovingASectionWhileTheNewBaseAddsOneKeepsBoth(): void {
    $copy = self::with(fn(&$d) => array_pop($d['sections']));
    $theirs = self::with(fn(&$d) => array_unshift($d['sections'], ['id' => 't', 'component' => 'faq', 'props' => []]));
    [$merged, $conflicts] = self::mergeOnto($copy, $theirs);
    $this->assertSame(['t', 'a'], self::ids($merged));
    $this->assertSame([], $conflicts);
  }

  public function testAWorkingCopyReorderStandsWhenOnlyTextMovedOnTheOtherSide(): void {
    $copy = self::with(fn(&$d) => $d['sections'] = array_reverse($d['sections']));
    $theirs = self::with(fn(&$d) => $d['title'] = 'Theirs');
    [$merged, $conflicts] = self::mergeOnto($copy, $theirs);
    $this->assertSame(['b', 'a'], self::ids($merged));
    $this->assertSame('Theirs', $merged['title']);
    $this->assertSame([], $conflicts);
  }

  public function testTwoDifferentReordersKeepTheNewBasesAndListTheWorkingCopies(): void {
    $old = self::OLD;
    $old['sections'][] = ['id' => 'c', 'component' => 'faq', 'props' => []];
    $copy = $old;
    $copy['sections'] = [$old['sections'][2], $old['sections'][0], $old['sections'][1]];
    $theirs = $old;
    $theirs['sections'] = [$old['sections'][1], $old['sections'][0], $old['sections'][2]];
    [$keep, $conflicts] = WorkingCopyMerge::merge($old, $copy, $theirs);
    $this->assertSame(['b', 'a', 'c'], self::ids(WorkingCopyPatch::apply($theirs, $keep)));
    $this->assertSame('sections/#', $conflicts[0]['p']);
  }

  public function testWorkingCopyRemovingASectionAndRestoringItKeepsItsPlace(): void {
    // The working copy removed @a, then reordered: @a is restored after nothing
    // (it was first), and the working copy's own order of the rest stands.
    $old = self::OLD;
    $old['sections'][] = ['id' => 'c', 'component' => 'faq', 'props' => []];
    $copy = $old;
    $copy['sections'] = [$old['sections'][2], $old['sections'][1]];
    $theirs = $old;
    $theirs['sections'][0]['props']['heading'] = 'Edited';
    [$keep, $conflicts] = WorkingCopyMerge::merge($old, $copy, $theirs);
    $this->assertSame(['a', 'c', 'b'], self::ids(WorkingCopyPatch::apply($theirs, $keep)));
    $this->assertSame([['p' => 'sections/@a']], $conflicts);
  }

  public function testAWorkingCopyReorderStandsWhenTheNewBaseOnlyAddedASection(): void {
    $copy = self::with(fn(&$d) => $d['sections'] = array_reverse($d['sections']));
    $theirs = self::with(fn(&$d) => $d['sections'][] = ['id' => 't', 'component' => 'faq', 'props' => []]);
    [$merged, $conflicts] = self::mergeOnto($copy, $theirs);
    $this->assertSame(['b', 'a', 't'], self::ids($merged));
    $this->assertSame([], $conflicts);
  }

  public function testAWorkingCopyReorderAndAdditionStandWhenTheNewBaseAddedAndRemoved(): void {
    $old = self::OLD;
    $old['sections'][] = ['id' => 'c', 'component' => 'faq', 'props' => []];
    // Working copy: c, a, b plus its own m after a. New base: drops b, adds t
    // first.
    $copy = $old;
    $copy['sections'] = [$old['sections'][2], $old['sections'][0], ['id' => 'm', 'component' => 'prose', 'props' => []], $old['sections'][1]];
    $theirs = $old;
    $theirs['sections'] = [['id' => 't', 'component' => 'faq', 'props' => []], $old['sections'][0], $old['sections'][2]];
    [$keep, $conflicts] = WorkingCopyMerge::merge($old, $copy, $theirs);
    $this->assertSame(['t', 'c', 'a', 'm'], self::ids(WorkingCopyPatch::apply($theirs, $keep)));
    $this->assertSame([], $conflicts);
  }

  public function testOnlyTheNewBaseReorderingKeepsItsOrder(): void {
    $copy = self::with(fn(&$d) => $d['sections'][] = ['id' => 'm', 'component' => 'prose', 'props' => []]);
    $theirs = self::with(fn(&$d) => $d['sections'] = array_reverse($d['sections']));
    [$merged, $conflicts] = self::mergeOnto($copy, $theirs);
    $this->assertSame(['b', 'm', 'a'], self::ids($merged), 'The working copy\'s addition follows b, the item it followed.');
    $this->assertSame([], $conflicts);
  }

  /**
   * All-digit ids stay strings through flatten and the order merge (PHP
   * would turn them into int array keys).
   */
  public function testAllDigitIdsMergeWhenBothSidesChangedTheList(): void {
    $old = ['sections' => [
      ['id' => '40213377', 'component' => 'hero', 'props' => []],
      ['id' => '40213378', 'component' => 'cta', 'props' => []],
    ]];
    $this->assertSame(['40213377', '40213378'], WorkingCopyPatch::flatten($old)['sections/#']);
    $copy = $old;
    $copy['sections'][] = ['id' => '11', 'component' => 'prose', 'props' => []];
    $theirs = $old;
    array_unshift($theirs['sections'], ['id' => '22', 'component' => 'faq', 'props' => []]);
    [$keep, $conflicts] = WorkingCopyMerge::merge($old, $copy, $theirs);
    $this->assertSame(['22', '40213377', '40213378', '11'], array_column(WorkingCopyPatch::apply($theirs, $keep)['sections'], 'id'));
    $this->assertSame([], $conflicts);
  }

}
