<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\WorkingCopy\WorkingCopyFormat;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormatException;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one list of a kind's formats (0649): every step is taken in turn, and a
 * format without its notes or its step is not accepted at all.
 *
 * @group aincient_core
 */
final class WorkingCopyFormatsTest extends TestCase {

  public function testEveryStepInTurn(): void {
    $add = static fn(string $word): \Closure => static fn(array $d): array => ['words' => [...$d['words'], $word]];
    $formats = new WorkingCopyFormats('x', [
      new WorkingCopyFormat('x/1', '1', 'First.'),
      new WorkingCopyFormat('x/2', '2', 'Two.', $add('two')),
      new WorkingCopyFormat('x/3', '3', 'Three.', $add('three')),
    ]);
    $this->assertSame('x/3', $formats->current());
    $this->assertSame(['words' => ['one', 'two', 'three']], $formats->upgrade(['words' => ['one']], 'x/1'));
    $this->assertSame(['words' => ['three']], $formats->upgrade(['words' => []], 'x/2'));
    $this->assertSame(['words' => []], $formats->upgrade(['words' => []], 'x/3'));
    foreach (['x/4', 'x', '', 'y/1'] as $unknown) {
      try {
        $formats->upgrade([], $unknown);
        $this->fail("$unknown was read.");
      }
      catch (WorkingCopyFormatException) {
      }
    }
  }

  public function testAStepThatMissesAFieldFails(): void {
    $formats = new WorkingCopyFormats('x', [
      new WorkingCopyFormat('x/1', '1', 'First.'),
      new WorkingCopyFormat('x/2', '2', 'Two.', static fn(array $d): array => ['text' => $d['body']]),
    ]);
    $this->expectException(WorkingCopyFormatException::class);
    $formats->upgrade(['odd' => 'Milk'], 'x/1');
  }

  #[DataProvider('incomplete')]
  public function testNothingIsLeftOut(array $formats): void {
    $this->expectException(\LogicException::class);
    new WorkingCopyFormats('x', $formats);
  }

  public static function incomplete(): array {
    $first = new WorkingCopyFormat('x/1', '1', 'First.');
    $step = static fn(array $d): array => $d;
    return [
      'none at all' => [[]],
      'another kind' => [[new WorkingCopyFormat('y/1', '1', 'First.')]],
      'a number left out' => [[$first, new WorkingCopyFormat('x/3', '2', 'Three.', $step)]],
      'no version' => [[$first, new WorkingCopyFormat('x/2', '', 'Two.', $step)]],
      'no notes' => [[$first, new WorkingCopyFormat('x/2', '2', ' ', $step)]],
      'no step' => [[$first, new WorkingCopyFormat('x/2', '2', 'Two.')]],
      'a first with a step' => [[new WorkingCopyFormat('x/1', '1', 'First.', $step)]],
    ];
  }

}
