<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\WorkingCopy\WorkingCopyAccessInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyContentInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKinds;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\aincient_core\WorkingCopy\WorkingCopyKinds
 * @group aincient_core
 */
final class WorkingCopyKindsTest extends UnitTestCase {

  private function kind(string $name): WorkingCopyKind {
    return new WorkingCopyKind(
      $name,
      $this->createMock(WorkingCopyContentInterface::class),
      $this->createMock(WorkingCopyLifecycleInterface::class),
      $this->createMock(WorkingCopyAccessInterface::class),
    );
  }

  public function testKindsByName(): void {
    $page = $this->kind('page');
    $registry = new WorkingCopyKinds([$page, $this->kind('menu')]);
    $this->assertSame($page, $registry->get('page'));
    $this->assertNull($registry->get('block'));
    $this->assertSame(['page', 'menu'], $registry->kinds());
  }

  /**
   * Two services for one kind is a wiring bug: neither may silently win.
   */
  public function testADuplicateKindThrows(): void {
    $this->expectException(\LogicException::class);
    (new WorkingCopyKinds([$this->kind('page'), $this->kind('page')]))->get('page');
  }

}
