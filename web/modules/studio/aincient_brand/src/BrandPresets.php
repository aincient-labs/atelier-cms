<?php

declare(strict_types=1);

namespace Drupal\aincient_brand;

/**
 * The branding agent's curated starting palettes ("quick brand" presets).
 *
 * A preset is a whole look: every palette colour, both typefaces, and the few
 * other tokens that make it. The picker gives every token it does not name its
 * shipped value, so a preset looks the same on every site and nothing of the
 * brand before it shows through (BrandAgentTest holds that it is complete and
 * readable). Colours reference the immutable Tailwind base (`var(--color-…)`, a
 * legal Tier-1 → Tier-0 reference); `primary`/`accent` repeat two of them as hex,
 * so the chat widget can paint a swatch without resolving the var() chain.
 *
 * This is deliberately a SMALL, opinionated set — the in-chat picker exposes
 * only primary + accent + one of these presets, not the full token studio.
 */
final class BrandPresets {

  /**
   * The preset library, keyed by id.
   *
   * @var array<string, array{label: string, blurb: string, primary: string, accent: string, tokens: array<string, string>, fonts: list<string>}>
   */
  private const PRESETS = [
    'saas' => [
      'label' => 'SaaS',
      'blurb' => 'Cool indigo, crisp and modern.',
      'primary' => '#4F39F6',
      'accent' => '#00B8DB',
      'tokens' => [
        'brand_primary' => 'var(--color-indigo-600)',
        'brand_primary_foreground' => 'var(--color-white)',
        'brand_accent' => 'var(--color-cyan-500)',
        'brand_accent_foreground' => 'var(--color-slate-950)',
        'neutral_surface' => 'var(--color-white)',
        'neutral_card' => 'var(--color-white)',
        'neutral_subtle' => 'var(--color-slate-100)',
        'neutral_border' => 'var(--color-slate-200)',
        'neutral_muted_foreground' => 'var(--color-slate-600)',
        'neutral_ink' => 'var(--color-slate-900)',
        'focus_ring' => 'var(--brand-primary)',
        'font_family_base' => '"Inter", ui-sans-serif, system-ui, sans-serif',
        'font_family_display' => '"Inter Tight", ui-sans-serif, system-ui, sans-serif',
        'button_radius' => 'var(--radius-md)',
        'tabs_radius' => 'var(--radius-md)',
        'card_radius' => 'var(--radius-xl)',
      ],
      'fonts' => ['Inter', 'Inter Tight'],
    ],
    'playful' => [
      'label' => 'Playful',
      'blurb' => 'Warm fuchsia and amber, high energy.',
      'primary' => '#A800B7',
      'accent' => '#FFB900',
      'tokens' => [
        'brand_primary' => 'var(--color-fuchsia-700)',
        'brand_primary_foreground' => 'var(--color-white)',
        'brand_accent' => 'var(--color-amber-400)',
        'brand_accent_foreground' => 'var(--color-zinc-900)',
        'neutral_surface' => 'var(--color-amber-50)',
        'neutral_card' => 'var(--color-white)',
        'neutral_subtle' => 'var(--color-amber-100)',
        'neutral_border' => 'var(--color-amber-200)',
        'neutral_muted_foreground' => 'var(--color-zinc-600)',
        'neutral_ink' => 'var(--color-zinc-900)',
        'focus_ring' => 'var(--brand-primary)',
        'font_family_base' => '"Poppins", ui-sans-serif, system-ui, sans-serif',
        'font_family_display' => '"Poppins", ui-sans-serif, system-ui, sans-serif',
        'heading_weight' => 'var(--weight-semibold)',
        'radius_2xl' => '1.5rem',
      ],
      'fonts' => ['Poppins'],
    ],
    'editorial' => [
      'label' => 'Editorial',
      'blurb' => 'Inky serif headlines, a single deep accent.',
      'primary' => '#292524',
      'accent' => '#C10007',
      'tokens' => [
        'brand_primary' => 'var(--color-stone-800)',
        'brand_primary_foreground' => 'var(--color-stone-50)',
        'brand_accent' => 'var(--color-red-700)',
        'brand_accent_foreground' => 'var(--color-white)',
        'neutral_surface' => 'var(--color-stone-50)',
        'neutral_card' => 'var(--color-white)',
        'neutral_subtle' => 'var(--color-stone-100)',
        'neutral_border' => 'var(--color-stone-200)',
        'neutral_muted_foreground' => 'var(--color-stone-600)',
        'neutral_ink' => 'var(--color-stone-900)',
        'focus_ring' => 'var(--brand-primary)',
        'font_family_base' => '"Lora", Georgia, "Times New Roman", serif',
        'font_family_display' => '"Playfair Display", Georgia, "Times New Roman", serif',
        'radius_sm' => '0px',
        'radius_md' => '0px',
        'radius_lg' => '0px',
        'radius_xl' => '0px',
        'radius_2xl' => '0px',
        'button_radius' => 'var(--radius-none)',
        'tabs_radius' => 'var(--radius-none)',
        'card_shadow' => 'none',
      ],
      'fonts' => ['Playfair Display', 'Lora'],
    ],
  ];

  /**
   * Whether a preset id is known.
   */
  public function has(string $id): bool {
    return isset(self::PRESETS[$id]);
  }

  /**
   * A single preset definition, or NULL when the id is unknown.
   *
   * @return array{label: string, blurb: string, primary: string, accent: string, tokens: array<string, string>, fonts: list<string>}|null
   *   The preset definition, or NULL.
   */
  public function get(string $id): ?array {
    return self::PRESETS[$id] ?? NULL;
  }

  /**
   * The picker-facing list: id + label + blurb + preview swatches, plus the
   * full token map and web fonts so the picker can stage a whole preset as a
   * studio draft (preview now, persist on Publish).
   *
   * @return list<array{id: string, label: string, blurb: string, primary: string, accent: string, tokens: array<string, string>, fonts: list<string>}>
   *   One entry per preset.
   */
  public function summaries(): array {
    $out = [];
    foreach (self::PRESETS as $id => $preset) {
      $out[] = [
        'id' => $id,
        'label' => $preset['label'],
        'blurb' => $preset['blurb'],
        'primary' => $preset['primary'],
        'accent' => $preset['accent'],
        'tokens' => $preset['tokens'] ?? [],
        'fonts' => $preset['fonts'] ?? [],
      ];
    }
    return $out;
  }

}
