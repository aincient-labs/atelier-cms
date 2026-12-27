<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Swap-all where the page guard judges every save (0633).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class ComponentSwapSharedDraftsTest extends ComponentSwapTest {

  protected static $modules = ['revision_graph'];

  protected function setUp(): void {
    parent::setUp();
    $this->assertTrue($this->container->get('aincient_pages.save_guard')->active());
  }

}
