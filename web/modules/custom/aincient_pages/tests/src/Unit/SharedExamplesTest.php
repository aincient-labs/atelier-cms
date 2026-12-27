<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Aincient\PageModel\AnchorSlug;
use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Small rules that the browser has as well: both sides read the same examples
 * (`slug.test.ts`).
 *
 * @group aincient
 */
final class SharedExamplesTest extends TestCase {

  public static function anchors(): array {
    return self::read('anchor-examples');
  }

  #[DataProvider('anchors')]
  public function testAnchor(string $text, ?string $anchor): void {
    if (PHP_OS_FAMILY === 'Darwin' && preg_match('/[^\x00-\x7F]/', $text)) {
      $this->markTestSkipped('The letters of macOS differ from those of the image.');
    }
    $this->assertSame($anchor, AnchorSlug::slug($text));
  }

  public static function values(): array {
    return self::read('same-value-examples');
  }

  #[DataProvider('values')]
  public function testSameValue(mixed $a, mixed $b, bool $same): void {
    $this->assertSame($same, WorkingCopyPatch::same($a, $b));
  }

  private static function read(string $name): array {
    return json_decode(file_get_contents(dirname(__DIR__, 2) . "/fixtures/$name.json"), TRUE, 16, JSON_THROW_ON_ERROR)['examples'];
  }

}
