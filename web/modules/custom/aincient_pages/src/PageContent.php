<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Aincient\PageModel\AnchorSlug;
use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Aincient\PageModel\Catalog\EffectiveCatalog;
use Aincient\PageModel\Catalog\PageComponents;
use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\ComponentId;
use Aincient\PageModel\FieldTable;
use Aincient\PageModel\PageSchemaCodec;
use Aincient\PageModel\PropSchema;
use Aincient\PageModel\RowIdentity;
use Drupal\Component\Uuid\UuidInterface;

/**
 * The content rules of pages and blocks (0644, 0665): what a valid page-schema
 * is, and how a change is applied to one.
 *
 * Arrays in, arrays out: it reads no stored page and asks no account, so what a
 * page already holds comes in as `$keep` ({@see self::keepSet()}).
 * {@see PageStore} reads and writes the pages.
 */
final class PageContent {

  /**
   * The image fit values (0552). Absent means crop.
   */
  public const FITS = ['crop', 'whole'];

  /**
   * The fit a new placement is saved with (0552, D7). Absent on a stored one = crop.
   */
  public const NEW_FIT = 'whole';

  /**
   * The logo sizes (0552). Absent means medium.
   */
  public const SIZES = ['small', 'medium', 'large'];

  /**
   * The Slides section's band heights (C-02); absent = medium.
   */
  public const HEIGHTS = ['medium', 'tall', 'full'];

  /**
   * The SEO/meta keys a page draft may carry in its `meta` block, in the order
   * the studio + agent should present them. Each key IS a Metatag plugin id, so
   * the block maps 1:1 onto `field_metatag` with no translation table — the
   * page's <title> stays in the schema (`title`), everything else in `head` is a
   * per-page override here. `title` is deliberately absent (it lives in the
   * schema and drives both the node title and the `[node:title]` meta default).
   *
   * These flow through the SAME staged-draft → Publish loop as sections: the
   * agent stages them via `preview_page` `set_meta`, the manual SEO editor stages
   * them via the draft, and {@see PageStore::writeMeta()} persists the override to
   * `field_metatag` on Publish. Kept language-side content (translatable field),
   * so a translation carries its own description/OG copy.
   */
  public const META_KEYS = ['description', 'canonical_url', 'og_title', 'og_description', 'og_image'];

  /**
   * The teaser keys a page draft may carry in its `teaser` block — the page's
   * PRESENCE as a referenced card (title/description/image), distinct from both
   * the page body and the SEO/meta block. Unlike `meta` (one JSON field), each
   * teaser key maps onto its OWN dedicated field so a listing/reference can
   * render the fields natively:
   *   title       → field_teaser_title       (string)
   *   description → field_teaser_description  (string_long, plain)
   *   image       → field_teaser_image        (string; a `media:<id>` token,
   *                 resolved through {@see EntityEmbedResolver} like every other
   *                 image in the schema — NOT a media reference field).
   *
   * Never derived from a body field (aincient_page has none, by design) nor from
   * the meta description — teaser and meta stay distinct sources. Flows through
   * the SAME staged-draft → Publish loop as sections/meta: the agent stages it
   * via `preview_page` `set_teaser`, the manual editor stages it via the draft,
   * and {@see PageStore::writeTeaser()} persists it on Publish. Translatable, so a translation
   * carries its own teaser copy.
   */
  public const TEASER_KEYS = ['title', 'description', 'image'];

  /**
   * What the columns of a title and of a teaser title hold.
   */
  public const TITLE_MAX = 255;

  /**
   * The blog post's flat body fields — the whole content payload of the locked
   * blog recipe, besides the type-orthogonal title/meta/teaser blocks. `body_md`
   * is Markdown SOURCE (compiled to sanitised HTML at render via
   * {@see MarkdownRenderer::toSafeHtml}); the rest are plain-text metadata the
   * `article-header`/`byline` render. Staged by the `set_content` op and by a full
   * schema write; {@see validate} re-clamps them (and drops them on a landing page).
   */
  public const BLOG_CONTENT_KEYS = ['category', 'lead', 'author', 'author_bio', 'date', 'cover', 'body_md'];

  public function __construct(
    private readonly UuidInterface $uuid,
    private readonly ComponentCatalogInterface $catalog,
  ) {}

  /**
   * Why a schema's title or teaser title cannot be saved for its length, or
   * NULL. A write says it before the database does.
   */
  public static function titleTooLong(array $schema): ?string {
    $teaser = is_array($schema['teaser'] ?? NULL) ? $schema['teaser'] : [];
    foreach ([$schema['title'] ?? NULL, $teaser['title'] ?? NULL] as $title) {
      if (is_scalar($title) && mb_strlen((string) $title) > self::TITLE_MAX) {
        return sprintf('A title can have at most %d characters.', self::TITLE_MAX);
      }
    }
    return NULL;
  }

  /**
   * Bound a component's repeatable rows by its `rows` metadata (0567).
   *
   * `max` cuts the list to that many rows; `enums.<field>` keeps a row field
   * only when it holds one of the listed non-empty values. Components that
   * declare neither pass through untouched.
   *
   * @param array<string, mixed> $props
   * @param array<string, mixed> $rows
   *
   * @return array<string, mixed>
   */
  public static function clampRows(array $props, array $rows): array {
    foreach ($rows as $prop => $map) {
      if (!is_array($map) || !is_array($props[$prop] ?? NULL)) {
        continue;
      }
      $list = array_values(array_filter($props[$prop], 'is_array'));
      $max = (int) ($map['max'] ?? 0);
      if ($max > 0) {
        $list = array_slice($list, 0, $max);
      }
      foreach (is_array($map['enums'] ?? NULL) ? $map['enums'] : [] as $field => $allowed) {
        $allowed = array_values(array_filter(array_map('strval', (array) $allowed), static fn(string $v): bool => $v !== ''));
        foreach ($list as $i => $row) {
          if (array_key_exists($field, $row) && !in_array($row[$field], $allowed, TRUE)) {
            unset($list[$i][$field]);
          }
        }
      }
      $props[$prop] = $list;
    }
    return $props;
  }

  /**
   * Clamp a requested page type to a known kind id ('landing' when unknown —
   * the same never-fatal fallback the old two-literal clamp had).
   */
  public function clampKind(mixed $type): string {
    // Fragment kinds (block) included: a block's schema validates under its
    // own kind. The node write path refuses one as a PAGE type (pinnedType).
    return is_string($type) && $type !== '' && isset($this->catalog->kinds(TRUE)[$type]) ? $type : 'landing';
  }

  /**
   * TRUE when the kind is a locked content recipe (the blog regime shape):
   * flat typed fields, no section stack.
   */
  public function isRecipe(string $type): bool {
    return !$this->catalog->for($type)->isComposition();
  }

