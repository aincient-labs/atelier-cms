<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_export\Kernel;

use Drupal\aincient_export\ExportOptions;
use Drupal\aincient_export\NotWrittenException;
use Drupal\aincient_export\SnapshotStore;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A file that could not be written whole stops an export and a freeze: a cut
 * page or picture is never a copy to put before visitors, and what a failed
 * freeze wrote does not go on filling the disk.
 *
 * /dev/full answers every write as a full disk does.
 *
 * @group aincient_export
 */
#[RunTestsInSeparateProcesses]
final class FullDiskExportTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'image', 'link', 'menu_link_content', 'path_alias',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages', 'aincient_export',
  ];

  private const PICTURE = 'core/misc/druplicon.png';

  /**
   * The file for which the disk is full, below every folder in $parent that
   * is not finished.
   */
  private ?string $full = NULL;

  private string $parent;

  /**
   * An address that answers with a redirect.
   */
  private ?string $moved = NULL;

  private array $finished = [];

  protected function setUp(): void {
    parent::setUp();
    if (!file_exists('/dev/full')) {
      $this->markTestSkipped('Only Linux has /dev/full.');
    }
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('menu_link_content');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'workflows', 'content_moderation', 'aincient_pages']);
    $this->config('system.site')->set('page.front', '/node')->save();

    // A site of one page with a picture.
    $kernel = $this->createMock(HttpKernelInterface::class);
    $kernel->method('handle')->willReturnCallback(function (Request $request): Response {
      if ($request->getPathInfo() === $this->moved) {
        return new RedirectResponse('https://example.com/', 301);
      }
      // The folder is there by now, whatever its name.
      foreach ($this->full === NULL ? [] : array_diff(glob("$this->parent/*", GLOB_ONLYDIR), $this->finished) as $out) {
        @mkdir(dirname("$out/$this->full"), 0775, TRUE);
        @symlink('/dev/full', "$out/$this->full");
      }
      return new Response('<html><body><img src="/' . self::PICTURE . '">Page</body></html>', 200, ['Content-Type' => 'text/html']);
    });
    $this->container->set('http_kernel', $kernel);
    // A real directory: the test's own site directory is only in memory.
    $this->parent = sys_get_temp_dir() . '/aincient-full-disk-' . bin2hex(random_bytes(4));
  }

  protected function tearDown(): void {
    if (isset($this->parent)) {
      exec('rm -rf ' . escapeshellarg($this->parent));
    }
    parent::tearDown();
  }

  #[TestWith(['index.html'])]
  #[TestWith([self::PICTURE])]
  #[TestWith(['sitemap.xml'])]
  public function testAFileNotWrittenWholeStopsTheExport(string $file): void {
    $parent = $this->parent;
    $this->full = $file;
    $export = fn () => $this->container->get('aincient_export.exporter')->export(new ExportOptions(outDir: "$parent/one", baseUrl: 'https://example.com', runLinkCheck: FALSE));
    try {
      $export();
      $this->fail('It said nothing.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString($file, $e->getMessage());
    }
    $this->assertSame([], glob("$parent/one/*"));

    // With space again it works, into the same directory.
    $this->full = NULL;
    $export();
    $this->assertSame(filesize(DRUPAL_ROOT . '/' . self::PICTURE), filesize("$parent/one/" . self::PICTURE));
  }

  /**
   * Two addresses that cannot both be files are one page's failure, whichever
   * comes first; the rest of the site is exported.
   */
  #[TestWith([['/release-1.5', '/release-1.5/notes']])]
  #[TestWith([['/release-1.5/notes', '/release-1.5']])]
  public function testAnAddressThatIsFileAndFolderIsReported(array $paths): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    foreach ($paths as $path) {
      $node = Node::create(['type' => 'article', 'title' => $path, 'status' => 1]);
      $node->save();
      PathAlias::create(['path' => '/node/' . $node->id(), 'alias' => $path])->save();
    }
    $result = $this->container->get('aincient_export.exporter')->export(new ExportOptions(outDir: "$this->parent/one", baseUrl: 'https://example.com', runLinkCheck: FALSE));
    $this->assertSame([$paths[1]], array_keys($result->failures));
    $this->assertSame(['/', $paths[0]], array_keys($result->pages));
  }

  /**
   * An old address below a page that is a file: the redirect is in the rule
   * files, and the export goes on.
   */
  public function testARedirectBelowAFileDoesNotStopTheExport(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    foreach (['/release-1.5', '/release-1.5/old'] as $path) {
      $node = Node::create(['type' => 'article', 'title' => $path, 'status' => 1]);
      $node->save();
      PathAlias::create(['path' => '/node/' . $node->id(), 'alias' => $path])->save();
    }
    $this->moved = '/release-1.5/old';
    $result = $this->container->get('aincient_export.exporter')->export(new ExportOptions(outDir: "$this->parent/one", baseUrl: 'https://example.com', runLinkCheck: FALSE));
    $this->assertSame([], $result->failures);
    $this->assertStringContainsString('/release-1.5/old', (string) file_get_contents("$this->parent/one/_redirects"));
  }

  /**
   * A folder the disk refuses counts too, and the free space is named however
   * deep it was.
   */
  public function testTheMessageNamesFileAndSpace(): void {
    $this->assertMatchesRegularExpression('#/no/such/folder/a\.webp completely.*: \d+ MB are free#', (new NotWrittenException($this->parent . '/no/such/folder/a.webp'))->getMessage());
  }

  /**
   * A zip that does not fit says so; the site beside it is finished and stays.
   */
  public function testAZipThatDoesNotFitLeavesTheSite(): void {
    mkdir($this->parent, 0775, TRUE);
    $zip = $this->parent . '/no-such-folder/site.zip';
    try {
      $this->container->get('aincient_export.exporter')->export(new ExportOptions(outDir: "$this->parent/one", baseUrl: 'https://example.com', zipPath: $zip, runLinkCheck: FALSE));
      $this->fail('It said nothing.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('site.zip', $e->getMessage());
    }
    $this->assertFileExists("$this->parent/one/index.html");
  }

  public function testAFailedFreezeLeavesNothing(): void {
    $frozen = $this->parent;
    $store = new SnapshotStore($this->container->get('aincient_export.exporter'), $this->container->get('datetime.time'), $frozen);
    [$good] = $store->freeze('https://example.com', runLinkCheck: FALSE);
    $store->use($good->id);

    $this->finished = ["$frozen/$good->id", "$frozen/" . SnapshotStore::CURRENT];
    $this->full = 'sitemap.xml';
    try {
      $store->freeze('https://example.com', ['label' => 'Full'], runLinkCheck: FALSE);
      $this->fail('A cut copy was called a snapshot.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('disk', $e->getMessage());
    }
    $this->assertSame([$good->id, SnapshotStore::CURRENT], array_map('basename', glob("$frozen/*")));
    $this->assertSame($good->id, $store->current());
  }

}
