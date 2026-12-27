<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_export\Kernel;

use Drupal\aincient_export\ExportOptions;
use Drupal\Core\Menu\MenuLinkTreeInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A page that came without its menu is good for one visitor, not for a frozen
 * copy: the export reports it, so it is not served.
 *
 * @group aincient_export
 */
#[RunTestsInSeparateProcesses]
final class MissingMenuExportTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'image', 'link', 'menu_link_content',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages', 'aincient_export',
  ];

  private function export(bool $readable): array {
    $tree = $this->createMock(MenuLinkTreeInterface::class);
    $readable ? $tree->method('load')->willReturn([]) : $tree->method('load')->willThrowException(new \RuntimeException('Broken.'));
    $tree->method('transform')->willReturn([]);
    $this->container->set('menu.link_tree', $tree);
    $kernel = $this->createMock(HttpKernelInterface::class);
    $kernel->method('handle')->willReturnCallback(function (): Response {
      $this->container->get('aincient_pages.chrome')->nav('main');
      return new Response('<html><body>Page</body></html>', 200, ['Content-Type' => 'text/html']);
    });
    $this->container->set('http_kernel', $kernel);
    $out = $this->siteDirectory . '/export-' . (int) $readable;
    return $this->container->get('aincient_export.exporter')
      ->export(new ExportOptions(outDir: $out, baseUrl: 'https://example.com', runLinkCheck: FALSE))->failures;
  }

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('menu_link_content');
    $this->installConfig(['system', 'workflows', 'content_moderation', 'aincient_pages']);
    $this->config('system.site')->set('page.front', '/node')->save();
  }

  public function testPageWithoutItsMenuIsAFailure(): void {
    $failures = $this->export(FALSE);
    $this->assertStringContainsString('menu', $failures['/'] ?? '');
    $this->assertStringContainsString('menu', $failures['/404.html'] ?? '');
  }

  public function testReadableMenuIsNone(): void {
    $this->assertSame([], $this->export(TRUE));
  }

}
