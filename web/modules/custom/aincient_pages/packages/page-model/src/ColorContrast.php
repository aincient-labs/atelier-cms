<?php

declare(strict_types=1);

namespace Aincient\PageModel;

/**
 * Computes WCAG contrast for the design system's declared surface/on-colour
 * pairs (the tokens carrying an `on:` key in design-tokens.yml).
 *
 * The pairing convention guarantees every surface ships the text colour meant
 * to sit on it; this is the safety net that catches a low-contrast pairing
 * before it reaches a reader. It is ADVISORY — preview/publish surface the
 * ratio + pass/fail so the agent self-corrects and the human sees a warning,
 * but it does not hard-block (see BrandController::save / PreviewBrand).
 *
 * A colour value may be a raw `#hex`, `rgb()/rgba()`, `oklch()`, or a
 * `var(--token)` reference — so we resolve the var() chain through the
 * effective token map (overrides over registry defaults) and the Tier 0
 * Tailwind base palette, then convert to linear sRGB for the WCAG ratio.
 * Values we cannot parse (unknown function, alpha-only, etc.) are skipped
 * rather than guessed — a pair we can't assess is reported as `null` ratio.
 */
final class ColorContrast {

  /** WCAG AA for normal body text. */
  public const AA_NORMAL = 4.5;

  /** Recursion guard for var() chains. */
  private const MAX_DEPTH = 12;

  public function __construct(
    private readonly DesignTokens $tokens,
    private readonly TokenResolver $resolver,
  ) {}

  /**
   * A contrast report for every declared surface/on pair, evaluated against the
   * given token overrides merged over the registry defaults (so it reflects
   * exactly what a preview/publish would render).
   *
   * @param array<string, string> $overrides
   *   Token name => value overrides (e.g. a studio draft or saved brand).
   *
   * @return list<array{surface: string, on: string, surfaceValue: string, onValue: string, ratio: float|null, passes: bool|null}>
   *   One entry per pair. `ratio`/`passes` are NULL when a colour could not be
   *   resolved to a concrete value.
   */
  public function pairReport(array $overrides = []): array {
    $effective = $this->effective($overrides);
    $byCssVar = $this->cssVarToName();
    $tw = $this->tokens->tailwindValues();

    $out = [];
    foreach ($this->tokens->pairs() as $pair) {
      $surface = $pair['surface'];
      $on = $pair['on'];
      $surfaceValue = (string) ($effective[$surface] ?? '');
      $onValue = (string) ($effective[$on] ?? '');

      $a = $this->toLinear($surfaceValue, $effective, $byCssVar, $tw);
      $b = $this->toLinear($onValue, $effective, $byCssVar, $tw);
      $ratio = ($a !== NULL && $b !== NULL) ? $this->ratio($a, $b) : NULL;

      $out[] = [
        'surface' => $surface,
        'on' => $on,
        'surfaceValue' => $surfaceValue,
        'onValue' => $onValue,
        'ratio' => $ratio,
        'passes' => $ratio === NULL ? NULL : $ratio >= self::AA_NORMAL,
      ];
    }
    return $out;
  }

  /**
   * The subset of {@see pairReport} entries that resolved to a concrete ratio
   * and fail AA — the warnings worth showing.
   *
   * @return list<array{surface: string, on: string, surfaceValue: string, onValue: string, ratio: float|null, passes: bool|null}>
   */
  public function failures(array $overrides = []): array {
    return array_values(array_filter(
      $this->pairReport($overrides),
      static fn (array $r) => $r['passes'] === FALSE,
    ));
  }

