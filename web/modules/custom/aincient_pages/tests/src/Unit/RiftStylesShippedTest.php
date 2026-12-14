<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Every image style a Rift view mode renders through ships in config/sync.
 *
 * Rift creates a missing `WxHh` / `Nw` style the first time it renders one. On
 * an appliance that is a config entity config/sync does not know: config:status
 * stops being clean (the lane's upgrade gate fails on it) and the next
 * converge's full import deletes the style again, flushing its derivatives.
 * 0.34.0's new image modes first shipped without theirs.
 *
 * The names are derived the way Rift's DefaultBuilder derives them: width =
 * intval(screen × vw%) or the fixed px, times each multiplier; height =
 * intval(width ÷ ratio); `nop` = width only. Plus each fallback_transform.
 */
final class RiftStylesShippedTest extends UnitTestCase {

  public function testEveryRiftViewModeStyleIsShipped(): void {
    $sync = $this->root . '/../config/sync';
    $rift = Yaml::decode((string) file_get_contents("$sync/rift.settings.yml"));
    $screens = $rift['config']['screens'];
    $multipliers = array_map(static fn(string $m) => (float) rtrim($m, 'x'), $rift['config']['multipliers']);

    $expected = [];
    $fallbacks = [$rift['config']['fallback_transform'] ?? ''];
    foreach ($rift['view_modes'] as $mode => $settings) {
      $fallbacks[] = $settings['fallback_transform'] ?? '';
      $sizes = preg_split('/\s+/', trim($settings['sizes'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
      $ratios = preg_split('/\s+/', trim($settings['aspect_ratios'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
      foreach ($sizes as $i => $size) {
        [$screen, $view] = explode(':', $size);
        $view = trim($view, 'px');
        $width = str_ends_with($view, 'vw')
          ? (int) ($screens[$screen]['width'] * (float) rtrim($view, 'vw') / 100)
          : (int) $view;
        $ratio = $ratios[$i] ?? 'nop';
        foreach ($multipliers as $m) {
          $w = (int) ($width * $m);
          if ($ratio === 'nop') {
            $expected["{$w}w"][] = $mode;
            continue;
          }
          [$rw, $rh] = array_map('intval', explode('x', $ratio));
          $expected[$w . 'w' . (int) ($w / ($rw / $rh)) . 'h'][] = $mode;
        }
      }
    }
    foreach (array_filter($fallbacks) as $fallback) {
      $expected[explode('-', $fallback)[0]][] = 'fallback';
    }

    $missing = [];
    foreach ($expected as $style => $modes) {
      if (!is_file("$sync/image.style.$style.yml")) {
        $missing[] = "$style (" . implode(', ', array_unique($modes)) . ')';
      }
    }
    $this->assertSame([], $missing, 'Rift styles not in config/sync; generate them on a dev site and write them to sync.');
  }

  /**
   * The Slides section's bands (C-02, D-03): one crop mode per height, cut at
   * a ratio per screen (portrait on phones, wide on desktops) and one uncut
   * mode, all full-bleed. Their styles are covered by the test above.
   */
  public function testSlidesViewModesAreDeclared(): void {
    $rift = Yaml::decode((string) file_get_contents($this->root . '/../config/sync/rift.settings.yml'));
    $modes = $rift['view_modes'];
    foreach (['slides_medium', 'slides_tall', 'slides_full'] as $mode) {
      $this->assertArrayHasKey($mode, $modes);
      $ratios = preg_split('/\s+/', $modes[$mode]['aspect_ratios']);
      $this->assertCount(5, $ratios, "$mode has a ratio per screen");
      $this->assertNotContains('nop', $ratios, "$mode crops on every screen");
      // Phones get a portrait band (taller than wide), desktops a wide one.
      [$w, $h] = array_map('intval', explode('x', $ratios[0]));
      $this->assertLessThan($h, $w, "$mode is portrait on the smallest screen");
      [$w, $h] = array_map('intval', explode('x', $ratios[4]));
      $this->assertGreaterThan($h, $w, "$mode is wide on the largest screen");
      $this->assertSame('xs:100vw sm:100vw md:100vw lg:100vw xl:100vw', $modes[$mode]['sizes']);
    }
    $this->assertSame('nop nop nop nop nop', $modes['slides_whole']['aspect_ratios']);
  }

}
