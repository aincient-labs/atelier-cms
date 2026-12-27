<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_chat\Unit;

use Drupal\aincient_chat\Chat\BrandOutcome;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The brand assistant never claims a change that was refused.
 *
 * @group aincient
 */
final class BrandOutcomeTest extends UnitTestCase {

  #[DataProvider('outcomes')]
  public function testReply(?string $expected, ?array $written): void {
    $payload = ['commands' => []] + ($written === NULL ? [] : ['written' => $written + ['changes' => [], 'kept' => [], 'refused' => [], 'stopped' => NULL]]);
    $this->assertSame($expected, BrandOutcome::reply([['widget' => 'page_preview', 'payload' => []], ['widget' => 'brand_preview', 'payload' => $payload]]));
  }

  public static function outcomes(): iterable {
    $red = ['label' => 'Main colour', 'code' => 'conflict', 'reason' => 'Ben changed it.'];
    yield 'not in a shared draft' => [NULL, NULL];
    yield 'all of it went in' => [NULL, ['changes' => ['Corners']]];
    yield 'nobody else may write' => ['Nothing was changed. The card above says why.', ['stopped' => ['code' => 'pen_tied', 'reason' => 'x']]];
    yield 'changed by somebody else meanwhile' => ['Nothing was changed. The card above says why.', ['refused' => [$red]]];
    yield 'one in, one not' => ['Changed in the draft: Corners. Not changed: Main colour. The card above says why.', ['changes' => ['Corners', 'Corners'], 'refused' => [$red]]];
    yield 'broken off' => ['Changed in the draft: Corners. The rest was not changed. The card above says why.', ['changes' => ['Corners'], 'stopped' => ['code' => 'closed', 'reason' => 'x']]];
    yield 'reset kept the work of others' => ['Changed in the draft: Corners. Not changed: Heading font. The card above says why.', ['changes' => ['Corners'], 'kept' => ['Heading font']]];
  }

  public function testNoCardNoOpinion(): void {
    $this->assertNull(BrandOutcome::reply([]));
  }

}
