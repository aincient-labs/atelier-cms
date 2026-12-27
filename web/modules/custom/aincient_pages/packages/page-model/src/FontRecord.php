<?php

declare(strict_types=1);

namespace Aincient\PageModel;

/**
 * What Atelier knows about one font (DECISIONS 0663).
 *
 * Kind, weights and fallback belong to the font, not to whoever picks it, so
 * the CSS built around a font is the same whoever named it.
 */
final readonly class FontRecord {

  /**
   * The weights the design tokens can ask for (weight_normal … weight_extrabold).
   */
  private const MIN_WEIGHT = 400;
  private const MAX_WEIGHT = 800;

  /**
   * Builds a record.
   *
   * @param string $name
   *   The family name as Google Fonts spells it.
   * @param string $kind
   *   One of serif, sans, display, mono, hand.
   * @param list<int> $weights
   *   The upright weights the font has.
   * @param array{int, int}|null $range
   *   The weight range of a variable font, NULL for a static one.
   * @param bool $serif
   *   Whether a display font has serifs (picks its fallback).
   * @param bool $loose
   *   Whether headings in this font are set without tightening.
   * @param string $licence
   *   One of ofl, apache, ufl.
   */
  public function __construct(
    public string $name,
    public string $kind,
    public array $weights,
    public ?array $range = NULL,
    public bool $serif = FALSE,
    public bool $loose = FALSE,
    public string $licence = 'ofl',
  ) {}

  /**
   * The CSS fallback fonts, ending in a generic family.
   */
  public function fallback(): string {
    return match (TRUE) {
      $this->kind === 'serif', $this->kind === 'display' && $this->serif => 'Georgia, "Times New Roman", serif',
      $this->kind === 'mono' => 'ui-monospace, monospace',
      $this->kind === 'hand' => 'cursive',
      default => 'ui-sans-serif, system-ui, sans-serif',
    };
  }

  /**
   * The full CSS font-family value: the font, then its fallback.
   */
  public function stack(): string {
    return '"' . $this->name . '", ' . $this->fallback();
  }

  /**
   * The weights to load, as a Google css2 axis (":wght@400..800").
   *
   * Only weights the font has: css2 refuses a list naming any other. A font
   * with nothing in the range the design tokens use gives its nearest weight.
   */
  public function axis(): string {
    if ($this->range !== NULL) {
      $min = max($this->range[0], self::MIN_WEIGHT);
      $max = min($this->range[1], self::MAX_WEIGHT);
      if ($min < $max) {
        return ":wght@$min..$max";
      }
    }
    $weights = array_values(array_filter($this->weights, static fn (int $w): bool => $w >= self::MIN_WEIGHT && $w <= self::MAX_WEIGHT));
    if (!$weights) {
      $nearest = $this->weights;
      usort($nearest, static fn (int $a, int $b): int => abs($a - self::MIN_WEIGHT) <=> abs($b - self::MIN_WEIGHT));
      $weights = array_slice($nearest, 0, 1);
    }
    return ':wght@' . implode(';', $weights);
  }

}
