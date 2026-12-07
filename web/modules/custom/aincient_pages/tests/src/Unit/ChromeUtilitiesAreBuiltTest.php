<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards that every utility the chrome Twig names exists in BOTH built bundles.
 *
 * The chrome components write their height utilities as Twig *literal maps*
 * precisely so Tailwind v4's content scanner can see them — but that only helps
 * if the CSS is actually rebuilt. Two independent Tailwind builds consume the
 * same components:
 *
 *   - web/themes/custom/aincient_theme/css/aincient-theme.css  (public front end)
 *   - web/modules/custom/aincient_pages/assets/aincient-pages.css  (preview iframe)
 *
 * Both are committed build artifacts, and nothing about editing a Twig template
 * forces either to be regenerated. That has now failed twice: DECISIONS 0271
 * shipped `logo_size` with `h-5`/`h-6`/`max-h-full` missing from the theme
 * bundle (caught pre-ship, rebuilt), and the module bundle was left stale
 * anyway — so `logo_size: small` rendered the logo at the 480x480 derivative's
 * intrinsic size in the Globals studio preview while the front end was correct.
 *
 * A missing utility is invisible in review (the Twig is right, the props are
 * right, the tests pass) and only shows up as a visually broken preview, which
 * is why this is asserted mechanically rather than trusted to a rebuild habit.
 *
 * @group aincient_pages
 */
final class ChromeUtilitiesAreBuiltTest extends TestCase {

  /**
   * Built stylesheets that must contain every chrome utility, keyed by label.
   */
  private const BUNDLES = [
    'front end (aincient_theme)' => 'web/themes/custom/aincient_theme/css/aincient-theme.css',
    'preview iframe (aincient_pages)' => 'web/modules/custom/aincient_pages/assets/aincient-pages.css',
  ];

  /**
   * Chrome components whose class attributes drive the assertions.
   */
  private const COMPONENTS = [
    'web/modules/custom/atelier/components/site-header/site-header.twig',
    'web/modules/custom/atelier/components/site-footer/site-footer.twig',
  ];

  /**
   * The repository root, found by walking up to the composer.json that owns it.
   *
   * Walked rather than counted with dirname($x, N): the depth is easy to get
   * wrong by one and the resulting failure ("component missing") reads like the
   * real defect this test hunts for.
   */
  private function repoRoot(): string {
    $dir = __DIR__;
    while ($dir !== dirname($dir)) {
      if (is_file("$dir/composer.json") && is_dir("$dir/web/modules/custom")) {
        return $dir;
      }
      $dir = dirname($dir);
    }
    self::fail('Could not locate the repository root from ' . __DIR__);
  }

  /**
   * Variant utilities the language switcher depends on, in their MINIFIED
   * selector spelling (Tailwind escapes `:` and `/`).
   *
   * These are not sizing steps so the `h-N` regex below cannot find them, but
   * they fail exactly the same silent way: the switcher's popover is revealed
   * purely by `group-hover`/`group-focus-within` and its trigger label swaps on
   * a breakpoint, so a stale bundle leaves a dropdown that never opens and an
   * endonym that never shows — with correct Twig and passing tests. This bit in
   * review during the 9-language rework (DECISIONS 0420).
   *
   * Escaped spellings are asserted as-written rather than derived, because the
   * escaping is the part that is easy to get wrong in both directions.
   */
  private const SWITCHER_UTILITIES = [
    'max-sm\\:hidden',
    'sm\\:hidden',
    'group-hover\\/lang\\:opacity-100',
    'group-hover\\/lang\\:pointer-events-auto',
    'group-focus-within\\/lang\\:opacity-100',
    'group-focus-within\\/lang\\:pointer-events-auto',
  ];

  /**
   * Utilities the narrow-screen menu depends on (atelier-cms#40).
   *
   * Same silent failure as the switcher: `md:hidden` is what hides the menu
   * button on desktop, `has-[details[open]]:z-30` lifts a non-sticky header
   * above the page while the panel is open, `min-h-11` is the 44px touch
   * target, and the marker rule hides Safari's disclosure triangle. A stale
   * bundle would show the button on desktop or a panel under the content.
   */
  private const MOBILE_MENU_UTILITIES = [
    'md\\:hidden',
    'has-\\[details\\[open\\]\\]\\:z-30',
    'min-h-11',
    'inset-x-0',
    'overscroll-contain',
    'border-l',
    '\\[\\&\\:\\:-webkit-details-marker\\]\\:hidden',
  ];

  /**
   * Utilities named in the chrome Twig that Tailwind must have emitted.
   *
   * Deliberately narrow: sizing utilities chosen by a prop value, which are the
   * ones that silently vanish from a stale bundle and visibly break layout. A
   * broader sweep of every class in the templates would drag in variants whose
   * selector spelling (escaping, nesting) makes a literal match unreliable.
   */
  private function expectedUtilities(): array {
    $root = $this->repoRoot();
    $found = [];
    foreach (self::COMPONENTS as $relative) {
      $path = "$root/$relative";
      self::assertFileExists($path, "Chrome component missing: $relative");
      $twig = (string) file_get_contents($path);

      // Height steps from the literal maps, e.g. {'small': 'h-6', ...}.
      preg_match_all("/'(h-\d+)'/", $twig, $m);
      $found = array_merge($found, $m[1]);

      // Constraints written directly onto the logo img.
      foreach (['max-h-full'] as $utility) {
        if (str_contains($twig, $utility)) {
          $found[] = $utility;
        }
      }
    }
    $found = array_merge($found, self::SWITCHER_UTILITIES, self::MOBILE_MENU_UTILITIES);
    $found = array_values(array_unique($found));
    sort($found);

    // If this ever comes back empty the regex has drifted and the test would
    // pass vacuously — the exact failure mode it exists to prevent.
    self::assertNotEmpty($found, 'Parsed no utilities from the chrome components.');

    return $found;
  }

  /**
   * Every utility the chrome names must be present in every built bundle.
   */
  public function testChromeUtilitiesArePresentInEveryBuiltBundle(): void {
    $root = $this->repoRoot();
    $utilities = $this->expectedUtilities();

    foreach (self::BUNDLES as $label => $relative) {
      $path = "$root/$relative";
      self::assertFileExists($path, "Built stylesheet missing: $relative");
      $css = (string) file_get_contents($path);

      $missing = [];
      foreach ($utilities as $utility) {
        // Minified Tailwind emits a plain utility as `.h-6{height:...}` but a
        // GROUP variant as `.group-hover\\/lang\\:opacity-100:is(…){…}` — so the
        // terminator is `{` or `:`, not `{` alone. Anchor on "next character
        // cannot continue a class name" instead: that still stops `.h-6` being
        // satisfied by `.h-60`, and stops a leading-`.` match inside `.max-h-6`.
        if (!preg_match('/\\.' . preg_quote($utility, '/') . '(?![\\w-])/', $css)) {
          $missing[] = $utility;
        }
      }

      self::assertSame([], $missing, sprintf(
        "%s is stale — missing %s.\nThe chrome Twig names these utilities but %s does not define them, so the affected sizes render unstyled.\nRebuild it: npm run build in %s",
        $label,
        implode(', ', $missing),
        $relative,
        str_starts_with($relative, 'web/themes')
          ? 'web/themes/custom/aincient_theme'
          : 'web/modules/custom/aincient_pages',
      ));
    }
  }

}
