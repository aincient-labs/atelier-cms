<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests that both built stylesheets keep brand fonts evenly spaced.
 *
 * "Noto Emoji" has digits and a very wide space. A brand font saved without a
 * fallback ("Cormorant Garamond") that has not loaded left the emoji font next
 * in line, so Safari drew its spaces between words and every browser drew its
 * digits. And a font with one weight (Anton) got a browser-made bold whose
 * letters ran together.
 *
 * @group aincient
 */
final class FontFallbackIsBuiltTest extends UnitTestCase {

  /**
   * The two stylesheets public pages load.
   */
  public static function stylesheets(): array {
    $custom = dirname(__DIR__, 6);
    return [
      'page shell' => [$custom . '/modules/custom/aincient_pages/assets/aincient-pages.css'],
      'theme' => [$custom . '/themes/custom/aincient_theme/css/aincient-theme.css'],
    ];
  }

  /**
   * A generic family stands between the brand font and the emoji font.
   */
  #[DataProvider('stylesheets')]
  public function testGenericFamilyComesBeforeTheEmojiFont(string $file): void {
    $this->assertFileExists($file);
    $css = (string) file_get_contents($file);
    foreach (['sans' => 'base', 'display' => 'display'] as $role => $family) {
      $this->assertMatchesRegularExpression(
        '/--font-' . $role . ':\s*var\(--font-family-' . $family . '\),[^;}]*\bsans-serif,\s*"Noto Emoji"/',
        $css,
      );
    }
  }

  /**
   * Headings never get a browser-made bold.
   */
  #[DataProvider('stylesheets')]
  public function testHeadingsHaveNoSyntheticBold(string $file): void {
    $this->assertFileExists($file);
    $css = (string) file_get_contents($file);
    $this->assertMatchesRegularExpression('/h1,h2,h3,\.font-display\{font-synthesis-weight:none\}/', $css);
  }

}
