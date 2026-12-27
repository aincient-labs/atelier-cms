<?php

declare(strict_types=1);

namespace Aincient\PageModel\Tests;

use Aincient\PageModel\FontCatalogue;
use Aincient\PageModel\FontPairings;
use Aincient\PageModel\TokenValue;
use PHPUnit\Framework\TestCase;

/**
 * The font records: real weights, a safe fallback, a licence (DECISIONS 0663).
 */
final class FontCatalogueTest extends TestCase {

  public function testAntonHasOneWeightAndIsNotTightened(): void {
    $anton = (new FontCatalogue())->find('Anton');
    $this->assertSame([400], $anton->weights);
    $this->assertSame(':wght@400', $anton->axis());
    $this->assertTrue($anton->loose);
  }

  public function testNameIsFoundInAnyCase(): void {
    $font = (new FontCatalogue())->find(' cormorant garamond ');
    $this->assertSame('Cormorant Garamond', $font->name);
    $this->assertSame('"Cormorant Garamond", Georgia, "Times New Roman", serif', $font->stack());
    $this->assertSame(':wght@400..700', $font->axis());
    $this->assertFalse($font->loose);
  }

  public function testUnknownFontHasNoRecord(): void {
    $this->assertNull((new FontCatalogue())->find('Not A Real Font'));
    $this->assertNull((new FontCatalogue())->find(''));
  }

  public function testAFontWithoutTheUsualWeightsGivesItsNearest(): void {
    $this->assertSame(':wght@300', (new FontCatalogue())->find('Buda')->axis());
  }

  public function testEveryRecordGivesAValidStack(): void {
    $catalogue = new FontCatalogue();
    $names = array_keys(require dirname(__DIR__) . '/data/fonts.php');
    $this->assertGreaterThan(1500, count($names));
    foreach ($names as $name) {
      $font = $catalogue->find((string) $name);
      $this->assertTrue(TokenValue::isValid('font-family', $font->stack()), $name);
      $this->assertMatchesRegularExpression('/(serif|monospace|cursive)$/', $font->stack());
      $this->assertMatchesRegularExpression('/^:wght@\d+(\.\.\d+|(;\d+)*)$/', $font->axis(), $name);
    }
  }

  public function testEveryBundledFontHasARecord(): void {
    foreach ([...FontPairings::bundledFamilies(), ...FontPairings::DEFAULT_FAMILIES] as $family) {
      $this->assertNotNull((new FontCatalogue())->find($family), $family);
    }
  }

  public function testLicenceNamesTheCopyrightAndTheTerms(): void {
    $catalogue = new FontCatalogue();
    $lora = $catalogue->licenceText($catalogue->find('Lora'));
    $this->assertStringContainsString('Reserved Font Name "Lora"', $lora);
    $this->assertStringContainsString('SIL Open Font License, Version 1.1', $lora);
    $this->assertStringContainsString('Apache License', $catalogue->licenceText($catalogue->find('Roboto Slab')));
    $this->assertStringContainsString('UBUNTU FONT LICENCE', $catalogue->licenceText($catalogue->find('Ubuntu')));
  }

}