  /**
   * A contrast report for every accent text × surface combination templates
   * render that is NOT the surface's declared on-colour (the `legible_on`
   * combos — e.g. brand `primary` text on the neutral background/muted/card
   * surfaces). Same var()-resolution and AA threshold as {@see pairReport};
   * reported separately because the surface/on contract is the hard guarantee
   * while these are advisory — a brand that darkens a neutral surface can leave
   * its accent text unreadable there even though every `on:` pair passes.
   *
   * @param array<string, string> $overrides
   *   Token name => value overrides (a studio draft or saved brand).
   *
   * @return list<array{text: string, surface: string, textValue: string, surfaceValue: string, ratio: float|null, passes: bool|null}>
   */
  public function legibilityReport(array $overrides = []): array {
    $effective = $this->effective($overrides);
    $byCssVar = $this->cssVarToName();
    $tw = $this->tokens->tailwindValues();

    $out = [];
    foreach ($this->tokens->legiblePairs() as $combo) {
      $text = $combo['text'];
      $surface = $combo['surface'];
      $textValue = (string) ($effective[$text] ?? '');
      $surfaceValue = (string) ($effective[$surface] ?? '');

      $a = $this->toLinear($textValue, $effective, $byCssVar, $tw);
      $b = $this->toLinear($surfaceValue, $effective, $byCssVar, $tw);
      $ratio = ($a !== NULL && $b !== NULL) ? $this->ratio($a, $b) : NULL;

      $out[] = [
        'text' => $text,
        'surface' => $surface,
        'textValue' => $textValue,
        'surfaceValue' => $surfaceValue,
        'ratio' => $ratio,
        'passes' => $ratio === NULL ? NULL : $ratio >= self::AA_NORMAL,
      ];
    }
    return $out;
  }

  /**
   * The subset of {@see legibilityReport} entries that resolved to a concrete
   * ratio and fail AA — the advisory accent warnings worth showing.
   *
   * @return list<array{text: string, surface: string, textValue: string, surfaceValue: string, ratio: float|null, passes: bool|null}>
   */
  public function legibilityFailures(array $overrides = []): array {
    return array_values(array_filter(
      $this->legibilityReport($overrides),
      static fn (array $r) => $r['passes'] === FALSE,
    ));
  }

  /**
   * The WCAG contrast ratio between two linear-sRGB colours, 1.0–21.0.
   *
   * @param array{0: float, 1: float, 2: float} $a
   * @param array{0: float, 1: float, 2: float} $b
   */
  public function ratio(array $a, array $b): float {
    $la = $this->luminance($a);
    $lb = $this->luminance($b);
    [$hi, $lo] = $la >= $lb ? [$la, $lb] : [$lb, $la];
    return round(($hi + 0.05) / ($lo + 0.05), 2);
  }

  /**
   * Whether a colour TOKEN renders dark: white reads better on it than black.
   *
   * The same test WCAG uses to pick black or white text (luminance below
   * ~0.179, where the two contrasts meet). The site chrome uses it to choose
   * between the logo and the logo for dark backgrounds per surface (DECISIONS
   * 0559). NULL when the token does not resolve to a colour we can parse.
   *
   * @param string $token
   *   A design-token name (e.g. `site_footer_bg`, `background`).
   * @param array<string, string> $overrides
   *   Token overrides (the saved brand or a studio draft).
   */
  public function isDark(string $token, array $overrides = []): ?bool {
    $effective = $this->effective($overrides);
    if (!array_key_exists($token, $effective)) {
      return NULL;
    }
    $rgb = $this->toLinear((string) $effective[$token], $effective, $this->cssVarToName(), $this->tokens->tailwindValues());
    if ($rgb === NULL) {
      return NULL;
    }
    return $this->ratio($rgb, [1.0, 1.0, 1.0]) > $this->ratio($rgb, [0.0, 0.0, 0.0]);
  }

  /**
   * The effective value of every token: a known override, else its default.
   *
   * Overrides may be keyed by token name or css_var — {@see TokenResolver} owns
   * that tolerance so every consumer gets it.
   *
   * @return array<string, string>
   */
  private function effective(array $overrides): array {
    return $this->resolver->effective($overrides);
  }

  /** @return array<string, string> css_var => token name. */
  private function cssVarToName(): array {
    return $this->resolver->cssVarToName();
  }

  /**
   * Resolve a CSS colour value to linear sRGB [r, g, b] in 0..1, following any
   * var() reference through the token map then the Tailwind base palette.
   *
   * @return array{0: float, 1: float, 2: float}|null
   */
  private function toLinear(string $value, array $effective, array $byCssVar, array $tw, int $depth = 0): ?array {
    $value = trim($value);
    if ($value === '' || $depth > self::MAX_DEPTH) {
      return NULL;
    }
    if (stripos($value, 'var(') === 0) {
      if (!preg_match('/var\(\s*(--[a-z0-9-]+)/i', $value, $m)) {
        return NULL;
      }
      $cssVar = ltrim($m[1], '-');
      // A reference to another design token: resolve its effective value.
      if (isset($byCssVar[$cssVar])) {
        return $this->toLinear((string) ($effective[$byCssVar[$cssVar]] ?? ''), $effective, $byCssVar, $tw, $depth + 1);
      }
      // A reference to a Tier 0 Tailwind swatch (--color-*).
      if (isset($tw[$cssVar])) {
        return $this->toLinear($tw[$cssVar], $effective, $byCssVar, $tw, $depth + 1);
      }
      return NULL;
    }
    return $this->parse($value);
  }

