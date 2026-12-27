<?php

declare(strict_types=1);

namespace Aincient\PageModel\Catalog;

use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\ComponentId;
use Aincient\PageModel\PropSchema;

/**
 * Pure compile step: SDC definitions ∩ site-constraint ∩ kind → an
 * {@see EffectiveCatalog}.
 *
 * Deliberately container-free (static, no services) so the grammar lints run
 * as plain unit tests over parsed YAML and so W4's `drush atelier:pack-validate`
 * can reuse the exact same admission logic. The catalog SERVICE
 * ({@see \Drupal\aincient_pages\Catalog\AtelierComponentCatalog}) owns discovery + caching and delegates here.
 *
 * Discovery is a source BEHIND the interface, never the interface (study steal
 * S2): a def needs no backing file — {@see VIRTUAL_REFERENCE} carries `block`,
 * whose render is the referenced global block's own sections expanded inline.
 *
 * NEVER FATAL (ratified decision #4): a kind or constraint naming an unknown
 * component/variant/tone degrades — the entry is skipped and a warning is
 * collected on the catalog — so a config typo cannot 500 the studio or blank
 * the agent manifest.
 */
final class CatalogCompiler {

  /**
   * Placeable tiers — defs the agent may place as top-level blocks.
   */
  private const PLACEABLE_TIERS = ['section', 'layout', 'reference'];

  /**
   * Reference placeables with no SDC of their own. `block` is expanded by the
   * renderer into the referenced global block's sections; there is nothing to
   * discover, so its def lives here (provider '' = virtual).
   */
  private const VIRTUAL_REFERENCE = [
    'block' => [
      'order' => 20,
      'icon' => '▣',
      'use' => 'A saved GLOBAL BLOCK (a shared CTA, banner or footer note): edit it once and every page using it updates. For content that repeats across pages.',
      'props' => [
        'ref' => '',
      ],
    ],
  ];