  /**
   * Clamp an arbitrary schema to the grammar. Always returns a renderable page.
   *
   * @param array $schema
   *   The schema.
   * @param array<string, array> $keep
   *   Stored slots by id ({@see keepSet()}).
   * @param bool $checked
   *   Whether $schema is the server's own ({@see PageStore::writeSchema()}): then the text
   *   of a field its component no longer has is what $schema says, else what
   *   $keep holds.
   */
  public function validate(array $schema, array $keep = [], bool $checked = FALSE): array {
    $type = $this->clampKind($schema['type'] ?? '');
    $out = [
      'type' => $type,
      'title' => $this->decodeEntities(isset($schema['title']) && is_scalar($schema['title']) ? (string) $schema['title'] : 'AIncient page'),
    ];

    // The SEO/meta override block is orthogonal to the page type (both landing
    // and blog carry it), so clamp it up-front before the type branches.
    $meta = $this->clampMeta($schema['meta'] ?? NULL);
    if ($meta !== []) {
      $out['meta'] = $meta;
    }

    // The teaser block (the page's presence as a referenced card) is likewise
    // type-orthogonal, so clamp it here too before the branch.
    $teaser = $this->clampTeaser($schema['teaser'] ?? NULL);
    if ($teaser !== []) {
      $out['teaser'] = $teaser;
    }

    if ($this->isRecipe($type)) {
      foreach (self::BLOG_CONTENT_KEYS as $k) {
        if (!isset($schema[$k])) {
          continue;
        }
        // body_md is Markdown SOURCE — store it VERBATIM: it is compiled to
        // sanitised HTML at render time via {@see MarkdownRenderer::toSafeHtml}
        // (CommonMark html_input=escape + Xss::filterAdmin), so pre-filtering here
        // would corrupt the source (mangle list markers, headings, code fences).
        // Every OTHER field is plain text Twig escapes on output, so normalise any
        // over-encoded entity to raw text first (see {@see decodeEntities}).
        $out[$k] = $k === 'body_md'
          ? str_replace("\0", '', self::text($schema[$k]))
          : $this->decodeEntities(self::text($schema[$k]));
      }
      return $out;
    }

    $out['sections'] = [];
    // Every section carries a STABLE id (slot identity). It survives re-validation
    // so targeted ops and the per-language content overlay can address a slot by a
    // key that doesn't shift when sections are reordered (the array index does).
    $used = [];
    $anchors = [];
    $catalog = $this->catalog->for($type);
    $components = $this->components($type);
    $sections = is_array($schema['sections'] ?? NULL) ? $schema['sections'] : [];
    foreach ($sections as $section) {
      // A section is an object; anything else is dropped, never a 500.
      if (!is_array($section)) {
        continue;
      }
      $name = is_string($section['component'] ?? NULL) ? $section['component'] : '';
      // A slot the kind or site no longer offers is KEPT when it already exists
      // (same slot id, same component) — narrowing stops new placements, it
      // never deletes an editor's work on the next save (DECISIONS 0455, P0).
      // It is clamped against the discovered palette (the admission-gated
      // floor), so a kept slot is still a valid render of a real component.
      $kept = $this->keptSlot($section, $keep, $components);
      $texts = $checked && is_array($section['props'] ?? NULL) ? $section['props'] : ($kept['props'] ?? []);
      if (isset($kept['fields'])) {
        $texts = array_intersect_key($texts, $kept['fields']);
      }
      // By the name it has today: an editor opened while its pack was away
      // still says the full id.
      $name = $kept['component'] ?? $name;
      // placeable() takes a short name or the offered component's full id
      // (a switch marks its choice with the full id, 0539).
      if ($catalog->placeable($name) === NULL) {
        if ($kept === NULL) {
          continue;
        }
        if (!$this->catalog->discovered()->isPlaceable($name)) {
          // Its component is not installed: kept as it is stored until
          // somebody removes or replaces it (0645). Nothing can check its
          // fields, so they never come from $schema; no page renders it.
          $out['sections'][] = ['id' => $this->slotId($section['id'], $used), 'component' => $name, 'props' => $kept['props']];
          continue;
        }
        $props = $this->clampProps($this->catalog->discovered(), $name, $section['props'] ?? NULL, FALSE, $kept);
      }
      else {
        $props = $this->clampProps($catalog, $name, $section['props'] ?? NULL, FALSE, $kept);
      }
      // Text in a field the component no longer has (its pack renamed or
      // removed it) is somebody's work: it stays, unshown. Nothing can check
      // it, so it never comes from a sender. Settings are not text.
      $declared = self::declaredProps($catalog, $name) ?? self::declaredProps($this->catalog->discovered(), $name);
      if ($declared !== NULL) {
        $props += array_diff_key($texts, $declared, array_flip(PageSchemaCodec::STRUCTURAL_PROPS));
      }
      // An anchor is an HTML id, so it must be unique on the page: a repeat
      // gets a numeric suffix (the first keeps the plain slug) rather than being
      // dropped — the author asked for a target and still gets one.
      if (isset($props['anchor'])) {
        $props['anchor'] = self::uniqueAnchor($props['anchor'], $anchors);
      }
      $out['sections'][] = [
        'id' => $this->slotId($section['id'] ?? NULL, $used),
        'component' => $name,
        // Every repeatable row carries a stable id (0568): kept when valid and
        // unique, minted when missing, so edits and translations address a row.
        'props' => RowIdentity::mint($props),
      ];
    }
    return $out;
  }

  /**
   * The fields a component has, also when it is the one of a same-name pair
   * the site does not offer. NULL when $catalog does not know it.
   */
  private static function declaredProps(EffectiveCatalog $catalog, string $name): ?array {
    return ($catalog->placeable($name) ?? (str_contains($name, ':') ? $catalog->defById($name) : NULL))['props'] ?? NULL;
  }

  /**
   * The stored slot this section continues, or NULL when it is a new placement.
   *
   * A section continues a stored slot when it carries that slot's id AND the
   * same component — a conversion to another component is a new placement and
   * must pass the current catalog like any other.
   *
   * @param array $section
   *   The incoming section.
   * @param array<string, array> $keep
   *   Stored slots by id ({@see keepSet()}).
   * @param \Aincient\PageModel\Catalog\PageComponents $components
   *   What a component's name means on this page.
   */
  private function keptSlot(array $section, array $keep, PageComponents $components): ?array {
    $id = $section['id'] ?? NULL;
    if (!is_string($id) || !isset($keep[$id])) {
      return NULL;
    }
    $ref = is_string($section['component'] ?? NULL) ? $section['component'] : '';
    return $ref !== '' && $components->resolve((string) $keep[$id]['component']) === $components->resolve($ref) ? $keep[$id] : NULL;
  }

  /**
   * Index a schema's existing sections by slot id — the set {@see validate()}
   * keeps when the catalog has since narrowed. Carries the component plus the
   * stored variant + tone (a kept slot keeps those too), and the props, which
   * a slot of a component not installed keeps whole, and any other slot where
   * its component no longer has the field.
   *
   * @return array<string, array{component: string, props: array, variant?: string, tone?: string, blocks?: list<string>, fields?: array, as_is?: bool}>
   */
  public static function keepSet(array $schema): array {
    $keep = [];
    // Accepts a merged schema (`sections`) or a stored structure layer (`slots`).
    // Either may arrive malformed from a client (a string `sections` 500'd
    // /atelier/page/apply in the contract suite): a non-list keeps nothing.
    $sections = is_array($schema['sections'] ?? NULL) ? $schema['sections'] : [];
    $slots = is_array($schema['slots'] ?? NULL) ? $schema['slots'] : [];
    foreach (array_merge($sections, $slots) as $section) {
      if (!is_array($section) || !is_string($section['id'] ?? NULL) || !is_string($section['component'] ?? NULL)) {
        continue;
      }
      $props = is_array($section['props'] ?? NULL) ? $section['props'] : $section;
      $slot = ['component' => $section['component'], 'props' => is_array($section['props'] ?? NULL) ? $section['props'] : []];
      foreach (['variant', 'tone'] as $key) {
        if (is_string($props[$key] ?? NULL) && $props[$key] !== '') {
          $slot[$key] = $props[$key];
        }
      }
      // A container's child blocks have no slot id of their own: they are
      // known by their fingerprint, so a save can tell a stored child from one
      // just added (image fit default, 0552 D7).
      if (is_array($props['panels'] ?? NULL)) {
        $slot['blocks'] = [];
        foreach ($props['panels'] as $panel) {
          foreach (is_array($panel['blocks'] ?? NULL) ? $panel['blocks'] : [] as $block) {
            if (is_array($block)) {
              $slot['blocks'][] = self::blockFingerprint($block);
            }
          }
        }
      }
      $keep[$section['id']] = $slot;
    }
    return $keep;
  }

  /**
   * A child block's identity inside a container: its component and image.
   */
  private static function blockFingerprint(array $block): string {
    $props = is_array($block['props'] ?? NULL) ? $block['props'] : [];
    $image = $props['image'] ?? '';
    return (string) ($block['component'] ?? '') . '|' . (is_string($image) ? $image : '');
  }

  /**
   * Make an anchor unique within the page: `pricing`, then `pricing-2`, … .
   */
  private static function uniqueAnchor(string $slug, array &$taken): string {
    $candidate = $slug;
    for ($n = 2; isset($taken[$candidate]); $n++) {
      $candidate = $slug . '-' . $n;
    }
    $taken[$candidate] = TRUE;
    return $candidate;
  }

  /**
   * A stable per-section slot id: preserve a valid existing one (so re-validating
   * a loaded page keeps its slot identity), else mint a short unique one. $used
   * guards uniqueness within the page.
   */
  private function slotId(mixed $existing, array &$used): string {
    if (is_string($existing) && preg_match('/^[a-z0-9]{4,32}$/i', $existing) && !isset($used[$existing])) {
      $used[$existing] = TRUE;
      return $existing;
    }
    do {
      $id = substr(str_replace('-', '', $this->uuid->generate()), 0, 8);
    } while (isset($used[$id]));
    $used[$id] = TRUE;
    return $id;
  }

