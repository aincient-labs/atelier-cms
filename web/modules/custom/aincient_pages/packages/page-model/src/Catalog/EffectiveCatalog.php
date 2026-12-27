<?php

declare(strict_types=1);

namespace Aincient\PageModel\Catalog;

use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\ComponentId;

/**
 * The compiled, immutable component palette ONE page kind sees.
 *
 * `discovered ∩ site-constraint ∩ kind` (plans/byo-components.md decisions
 * #2/#3): the compiler ({@see CatalogCompiler}) resolves discovery, the
 * site-wide constraint layer and the kind's narrowing into this dumb value
 * object, so the nine consumers (validator, renderer, studio manifest, agent
 * prompt, linter…) never re-derive policy. Serializable (plain arrays only) so
 * the catalog service can cache one per kind.
 *
 * Each def: ['provider','tier','order','icon','use','props'] where props is
 * the ordered author-visible hint map (prop => '' bare | 'a|b' enum |
 * '[{…}]' repeatable shape) — the same notation the old ComponentCatalog
 * consts carried, so the manifest/signature output is byte-compatible.
 */
final class EffectiveCatalog {

  /**
   * @param string $kind
   *   The page kind id this palette was compiled for.
   * @param string $mode
   *   composition | recipe.
   * @param array<string, array> $sections
   *   Ordered section defs (name => def).
   * @param array<string, array> $layout
   *   Ordered placeable layout-container defs.
   * @param array<string, array> $reference
   *   Ordered reference-placeable defs.
   * @param array<string, array> $chrome
   *   Chrome component defs (site wrapper; never placeable).
   * @param array<string, array> $contentAtoms
   *   Content-atom defs (recipe/listing internals; never placeable).
   * @param string[] $tones
   *   The effective tone enum.
   * @param array<string, list<string>> $variants
   *   Per-component variant enums (first value = clamp default), derived from
   *   each def's `variant` prop hint after narrowing.
   * @param string|null $opener
   *   The kind's required first section, or NULL.
   * @param array<string, int> $limits
   *   Per-component placement limits.
   * @param bool $collectionSource
   *   Whether a collection may list pages of this kind.
   * @param string $hint
   *   The kind's one-line picker/agent hint.
   * @param string[] $warnings
   *   Never-fatal degradations collected at compile (unknown component in a
   *   kind, typo'd variant, missing opener…) — surfaced, never thrown.
   * @param array<string, array> $hidden
   *   Admitted components this palette does NOT offer because another
   *   component with the same short name won the pair choice (DECISIONS
   *   0539), keyed by full id. Pages may still hold them: render and the
   *   in-chat switch resolve them through {@see defById()}.
   */
  public function __construct(
    private readonly string $kind,
    private readonly string $mode,
    private readonly array $sections,
    private readonly array $layout,
    private readonly array $reference,
    private readonly array $chrome,
    private readonly array $contentAtoms,
    private readonly array $tones,
    private readonly array $variants,
    private readonly ?string $opener,
    private readonly array $limits,
    private readonly bool $collectionSource,
    private readonly string $hint,
    private readonly array $warnings,
    private readonly array $hidden = [],
  ) {}

  /**
   * The page kind id this palette belongs to.
   */
  public function kind(): string {
    return $this->kind;
  }

  /**
   * composition | recipe.
   */
  public function mode(): string {
    return $this->mode;
  }

  /**
   * TRUE when pages of this kind compose a section stack.
   */
  public function isComposition(): bool {
    return $this->mode !== 'recipe';
  }

  /**
   * Ordered section defs (name => def).
   */
  public function sections(): array {
    return $this->sections;
  }

  /**
   * Ordered placeable layout-container defs (name => def).
   */
  public function layout(): array {
    return $this->layout;
  }

  /**
   * Ordered reference-placeable defs (name => def).
   */
  public function reference(): array {
    return $this->reference;
  }

