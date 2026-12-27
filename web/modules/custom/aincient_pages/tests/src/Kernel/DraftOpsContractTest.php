<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The console editor's operations do on the server what the person did on
 * screen. The cases come from `draft-ops.contract.test.ts`, which fails when
 * the editor sends something else.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftOpsContractTest extends DraftEngineTestBase {

  public function testTheEditorsOperationsGiveThePageOnScreen(): void {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../fixtures/draft-ops.json'), TRUE, 64, JSON_THROW_ON_ERROR);
    $this->assertGreaterThan(10, count($cases));
    foreach ($cases as $case) {
      $clean = fn (array $page): array => $this->pages()->applyOps($page, [], TRUE)['schema'];
      $this->assertSame([], WorkingCopyPatch::diff($case['before'], $clean($case['before'])), 'The page is one the server keeps as it is.');
      $result = $this->pages()->applyOps($case['before'], $case['ops'], TRUE);
      $this->assertSame([], $result['rejected'], $case['name']);
      $this->assertSame([], self::changes($clean($case['after']), $result['schema']), $case['name']);
      $this->assertSame([], self::changes($case['after'], $result['schema']), $case['name'] . ': as typed');
    }
  }

  /**
   * What differs; the order of an object's keys does not count.
   */
  private static function changes(array $a, array $b): array {
    return WorkingCopyPatch::diff($a, $b);
  }

}