  /**
   * Clamp a placeable's props to the grammar so a hallucinated value can never
   * render something broken (an unknown enum) or 500 (an out-of-enum typed
   * prop). Driven entirely by the compiled {@see EffectiveCatalog} so the
   * clamp and the SDC schemas stay in lock-step as the palette grows.
   */
  private function clampProps(EffectiveCatalog $catalog, string $name, mixed $props, bool $nested = FALSE, ?array $kept = NULL, ?bool $fresh = NULL): array {
    // A new placement (no stored slot with this id and component) — or, for a
    // child block, one its container did not hold before.
    $fresh ??= $kept === NULL;
    $props = is_array($props) ? $props : [];
    // Nobody touched it in this draft: written another way it would look like
    // an edit, in the form and to the others. A save puts it in order. Not
    // with a field the component has no more: that text is settled below.
    if (!empty($kept['as_is']) && $props === $kept['props']
      && array_diff_key($props, self::declaredProps($catalog, $name) ?? [], array_flip(PageSchemaCodec::STRUCTURAL_PROPS)) === []) {
      return $props;
    }
    // anchor: the universal in-page link target (`#<slug>`), accepted on every
    // TOP-LEVEL placeable and rendered as the slot wrapper's id — so it is not
    // in any component's declared props and must survive the declared-props
    // intersect below. A child block inside a container has no wrapper of its
    // own, so an anchor there would silently never render: dropped.
    $anchor = $nested ? NULL : AnchorSlug::slug($props['anchor'] ?? NULL);
    unset($props['anchor']);
    // A kept slot keeps its STORED variant + tone even when the catalog no
    // longer offers them — but only while the component itself still declares
    // them (the discovered palette), so the SDC enum can never be tripped.
    $discovered = $kept === NULL ? NULL : $this->catalog->discovered();
    // tone: drop an unknown surface enum — each SDC defaults its own tone.
    $tones = $catalog->tonesFor($name);
    if ($discovered !== NULL && isset($kept['tone']) && ($props['tone'] ?? NULL) === $kept['tone']
      && in_array($kept['tone'], $discovered->tonesFor($name), TRUE)) {
      $tones[] = $kept['tone'];
    }
    if (isset($props['tone']) && !in_array($props['tone'], $tones, TRUE)) {
      unset($props['tone']);
    }
    // variant: a required SDC enum — clamp an unknown OR missing value to the
    // component's default (the first listed) so it can never trip the enum.
    $allowed = $catalog->variantsFor($name);
    if ($allowed !== NULL && $discovered !== NULL && isset($kept['variant']) && ($props['variant'] ?? NULL) === $kept['variant']
      && in_array($kept['variant'], $discovered->variantsFor($name) ?? [], TRUE)) {
      $allowed[] = $kept['variant'];
    }
    if ($allowed !== NULL) {
      $props['variant'] = in_array($props['variant'] ?? '', $allowed, TRUE)
        ? $props['variant']
        : $allowed[0];
    }
    // columns: typed integer in the SDC schema — coerce a form select ("3") or
    // a model string, then clamp into the component's declared column range so
    // it can't exceed the SDC enum (features tops at 3; wider grids allow 4).
    // An empty value is the editor's "(default)": not set, so the component's
    // own default applies (pricing: by tier count, atelier-cms#53), never 1.
    if (isset($props['columns']) && $props['columns'] === '') {
      unset($props['columns']);
    }
    $def = $catalog->placeable($name) ?? $catalog->def($name);
    // A pack that lists no counts says in its own file what fits.
    if (isset($props['columns']) && preg_match('/^\d+(\|\d+)*$/', $def['props']['columns'] ?? '2|3')) {
      $allowed = isset($def['props']['columns'])
        ? array_map('intval', explode('|', $def['props']['columns']))
        : [2, 3];
      $props['columns'] = max(min($allowed), min((int) $props['columns'], max($allowed)));
    }
    // embed: the `entity` prop is an embed token resolved at render — drop a
    // malformed one so a hallucinated value can never reach the resolver (a blank
    // entity simply renders nothing). Validated by shape only (no entity load).
    if ($name === 'embed' && isset($props['entity'])) {
      $token = is_string($props['entity']) ? trim($props['entity']) : '';
      if ($token === '' || !EntityEmbedResolver::isWellFormed($token)) {
        unset($props['entity']);
      }
      else {
        $props['entity'] = $token;
      }
    }
    // block: `ref` is a global-block reference TOKEN — the same text-token scheme
    // media/embed use. Two forms are accepted: the legacy `block:<id>` (an
    // aincient_block NODE) and, as blocks migrate onto the media bundle (DECISIONS
    // 0137), `media:<id>` (a `block` media entity). A bare positive integer is
    // accepted as sugar (manual entry / older agent output) and normalised to the
    // legacy node form; anything else, or a zero/dangling id, is dropped (a missing
    // ref renders nothing).
    if ($name === 'block' && isset($props['ref'])) {
      $ref = is_string($props['ref']) ? trim($props['ref']) : (is_int($props['ref']) ? (string) $props['ref'] : '');
      if (ctype_digit($ref)) {
        $ref = 'block:' . $ref;
      }
      if (preg_match('/^(?:block|media):(\d+)$/', $ref, $m) && (int) $m[1] > 0) {
        $props['ref'] = $ref;
      }
      else {
        unset($props['ref']);
      }
    }
    // collection: a live listing (DECISIONS 0329). Clamp the query knobs to the
    // grammar so a hallucinated value can never trip the SDC's `mode` enum (a
    // 500) or produce a nonsense query. `mode`/`source`/`sort` clamp to their
    // allow-list default (the resolver would clamp again, but a clean stored
    // value keeps the schema honest); `limit`/`per_page` coerce to a bounded
    // positive integer so a runaway value can't page the whole site into one HTML.
    if ($name === 'collection') {
      if (isset($props['mode']) && !in_array($props['mode'], ['strip', 'index'], TRUE)) {
        $props['mode'] = 'strip';
      }
      if (isset($props['source']) && !in_array($props['source'], $this->catalog->collectionSources(), TRUE)) {
        $props['source'] = CollectionInventory::DEFAULT_SOURCE;
      }
      if (isset($props['sort']) && !in_array($props['sort'], CollectionInventory::SORTS, TRUE)) {
        $props['sort'] = CollectionInventory::DEFAULT_SORT;
      }
      foreach (['limit', 'per_page'] as $count) {
        if (isset($props[$count])) {
          $props[$count] = max(1, min((int) $props[$count], ComponentCatalog::COLLECTION_MAX));
        }
      }
    }
    // Typed SDC booleans (BOOLEAN_PROPS: accordion `exclusive`, gallery
    // `lightbox`) — coerce ALWAYS, or a studio text field / model string reaches
    // the SDC as a string and 500s the render. filter_var maps
    // "true"/"1"/"yes"/"on" → TRUE and "false"/"0"/""/"no"/"off" → FALSE; any
    // other free text → FALSE.
    foreach (ComponentCatalog::BOOLEAN_PROPS as $flag) {
      if (isset($props[$flag]) && !is_bool($props[$flag])) {
        $props[$flag] = filter_var($props[$flag], FILTER_VALIDATE_BOOLEAN);
      }
    }
    // Typed row fields (pricing tiers: `features` list, `featured` bool),
    // atelier-cms#47 — also repairs rows a studio text box saved as strings.
    $props = ComponentCatalog::normalizeRows($props);
    // accordion: the first heterogeneous container.
    if ($name === 'accordion') {
      // Validate each panel's child blocks against the bounded child allow-list
      // (ACCORDION_BLOCKS) — dropping anything unknown or any container, so a
      // panel can never nest a section or another accordion — and clamp each
      // surviving child's props with the SAME per-component clamp (recurses ONE
      // level; a child is never a container, so it bottoms out). Normalises
      // panels to {label, open, blocks} so the stored shape is predictable for
      // the renderer + the studio.
      if (isset($props['panels'])) {
        $panels = is_array($props['panels']) ? $props['panels'] : [];
        $clean = [];
        foreach ($panels as $panel) {
          if (!is_array($panel)) {
            continue;
          }
          $blocks = [];
          foreach (is_array($panel['blocks'] ?? NULL) ? $panel['blocks'] : [] as $block) {
            $child = is_array($block) ? (string) ($block['component'] ?? '') : '';
            if (!in_array($child, ComponentCatalog::ACCORDION_BLOCKS, TRUE)) {
              continue;
            }
            $childFresh = $kept === NULL || !in_array(self::blockFingerprint($block), $kept['blocks'] ?? [], TRUE);
            $blocks[] = [
              'component' => $child,
              'props' => $this->clampProps($catalog, $child, $block['props'] ?? NULL, TRUE, NULL, $childFresh),
            ];
          }
          $clean[] = (RowIdentity::idOf($panel) !== NULL ? ['id' => RowIdentity::idOf($panel)] : []) + [
            'label' => (string) ($panel['label'] ?? ''),
            'open' => !empty($panel['open']),
            'blocks' => $blocks,
          ];
        }
        $props['panels'] = $clean;
      }
    }
    // Drop props the component doesn't declare: they're how the agent's data
    // lands in the wrong place, and the renderer leaves them out. The
    // SchemaLinter is what tells the agent WHY a prop was dropped.
    $declared = self::declaredProps($catalog, $name);
    $props = $declared === NULL ? $props : array_intersect_key($props, $declared);
    // A pack's own props keep the type its SDC declares (0667); the built-ins'
    // are clamped by name above.
    $builtin = ($def['provider'] ?? ComponentCatalog::BUILTIN_PROVIDER) === ComponentCatalog::BUILTIN_PROVIDER;
    if (!$builtin) {
      $props = PropSchema::coerce($props, $def['schema'] ?? [], $kept['props'] ?? []);
    }
    // The words below are the built-ins'. A pack that gives one of them its own
    // choices means something else by it.
    $own = static fn(string $prop, array $ours): bool => PropSchema::hasOwnChoices($def['schema'][$prop] ?? [], $ours);
    // fit (image, content, gallery — 0552): crop | whole. Absent = crop, so a
    // stored section never changes; an unknown value is dropped. A NEW
    // placement is saved whole (D7): filled here, never by the model.
    if (isset($declared['fit']) && !$own('fit', self::FITS)) {
      if (isset($props['fit']) && !in_array($props['fit'], self::FITS, TRUE)) {
        unset($props['fit']);
      }
      if (!isset($props['fit']) && $fresh) {
        $props['fit'] = self::NEW_FIT;
      }
    }
    // card_tone (pricing, features, testimonials, team): the card surfaces'
    // tone, from the same enum as `tone` (narrowed per site). Empty (the
    // editor's "(default)") or unknown = unset: the cards follow the section.
    if (isset($declared['card_tone']) && array_key_exists('card_tone', $props) && !$own('card_tone', ComponentCatalog::TONES)
      && !in_array($props['card_tone'], $catalog->tonesFor($name), TRUE)) {
      unset($props['card_tone']);
    }
    // Repeatable rows with a declared bound (slides — 0567): at most `max` rows,
    // and a row field with an `enums` list keeps only a listed value (an
    // unknown or empty one is dropped, so absent means "work it out").
    $props = self::clampRows($props, $catalog->placeable($name)['rows'] ?? []);
    // height (slides — C-02): medium | tall | full; absent = medium. An unknown
    // value is dropped so it can never trip the SDC enum.
    if (isset($declared['height'], $props['height']) && $builtin && !in_array($props['height'], self::HEIGHTS, TRUE)) {
      unset($props['height']);
    }
    // size (logos — 0552): small | medium | large; absent = medium. An unknown
    // value is dropped so it can never trip the SDC enum.
    if (isset($declared['size'], $props['size']) && $builtin && !in_array($props['size'], self::SIZES, TRUE)) {
      unset($props['size']);
    }
    if ($anchor !== NULL) {
      $props['anchor'] = $anchor;
    }
    // Normalise over-encoded HTML entities to raw text across every prop (incl.
    // nested rows/panels). Landing props are all plain text Twig escapes — or
    // inline-markdown its renderer re-escapes — so a stored "&amp;" must be a raw
    // "&" first, or output double-encodes to a literal "&amp;". See decodeEntities.
    return $this->decodeEntities($props);
  }