  /**
   * The section allow-list (names only).
   */
  public function sectionNames(): array {
    return array_keys($this->sections);
  }

  /**
   * The placeable layout-container names.
   */
  public function layoutNames(): array {
    return array_keys($this->layout);
  }

  /**
   * The reference placeable names.
   */
  public function referenceNames(): array {
    return array_keys($this->reference);
  }

  /**
   * Every component the page agent may PLACE as a top-level block.
   */
  public function placeableNames(): array {
    return array_merge($this->sectionNames(), $this->layoutNames(), $this->referenceNames());
  }

  /**
   * The def for any placeable name, or NULL.
   */
  public function placeable(string $name): ?array {
    if (str_contains($name, ':')) {
      // A full id is placeable here only when it is the one this palette
      // OFFERS under its short name (0539) — never the hidden one of a pair.
      $short = ComponentId::short($name);
      $def = $this->sections[$short] ?? $this->layout[$short] ?? $this->reference[$short] ?? NULL;
      return $def !== NULL && $this->defById($name) === $def && !isset($this->hidden[$name]) ? $def : NULL;
    }
    return $this->sections[$name] ?? $this->layout[$name] ?? $this->reference[$name] ?? NULL;
  }

  /**
   * Whether a page that ALREADY holds this component may keep and render it:
   * offered here (short name or full id), or the hidden one of a same-name
   * pair by full id (0539). Never a test for a new placement — that is
   * {@see placeable()}.
   */
  public function isPlaceable(string $name): bool {
    if ($this->placeable($name) !== NULL) {
      return TRUE;
    }
    $def = str_contains($name, ':') ? ($this->hidden[$name] ?? NULL) : NULL;
    return $def !== NULL && in_array($def['tier'] ?? '', ['section', 'layout', 'reference'], TRUE);
  }

  /**
   * The SDC plugin id for a placeable ("provider:name"), or NULL for a
   * virtual placeable (e.g. `block`, which the renderer expands itself).
   */
  public function pluginId(string $name): ?string {
    $def = $this->def($name);
    if ($def === NULL || ($def['provider'] ?? '') === '') {
      return NULL;
    }
    return $def['provider'] . ':' . ComponentId::short($name);
  }

  /**
   * Chrome component names (site wrapper on every page).
   */
  public function chrome(): array {
    return array_keys($this->chrome);
  }

  /**
   * Content-atom names (composed inside recipes/listings, never placed).
   */
  public function contentAtoms(): array {
    return array_keys($this->contentAtoms);
  }

  /**
   * The def for ANY discovered component across all five tiers — what the
   * RENDERER resolves against (it also builds chrome and content atoms), where
   * {@see placeable()} is the author/agent-facing allow-list. Takes a short
   * name (the one offered) or a full id (exactly that one, 0539).
   */
  public function def(string $name): ?array {
    // A full id names exactly one component — offered or hidden (0539): what
    // a page that stores the other one of a pair renders with.
    if (str_contains($name, ':')) {
      return $this->defById($name);
    }
    return $this->placeable($name) ?? $this->chrome[$name] ?? $this->contentAtoms[$name] ?? NULL;
  }

  /**
   * The def for a full id ("provider:name") — offered or hidden — or NULL.
   *
   * What a page that stores full ids renders against: a short name is not an
   * identity once two providers may share it (DECISIONS 0539).
   */
  public function defById(string $id): ?array {
    if (isset($this->hidden[$id])) {
      return $this->hidden[$id];
    }
    $name = ComponentId::short($id);
    $def = $this->def($name);
    if ($def === NULL) {
      return NULL;
    }
    $provider = (string) ($def['provider'] ?? '');
    if ($provider === '') {
      // A virtual def (`block`): stored as `atelier:block` since 0.30.0.
      return $id === $name || $id === ComponentCatalog::BUILTIN_PROVIDER . ':' . $name ? $def : NULL;
    }
    return $id === $provider . ':' . $name ? $def : NULL;
  }

