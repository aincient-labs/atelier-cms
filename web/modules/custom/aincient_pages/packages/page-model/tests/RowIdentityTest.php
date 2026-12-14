<?php

declare(strict_types=1);

namespace Aincient\PageModel\Tests;

use Aincient\PageModel\RowIdentity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Stable row ids, per-row merge, translation layering and deltas (0568).
 */
#[CoversClass(RowIdentity::class)]
#[Group('aincient')]
final class RowIdentityTest extends TestCase {

  private const STORED = [
    ['id' => 'aaaa1111', 'image' => 'media:1', 'heading' => 'One', 'fit' => 'whole', 'overlay' => FALSE],
    ['id' => 'bbbb2222', 'image' => 'media:2', 'heading' => 'Two', 'fit' => 'crop'],
  ];

  public function testRowListIsAListOfObjects(): void {
    $this->assertTrue(RowIdentity::isRowList([['a' => 1]]));
    $this->assertFalse(RowIdentity::isRowList([]));
    $this->assertFalse(RowIdentity::isRowList(['a', 'b']));
    $this->assertFalse(RowIdentity::isRowList(['x' => ['a' => 1]]));
    $this->assertFalse(RowIdentity::isRowList([['a', 'b']]));
  }

  public function testDerivedIdsAreStablePerSlotPropAndPosition(): void {
    $props = ['slides' => [['heading' => 'A'], ['heading' => 'B']], 'heading' => 'x'];
    $a = RowIdentity::derive($props, 'slot1');
    $b = RowIdentity::derive($props, 'slot1');
    $this->assertSame($a, $b);
    $this->assertMatchesRegularExpression(RowIdentity::PATTERN, $a['slides'][0]['id']);
    $this->assertNotSame($a['slides'][0]['id'], $a['slides'][1]['id']);
    $this->assertNotSame($a['slides'][0]['id'], RowIdentity::derive($props, 'slot2')['slides'][0]['id']);
    $this->assertSame('x', $a['heading']);
  }

  public function testIdsKeptWhenValidAndUniqueElseReplaced(): void {
    $out = RowIdentity::mint(['rows' => [
      ['id' => 'keep1234', 'a' => 1],
      ['id' => 'keep1234', 'a' => 2],
      ['id' => 'media:3', 'a' => 3],
    ]]);
    $this->assertSame('keep1234', $out['rows'][0]['id']);
    $this->assertNotSame('keep1234', $out['rows'][1]['id']);
    $this->assertMatchesRegularExpression(RowIdentity::PATTERN, $out['rows'][2]['id']);
    $this->assertSame(3, $out['rows'][2]['a']);
  }

  public function testChatEditKeepsFieldsItDidNotSend(): void {
    $out = RowIdentity::mergeRows(self::STORED, [
      ['id' => 'aaaa1111', 'heading' => 'One, new'],
      ['id' => 'bbbb2222', 'heading' => 'Two'],
    ]);
    $this->assertSame(['id' => 'aaaa1111', 'image' => 'media:1', 'heading' => 'One, new', 'fit' => 'whole', 'overlay' => FALSE], $out[0]);
    $this->assertSame('crop', $out[1]['fit']);
  }

  public function testRowsWithoutIdsMatchByPictureThenPosition(): void {
    // Reordered, no ids: the pictures say which is which.
    $out = RowIdentity::mergeRows(self::STORED, [
      ['image' => 'media:2', 'heading' => 'Two'],
      ['image' => 'media:1', 'heading' => 'One'],
    ]);
    $this->assertSame(['bbbb2222', 'aaaa1111'], array_column($out, 'id'));
    $this->assertSame('whole', $out[1]['fit']);
    // No ids, no pictures, same count: by position.
    $out = RowIdentity::mergeRows(self::STORED, [['heading' => 'A'], ['heading' => 'B']]);
    $this->assertSame(['aaaa1111', 'bbbb2222'], array_column($out, 'id'));
    $this->assertSame('whole', $out[0]['fit']);
  }

  public function testNewRemovedAndClearedRows(): void {
    $out = RowIdentity::mergeRows(self::STORED, [
      ['id' => 'bbbb2222', 'fit' => NULL],
      ['heading' => 'Three'],
      ['id' => 'zzzz9999', 'heading' => 'Invented id'],
    ]);
    $this->assertCount(3, $out);
    $this->assertSame('bbbb2222', $out[0]['id']);
    $this->assertArrayNotHasKey('fit', $out[0], 'null clears a field');
    $this->assertSame('media:2', $out[0]['image']);
    $this->assertSame(['heading' => 'Three'], $out[1], 'a new row has no id until the save mints one');
    $this->assertSame(['heading' => 'Invented id'], $out[2], 'an id matching nothing is not kept');
  }