  /**
   * Parse a concrete colour literal (#hex, rgb(), oklch()) to linear sRGB.
   *
   * @return array{0: float, 1: float, 2: float}|null
   */
  private function parse(string $value): ?array {
    $value = trim($value);

    // #rgb / #rrggbb
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value, $m)) {
      $hex = $m[1];
      if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
      }
      return [
        $this->srgbToLinear(hexdec(substr($hex, 0, 2)) / 255),
        $this->srgbToLinear(hexdec(substr($hex, 2, 2)) / 255),
        $this->srgbToLinear(hexdec(substr($hex, 4, 2)) / 255),
      ];
    }

    // rgb()/rgba() — comma or space separated; alpha ignored (treated opaque).
    if (preg_match('/^rgba?\(([^)]+)\)$/i', $value, $m)) {
      $parts = preg_split('/[\s,\/]+/', trim($m[1])) ?: [];
      if (count($parts) < 3) {
        return NULL;
      }
      $chan = static function (string $p): ?float {
        if (!is_numeric(rtrim($p, '%'))) {
          return NULL;
        }
        $n = (float) rtrim($p, '%');
        return str_ends_with($p, '%') ? $n / 100 : $n / 255;
      };
      $r = $chan($parts[0]);
      $g = $chan($parts[1]);
      $b = $chan($parts[2]);
      if ($r === NULL || $g === NULL || $b === NULL) {
        return NULL;
      }
      return [$this->srgbToLinear($r), $this->srgbToLinear($g), $this->srgbToLinear($b)];
    }

    // oklch(L C H) — L as 0..1 or %, C absolute, H in degrees; alpha ignored.
    if (preg_match('/^oklch\(([^)]+)\)$/i', $value, $m)) {
      $parts = preg_split('/[\s,]+/', trim(preg_replace('#/.*$#', '', $m[1]) ?? '')) ?: [];
      if (count($parts) < 3) {
        return NULL;
      }
      // CSS Color 4: a `none` (missing) channel computes as 0 — Tailwind
      // ≥ 4.3.5 writes its greys as `oklch(97% 0 none)`.
      $parts = array_map(static fn(string $p): string => strcasecmp($p, 'none') === 0 ? '0' : $p, $parts);
      $l = rtrim($parts[0], '%');
      $c = $parts[1];
      $h = rtrim($parts[2], 'deg');
      if (!is_numeric($l) || !is_numeric($c) || !is_numeric($h)) {
        return NULL;
      }
      $lightness = str_ends_with($parts[0], '%') ? (float) $l / 100 : (float) $l;
      return $this->oklchToLinear($lightness, (float) $c, (float) $h);
    }

    return NULL;
  }

  /** sRGB channel (0..1) → linear-light. */
  private function srgbToLinear(float $c): float {
    return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
  }

  /**
   * OKLCH → linear sRGB [r, g, b], clamped to 0..1 (Björn Ottosson's matrices).
   *
   * @return array{0: float, 1: float, 2: float}
   */
  private function oklchToLinear(float $l, float $c, float $h): array {
    $hr = deg2rad($h);
    $a = $c * cos($hr);
    $b = $c * sin($hr);

    $l_ = $l + 0.3963377774 * $a + 0.2158037573 * $b;
    $m_ = $l - 0.1055613458 * $a - 0.0638541728 * $b;
    $s_ = $l - 0.0894841775 * $a - 1.2914855480 * $b;

    $l3 = $l_ ** 3;
    $m3 = $m_ ** 3;
    $s3 = $s_ ** 3;

    $r = 4.0767416621 * $l3 - 3.3077115913 * $m3 + 0.2309699292 * $s3;
    $g = -1.2684380046 * $l3 + 2.6097574011 * $m3 - 0.3413193965 * $s3;
    $bl = -0.0041960863 * $l3 - 0.7034186147 * $m3 + 1.7076147010 * $s3;

    $clamp = static fn (float $x): float => max(0.0, min(1.0, $x));
    return [$clamp($r), $clamp($g), $clamp($bl)];
  }

  /**
   * WCAG relative luminance from linear-sRGB [r, g, b].
   *
   * @param array{0: float, 1: float, 2: float} $rgb
   */
  private function luminance(array $rgb): float {
    return 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
  }

  /**
   * A #rrggbb approximation of a colour value, or NULL.
   *
   * Grounding aid for the agent: models recognise a tint in hex far more
   * reliably than in oklch() (oklch(0.98 0.01 0) reads as "white" to a model
   * but renders #FFF6F8 — pink), so everywhere we echo brand state back into a
   * prompt we annotate colours with their hex equivalent.
   *
   * A `var()` reference is FOLLOWED (registry tokens, then the Tier-0 Tailwind
   * palette) rather than skipped — the same resolution the contrast reports
   * use. Leaving it unresolved was a real bug: a swatch picked from the studio's
   * Tailwind grid reached the colour specialist as the opaque literal
   * `var(--color-yellow-100)`, so a relative request ("make primary darker")
   * had no number to work from and the model anchored on the only concrete
   * primary in the prompt — the SAVED palette — and darkened that instead.
   *
   * Returns NULL for values that are already hex (nothing to add) and for
   * anything that does not resolve to a concrete colour.
   *
   * @param string $value
   *   The colour value: a literal, or a `var(--token)` reference to follow.
   * @param array<string, string> $overrides
   *   Token overrides the reference should resolve against (a studio draft or
   *   saved brand), keyed by token name OR css_var. Without them a reference
   *   resolves against the registry defaults.
   */
  public function hexApproximation(string $value, array $overrides = []): ?string {
    $value = trim($value);
    if ($value === '' || $value[0] === '#') {
      return NULL;
    }
    $linear = $this->toLinear(
      $value,
      $this->effective($overrides),
      $this->cssVarToName(),
      $this->tokens->tailwindValues(),
    );
    if ($linear === NULL) {
      return NULL;
    }
    $hex = '#';
    foreach ($linear as $channel) {
      $hex .= str_pad(dechex((int) round($this->linearToSrgb($channel) * 255)), 2, '0', STR_PAD_LEFT);
    }
    return strtoupper($hex);
  }

  /**
   * The parenthesised grounding suffix to append when echoing a colour into a
   * prompt — '' when there is nothing useful to add.
   *
   * ONE renderer for every model-facing echo, so the live-draft lines and the
   * saved-palette line cannot drift apart again. A concrete literal gets its
   * hex (`(≈ #AB5637)`); a `var()` reference also gets the literal it resolves
   * to (`(= oklch(97.3% 0.071 103.193) ≈ #FEFCE8)`), because a relative edit
   * needs the numbers, not just the colour's identity.
   *
   * @param string $value
   *   The colour value being echoed.
   * @param array<string, string> $overrides
   *   Token overrides to resolve a reference against, keyed by token name OR
   *   css_var.
   */
  public function colorEcho(string $value, array $overrides = []): string {
    $value = trim($value);
    $hex = $this->hexApproximation($value, $overrides);
    if ($hex === NULL) {
      return '';
    }
    if (stripos($value, 'var(') !== 0) {
      return ' (≈ ' . $hex . ')';
    }
    $literal = $this->resolveToLiteral($value, $overrides);
    return $literal === NULL || $literal === $hex
      ? ' (≈ ' . $hex . ')'
      : ' (= ' . $literal . ' ≈ ' . $hex . ')';
  }

  /**
   * Follow a `var()` chain to the concrete COLOUR literal behind it, or NULL
   * when it does not land on one. A value that is already a colour literal is
   * returned unchanged.
   *
   * The chain-walking itself belongs to {@see TokenResolver}; this adds only
   * the colour-specific requirement that the endpoint actually parse as one.
   *
   * @param array<string, string> $overrides
   *   Token overrides, keyed by token name OR css_var.
   */
  public function resolveToLiteral(string $value, array $overrides = []): ?string {
    $resolved = $this->resolver->resolve($value, $overrides);
    return ($resolved === NULL || $this->parse($resolved) === NULL) ? NULL : $resolved;
  }

  /** Linear-light channel (0..1) → gamma-encoded sRGB (0..1). */
  private function linearToSrgb(float $c): float {
    $c = max(0.0, min(1.0, $c));
    return $c <= 0.0031308 ? $c * 12.92 : 1.055 * $c ** (1 / 2.4) - 0.055;
  }

}