  /**
   * Full ids of the admitted components this palette hides (0539).
   *
   * @return string[]
   */
  public function hiddenIds(): array {
    return array_keys($this->hidden);
  }

  /**
   * The effective tone enum.
   */
  public function tones(): array {
    return $this->tones;
  }

  /**
   * Per-component variant enums (first value = clamp default).
   */
  public function variants(): array {
    return $this->variants;
  }

  /**
   * The variant enum for one component, or NULL when it has none.
   */
  public function variantsFor(string $name): ?array {
    if (str_contains($name, ':')) {
      if ($this->placeable($name) !== NULL) {
        return $this->variants[ComponentId::short($name)] ?? NULL;
      }
      // The hidden one of a pair (0539): its own declared variants, never
      // narrowed (it is only ever a kept slot).
      $hint = (string) ($this->hidden[$name]['props']['variant'] ?? '');
      $values = array_values(array_filter(array_map('trim', explode('|', $hint)), static fn(string $v): bool => $v !== ''));
      return $values === [] ? NULL : $values;
    }
    return $this->variants[$name] ?? NULL;
  }

  /**
   * The tone enum for one component — the kind's per-component subset when it
   * declares one, the effective site-wide enum otherwise.
   */
  public function tonesFor(string $name): array {
    return $this->placeable($name)['tones'] ?? $this->tones;
  }

  /**
   * The kind's required first section, or NULL.
   */
  public function opener(): ?string {
    return $this->opener;
  }

  /**
   * Per-component placement limits (name => max). Empty = unlimited.
   */
  public function limits(): array {
    return $this->limits;
  }

  /**
   * Whether a collection may list pages of this kind.
   */
  public function isCollectionSource(): bool {
    return $this->collectionSource;
  }

  /**
   * The kind's one-line picker/agent hint.
   */
  public function hint(): string {
    return $this->hint;
  }

  /**
   * Never-fatal compile degradations (decision #4) — for logs and the console.
   */
  public function warnings(): array {
    return $this->warnings;
  }

  /**
   * Every emitted identifier across all tiers — the uniqueness-lint set and
   * the reserved words the grammar must not collide with.
   */
  public function reservedNames(): array {
    return array_values(array_unique(array_merge(
      $this->sectionNames(),
      $this->referenceNames(),
      $this->chrome(),
      $this->contentAtoms(),
      ComponentCatalog::LAYOUT_RESERVED,
    )));
  }

  /**
   * The catalog-declared PACK stylesheets: unique (provider, path) pairs
   * across every tier, ordered by provider then path — the shell, the studio
   * preview and the static export link these AFTER ours, so a pack's
   * pre-compiled CSS reaches every render path with no code hook (W5). Our
   * own components declare none (their styles ride the module bundle).
   *
   * @return list<array{provider: string, path: string}>
   */
  public function stylesheets(): array {
    $seen = [];
    foreach ([$this->sections, $this->layout, $this->reference, $this->chrome, $this->contentAtoms] as $tier) {
      foreach ($tier as $def) {
        $provider = (string) ($def['provider'] ?? '');
        $path = (string) ($def['stylesheet'] ?? '');
        if ($provider === '' || $path === '') {
          continue;
        }
        $seen[$provider . ':' . $path] = ['provider' => $provider, 'path' => $path];
      }
    }
    ksort($seen);
    return array_values($seen);
  }

  /**
   * The studio icon glyph for a component, or NULL (the studio falls back).
   */
  public function icon(string $name): ?string {
    $icon = $this->placeable($name)['icon'] ?? '';
    return $icon === '' ? NULL : $icon;
  }

