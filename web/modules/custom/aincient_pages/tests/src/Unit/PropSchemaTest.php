<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Aincient\PageModel\FieldTable;
use Aincient\PageModel\PropSchema;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A component's own schema drives its form and keeps its values typed (0667).
 */
#[Group('aincient_pages')]
final class PropSchemaTest extends UnitTestCase {

  private function schema(): array {
    return PropSchema::describe([
      'claim' => ['type' => 'string', 'title' => 'Big claim'],
      'wide' => ['type' => ['boolean', 'null'], 'default' => TRUE],
      'seats' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
      'rating' => ['type' => 'number', 'maximum' => 5],
      'side' => ['type' => 'string', 'enum' => ['left', 'right'], 'meta:enum' => ['left' => 'On the left']],
      'points' => ['type' => 'array', 'items' => ['type' => 'string']],
      'stops' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['day' => ['type' => 'integer'], 'open' => ['type' => 'boolean'], 'place' => ['type' => 'string']]]],
    ]);
  }

  /**
   * Text a form or the assistant stored comes out in the declared type.
   */
  public function testValuesTakeTheDeclaredType(): void {
    $this->assertSame([
      'claim' => 'Yes',
      'wide' => FALSE,
      'seats' => 20,
      'rating' => 4.5,
      'points' => ['One', 'Two'],
      'stops' => [['id' => 'abcd', 'day' => 3, 'open' => TRUE, 'place' => 'Hamburg'], ['place' => 'Kiel']],
      'other' => 'kept',
    ], PropSchema::coerce([
      'claim' => 'Yes',
      'wide' => 'false',
      'seats' => '99',
      'rating' => '4.5',
      'side' => 'above',
      'points' => "One\n\n Two ",
      'stops' => [['id' => 'abcd', 'day' => '3', 'open' => 'true', 'place' => 'Hamburg'], ['day' => 'soon', 'open' => '', 'place' => 'Kiel'], 'junk'],
      'other' => 'kept',
    ], $this->schema()));
  }

  /**
   * A word that is neither yes nor no is no value; a choice ignores capitals.
   */
  public function testAWordThatIsNoYesOrNoIsLeftOut(): void {
    $schema = [
      'open' => ['type' => 'boolean'],
      'mood' => ['type' => 'string', 'enum' => ['calm', 'busy']],
    ];
    $this->assertSame([], PropSchema::coerce(['open' => 'Open', 'mood' => 'stormy'], $schema));
    $this->assertSame(['open' => FALSE, 'mood' => 'calm'], PropSchema::coerce(['open' => 'no', 'mood' => 'Calm'], $schema));
  }

  /**
   * Right values pass through untouched.
   */
  public function testTypedValuesAreUntouched(): void {
    $values = ['wide' => TRUE, 'seats' => 4, 'rating' => 3, 'side' => 'left', 'points' => ['A'], 'stops' => [['day' => 1, 'open' => FALSE]]];
    $this->assertSame($values, PropSchema::coerce($values, $this->schema()));
  }

  /**
   * Own words, then the schema, then the shared table, then the name.
   */
  public function testWhoNamesAField(): void {
    $schema = $this->schema();
    $this->assertSame('Our claim', FieldTable::field('claim', NULL, ['label' => 'Our claim'], $schema['claim'])['label']);
    $this->assertSame('Big claim', FieldTable::field('claim', NULL, [], $schema['claim'])['label']);
    $this->assertSame('Heading', FieldTable::field('heading', NULL, [], ['type' => 'string'])['label']);
    $this->assertSame('Free seats', FieldTable::field('free_seats')['label']);
    $this->assertSame('Seats left', FieldTable::field('day', 'stops', ['label' => 'Seats left', 'control' => 'nonsense'], $schema['stops']['fields']['day'])['label']);
    $this->assertSame(['number', 1, 20], [FieldTable::field('seats', NULL, [], $schema['seats'])['control'], $schema['seats']['min'], $schema['seats']['max']]);
    $this->assertTrue(FieldTable::field('rating', NULL, [], $schema['rating'])['decimal']);
    $this->assertSame(['left' => 'On the left'], FieldTable::field('side', NULL, [], $schema['side'])['options']);
  }

  /**
   * A shared word with another type is not our number box.
   */
  public function testTheTypeWinsOverTheWord(): void {
    $entry = FieldTable::field('limit', NULL, [], ['type' => 'string']);
    $this->assertSame('line', $entry['control']);
    $this->assertArrayNotHasKey('max', $entry);
    $this->assertArrayNotHasKey('help', $entry);
  }

}
