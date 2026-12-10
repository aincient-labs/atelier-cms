<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\Asset\AssetVersion;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The hand-linked asset `?v=` follows content, never mtime (atelier-cms#48).
 */
#[CoversClass(AssetVersion::class)]
#[Group('aincient_core')]
final class AssetVersionTest extends UnitTestCase {

  /**
   * Temp files to remove.
   *
   * @var string[]
   */
  private array $files = [];

  protected function tearDown(): void {
    foreach ($this->files as $f) {
      @unlink($f);
    }
    parent::tearDown();
  }

  private function file(string $content, int $mtime): string {
    $path = tempnam(sys_get_temp_dir(), 'assetv');
    file_put_contents($path, $content);
    touch($path, $mtime);
    clearstatcache(TRUE, $path);
    $this->files[] = $path;
    return $path;
  }

  /**
   * Two releases ship a changed file with the SAME pinned mtime.
   *
   * This is the release-image case: SOURCE_DATE_EPOCH caps every mtime at
   * 1704067200, so the old mtime-based version never moved.
   */
  public function testChangedContentWithPinnedMtimeChangesVersion(): void {
    $old = $this->file('.md\:hidden{}', 1704067200);
    $new = $this->file('.md\:hidden{display:none}', 1704067200);
    $this->assertNotSame(AssetVersion::of($old), AssetVersion::of($new));
  }

  /**
   * Same bytes, different mtime: the browser's copy stays valid.
   */
  public function testSameContentKeepsVersion(): void {
    $a = $this->file('body{}', 1704067200);
    $b = $this->file('body{}', 1800000000);
    $this->assertSame(AssetVersion::of($a), AssetVersion::of($b));
    $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', AssetVersion::of($a));
  }

  /**
   * A file rewritten in place (dev rebuild) gets the new version.
   */
  public function testInPlaceRewriteIsNotServedFromMemo(): void {
    $path = $this->file('a{}', 1704067200);
    $first = AssetVersion::of($path);
    file_put_contents($path, 'a{color:red}');
    touch($path, 1704067200);
    clearstatcache(TRUE, $path);
    $this->assertNotSame($first, AssetVersion::of($path));
  }

  public function testMissingFileIsEmpty(): void {
    $this->assertSame('', AssetVersion::of('/nonexistent/aincient/asset.css'));
  }

  /**
   * Guard: nothing in our code builds a `?v=` from filemtime again.
   */
  public function testNoMtimeCacheBusters(): void {
    $root = dirname(__DIR__, 5);
    $offenders = [];
    foreach (['custom', 'studio'] as $dir) {
      $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
      foreach ($it as $file) {
        $p = $file->getPathname();
        if (str_contains($p, '/node_modules/') || str_contains($p, '/tests/') || !preg_match('/\.(php|module|theme|inc)$/', $p)) {
          continue;
        }
        if (preg_match('/\?v=[\'"]\s*\.\s*@?filemtime\(/', (string) file_get_contents($p))) {
          $offenders[] = substr($p, strlen($root) + 1);
        }
      }
    }
    $this->assertSame([], $offenders, 'Use AssetVersion::of() for ?v= (release images pin mtimes).');
  }

}