  /**
   * Clamp a page's SEO/meta override block to the allow-listed keys.
   *
   * Keeps only the {@see META_KEYS} (each a Metatag plugin id), coerces each to a
   * trimmed, entity-decoded string, and drops blanks — so a blank override never
   * shadows the site default (an absent key inherits the default; that's exactly
   * how "clear this override" is expressed). A non-array meta (or none) yields the
   * empty block, so a page without SEO overrides carries no `meta` key at all.
   *
   * @return array<string, string>
   */
  private function clampMeta(mixed $meta): array {
    if (!is_array($meta)) {
      return [];
    }
    $out = [];
    foreach (self::META_KEYS as $key) {
      if (!array_key_exists($key, $meta) || !is_scalar($meta[$key])) {
        continue;
      }
      $value = trim($this->decodeEntities((string) $meta[$key]));
      if ($value === '') {
        continue;
      }
      // og_image is the one meta value that names an image. Like every other
      // schema image it may be a `media:<id>` reference token (picked/uploaded in
      // the Presence editor, resolved to an absolute URL at render — see
      // aincient_pages_metatags_alter), and — because crawlers read the tag
      // directly — it may also be a raw URL pasted in. Accept a token or a URL
      // (absolute or root-relative); drop anything else so a hallucinated value
      // can never reach the tag.
      if ($key === 'og_image'
        && !preg_match('/^media:\d+$/', $value)
        && !preg_match('#^(https?:)?//#i', $value)
        && !str_starts_with($value, '/')) {
        continue;
      }
      $out[$key] = $value;
    }
    return $out;
  }

  /**
   * Clamp a page's teaser block to the allow-listed {@see TEASER_KEYS}.
   *
   * Mirrors {@see clampMeta}: keeps only the known keys, coerces each to a
   * trimmed, entity-decoded string, and drops blanks (a blank field simply
   * clears it). The `image` key must additionally be a well-formed `media:<id>`
   * token — a malformed value is dropped so a hallucinated image can never reach
   * the renderer (same guard the `embed`/`image` section props use). A non-array
   * teaser (or none) yields the empty block, so a page without a teaser carries
   * no `teaser` key at all.
   *
   * @return array<string, string>
   */
  private function clampTeaser(mixed $teaser): array {
    if (!is_array($teaser)) {
      return [];
    }
    $out = [];
    foreach (self::TEASER_KEYS as $key) {
      if (!array_key_exists($key, $teaser) || !is_scalar($teaser[$key])) {
        continue;
      }
      $value = trim($this->decodeEntities((string) $teaser[$key]));
      if ($value === '') {
        continue;
      }
      if ($key === 'image' && !preg_match('/^media:\d+$/', $value)) {
        continue;
      }
      $out[$key] = $value;
    }
    return $out;
  }