  /**
   * The AI-facing component listing for this kind's system prompt — same
   * contract as the old ComponentCatalog::manifest(): the menu only; grammar
   * and taste rules stay in the prompt.
   */
  public function manifest(): string {
    // A recipe kind has no placeable sections — section ops are inert on it —
    // so its prompt drops the whole menu (Phase 5: the blog turn stops paying
    // ~7k chars for a palette it cannot use).
    if (!$this->isComposition()) {
      return sprintf(
        '%s is a LOCKED RECIPE — a fixed layout with NO placeable sections (section ops are inert). Write it with set_meta {type,title} + set_content.',
        mb_strtoupper($this->kind),
      );
    }
    // Shared props are explained ONCE here; each line below carries only what
    // is specific to its component (a bare `tone` = the site-wide enum).
    $lines = [
      sprintf('%s sections (compose 3–6, in this rough order):', mb_strtoupper($this->kind)),
      sprintf('Shared props: tone = %s (the band\'s surface mood). fit = whole (the whole picture at its own shape; new sections start whole) or crop (fills the frame, edges cut). columns = items per row.', implode('|', $this->tones)),
    ];
    foreach ($this->sections as $name => $def) {
      $lines[] = sprintf('- %s — %s', $name, $def['use']);
      $lines[] = '    props: ' . $this->describeProps(self::hints($def), $name);
      if (($meanings = self::meanings($def)) !== NULL) {
        $lines[] = $meanings;
      }
      if (($fewShot = $this->fewShot($name, $def)) !== NULL) {
        $lines[] = $fewShot;
      }
    }
    $lines[] = '';
    $lines[] = 'LAYOUT containers (only when no named section fits; one level, never nested):';
    foreach ($this->layout as $name => $def) {
      $lines[] = sprintf('- %s — %s', $name, $def['use']);
      $lines[] = '    props: ' . $this->describeProps(self::hints($def), $name);
      if (($meanings = self::meanings($def)) !== NULL) {
        $lines[] = $meanings;
      }
      if (($fewShot = $this->fewShot($name, $def)) !== NULL) {
        $lines[] = $fewShot;
      }
    }
    $lines[] = '';
    $lines[] = 'REFERENCE placeables (point at real content instead of typing it; only when the user names it, token from find_reference):';
    foreach ($this->reference as $name => $def) {
      $lines[] = sprintf('- %s — %s', $name, $def['use']);
      $lines[] = '    props: ' . $this->describeProps(self::hints($def), $name);
      if (($meanings = self::meanings($def)) !== NULL) {
        $lines[] = $meanings;
      }
      if (($fewShot = $this->fewShot($name, $def)) !== NULL) {
        $lines[] = $fewShot;
      }
    }
    $lines[] = '';
    $lines[] = ComponentCatalog::anchorNote();
    $lines[] = '';
    // The link note stays the closing block (tests pin it as the manifest's end).
    $lines[] = ComponentCatalog::linkTargetNote();
    return implode("\n", $lines);
  }

  /**
   * The manifest's prop list for one placeable: {@see signature()} with the
   * site-wide tone enum shortened to a bare `tone` (the manifest states it
   * once, in its Shared props line).
   */
  public function manifestSignature(string $name): string {
    $def = $this->placeable($name);
    return $def ? $this->describeProps(self::hints($def), $name) : '';
  }

  /**
   * The compact prop signature for one placeable ('' for an unknown name) —
   * used by the schema linter to tell the agent which props a component takes.
   */
  public function signature(string $name): string {
    $def = $this->placeable($name);
    return $def ? $this->describeProps(self::hints($def)) : '';
  }

  /**
   * Whether a def comes from a pack (a virtual def has no provider).
   */
  private static function isPack(array $def): bool {
    return !in_array((string) ($def['provider'] ?? ''), ['', ComponentCatalog::BUILTIN_PROVIDER], TRUE);
  }

