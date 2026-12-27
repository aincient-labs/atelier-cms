<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Aincient\PageModel\FontPairings;
use Drupal\Tests\UnitTestCase;

/**
 * Tests that every bundled font ships with its licence text.
 *
 * The Open Font License asks for the notice and the licence with every copy.
 * For a new font, save its OFL.txt from github.com/google/fonts as
 * fonts/licenses/<slug>.txt in the module that ships it.
 *
 * @group aincient
 */
final class FontLicensesShipTest extends UnitTestCase {

  /**
   * Each family declared in a module's font CSS has its licence beside it.
   */
  public function testEveryBundledFamilyHasItsLicence(): void {
    $custom = dirname(__DIR__, 4);
    $missing = [];
    $families = 0;
    foreach (['aincient_chat', 'aincient_core', 'aincient_pages'] as $module) {
      $css = '';
      foreach (['/*.css', '/pairings/*.css'] as $pattern) {
        foreach (glob("$custom/$module/fonts$pattern") ?: [] as $file) {
          $css .= file_get_contents($file);
        }
      }
      preg_match_all('/font-family:\s*[\'"]([^\'"]+)[\'"]/', $css, $m);
      foreach (array_unique($m[1]) as $family) {
        $families++;
        $licence = "$module/fonts/licenses/" . FontPairings::slug($family) . '.txt';
        $text = is_file("$custom/$licence") ? (string) file_get_contents("$custom/$licence") : '';
        if (!str_starts_with($text, 'Copyright') || !str_contains($text, 'SIL OPEN FONT LICENSE Version 1.1')) {
          $missing[] = $licence;
        }
      }
    }
    $this->assertGreaterThanOrEqual(15, $families);
    $this->assertSame([], $missing);
  }

}