  public function testSymmetricOverlaySourceDecidesRows(): void {
    $lang = [['id' => 'bbbb2222', 'heading' => 'Zwei'], ['id' => 'cccc3333', 'heading' => 'Extra']];
    $out = RowIdentity::overlay(self::STORED, $lang, TRUE);
    $this->assertCount(2, $out);
    $this->assertSame('One', $out[0]['heading']);
    $this->assertSame(['id' => 'bbbb2222', 'image' => 'media:2', 'heading' => 'Zwei', 'fit' => 'crop'], $out[1]);
  }

  public function testAsymmetricTranslationListWinsWhole(): void {
    $lang = [['id' => 'bbbb2222', 'heading' => 'Zwei'], ['id' => 'cccc3333', 'heading' => 'Eigene']];
    $this->assertSame($lang, RowIdentity::overlay(self::STORED, $lang, FALSE));
  }

  public function testATranslatorCanClearARowField(): void {
    $delta = RowIdentity::diffProps(['slides' => self::STORED], ['slides' => [
      ['id' => 'aaaa1111', 'image' => 'media:1', 'heading' => '', 'fit' => 'whole', 'overlay' => FALSE],
      self::STORED[1],
    ]]);
    $out = RowIdentity::overlay(self::STORED, $delta['slides'], TRUE);
    $this->assertSame('', $out[0]['heading']);
  }

  public function testReorderWithoutIdsPairsByName(): void {
    $tiers = [
      ['id' => 'basic001', 'name' => 'Basic', 'price' => '9'],
      ['id' => 'pro00002', 'name' => 'Pro', 'price' => '29'],
      ['id' => 'ent00003', 'name' => 'Enterprise', 'price' => '99'],
    ];
    $out = RowIdentity::mergeRows($tiers, [['name' => 'Enterprise'], ['name' => 'Basic'], ['name' => 'Pro']]);
    $this->assertSame(['ent00003', 'basic001', 'pro00002'], array_column($out, 'id'));
    $this->assertSame('99', $out[0]['price']);
    // A question added to a text-only list: the others keep their ids.
    $faq = [['id' => 'q0000001', 'question' => 'A?', 'answer' => 'a'], ['id' => 'q0000002', 'question' => 'B?', 'answer' => 'b']];
    $out = RowIdentity::mergeRows($faq, [['question' => 'A?'], ['question' => 'New?', 'answer' => 'n'], ['question' => 'B?']]);
    $this->assertSame('q0000001', $out[0]['id']);
    $this->assertArrayNotHasKey('id', $out[1]);
    $this->assertSame(['id' => 'q0000002', 'question' => 'B?', 'answer' => 'b'], $out[2]);
  }

  public function testLegacyTranslationListWithoutIdsWinsWhole(): void {
    $lang = [['heading' => 'Nur eins']];
    $this->assertSame($lang, RowIdentity::overlay(self::STORED, $lang, TRUE));
  }

  public function testTranslationStoresOnlyWhatDiffers(): void {
    $source = ['heading' => 'Hello', 'fit' => 'whole', 'slides' => self::STORED];
    $lang = [
      'heading' => 'Hallo',
      'fit' => 'whole',
      'slides' => [
        ['id' => 'aaaa1111', 'image' => 'media:1', 'heading' => 'Eins', 'fit' => 'whole', 'overlay' => FALSE],
        ['id' => 'bbbb2222', 'image' => 'media:2', 'heading' => 'Two', 'fit' => 'crop'],
      ],
    ];
    $this->assertSame([
      'heading' => 'Hallo',
      'slides' => [['id' => 'aaaa1111', 'heading' => 'Eins']],
    ], RowIdentity::diffProps($source, $lang));
  }

  public function testDeltaOverlaysBackToTheTranslation(): void {
    $lang = [
      ['id' => 'aaaa1111', 'image' => 'media:1', 'heading' => 'Eins', 'fit' => 'whole', 'overlay' => FALSE],
      ['id' => 'bbbb2222', 'image' => 'media:9', 'heading' => 'Zwei', 'fit' => 'crop'],
    ];
    $delta = RowIdentity::diffProps(['slides' => self::STORED], ['slides' => $lang]);
    $this->assertTrue(RowIdentity::same($lang, RowIdentity::overlay(self::STORED, $delta['slides'], TRUE)));
  }

  public function testAdoptIdsOnlyForAListWithNoIds(): void {
    $out = RowIdentity::adoptIds(self::STORED, [['image' => 'media:2'], ['image' => 'media:1']]);
    $this->assertSame(['bbbb2222', 'aaaa1111'], array_column($out, 'id'));
    $mixed = [['id' => 'aaaa1111'], ['heading' => 'new']];
    $this->assertSame($mixed, RowIdentity::adoptIds(self::STORED, $mixed));
  }

  public function testSameIgnoresRowIdsAndKeyOrder(): void {
    $this->assertTrue(RowIdentity::same([['id' => 'x1x1', 'a' => 1, 'b' => 2]], [['b' => 2, 'a' => 1]]));
    $this->assertFalse(RowIdentity::same([['a' => 1]], [['a' => 2]]));
  }

}