  /**
   * A def's prop hints; a pack's empty hint says what its SDC schema declares
   * (0667), so the assistant doesn't write "a few" into a number.
   */
  private static function hints(array $def): array {
    $hints = $def['props'];
    if (!self::isPack($def)) {
      return $hints;
    }
    foreach ($hints as $prop => $hint) {
      $schema = $def['schema'][$prop] ?? [];
      if ($hint !== '' || $schema === [] || in_array($prop, ['tone', 'card_tone'], TRUE)) {
        continue;
      }
      $hints[$prop] = self::typeHint($schema);
    }
    return $hints;
  }

  /**
   * One declared type in the prompt notation: `left|right`, `integer 1-7`,
   * `[text]`, `[{place,day(integer 1-7)}]`; '' for plain text.
   */
  private static function typeHint(array $schema): string {
    if (($schema['enum'] ?? []) !== []) {
      return implode('|', $schema['enum']);
    }
    switch ($schema['type']) {
      case 'boolean':
        return 'boolean';

      case 'integer':
      case 'number':
        return $schema['type'] . (isset($schema['min'], $schema['max']) ? sprintf(' %s-%s', $schema['min'], $schema['max']) : '');

      case 'list':
        return '[text]';

      case 'rows':
        $fields = [];
        foreach (array_diff_key($schema['fields'], ['id' => TRUE]) as $name => $field) {
          $hint = self::typeHint($field);
          $fields[] = $hint === '' ? $name : $name . '(' . $hint . ')';
        }
        return '[{' . implode(',', $fields) . '}]';
    }
    return '';
  }

  /**
   * What a PACK component's own prop words mean, or NULL. Its file must explain
   * every word outside the shared vocabulary (AdmissionGate); the shared words
   * need no line.
   */
  private static function meanings(array $def): ?string {
    if (!self::isPack($def)) {
      return NULL;
    }
    $out = [];
    foreach (array_intersect_key($def['prop_vocab'] ?? [], $def['props']) as $prop => $meaning) {
      $meaning = is_scalar($meaning) ? trim((string) preg_replace('/\s+/', ' ', (string) $meaning)) : '';
      if ($meaning !== '') {
        $out[] = $prop . ' = ' . rtrim($meaning, '.');
      }
    }
    return $out === [] ? NULL : '    meaning: ' . implode('; ', $out) . '.';
  }

  /**
   * The few-shot fragment for a PACK component, or NULL (Phase 5).
   *
   * A client's `spotlight` carries no model prior the way our `hero` does, so
   * its first declared example (the gallery fixture) is inlined as a concrete
   * add_section shape. Built-ins (provider `atelier`) and virtual defs
   * (provider '') stay bare — priors exist and the prompt budget stays flat.
   */
  private function fewShot(string $name, array $def): ?string {
    if (!self::isPack($def)) {
      return NULL;
    }
    $props = ($def['examples'] ?? [])[0]['props'] ?? NULL;
    if (!is_array($props) || $props === []) {
      return NULL;
    }
    $json = json_encode(['component' => $name, 'props' => $props], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return is_string($json) ? '    e.g. ' . $json : NULL;
  }

  /**
   * Format a def's props into the compact prompt notation: bare name, an enum
   * `tone(a|b|c)`, or a repeatable `items:[{…}]` shape.
   */
  private function describeProps(array $props, ?string $manifestFor = NULL): string {
    $out = [];
    foreach ($props as $prop => $hint) {
      if ($hint === '') {
        // In the manifest a component on the site-wide enum shows a bare
        // `tone`; the linter's signature always spells the enum out.
        $bare = $manifestFor !== NULL && $this->tonesFor($manifestFor) === $this->tones;
        $out[] = in_array($prop, ['tone', 'card_tone'], TRUE) && !$bare ? $prop . '(' . implode('|', $this->tones) . ')' : $prop;
      }
      elseif (str_starts_with($hint, '[')) {
        $out[] = $prop . ':' . $hint;
      }
      else {
        $out[] = $prop . '(' . $hint . ')';
      }
    }
    return implode(', ', $out);
  }

}
