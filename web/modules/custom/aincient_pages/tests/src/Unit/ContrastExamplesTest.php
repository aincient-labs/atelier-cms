<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Aincient\PageModel\ColorContrast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Colour contrast is the same here and in the Identity studio (`colour.ts`).
 *
 * @group aincient
 */
final class ContrastExamplesTest extends TestCase {

  /**
   * @return list<array{string, string, float|int|null}>
   */
  public static function examples(): array {
    return json_decode(file_get_contents(dirname(__DIR__, 2) . '/fixtures/contrast-examples.json'), TRUE, 8, JSON_THROW_ON_ERROR)['examples'];
  }

  #[DataProvider('examples')]
  public function testTheRatio(string $a, string $b, float|int|null $ratio): void {
    // Literals only: neither the tokens nor the resolver are asked.
    $contrast = (new \ReflectionClass(ColorContrast::class))->newInstanceWithoutConstructor();
    $read = new \ReflectionMethod($contrast, 'parse');
    [$one, $two] = [$read->invoke($contrast, $a), $read->invoke($contrast, $b)];
    $this->assertEquals($ratio, $one === NULL || $two === NULL ? NULL : $contrast->ratio($one, $two));
  }

}
