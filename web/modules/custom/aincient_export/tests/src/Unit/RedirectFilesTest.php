<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_export\Unit;

use Drupal\aincient_export\Controller\MovedAddressController;
use Drupal\aincient_export\Exporter;
use Drupal\aincient_export\RedirectFiles;
use Drupal\aincient_export\SnapshotStore;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Redirects in every host format, and the frozen site's answer (0556, C-08).
 *
 * @coversDefaultClass \Drupal\aincient_export\RedirectFiles
 * @group aincient_export
 */
final class RedirectFilesTest extends UnitTestCase {

  private const ENTRIES = [
    ['source' => '/web-design', 'target' => '/services/web-design', 'status' => 301],
    ['source' => '/de/webdesign', 'target' => '/de/leistungen/webdesign', 'status' => 301],
    ['source' => '/old?id=4', 'target' => '/new', 'status' => 302],
    ['source' => '/odd"name', 'target' => '/x', 'status' => 301],
    ['source' => '/../../etc/passwd', 'target' => '/x', 'status' => 301],
    ['source' => '/web-design', 'target' => '/elsewhere', 'status' => 301],
    ['source' => '/is-a-page', 'target' => '/x', 'status' => 301],
  ];

  /**
   * @return array<string, string>
   */
  private function write(bool $snapshot): array {
    $files = [];
    RedirectFiles::write(self::ENTRIES, ['/is-a-page' => 'is-a-page/index.html'], 'https://example.com', $snapshot, function (string $f, string $c) use (&$files): void {
      $files[$f] = $c;
    });
    return $files;
  }

  /**
   * @covers ::write
   */
  public function testExportCarriesEveryHostFormat(): void {
    $files = $this->write(FALSE);

    $this->assertStringContainsString("/web-design /services/web-design 301\n", $files['_redirects']);
    $this->assertStringNotContainsString('/elsewhere', $files['_redirects'], 'The first redirect for a source wins.');
    $this->assertStringContainsString("/old?id=4 /new 302\n", $files['_redirects']);

    $vercel = json_decode($files['vercel.json'], TRUE)['redirects'];
    $this->assertContains(['source' => '/de/webdesign', 'destination' => '/de/leistungen/webdesign', 'statusCode' => 301], $vercel);

    $this->assertStringContainsString('location = "/web-design" { return 301 "/services/web-design"; }', $files['redirects.nginx.conf']);
    $this->assertStringContainsString('RedirectMatch 301 "^/web\-design$" "/services/web-design"', $files['redirects.apache.conf']);
    // A quote would break out of the quoted argument: never written as a rule.
    $this->assertStringNotContainsString('location = "/odd"', $files['redirects.nginx.conf']);
    $this->assertStringContainsString('# skipped (needs a hand-written rule): /odd"name', $files['redirects.nginx.conf']);

    $page = $files['web-design/index.html'];
    $this->assertStringContainsString('<link rel="canonical" href="https://example.com/services/web-design">', $page);
    $this->assertStringContainsString('<meta http-equiv="refresh" content="0; url=/services/web-design">', $page);
    $this->assertArrayHasKey('de/webdesign/index.html', $files);
    // No refresh page over a real page, for a query, or outside the export.
    $this->assertArrayNotHasKey('is-a-page/index.html', $files);
    foreach (array_keys($files) as $file) {
      $this->assertStringNotContainsString('..', $file);
    }
  }

  /**
   * @covers ::write
   */
  public function testSnapshotCarriesTheEdgeMapAndMarkersOnly(): void {
    $files = $this->write(TRUE);
    $this->assertArrayNotHasKey('_redirects', $files);
    $this->assertArrayNotHasKey('web-design/index.html', $files, 'A refresh page at the old address would be served 200 instead of the redirect.');
    $map = json_decode($files[RedirectFiles::MAP], TRUE);
    $this->assertSame(['to' => '/services/web-design', 'status' => 301], $map['/web-design']);
    $this->assertArrayNotHasKey('/is-a-page', $map);
    $this->assertArrayHasKey(RedirectFiles::MOVED . '/web-design/index.html', $files);
    $this->assertArrayHasKey(RedirectFiles::MOVED . '/de/webdesign/index.html', $files);
  }

  /**
   * @covers \Drupal\aincient_export\Controller\MovedAddressController::answer
   */
  public function testFrozenSiteAnswersOnlyFromTheServedSnapshot(): void {
    $dir = sys_get_temp_dir() . '/aincient-moved-' . bin2hex(random_bytes(4));
    mkdir($dir . '/20261209-1000', 0775, TRUE);
    file_put_contents($dir . '/20261209-1000/' . Exporter::MARKER, json_encode(['generator' => 'aincient_export']));
    file_put_contents($dir . '/20261209-1000/' . RedirectFiles::MAP, $this->write(TRUE)[RedirectFiles::MAP]);
    $controller = new MovedAddressController(new SnapshotStore($this->createMock(Exporter::class), $this->createMock(TimeInterface::class), $dir));
    $ask = static function (string $address) use ($controller) {
      $request = Request::create('/atelier/moved-address');
      $request->headers->set('X-Atelier-Old-Address', $address);
      return $controller->answer($request);
    };
    try {
      // Live: nothing is answered.
      $this->assertSame(404, $ask('/web-design')->getStatusCode());

      symlink('20261209-1000', $dir . '/current');
      $hit = $ask('/web-design/?utm=1');
      $this->assertSame(301, $hit->getStatusCode());
      $this->assertSame('/services/web-design', $hit->headers->get('Location'));
      $this->assertSame('/de/leistungen/webdesign', $ask('/de/webdesign')->headers->get('Location'));
      $this->assertSame(404, $ask('/somewhere-else')->getStatusCode());
      $this->assertSame('', $ask('/somewhere-else')->getContent(), 'Never a page.');
    }
    finally {
      exec('rm -rf ' . escapeshellarg($dir));
    }
  }

}
