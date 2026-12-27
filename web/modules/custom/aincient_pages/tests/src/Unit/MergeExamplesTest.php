<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Drupal\aincient_core\WorkingCopy\WorkingCopyMerge;
use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use Drupal\aincient_pages\WorkingCopy\PageDraftContent;
use Drupal\Tests\UnitTestCase;

/**
 * One merge rule, two programs (0651): the examples `draft-merge.contract.test.ts`
 * wrote with the console's merge come out the same here.
 *
 * @group aincient_pages
 */
final class MergeExamplesTest extends UnitTestCase {

  public function testTheServerMergesAsTheConsoleDoes(): void {
    $file = getenv('MERGE_EXAMPLES_FILE') ?: dirname(__DIR__, 2) . '/fixtures/merge-examples.json';
    ['old' => $old, 'cases' => $cases] = json_decode((string) file_get_contents($file), TRUE, 512, JSON_THROW_ON_ERROR);
    // Only its rules about paths are asked, which need no service.
    $kind = (new \ReflectionClass(PageDraftContent::class))->newInstanceWithoutConstructor();
    $wrong = [];
    foreach ($cases as ['name' => $name, 'mine' => $mine, 'theirs' => $theirs, 'page' => $page, 'clash' => $clash]) {
      [$patch, $conflicts] = WorkingCopyMerge::merge($old, $mine, $theirs, $kind);
      $diff = WorkingCopyPatch::diff($page, WorkingCopyPatch::apply($theirs, $patch));
      if ($diff !== [] || ($conflicts !== []) !== $clash) {
        $wrong[$name] = ['console → server' => $diff, 'clash here' => array_column($conflicts, 'p'), 'clash in the console' => $clash];
      }
    }
    $this->assertGreaterThan(100, count($cases));
    $this->assertSame([], array_slice($wrong, 0, 5), count($wrong) . ' of ' . count($cases) . ' differ.');
  }

}
