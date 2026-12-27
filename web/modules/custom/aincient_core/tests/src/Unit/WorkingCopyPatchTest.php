<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use PHPUnit\Framework\TestCase;

/**
 * Paths, diffs and conditional inverses of working copy documents (docs/shared-drafts.md).
 *
 * @group aincient_core
 * @covers \Drupal\aincient_core\WorkingCopy\WorkingCopyPatch
 */
final class WorkingCopyPatchTest extends TestCase {

  private const DOC = [
    'type' => 'landing',
    'title' => 'Lumen',
    'meta' => ['description' => 'a/b ~ c'],
    'sections' => [
      ['id' => 'aaaa', 'component' => 'hero', 'props' => ['heading' => 'Hi', 'tags' => ['x', 'y']]],
      ['id' => 'bbbb', 'component' => 'faq', 'props' => ['items' => [
        ['id' => 'q001', 'question' => 'Why?'],
        ['id' => 'q002', 'question' => 'How?'],
      ]]],
    ],
    '@odd' => ['#key' => 1, 'sl/ash' => TRUE, '~t' => NULL],
    'empty' => [],
  ];

  public function testFlattenRoundTrips(): void {
    $flat = WorkingCopyPatch::flatten(self::DOC);
    $this->assertSame(['aaaa', 'bbbb'], $flat['sections/#']);
    $this->assertSame('Hi', $flat['sections/@aaaa/props/heading']);
    $this->assertSame(['x', 'y'], $flat['sections/@aaaa/props/tags'], 'An unkeyed list is one value.');
    $this->assertSame('Why?', $flat['sections/@bbbb/props/items/@q001/question']);
    $this->assertArrayHasKey('~2odd/~3key', $flat);
    $this->assertArrayHasKey('~2odd/sl~1ash', $flat);
    $this->assertArrayHasKey('~2odd/~0t', $flat);
    $this->assertSame(self::DOC, WorkingCopyPatch::unflatten($flat));
  }

  public function testAReorderChangesOnlyTheOrder(): void {
    $after = self::DOC;
    $after['sections'] = array_reverse($after['sections']);
    $diff = WorkingCopyPatch::diff(self::DOC, $after);
    $this->assertSame([['p' => 'sections/#', 'b' => ['aaaa', 'bbbb'], 'a' => ['bbbb', 'aaaa']]], $diff);
    $this->assertSame($after, WorkingCopyPatch::apply(self::DOC, $diff));
  }

  public function testDiffAppliesAndInverts(): void {
    $after = self::DOC;
    $after['title'] = 'Lumen 2';
    unset($after['meta']);
    $after['sections'][1]['props']['items'][] = ['id' => 'q003', 'question' => 'When?'];
    $after['empty'] = ['now' => 'full'];
    $after['teaser'] = ['title' => 'T'];
    $diff = WorkingCopyPatch::diff(self::DOC, $after);
    $this->assertEquals($after, WorkingCopyPatch::apply(self::DOC, $diff));
    $inverted = WorkingCopyPatch::invert($after, $diff);
    $this->assertSame([], $inverted['conflicts']);
    // A key put back lands last: JSON objects carry no order, lists do.
    $this->assertEquals(self::DOC, $inverted['document']);
  }

  public function testInvertRefusesWhenAValueMovedOn(): void {
    $after = self::DOC;
    $after['sections'][0]['props']['heading'] = 'B';
    $diff = WorkingCopyPatch::diff(self::DOC, $after);
    $moved = $after;
    $moved['sections'][0]['props']['heading'] = 'C';
    $moved['title'] = 'Other';
    $inverted = WorkingCopyPatch::invert($moved, $diff);
    $this->assertSame(['sections/@aaaa/props/heading'], $inverted['conflicts']);
    $this->assertSame($moved, $inverted['document']);

    // A section removed since is a conflict too, not a silent re-add.
    $gone = $after;
    array_shift($gone['sections']);
    $this->assertNotSame([], WorkingCopyPatch::invert($gone, $diff)['conflicts']);
  }

  public function testEmptyDocuments(): void {
    $diff = WorkingCopyPatch::diff([], self::DOC);
    $this->assertSame(self::DOC, WorkingCopyPatch::apply([], $diff));
    $this->assertSame([], WorkingCopyPatch::invert(self::DOC, $diff)['document']);
  }

}