  /**
   * Recursively HTML-entity-decode every string leaf in a value.
   *
   * The page agent (and occasionally pasted/imported copy) emits HTML entities
   * in plain-text props — "AI Ethics &amp; Policy" instead of "AI Ethics &
   * Policy". Stored verbatim, Twig then escapes the entity AGAIN on output
   * ("&amp;amp;"), so the page shows a literal "&amp;". Decoding to raw text at
   * the persist boundary fixes it at the source for EVERY write path (one-shot,
   * ops, the no-AI studio editor, the demo seed) and is correct for plain-text
   * props (Twig re-escapes), inline-markdown props (the inline renderer
   * re-escapes), and URL props alike. Idempotent — decoding raw text is a no-op,
   * so re-validating a clean schema never changes it.
   */
  private function decodeEntities(mixed $value): mixed {
    if (is_string($value)) {
      // PostgreSQL has no U+0000 in a text, and cuts there.
      return str_replace("\0", '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    if (is_array($value)) {
      return array_map([$this, 'decodeEntities'], $value);
    }
    return $value;
  }

  /**
   * Apply a list of page-DSL ops to a working schema, then clamp the result.
   *
   * This is the page agent's edit grammar — the parallel of the brand agent's
   * per-token diff, lifted to the SECTION. Ops apply sequentially against the
   * current working sections (so indices reflect prior ops in the same batch);
   * an op that can't apply is skipped and reported in `rejected` (the tool feeds
   * that back to the agent so it can self-correct) rather than aborting the
   * batch. The result is run through {@see validate()} — the SAME guardrail the
   * one-shot path uses — so a bad op can never produce an unrenderable page.
   *
   * Sections are addressed by their stable `id` (preferred — survives reordering)
   * or, as a fallback, by 0-based `index`. add_section mints a fresh id — unless
   * it names `replaces`, which keeps the replaced slot's id, or carries a valid,
   * unused `id` (pinned by preview_page so its dry run and this apply agree). CONVERTING a section
   * to another component must keep the id (update_section {component} or
   * add_section {replaces}): the per-language content overlay is keyed by slot id,
   * so a remove+add discards that slot's translations without a word.
   *
   * Supported ops (each a map with an `op` key):
   *   - set_meta       {type?, title?, description?,  page-level fields + SEO
   *                     canonical_url?, og_title?,    overrides (null/blank a
   *                     og_description?, og_image?}   meta key ⇒ back to default)
   *   - set_teaser     {title?, description?, image?} teaser card fields (image =
   *                                                   a media:<id> token; null/
   *                                                   blank a key clears it)
   *   - set_content    {category?, lead?, author?,   BLOG body fields (body_md is
   *                     author_bio?, date?, cover?,   Markdown source; null/blank a
   *                     body_md?}                     key clears it) — blog-only
   *   - add_section    {component, props?, after?,   insert (after = id|index; append if absent).
   *                     replaces?}                   replaces = an existing slot id: the new
   *                                                   section TAKES that id + position (after is
   *                                                   ignored) so translations survive.
   *   - update_section {id|index, props?,            shallow prop-merge (null=unset); component?
   *                     component?, rows?}            converts the section IN PLACE, same id.
   *                                                   rows: "replace" (the console editor) = the
   *                                                   rows are sent whole, each under its own id;
   *                                                   without it they are matched and merged.
   *   - remove_section {id|index}                    drop a section
   *   - reorder        {order: [id|int,…]}           permutation of all slots
   *   - switch_components {name?}                    0539: convert every section
   *                                                   holding the older one of a
   *                                                   same-name pair, in place.
   *                                                   add/update_section are
   *                                                   refused until it ran. name
   *                                                   = only that short name
   *                                                   (swap-all, D-07).
   *
   * The section ops target the landing section list; set_content targets the blog
   * body. The two regimes never mix: an op belonging to the other regime is
   * REJECTED by name (never silently dropped), and set_meta may only choose the
   * type while the page is still unborn — see $typeLocked.
   *
   * @param array $schema
   *   The current working schema (may be empty for a fresh page).
   * @param array $ops
   *   The ordered ops to apply.
   * @param bool $typeLocked
   *   Whether the draft belongs to a page that already EXISTS, whose type was
   *   fixed at birth (DECISIONS 0378). TRUE refuses a set_meta type flip by
   *   name. FALSE is the unborn draft — an agent composing a page in chat that
   *   has never been saved — where choosing the type IS the birth choice and
   *   must stay possible.
   * @param bool $agent
   *   Whether an agent sends the ops. A person edits a page that holds the
   *   older of a same-name pair as before; only placing the newer one next to
   *   it waits for the switch.
   * @param array<string, array>|null $keep
   *   What $schema's sections keep ({@see keepSet()}); by default all of it.
   *
   * @return array{schema: array, rejected: array<int, array{op: string, reason: string}>}
   *   The clamped result schema and the list of skipped ops with reasons.
   */
  public function applyOps(array $schema, array $ops, bool $typeLocked = FALSE, bool $agent = TRUE, ?array $keep = NULL): array {
    $work = [
      'type' => $this->clampKind($schema['type'] ?? ''),
      'title' => is_scalar($schema['title'] ?? NULL) ? (string) $schema['title'] : 'AIncient page',
      'sections' => [],
    ];
    // Carry the SEO/meta override block forward so set_meta ops merge onto the
    // current overrides (rather than replacing the whole block each turn).
    if (isset($schema['meta']) && is_array($schema['meta'])) {
      $work['meta'] = $schema['meta'];
    }
    // Likewise carry the teaser block forward so set_teaser ops merge onto it.
    if (isset($schema['teaser']) && is_array($schema['teaser'])) {
      $work['teaser'] = $schema['teaser'];
    }
    // Carry the blog body fields forward so set_content ops merge onto the current
    // post (partial edits) instead of replacing it each turn. Inert while the page
    // is a landing (validate() drops them unless type === 'blog').
    foreach (self::BLOG_CONTENT_KEYS as $key) {
      if (array_key_exists($key, $schema)) {
        $work[$key] = $schema[$key];
      }
    }
    // Carry forward only well-formed, allow-listed sections (reindexed 0..n),
    // preserving each slot id so id-addressed ops in this batch resolve. $used
    // tracks ids so add_section mints non-colliding ones.
    // A slot the catalog no longer offers is carried too (validate() keeps it
    // against the incoming schema's keep set — DECISIONS 0455, P0).
    $used = [];
    $keep ??= self::keepSet($schema);
    foreach (is_array($schema['sections'] ?? NULL) ? $schema['sections'] : [] as $section) {
      if (!is_array($section)) {
        continue;
      }
      $name = is_string($section['component'] ?? NULL) ? $section['component'] : '';
      // One of a component not installed is carried by its id (0645).
      if ($this->catalog->discovered()->isPlaceable($name) || ($name !== '' && $this->keptSlot($section, $keep, $this->components($work['type'])) !== NULL)) {
        $work['sections'][] = [
          'id' => $this->slotId($section['id'] ?? NULL, $used),
          'component' => $section['component'],
          'props' => is_array($section['props'] ?? NULL) ? $section['props'] : [],
        ];
      }
    }

    $rejected = [];
    foreach ($ops as $i => $op) {
      // Structured detail for the owner-facing card, set only by the
      // switch-first refusal below (the agent-facing reason text is unchanged).
      $detail = [];
      // Per op: a set_meta {type} earlier in this batch (an unborn draft) may
      // have changed the kind, and with it what a short name means (0539).
      $components = $this->components((string) $work['type']);
      $type = is_array($op) ? (string) ($op['op'] ?? '') : '';
      if (is_array($op)) {
        $op = self::normalizeOpShape($op);
      }
      // An op that is refused changes nothing, also not what it had begun with.
      $was = $work;
      try {
        // One component per short name per page (0539): while the page holds
        // the older one of a same-name pair, nothing may place or change a
        // component until the owner has agreed to switch them all. A person
        // may go on editing the sections there; only a second one waits.
        if (in_array($type, ['add_section', 'update_section'], TRUE) && ($outdated = $components->outdated($work['sections'])) !== [] && ($agent || $this->placesPair($op, $outdated))) {
          if (!$agent) {
            throw new \InvalidArgumentException(sprintf('This page still uses the older "%s" component. Switch it to the new one in the Components studio first, then add another.', ComponentId::short((string) $op['component'])));
          }
          $detail = ['code' => 'switch_first', 'pairs' => $this->switchFirstPairs($outdated, $work['sections'])];
          throw new \InvalidArgumentException($this->switchFirst($outdated, $work['sections']));
        }
        switch ($type) {
          case 'switch_components':
            // `name` (optional) narrows the switch to one short name — the
            // Components studio's swap-all switches one pair at a time (D-07).
            $only = is_string($op['name'] ?? NULL) && $op['name'] !== '' ? $op['name'] : NULL;
            $work['sections'] = $this->switchComponents($components, $work['sections'], $only);
            break;

          case 'set_meta':
            if (isset($op['type']) && is_string($op['type']) && isset($this->catalog->kinds()[$op['type']])) {
              // The type is chosen at birth and locked (DECISIONS 0378). On a
              // page that already exists, a flip is REFUSED by name rather than
              // staged-then-silently-pinned by writeSchema: the agent has to
              // learn it cannot switch regimes, or it will keep "converting"
              // pages and reporting success. A no-op restatement of the current
              // type is harmless, so only a real change is rejected.
              if ($typeLocked && $op['type'] !== $work['type']) {
                throw new \InvalidArgumentException(sprintf(
                  'the page type is fixed at creation — this page is a %s and cannot become a %s. Create a new %s page instead.',
                  $work['type'],
                  $op['type'],
                  $op['type'],
                ));
              }
              $work['type'] = $op['type'];
            }
            // is_scalar, not is_string: a numeric-looking title
            // ({"title": 2026}) arrives as a JSON number and used to fall back
            // to the default page title silently — while the SEO/meta keys
            // right below it coerce scalars.
            if (array_key_exists('title', $op)) {
              self::texts($op, ['title']);
              $title = trim((string) $op['title']);
              if ($title === '') {
                throw new \InvalidArgumentException('A page needs a title, so the title cannot be empty.');
              }
              $work['title'] = $title;
            }
            self::texts($op, self::META_KEYS);
            // SEO/meta overrides ride flat on the op alongside title (one staging
            // path): a present key sets that override, an explicit null / blank
            // clears it (back to the site default). Only the allow-listed keys
            // are read; validate() re-clamps the merged block.
            $meta = is_array($work['meta'] ?? NULL) ? $work['meta'] : [];
            foreach (self::META_KEYS as $key) {
              if (!array_key_exists($key, $op)) {
                continue;
              }
              $value = $op[$key];
              if ($value === NULL || (is_scalar($value) && trim((string) $value) === '')) {
                unset($meta[$key]);
              }
              elseif (is_scalar($value)) {
                $meta[$key] = trim((string) $value);
              }
            }
            if ($meta === []) {
              unset($work['meta']);
            }
            else {
              $work['meta'] = $meta;
            }
            break;

          case 'set_teaser':
            // The teaser block (the page's presence as a referenced card) stages
            // just like set_meta: each key rides flat on the op, a present value
            // sets it, an explicit null / blank clears it. validate() re-clamps
            // the merged block (drops blanks; rejects a non-media-token image).
            self::texts($op, self::TEASER_KEYS);
            $teaser = is_array($work['teaser'] ?? NULL) ? $work['teaser'] : [];
            foreach (self::TEASER_KEYS as $key) {
              if (!array_key_exists($key, $op)) {
                continue;
              }
              $value = $op[$key];
              if ($value === NULL || (is_scalar($value) && trim((string) $value) === '')) {
                unset($teaser[$key]);
              }
              elseif (is_scalar($value)) {
                $teaser[$key] = trim((string) $value);
              }
            }
            if ($teaser === []) {
              unset($work['teaser']);
            }
            else {
              $work['teaser'] = $teaser;
            }
            break;

          case 'set_content':
            // The blog recipe's body fields (title lives on set_meta; category,
            // lead, author, author_bio, date, cover, and the Markdown body_md).
            // Stages like set_meta: each allow-listed key rides flat on the op, a
            // present value sets it, an explicit null / blank clears it.
            //
            // Refuse it outright on a landing page. These fields only exist in
            // the blog regime, so validate() drops every one of them at the end
            // of this method — which USED to happen with no rejection at all:
            // the agent wrote a whole post, was told nothing, and reported
            // success while the studio rail still showed an empty Sections
            // stack. That silent discard is the bug this names.
            if (!$this->isRecipe((string) ($work['type'] ?? ''))) {
              throw new \InvalidArgumentException(
                'set_content writes a BLOG post, but this page is a landing page — its body is built from sections (add_section), not blog fields. The page type is fixed at creation, so create a new blog page instead.'
              );
            }
            self::texts($op, self::BLOG_CONTENT_KEYS);
            foreach (self::BLOG_CONTENT_KEYS as $key) {
              if (!array_key_exists($key, $op)) {
                continue;
              }
              $value = $op[$key];
              if ($value === NULL || (is_string($value) && trim($value) === '')) {
                unset($work[$key]);
              }
              elseif (is_scalar($value)) {
                $work[$key] = (string) $value;
              }
            }
            break;

          case 'add_section':
            $name = (string) ($op['component'] ?? '');
            if (!in_array($name, $this->catalog->for($work['type'])->placeableNames(), TRUE)) {
              throw new \InvalidArgumentException(sprintf('unknown component "%s"', $name));
            }
            // `replaces` converts a slot IN PLACE: the new section takes the old
            // one's stable id and position, so the per-language content overlay
            // (keyed by slot id — see PageSchemaCodec) survives the swap. Without
            // it the agent's remove+add mints a fresh id and every translation of
            // that slot is orphaned, silently falling back to the source copy.
            $replaces = $op['replaces'] ?? NULL;
            if ($replaces !== NULL && $replaces !== '') {
              if (!is_string($replaces)) {
                throw new \InvalidArgumentException('add_section "replaces" must be a section id');
              }
              $at = $this->resolveIndex(['id' => $replaces], $work['sections']);
              $props = $this->fitting((string) $work['type'], $name, self::opProps($op, 'add_section'));
              // Rows keep their ids too (0568): a row list of the same name
              // takes the replaced rows' ids where it matches them, so their
              // translations stay on them.
              $old = $work['sections'][$at]['props'] ?? [];
              foreach ($props as $prop => $rows) {
                if (RowIdentity::isRowList($rows) && RowIdentity::isRowList($old[$prop] ?? NULL)) {
                  $props[$prop] = RowIdentity::adoptIds($old[$prop], $rows);
                }
              }
              $work['sections'][$at] = [
                'id' => $work['sections'][$at]['id'],
                'component' => $name,
                'props' => $props,
              ];
              break;
            }
            // An id already on the op is kept when valid and free: preview_page
            // pins one on each new section before its dry run, so the id the
            // agent is told is the id the studio's apply stores (a later
            // update_section in the same turn then finds it). Absent, taken or
            // malformed → a fresh one, as before.
            $new = [
              'id' => $this->slotId($op['id'] ?? NULL, $used),
              'component' => $name,
              'props' => $this->fitting((string) $work['type'], $name, self::opProps($op, 'add_section')),
            ];
            if (($op['after'] ?? NULL) === NULL) {
              $work['sections'][] = $new;
            }
            else {
              $pos = $this->afterPos($op['after'], $work['sections']);
              array_splice($work['sections'], $pos + 1, 0, [$new]);
            }
            break;

          case 'update_section':
            $idx = $this->resolveIndex($op, $work['sections']);
            $held = $work['sections'][$idx]['component'];
            if (!$this->catalog->discovered()->isPlaceable($held) && ($op['component'] ?? $held) === $held) {
              throw new \InvalidArgumentException(sprintf('the component "%s" is not installed on this site, so this section cannot be edited. It can be moved, replaced or removed.', ComponentId::short($held)));
            }
            // An optional `component` CONVERTS the section to another placeable
            // while keeping its stable id — the only conversion that preserves
            // translations. Props are merged as usual and validate()/clampProps
            // then clamps them to the new component's grammar, so props the new
            // component doesn't declare are dropped (drop only what no longer
            // exists). The per-language overlay is carried across BY PROP NAME:
            // scalar copy props that exist on both components (heading,
            // subheading, eyebrow, cta_label, …) survive automatically, while a
            // repeatable renamed across components (features[] → cards[]) does
            // NOT match by name and its translated rows are lost. That is
            // accepted: guessing a row-level mapping would silently mistranslate.
            if (array_key_exists('component', $op) && $op['component'] !== NULL) {
              $name = is_string($op['component']) ? $op['component'] : '';
              // Re-stating a kept slot's own component is not a conversion.
              if ($name !== $work['sections'][$idx]['component'] && !in_array($name, $this->catalog->for($work['type'])->placeableNames(), TRUE)) {
                throw new \InvalidArgumentException(sprintf('unknown component "%s"', $name));
              }
              $work['sections'][$idx]['component'] = $name;
            }
            $merged = $work['sections'][$idx]['props'];
            $sent = $this->fitting((string) $work['type'], $work['sections'][$idx]['component'], self::opProps($op, 'update_section'), $merged);
            foreach ($sent as $k => $v) {
              if ($v === NULL) {
                // Also the text of a field the component no longer has.
                unset($merged[$k], $keep[$work['sections'][$idx]['id']]['props'][$k]);
              }
              elseif (($op['rows'] ?? NULL) !== 'replace' && RowIdentity::isRowList($v) && RowIdentity::isRowList($merged[$k] ?? NULL)) {
                // A row list merges per row (0568): the sent list decides which
                // rows exist and their order; a row matching a stored one (id,
                // then a unique picture, then position) keeps every field the
                // edit didn't send — the studio-only fields the chat can't see.
                $merged[$k] = RowIdentity::mergeRows($merged[$k], $v);
              }
              else {
                $merged[$k] = $v;
              }
            }
            $work['sections'][$idx]['props'] = $merged;
            break;

          case 'remove_section':
            $idx = $this->resolveIndex($op, $work['sections']);
            array_splice($work['sections'], $idx, 1);
            break;

          case 'reorder':
            $order = $op['order'] ?? NULL;
            if (!is_array($order)) {
              throw new \InvalidArgumentException('reorder needs an "order" array');
            }
            $count = count($work['sections']);
            $ints = $this->reorderIndices(array_values($order), $work['sections']);
            $sorted = $ints;
            sort($sorted);
            if ($sorted !== range(0, $count - 1) && !($count === 0 && $ints === [])) {
              throw new \InvalidArgumentException('order must list every section index exactly once');
            }
            $reordered = [];
            foreach ($ints as $pos) {
              $reordered[] = $work['sections'][$pos];
            }
            $work['sections'] = $reordered;
            break;

          default:
            throw new \InvalidArgumentException(sprintf('unknown op "%s"', $type === '' ? '(missing)' : $type));
        }
      }
      catch (\InvalidArgumentException $e) {
        $work = $was;
        $rejected[] = ['op' => $type !== '' ? $type : (string) $i, 'reason' => $e->getMessage()] + $detail;
      }
    }

    return ['schema' => $this->validate($work, $keep), 'rejected' => $rejected];
  }

  /**
   * $sent, when every value fits its field.
   *
   * @param array<string, mixed> $stored
   *   What the section holds now: what is there already may stay.
   *
   * @throws \InvalidArgumentException
   *   Says in words which value does not (caught by applyOps → `rejected`).
   */
  private function fitting(string $type, string $component, array $sent, array $stored = []): array {
    $catalog = $this->catalog->for($type);
    $declared = self::declaredProps($catalog, $component) ?? self::declaredProps($this->catalog->discovered(), $component) ?? [];
    $def = $catalog->placeable($component) ?? $catalog->def($component) ?? $this->catalog->discovered()->placeable($component) ?? [];
    foreach ($sent as $prop => $value) {
      $prop = (string) $prop;
      $hint = $declared[$prop] ?? NULL;
      // A word the component does not have is dropped, and the linter says so.
      if ($hint === NULL) {
        continue;
      }
      $entry = self::described($hint, $def['schema'][$prop] ?? NULL);
      $misfit = PropSchema::misfit($value, $entry, $stored[$prop] ?? NULL, $prop);
      $field = $misfit['field'] ?? '';
      if ($misfit === NULL && $prop === 'panels') {
        // The blocks in a panel are components with fields of their own.
        foreach ($value ?? [] as $panel) {
          foreach (is_array($panel['blocks'] ?? NULL) ? $panel['blocks'] : [] as $block) {
            if (is_array($block) && is_string($block['component'] ?? NULL) && is_array($block['props'] ?? NULL) && !self::holds($stored[$prop] ?? NULL, $block)) {
              $this->fitting($type, $block['component'], $block['props']);
            }
          }
        }
      }
      if ($misfit !== NULL) {
        $label = FieldTable::field($field !== '' ? $field : $prop, $field !== '' ? $prop : NULL, (array) ($def['fields'][$field !== '' ? "$prop.$field" : $prop] ?? []), $field !== '' ? $entry['fields'][$field] ?? [] : $entry)['label'];
        throw new \InvalidArgumentException(sprintf('The value of “%s” (%s) must be %s.', $label, $field !== '' ? "$prop.$field" : $prop, $misfit['must']));
      }
    }
    return $sent;
  }

  /**
   * A field as its component's file describes it, and where that says nothing
   * (our own row lists, an image), as the hint for the assistant does.
   */
  private static function described(string $hint, ?array $entry): array {
    if (!str_starts_with($hint, '[')) {
      return $entry ?? ['type' => $hint === 'integer' ? 'integer' : 'string'];
    }
    if (($entry['type'] ?? '') === 'list') {
      return $entry;
    }
    $names = preg_match('/^\[\{([^{}\[\]]*)\}\]$/', $hint, $m) ? array_filter(array_map('trim', explode(',', $m[1]))) : ['label', 'open'];
    $fields = [];
    foreach ($names as $name) {
      $fields[$name] = ['type' => match (TRUE) {
        in_array($name, ComponentCatalog::ROW_LIST_FIELDS, TRUE) => 'list',
        in_array($name, [...ComponentCatalog::ROW_BOOLEAN_FIELDS, 'open'], TRUE) => 'boolean',
        default => 'string',
      }];
    }
    return ['type' => 'rows', 'fields' => ($entry['fields'] ?? []) + $fields] + ($entry ?? []);
  }

  /**
   * Whether a stored panels list has this very block.
   */
  private static function holds(mixed $panels, array $block): bool {
    foreach (is_array($panels) ? $panels : [] as $panel) {
      if (is_array($panel['blocks'] ?? NULL) && in_array($block, $panel['blocks'], TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private static function text(mixed $value): string {
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * Refuses an op with a list or an object where one of $keys is a text.
   *
   * @throws \InvalidArgumentException
   */
  private static function texts(array $op, array $keys): void {
    foreach ($keys as $key) {
      if (isset($op[$key]) && (!is_scalar($op[$key]) || is_bool($op[$key]))) {
        throw new \InvalidArgumentException(sprintf('The value of “%s” must be text.', str_replace('_', ' ', $key)));
      }
    }
  }

  /**
   * The refusal that asks for the switch: what is outdated, and what the
   * switch would drop — so the agent can ask the owner first (0539).
   *
   * @param list<array{id: string, from: string, to: string, name: string}> $outdated
   */
  private function switchFirst(array $outdated, array $sections): string {
    $byName = [];
    foreach ($outdated as $row) {
      $byName[$row['name']][] = $row;
    }
    $parts = [];
    foreach ($byName as $name => $rows) {
      $dropped = $this->switchDrops($rows, $sections);
      $parts[] = sprintf('%d "%s" section%s%s', count($rows), $name, count($rows) === 1 ? '' : 's', $dropped === [] ? '' : sprintf(' (the switch drops: %s)', implode(', ', $dropped)));
    }
    return sprintf(
      'this page still uses an older version of %s, and the site now offers a newer one under the same name. A page can use only one of them, so nothing can be added or changed until they are switched. Ask the owner whether to switch them; if they agree, send {"op":"switch_components"} first (it converts every such section in place and keeps its id), then your edit. Do not remove and re-add sections instead.',
      implode(', ', $parts),
    );
  }

  /**
   * Whether an op would place a component of a name the page holds the older
   * one of.
   */
  private function placesPair(array $op, array $outdated): bool {
    $name = is_string($op['component'] ?? NULL) ? ComponentId::short($op['component']) : '';
    if ($name === '' || !in_array($name, array_column($outdated, 'name'), TRUE)) {
      return FALSE;
    }
    // Naming the component a section already is places nothing.
    return !in_array($op['component'], array_column($outdated, 'from'), TRUE);
  }

  /**
   * The same facts {@see switchFirst()} words for the agent, as data for the
   * owner-facing card: per short name, how many sections and what the switch
   * drops.
   *
   * @param list<array{id: string, from: string, to: string, name: string}> $outdated
   *
   * @return list<array{name: string, count: int, drops: string[]}>
   */
  private function switchFirstPairs(array $outdated, array $sections): array {
    $byName = [];
    foreach ($outdated as $row) {
      $byName[$row['name']][] = $row;
    }
    $pairs = [];
    foreach ($byName as $name => $rows) {
      $pairs[] = ['name' => (string) $name, 'count' => count($rows), 'drops' => $this->switchDrops($rows, $sections)];
    }
    return $pairs;
  }

  /**
   * Prop names the switch would drop for these outdated sections.
   *
   * @return string[]
   */
  private function switchDrops(array $rows, array $sections): array {
    $props = [];
    foreach ($sections as $section) {
      foreach ($rows as $row) {
        if ((string) ($section['id'] ?? '') === $row['id']) {
          foreach (array_keys(is_array($section['props'] ?? NULL) ? $section['props'] : []) as $key) {
            $props[$key] = TRUE;
          }
        }
      }
    }
    $target = $this->catalog->discovered()->def($rows[0]['to']);
    $keeps = array_keys((array) ($target['props'] ?? []));
    $dropped = array_diff(array_keys($props), $keeps, ['anchor']);
    sort($dropped);
    return array_values($dropped);
  }

  /**
   * Convert every outdated section to the component the kind offers under
   * its name, in place: same id, same position, props carried over and
   * clamped to the new component by validate() (0539).
   */
  private function switchComponents(PageComponents $components, array $sections, ?string $only = NULL): array {
    $outdated = $components->outdated($sections);
    if ($only !== NULL) {
      $outdated = array_filter($outdated, static fn(array $row): bool => $row['name'] === $only);
    }
    $ids = array_column($outdated, 'to', 'id');
    if ($ids === []) {
      throw new \InvalidArgumentException('nothing to switch — every section already uses the component this page offers under its name.');
    }
    foreach ($sections as &$section) {
      $id = (string) ($section['id'] ?? '');
      if (isset($ids[$id])) {
        // The FULL id, deliberately: it marks the switch as the owner's choice,
        // so the save keeps it (a stale short name for this slot would keep the
        // stored one). The page reads back short after the save.
        $section['component'] = $ids[$id];
      }
    }
    unset($section);
    return $sections;
  }

  /**
   * What swap-all would do to one schema (D-07 preview): each section holding
   * the other member of the pair named $name, with the props the switch drops
   * (as {@see switchFirst()} names them to the agent), plus the switched
   * schema clamped exactly as the save will clamp it — NULL when the schema
   * holds nothing to switch. Pure: nothing is written.
   *
   * @return array{sections: list<array{id: string, from: string, to: string, name: string, dropped: list<string>}>, schema: ?array}
   */
  public function switchPlan(array $schema, string $name): array {
    $sections = is_array($schema['sections'] ?? NULL) ? $schema['sections'] : [];
    $rows = array_values(array_filter(
      $this->components($this->clampKind($schema['type'] ?? ''))->outdated($sections),
      static fn(array $row): bool => $row['name'] === $name,
    ));
    if ($rows === []) {
      return ['sections' => [], 'schema' => NULL];
    }
    $plan = [];
    foreach ($rows as $row) {
      $plan[] = $row + ['dropped' => $this->switchDrops([$row], $sections)];
    }
    $result = $this->applyOps($schema, [['op' => 'switch_components', 'name' => $name]], TRUE);
    return ['sections' => $plan, 'schema' => $result['rejected'] === [] ? $result['schema'] : NULL];
  }

  /**
   * A schema without the sections whose component is not installed, and
   * without text in fields their component no longer has: what the page shows.
   */
  public function installed(array $schema): array {
    if (is_array($schema['sections'] ?? NULL)) {
      $schema['sections'] = array_values(array_filter(
        $schema['sections'],
        fn(mixed $section): bool => is_array($section) && $this->catalog->discovered()->isPlaceable((string) ($section['component'] ?? '')),
      ));
      foreach ($schema['sections'] as $i => $section) {
        $declared = self::declaredProps($this->catalog->discovered(), (string) $section['component']);
        if ($declared !== NULL && is_array($section['props'] ?? NULL)) {
          $schema['sections'][$i]['props'] = array_intersect_key($section['props'], $declared + array_flip(PageSchemaCodec::STRUCTURAL_PROPS));
        }
      }
    }
    return $schema;
  }

  /**
   * Repair the value shapes a model writes into an op, before it is applied.
   *
   * `props` is an OBJECT by contract, but the agent writing it is a language
   * model and the tool param it rides on is a list of loosely-typed objects, so
   * a stringified props (`"props": "{\"heading\":\"…\"}"`) turns up. Every
   * consumer gated on is_array() and replaced it with `[]`, so the section was
   * added carrying nothing but its component defaults — and because
   * {@see \Drupal\aincient_pages\Plugin\AiCapability\PreviewPage} gates its
   * structural linter on is_array() too, the agent got no warning either and
   * reported a section it had really left blank. Decoding it here, at the one
   * point both the tool and the studio's apply endpoint pass through, makes the
   * repaired props visible to the linter as well.
   *
   * Only `props` is repaired: a stringified `reorder` order was already a NAMED
   * rejection ("reorder needs an order array"), not a silent one, so it is not
   * part of this bug class and is left to be reported as before.
   *
   * @param array<string, mixed> $op
   *   One decoded op.
   *
   * @return array<string, mixed>
   *   The op with a stringified `props` object decoded. A `props` that is not a
   *   JSON object is left untouched, for opProps() to reject it by name.
   */
  public static function normalizeOpShape(array $op): array {
    if (is_string($op['props'] ?? NULL)) {
      $decoded = json_decode(trim($op['props']), TRUE);
      if (is_array($decoded)) {
        $op['props'] = $decoded;
      }
    }
    return $op;
  }

  /**
   * The `props` map from an op, or a named rejection if it isn't one.
   *
   * An absent props is legitimately empty (add a section, fill it later). A
   * props that is PRESENT but not an object — after normalizeOpShape() has
   * had its go at a stringified one — is a mistake worth surfacing: silently
   * substituting `[]` is what let a blank section render while the agent
   * reported the content it thought it had sent.
   *
   * @throws \InvalidArgumentException
   *   When props is present and unusable (caught by applyOps → `rejected`).
   */
  private static function opProps(array $op, string $opName): array {
    if (!array_key_exists('props', $op) || $op['props'] === NULL) {
      return [];
    }
    if (!is_array($op['props'])) {
      throw new \InvalidArgumentException(sprintf(
        '%s "props" must be an object of prop values, got %s — send props as '
        . 'JSON, not as a string.',
        $opName,
        get_debug_type($op['props']),
      ));
    }
    return $op['props'];
  }

  /**
   * Resolve a section to its current array position from an op.
   *
   * Prefers the stable slot `id` (survives reordering); falls back to a numeric
   * `index` (legacy / positional). Throws if neither resolves.
   */
  private function resolveIndex(array $op, array $sections): int {
    if (isset($op['id']) && is_string($op['id']) && $op['id'] !== '') {
      foreach ($sections as $i => $section) {
        if (($section['id'] ?? NULL) === $op['id']) {
          return $i;
        }
      }
      throw new \InvalidArgumentException(sprintf('no section with id "%s"', $op['id']));
    }
    if (!isset($op['index']) || !is_numeric($op['index'])) {
      throw new \InvalidArgumentException('op needs a section "id" (or numeric "index")');
    }
    $idx = (int) $op['index'];
    if ($idx < 0 || $idx >= count($sections)) {
      throw new \InvalidArgumentException(sprintf('section index %d out of range', $idx));
    }
    return $idx;
  }

  /**
   * Position to insert AFTER for an add_section anchor (id or index).
   *
   * An id resolves to that slot's position; a numeric index is clamped so a
   * stale anchor still inserts somewhere sane; an unknown id appends (-1 →
   * inserts at 0+1 from the caller, i.e. after the last existing section).
   */
  private function afterPos(mixed $after, array $sections): int {
    if (is_string($after) && $after !== '') {
      foreach ($sections as $i => $section) {
        if (($section['id'] ?? NULL) === $after) {
          return $i;
        }
      }
      return count($sections) - 1;
    }
    return max(-1, min((int) $after, count($sections) - 1));
  }

  /**
   * Map a reorder `order` list to integer positions.
   *
   * Accepts a list of slot ids (preferred) OR positional indices. The list is
   * treated as ids only when EVERY entry is a string matching a current slot id;
   * otherwise each entry is coerced to an int (legacy positional reorder). The
   * caller validates the result is a full permutation.
   */
  private function reorderIndices(array $order, array $sections): array {
    $byId = [];
    foreach ($sections as $i => $section) {
      if (isset($section['id'])) {
        $byId[$section['id']] = $i;
      }
    }
    $allIds = $order !== [] && array_reduce(
      $order,
      static fn(bool $carry, $v): bool => $carry && is_string($v) && isset($byId[$v]),
      TRUE,
    );
    return $allIds
      ? array_map(static fn($id) => $byId[$id], $order)
      : array_map('intval', $order);
  }

  /**
   * What component references mean on a page of this kind (0539).
   */
  public function components(string $type): PageComponents {
    return new PageComponents($this->catalog->for($type), $this->catalog->discovered());
  }

}