  /**
   * Compile the effective palette for one kind.
   *
   * @param array<string, array> $definitions
   *   SDC plugin definitions (or unit-test stand-ins: parsed .component.yml
   *   arrays that carry 'provider' + 'machineName' + 'thirdPartySettings').
   * @param \Aincient\PageModel\Catalog\PageKindDefinitionInterface|null $kind
   *   The kind entity, or NULL for the bare discovered palette (an unknown
   *   kind id degrades to landing semantics — never fatal).
   * @param array $constraint
   *   The aincient_pages.site_constraint payload:
   *   {components?: string[], tones?: string[], variants?: {name: string[]},
   *   component_tones?: {name: string[]}, pairs?: {name: {use: string,
   *   per_kind: bool}}} — each list REMOVES site-wide (narrowing-only; empty =
   *   no-op); `pairs` picks which of a same-name pair is offered.
   * @param string $kindId
   *   The kind id to stamp on the catalog (used when $kind is NULL).
   * @param array $fallback
   *   Kind semantics when $kind is NULL: {mode?, collection_source?, hint?} —
   *   the service's code floor for the built-in regimes.
   */
  public static function compile(array $definitions, ?PageKindDefinitionInterface $kind, array $constraint = [], string $kindId = 'landing', array $fallback = []): EffectiveCatalog {
    $warnings = [];
    // Stored constraint and kinds hold full ids (DECISIONS 0536). A REMOVAL
    // means the short name — "no testimonials" — exactly as before a pair
    // could exist: every stored removal was written meaning that (0539
    // review). A kind's ALLOW entry or opener naming a full id picks that one
    // of a same-name pair (below); otherwise names compile short, as before.
    $virtual = array_keys(self::VIRTUAL_REFERENCE);
    $exact = static fn(string $id): bool => str_contains($id, ':') && !in_array(ComponentId::short($id), $virtual, TRUE);
    $kindComponents = $kind?->components() ?? [];
    $kindRemoved = $kind?->removed() ?? [];
    $preferred = array_values(array_filter(array_merge(array_map('strval', array_keys($kindComponents)), [(string) ($kind?->opener() ?? '')]), $exact));
    $constraint = ComponentId::shortenConstraint($constraint);

    // 1. Discover: every definition carrying the atelier contract, by tier —
    // AFTER the admission gate (§3.3, the hard floor): a rejected def is
    // EXCLUDED and surfaced as a warning, never fatal (a bad pack must not
    // take a client site down).
    // Per definition: a rejected pack component that collides with a built-in
    // must not take the built-in down with it.
    $verdicts = AdmissionGate::checkEach($definitions, array_keys(self::VIRTUAL_REFERENCE));
    $tiers = ['section' => [], 'layout' => [], 'reference' => [], 'chrome' => [], 'content' => []];
    $found = [];
    foreach ($definitions as $id => $definition) {
      $atelier = $definition['thirdPartySettings']['atelier'] ?? NULL;
      if (!is_array($atelier)) {
        continue;
      }
      $name = (string) ($definition['machineName'] ?? '');
      $tier = (string) ($atelier['tier'] ?? '');
      if ($name === '' || !isset($tiers[$tier])) {
        continue;
      }
      if (($verdicts[$id]['errors'] ?? []) !== []) {
        $warnings[] = sprintf('component "%s:%s" rejected by the admission gate: %s', (string) ($definition['provider'] ?? ''), $name, implode(' ', $verdicts[$id]['errors']));
        continue;
      }
      $fullId = (string) ($definition['provider'] ?? '') . ':' . $name;
      $found[$fullId] = [$tier, $name, [
        'provider' => (string) ($definition['provider'] ?? ''),
        'tier' => $tier,
        'order' => (int) ($atelier['order'] ?? 0),
        'icon' => (string) ($atelier['icon'] ?? ''),
        'use' => (string) ($atelier['use'] ?? ''),
        // The gate names a hint that is no text.
        'props' => array_map(static fn ($hint): string => is_string($hint) ? $hint : '', is_array($atelier['props'] ?? NULL) ? $atelier['props'] : []),
        // Renderer maps (W3): per-image-prop tuning
        // {style?: core image style, view_mode?: rift view mode, container_query?: bool}
        // and per-repeatable row pictures {rows-prop: {image, view_mode}}.
        'image_props' => is_array($atelier['image_props'] ?? NULL) ? $atelier['image_props'] : [],
        'rows' => is_array($atelier['rows'] ?? NULL) ? $atelier['rows'] : [],
        // When the form shows a prop (0667): {prop: {other prop: [value, …]}}.
        // Hidden otherwise, never cleared. `variant_props` (D-04, 0567) is the
        // short form for a condition on `variant`.
        'show_when' => (is_array($atelier['show_when'] ?? NULL) ? $atelier['show_when'] : [])
          + array_map(static fn($only): array => ['variant' => (array) $only], is_array($atelier['variant_props'] ?? NULL) ? $atelier['variant_props'] : []),
        // The SDC's own types, titles, choices and defaults (0667).
        'schema' => PropSchema::describe((array) ($definition['props']['properties'] ?? [])),
        // What the assistant is told about a prop word of the pack's own.
        'prop_vocab' => is_array($atelier['prop_vocab'] ?? NULL) ? $atelier['prop_vocab'] : [],
        // The component's words for its own form fields (0667):
        // {prop | rows.field: {label, help, control, options}}.
        'fields' => is_array($atelier['fields'] ?? NULL) ? $atelier['fields'] : [],
        // The studio's choices for a prop whose agent hint differs (0567):
        // {prop: [value, …]}. Slides offers the chat only `tall|full` (its `use` says leave
        // height out unless asked) while the studio offers medium|tall|full.
        'studio_enums' => is_array($atelier['studio_enums'] ?? NULL) ? $atelier['studio_enums'] : [],
        // W5: a pack component's pre-compiled stylesheet, module-relative.
        'stylesheet' => (string) ($atelier['stylesheet'] ?? ''),
        // Phase 5: declared render fixtures double as the agent's few-shot
        // fragments — inlined into the manifest for PACK components only
        // (a client's names carry no model prior; ours do).
        'examples' => is_array($atelier['examples'] ?? NULL) ? $atelier['examples'] : [],
      ]];
    }

    // 1b. The pair choice (DECISIONS 0539). A short name may belong to a
    // built-in and one pack (the gate allows no other overlap); the palette
    // offers ONE — the one the kind names exactly, else the pack's (a new
    // built-in sharing a pack component's name lands hidden), else the
    // built-in. The other stays reachable by full id for render and the
    // in-chat switch, never offered.
    $byName = [];
    foreach ($found as $fullId => [, $name]) {
      $byName[$name][] = $fullId;
    }
    $hidden = [];
    // The owner's pair choice (D-03): {short: {use: <full id>, per_kind: bool}}.
    // An entry counts only while `use` is one of the discovered ids of a real
    // pair; otherwise (no entry, dangling, no longer a pair) the ranking below
    // is untouched, so a pair-free site compiles exactly as before.
    $pairs = is_array($constraint['pairs'] ?? NULL) ? $constraint['pairs'] : [];
    foreach ($byName as $name => $ids) {
      $choice = $pairs[$name] ?? NULL;
      $use = is_array($choice) && is_string($choice['use'] ?? NULL) && count($ids) > 1 && in_array($choice['use'], $ids, TRUE) ? $choice['use'] : NULL;
      // per_kind: a kind naming one of the pair by its full id keeps that one.
      $kindNames = $use !== NULL && !empty($choice['per_kind']) && array_intersect($ids, $preferred) !== [];
      usort($ids, static function (string $a, string $b) use ($preferred, $use, $kindNames): int {
        $rank = static function (string $id) use ($preferred, $use, $kindNames): int {
          if ($use !== NULL && !$kindNames) {
            return $id === $use ? 0 : 1;
          }
          return in_array($id, $preferred, TRUE) ? 0 : (str_starts_with($id, ComponentCatalog::BUILTIN_PROVIDER . ':') ? 2 : 1);
        };
        return [$rank($a), $a] <=> [$rank($b), $b];
      });
      foreach ($ids as $i => $fullId) {
        [$tier, , $def] = $found[$fullId];
        if ($i === 0) {
          $tiers[$tier][$name] = $def;
        }
        else {
          $hidden[$fullId] = $def;
        }
      }
    }
    foreach (self::VIRTUAL_REFERENCE as $name => $def) {
      $tiers['reference'][$name] ??= $def + ['provider' => '', 'tier' => 'reference', 'icon' => '', 'image_props' => [], 'rows' => [], 'variant_props' => [], 'studio_enums' => [], 'examples' => []];
    }
    foreach ($tiers as &$defs) {
      $sortable = [];
      foreach ($defs as $name => $def) {
        $sortable[$name] = [$def['order'], $name];
      }
      asort($sortable);
      $defs = array_replace($sortable, $defs);
    }
    unset($defs);

    // 2. Site constraint — removals only (narrowing can never widen).
    $tones = ComponentCatalog::TONES;
    if (!empty($constraint['tones']) && is_array($constraint['tones'])) {
      $kept = array_values(array_diff($tones, $constraint['tones']));
      // Removing every tone would leave the grammar unusable — degrade.
      if ($kept === []) {
        $warnings[] = 'site_constraint removes every tone — ignored.';
      }
      else {
        $tones = $kept;
      }
    }
    foreach ((array) ($constraint['components'] ?? []) as $removed) {
      $found = FALSE;
      foreach (self::PLACEABLE_TIERS as $tier) {
        if (isset($tiers[$tier][$removed])) {
          unset($tiers[$tier][$removed]);
          $found = TRUE;
        }
      }
      if (!$found) {
        $warnings[] = sprintf('site_constraint removes unknown component "%s" — ignored.', $removed);
      }
    }
    $variantRemovals = is_array($constraint['variants'] ?? NULL) ? $constraint['variants'] : [];
    // Per-component tone removals (DECISIONS 0455): a tone can be off for one
    // component while the site keeps it — e.g. inverted fails contrast on stats.
    $toneRemovals = is_array($constraint['component_tones'] ?? NULL) ? $constraint['component_tones'] : [];

    // 3. Kind narrowing — an allow-list when non-empty; empty = whole palette.
    $allow = ComponentId::shortenKind(['components' => $kindComponents])['components'];
    // "Allowed automatically" (includesNew): the map only narrows variants /
    // tones of the components it names; the deny list (3b) turns things off.
    if ($allow !== [] && !($kind?->includesNew() ?? FALSE)) {
      foreach (self::PLACEABLE_TIERS as $tier) {
        foreach (array_keys($tiers[$tier]) as $name) {
          if (!array_key_exists($name, $allow)) {
            unset($tiers[$tier][$name]);
          }
        }
      }
      foreach (array_keys($allow) as $name) {
        if (!isset($tiers['section'][$name]) && !isset($tiers['layout'][$name]) && !isset($tiers['reference'][$name])) {
          $warnings[] = sprintf('kind "%s" allows unknown component "%s" — skipped.', $kind?->id() ?? $kindId, $name);
        }
      }
    }

    // 3b. Kind deny list — applied after the allow list, so an empty allow
    // list + a deny list = every component (new pack ones included) except
    // these (DECISIONS 0455). A fragment kind (block) never holds a `block`
    // slot: the one-level-deep floor BlockStore also enforces.
    $deny = array_values(array_map(ComponentId::short(...), array_filter($kindRemoved, 'is_string')));
    if ($kind?->isFragment() ?? !empty($fallback['fragment'])) {
      $deny[] = 'block';
    }
    foreach (array_unique($deny) as $name) {
      foreach (self::PLACEABLE_TIERS as $tier) {
        unset($tiers[$tier][$name]);
      }
    }

    // 4. Per-component variant/tone narrowing + the derived variant map.
    $variants = [];
    foreach (self::PLACEABLE_TIERS as $tier) {
      foreach ($tiers[$tier] as $name => $def) {
        $declared = self::variantEnum($def['props']['variant'] ?? '');
        $narrowed = $declared;
        $removed = $variantRemovals[$name] ?? NULL;
        if (is_array($removed) && $narrowed !== NULL) {
          $kept = array_values(array_diff($narrowed, $removed));
          if ($kept === []) {
            $warnings[] = sprintf('every variant of "%s" removed — ignored.', $name);
          }
          else {
            $narrowed = $kept;
          }
        }
        $subset = $allow[$name]['variants'] ?? NULL;
        if (is_array($subset) && $subset !== [] && $narrowed !== NULL) {
          $kept = array_values(array_intersect($narrowed, $subset));
          if ($kept === []) {
            $warnings[] = sprintf('kind variant subset for "%s" matches nothing — ignored.', $name);
          }
          else {
            $narrowed = $kept;
          }
        }
        if ($narrowed !== NULL) {
          $variants[$name] = $narrowed;
          if ($narrowed !== $declared) {
            $tiers[$tier][$name]['props']['variant'] = implode('|', $narrowed);
          }
        }
        // Per-component tones: the site's removals for this component, then
        // the kind's subset (same never-fatal floor — never zero tones).
        $componentTones = $tones;
        $removedTones = $toneRemovals[$name] ?? NULL;
        if (is_array($removedTones) && $removedTones !== []) {
          $kept = array_values(array_diff($componentTones, $removedTones));
          if ($kept === []) {
            $warnings[] = sprintf('every tone of "%s" removed — ignored.', $name);
          }
          else {
            $componentTones = $kept;
          }
        }
        $toneSubset = $allow[$name]['tones'] ?? NULL;
        if (is_array($toneSubset) && $toneSubset !== []) {
          $kept = array_values(array_intersect($componentTones, $toneSubset));
          if ($kept === []) {
            $warnings[] = sprintf('kind tone subset for "%s" matches nothing — ignored.', $name);
          }
          else {
            $componentTones = $kept;
          }
        }
        if ($componentTones !== $tones) {
          $tiers[$tier][$name]['tones'] = $componentTones;
        }
      }
    }

    // 5. Opener + limits, never-fatal.
    $opener = $kind?->opener() === NULL ? NULL : ComponentId::short((string) $kind->opener());
    if ($opener !== NULL && !isset($tiers['section'][$opener])) {
      $warnings[] = sprintf('kind "%s" opener "%s" is not an available section — ignored.', $kind?->id() ?? $kindId, $opener);
      $opener = NULL;
    }
    $limits = [];
    foreach (ComponentId::shortenKind(['limits' => $kind?->limits() ?? []])['limits'] as $name => $max) {
      if (isset($tiers['section'][$name]) || isset($tiers['layout'][$name]) || isset($tiers['reference'][$name])) {
        $limits[$name] = max(1, (int) $max);
      }
      else {
        $warnings[] = sprintf('kind limit for unknown component "%s" — ignored.', $name);
      }
    }

    return new EffectiveCatalog(
      kind: $kind?->id() ?? $kindId,
      mode: $kind?->mode() ?? (($fallback['mode'] ?? '') === PageKindDefinitionInterface::MODE_RECIPE ? PageKindDefinitionInterface::MODE_RECIPE : PageKindDefinitionInterface::MODE_COMPOSITION),
      sections: $tiers['section'],
      layout: $tiers['layout'],
      reference: $tiers['reference'],
      chrome: $tiers['chrome'],
      contentAtoms: $tiers['content'],
      tones: $tones,
      variants: $variants,
      opener: $opener,
      limits: $limits,
      collectionSource: $kind?->isCollectionSource() ?? (bool) ($fallback['collection_source'] ?? FALSE),
      hint: $kind?->hint() ?? (string) ($fallback['hint'] ?? ''),
      warnings: $warnings,
      hidden: $hidden,
    );
  }

  /**
   * Parse a `variant` prop hint ('centered|split') into its enum, first value
   * = clamp default. NULL when the component declares no variant prop.
   */
  private static function variantEnum(string $hint): ?array {
    if ($hint === '') {
      return NULL;
    }
    $values = array_values(array_filter(array_map('trim', explode('|', $hint)), fn(string $v) => $v !== ''));
    return $values === [] ? NULL : $values;
  }

}
