<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Aincient\PageModel\AnchorSlug;
use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Aincient\PageModel\Catalog\EffectiveCatalog;
use Aincient\PageModel\Catalog\PageComponents;
use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\ComponentId;
use Aincient\PageModel\PageSchemaCodec;
use Aincient\PageModel\RowIdentity;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;
use Drupal\pathauto\PathautoGeneratorInterface;

/**
 * Validates, persists, and resolves agent-generated page-schemas.
 *
 * This is the GUARDRAIL: whatever the model emits, validate() clamps it to the
 * grammar (allow-listed components + enumerated variants/tones), so a malformed
 * or hallucinated schema can never render something broken. The LLM proposes;
 * PageStore disposes.
 *
 * Pages are persisted as `aincient_page` NODES. The validated schema is stored
 * SPLIT across two translatable fields — `field_page_structure` (the shared,
 * language-independent layout) and `field_page_content` (the per-language copy
 * overlay) — via {@see PageSchemaCodec}, so a translation can share one layout
 * while only the words diverge. Authoring, editing and rendering all speak the
 * single MERGED schema shape; {@see writeSchema} splits on write and
 * {@see resolve} merges (with per-language inheritance) on read. Using a real
 * content type gives the pages the full node ecosystem for free
 * (SEO/metatag/pathauto/sitemap, publishing workflow, revisions, Views). The
 * public face is the chrome-less render at the node's canonical URL (/node/{nid}
 * or its pathauto alias, via PageRouteSubscriber).
 */
final class PageStore {

  /**
   * Per-translation layout modes (stored in `field_layout_mode`, Phase 3b).
   *
   * SYMMETRIC: the translation inherits the source layout (its structure field
   * is empty); a source layout edit propagates to it. ASYMMETRIC: the
   * translation owns a divergent layout (copy-on-write snapshot of the source
   * skeleton at divergence time); source layout edits no longer reach it. The
   * source language is implicitly the canonical structure and carries no mode.
   */
  public const MODE_SYMMETRIC = 'symmetric';
  public const MODE_ASYMMETRIC = 'asymmetric';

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
   * them via the draft, and {@see writeMeta} persists the override to
   * `field_metatag` on Publish. Kept language-side content (translatable field),
   * so a translation carries its own description/OG copy.
   */
  /**
   * The image fit values (0552). Absent means crop.
   */
  public const FITS = ['crop', 'whole'];

  /**
   * The logo sizes (0552). Absent means medium.
   */
  public const SIZES = ['small', 'medium', 'large'];

  /**
   * The Slides section's band heights (C-02); absent = medium.
   */
  public const HEIGHTS = ['medium', 'tall', 'full'];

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
   * and {@see writeTeaser} persists it on Publish. Translatable, so a translation
   * carries its own teaser copy.
   */
  public const TEASER_KEYS = ['title', 'description', 'image'];

  /**
   * The blog post's flat body fields — the whole content payload of the locked
   * blog recipe, besides the type-orthogonal title/meta/teaser blocks. `body_md`
   * is Markdown SOURCE (compiled to sanitised HTML at render via
   * {@see MarkdownRenderer::toSafeHtml}); the rest are plain-text metadata the
   * `article-header`/`byline` render. Staged by the `set_content` op and by a full
   * schema write; {@see validate} re-clamps them (and drops them on a landing page).
   */
  public const BLOG_CONTENT_KEYS = ['category', 'lead', 'author', 'author_bio', 'date', 'cover', 'body_md'];

  // The component vocabulary (allow-list + enums) is sourced from ComponentCatalog
  // so the validator, renderer and agent prompt can never drift. Pages carry NO
  // colour/font scheme of their own — they always render with the live brand
  // tokens (the studio-only brand convention), so there is no page-level preset.

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountProxyInterface $currentUser,
    private readonly UuidInterface $uuid,
    private readonly LanguageManagerInterface $languageManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly NodeModeration $moderation,
    private readonly ComponentCatalogInterface $catalog,
    private readonly PageSchemaSummariser $summariser,
    // OPTIONAL (@?): NULL when pathauto is uninstalled (kernel tests, a site
    // that opted out) — the alias sync then no-ops. See syncTranslationAlias().
    private readonly ?PathautoGeneratorInterface $pathautoGenerator = NULL,
  ) {}

  /**
   * Clamp a requested page type to a known kind id ('landing' when unknown —
   * the same never-fatal fallback the old two-literal clamp had).
   */
  private function clampKind(mixed $type): string {
    // Fragment kinds (block) included: a block's schema validates under its
    // own kind. The node write path refuses one as a PAGE type (pinnedType).
    return is_string($type) && $type !== '' && isset($this->catalog->kinds(TRUE)[$type]) ? $type : 'landing';
  }

  /**
   * TRUE when the kind is a locked content recipe (the blog regime shape):
   * flat typed fields, no section stack.
   */
  private function isRecipe(string $type): bool {
    return !$this->catalog->for($type)->isComposition();
  }

  /**
   * Clamp an arbitrary schema to the grammar. Always returns a renderable page.
   */
  public function validate(array $schema, array $keep = []): array {
    $type = $this->clampKind($schema['type'] ?? '');
    $out = [
      'type' => $type,
      'title' => $this->decodeEntities((string) ($schema['title'] ?? 'AIncient page')),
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
          ? (string) $schema[$k]
          : $this->decodeEntities((string) $schema[$k]);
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
      $kept = $this->keptSlot($section, $keep);
      // placeable() takes a short name or the offered component's full id
      // (a switch marks its choice with the full id, 0539).
      if ($catalog->placeable($name) === NULL) {
        if ($kept === NULL || !$this->catalog->discovered()->isPlaceable($name)) {
          continue;
        }
        $props = $this->clampProps($this->catalog->discovered(), $name, $section['props'] ?? NULL, FALSE, $kept);
      }
      else {
        $props = $this->clampProps($catalog, $name, $section['props'] ?? NULL, FALSE, $kept);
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
   */
  private function keptSlot(array $section, array $keep): ?array {
    $id = $section['id'] ?? NULL;
    if (!is_string($id) || !isset($keep[$id])) {
      return NULL;
    }
    return ($keep[$id]['component'] ?? NULL) === ($section['component'] ?? '') ? $keep[$id] : NULL;
  }

  /**
   * The keep set of a stored page or block head — what an UNSAVED preview of
   * that document validates against, so a kept "No longer offered" slot renders
   * there exactly as it will after Save (DECISIONS 0455, P0).
   *
   * @return array<string, array{component: string, variant?: string, tone?: string}>
   */
  public function keepSetOf(ContentEntityInterface $entity): array {
    return $this->storedKeepSet($entity);
  }

  /**
   * The keep set of a stored page or block: slots from the structure layer,
   * plus each container's child-block fingerprints, which live in the content
   * layer (the structure layer holds no panels).
   */
  private function storedKeepSet(ContentEntityInterface $entity): array {
    $keep = self::keepSet($this->storedStructure($entity));
    foreach (self::keepSet($this->resolve($entity)) as $id => $slot) {
      if (isset($slot['blocks'], $keep[$id])) {
        $keep[$id]['blocks'] = $slot['blocks'];
      }
    }
    return $keep;
  }

  /**
   * Index a schema's existing sections by slot id — the set {@see validate()}
   * keeps when the catalog has since narrowed. Carries the component plus the
   * stored variant + tone (a kept slot keeps those too).
   *
   * @return array<string, array{component: string, variant?: string, tone?: string, blocks?: list<string>}>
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
      $slot = ['component' => $section['component']];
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
    if (isset($props['columns'])) {
      $def = $catalog->placeable($name) ?? $catalog->def($name);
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
          $props[$count] = max(1, min((int) $props[$count], 48));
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
    // Drop props the component doesn't declare: the renderer ignores them, so
    // keeping them only bloats the stored schema (and they're how the agent's
    // data lands in the wrong place). The SchemaLinter is what tells the agent
    // WHY a prop was dropped; here we just keep the persisted schema clean.
    $declared = $catalog->placeable($name)['props'] ?? NULL;
    $props = $declared === NULL ? $props : array_intersect_key($props, $declared);
    // fit (image, content, gallery — 0552): crop | whole. Absent = crop, so a
    // stored section never changes; an unknown value is dropped. A NEW
    // placement is saved whole (D7): filled here, never by the model.
    if (isset($declared['fit'])) {
      if (isset($props['fit']) && !in_array($props['fit'], self::FITS, TRUE)) {
        unset($props['fit']);
      }
      if (!isset($props['fit']) && $fresh) {
        $props['fit'] = 'whole';
      }
    }
    // card_tone (pricing, features, testimonials, team): the card surfaces'
    // tone, from the same enum as `tone` (narrowed per site). Empty (the
    // editor's "(default)") or unknown = unset: the cards follow the section.
    if (isset($declared['card_tone']) && array_key_exists('card_tone', $props)
      && !in_array($props['card_tone'], $catalog->tonesFor($name), TRUE)) {
      unset($props['card_tone']);
    }
    // Repeatable rows with a declared bound (slides — 0567): at most `max` rows,
    // and a row field with an `enums` list keeps only a listed value (an
    // unknown or empty one is dropped, so absent means "work it out").
    $props = self::clampRows($props, $catalog->placeable($name)['rows'] ?? []);
    // height (slides — C-02): medium | tall | full; absent = medium. An unknown
    // value is dropped so it can never trip the SDC enum.
    if (isset($declared['height'], $props['height']) && !in_array($props['height'], self::HEIGHTS, TRUE)) {
      unset($props['height']);
    }
    // size (logos — 0552): small | medium | large; absent = medium. An unknown
    // value is dropped so it can never trip the SDC enum.
    if (isset($declared['size'], $props['size']) && !in_array($props['size'], self::SIZES, TRUE)) {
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
      return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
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
   *                     component?}                   converts the section IN PLACE, same id.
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
   *
   * @return array{schema: array, rejected: array<int, array{op: string, reason: string}>}
   *   The clamped result schema and the list of skipped ops with reasons.
   */
  public function applyOps(array $schema, array $ops, bool $typeLocked = FALSE): array {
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
    $keep = self::keepSet($schema);
    foreach (is_array($schema['sections'] ?? NULL) ? $schema['sections'] : [] as $section) {
      if (!is_array($section)) {
        continue;
      }
      if ($this->catalog->discovered()->isPlaceable((string) ($section['component'] ?? ''))) {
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
      try {
        // One component per short name per page (0539): while the page holds
        // the older one of a same-name pair, nothing may place or change a
        // component until the owner has agreed to switch them all.
        if (in_array($type, ['add_section', 'update_section'], TRUE) && ($outdated = $components->outdated($work['sections'])) !== []) {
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
            $title = isset($op['title']) && is_scalar($op['title'])
              ? trim((string) $op['title'])
              : '';
            if ($title !== '') {
              $work['title'] = $title;
            }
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
              $props = self::opProps($op, 'add_section');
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
              'props' => self::opProps($op, 'add_section'),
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
            foreach (self::opProps($op, 'update_section') as $k => $v) {
              if ($v === NULL) {
                unset($merged[$k]);
              }
              elseif (RowIdentity::isRowList($v) && RowIdentity::isRowList($merged[$k] ?? NULL)) {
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
        $rejected[] = ['op' => $type !== '' ? $type : (string) $i, 'reason' => $e->getMessage()] + $detail;
      }
    }

    return ['schema' => $this->validate($work, $keep), 'rejected' => $rejected];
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
   * Swap-all's write for ONE page (D-07, plan B S3): the in-chat switch —
   * `switch_components` narrowed to $name — applied to the page's editable
   * head and saved through {@see writeSchema()} as ONE new revision that
   * keeps the head's moderation state (a draft stays a draft; a published
   * head gets a published revision). Slot ids are kept; props are clamped to
   * the new component as the in-chat switch clamps them.
   *
   * Translations: the structure is shared, so every symmetric translation
   * follows; each translation's content is re-clamped in the SAME revision
   * when that is safe — the new revision becomes the default and the
   * translation has no pending draft of its own. Otherwise the translation is
   * left as it is (its next save clamps it) and named in `left`. A
   * translation that owns its layout (asymmetric) is switched like the source,
   * on its own plan — the page switches when ANY structure it owns holds
   * something to switch. A structure the save would re-write that holds an
   * `unresolved:` section refuses the whole page (the save would drop it).
   *
   * @param string $id
   *   The node id.
   * @param int $baseVid
   *   The source head the caller previewed — a stale one is a conflict.
   * @param string $name
   *   The pair's short name.
   * @param string $log
   *   The revision log message.
   * @param \Closure|null $beforeSave
   *   Called right before the save; throw to refuse (nothing is written).
   *
   * @return array{vid: int, state: string, sections: int, pending_draft: bool, translations: list<string>, left: list<string>}
   *   `translations` = languages whose content this revision converted.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   *   When $baseVid is no longer the source head.
   * @throws \InvalidArgumentException
   *   When the page is gone, holds nothing of $name to switch, or a structure
   *   the save would re-write holds an `unresolved:` section.
   */
  public function switchPage(string $id, int $baseVid, string $name, string $log, ?\Closure $beforeSave = NULL): array {
    $this->moderation->assertHead($id, $baseVid);
    $head = $this->loadHead($id);
    if (!$head instanceof NodeInterface) {
      throw new \InvalidArgumentException('not a page');
    }
    $head = $head->getUntranslated();
    $moderated = $this->moderation->isModerated($head);
    $state = $moderated ? $this->moderation->state($head) : '';
    $isolated = $this->moderation->isolatesTranslations($head);
    // The same check the preview reads (ComponentSwap::details()): a source
    // head older than the default (another language saved since) is no draft.
    $pending = $moderated && $this->moderation->hasPendingDraft($head);
    $becomesDefault = !$moderated || $this->moderation->becomesDefault($head, $state);
    $defaultVid = $isolated ? (int) $this->storage()->load($id)?->getRevisionId() : 0;

    $revision = $this->moderation->createRevision($head);
    $source = $revision->getUntranslated();
    $plan = $this->switchPlan($this->resolve($source), $name);
    // Which translations this revision may convert (decided before the
    // source write changes what they inherit).
    $convertible = [];
    foreach (array_keys($revision->getTranslationLanguages(FALSE)) as $langcode) {
      $convertible[$langcode] = !$isolated
        || ($becomesDefault && (int) $this->moderation->latestVid($id, 'node', $langcode) <= $defaultVid);
    }
    // A translation that owns its layout switches on its own plan — even when
    // the source holds nothing to switch (S3.1).
    $own = [];
    foreach ($convertible as $langcode => $ok) {
      $translation = $revision->getTranslation($langcode);
      if ($ok && $this->ownsStructure($translation)) {
        $ownPlan = $this->switchPlan($this->resolve($translation), $name);
        if ($ownPlan['schema'] !== NULL) {
          $own[$langcode] = $ownPlan;
        }
      }
    }
    if ($plan['schema'] === NULL && $own === []) {
      throw new \InvalidArgumentException(sprintf('nothing to switch — the page holds no older "%s".', $name));
    }
    // Any save drops a section whose component is not installed (validate()
    // keeps discovered components only): refuse before writing anything, so
    // no caller can lose one (S3.11). A symmetric translation inherits the
    // source structure, checked with the source.
    $resaved = $plan['schema'] !== NULL ? [$source] : [];
    foreach (array_keys($own) as $langcode) {
      $resaved[] = $revision->getTranslation($langcode);
    }
    foreach ($resaved as $entity) {
      $unresolved = $this->unresolvedSection($entity);
      if ($unresolved !== NULL) {
        throw new \InvalidArgumentException(sprintf('the %s layout holds a section of "%s", which is no longer installed; saving would drop it.', $entity->language()->getId(), $unresolved));
      }
    }
    if ($plan['schema'] !== NULL) {
      $this->writeSchema($source, $plan['schema']);
    }

    $converted = [];
    $left = [];
    foreach ($convertible as $langcode => $ok) {
      if (!$ok) {
        $left[] = $langcode;
        continue;
      }
      $translation = $revision->getTranslation($langcode);
      $before = [(string) $translation->get('field_page_content')->value, $translation->hasField('field_page_structure') ? (string) $translation->get('field_page_structure')->value : ''];
      if ($this->ownsStructure($translation)) {
        if (!isset($own[$langcode])) {
          continue;
        }
        $this->writeSchema($translation, $own[$langcode]['schema']);
      }
      elseif ($plan['schema'] !== NULL) {
        // The shared structure now holds the new component: re-clamping this
        // language's content against it is the conversion.
        $this->writeSchema($translation, $this->resolve($translation));
      }
      $after = [(string) $translation->get('field_page_content')->value, $translation->hasField('field_page_structure') ? (string) $translation->get('field_page_structure')->value : ''];
      if ($after !== $before) {
        $converted[] = $langcode;
      }
    }
    if ($isolated) {
      $source->setRevisionTranslationAffected(TRUE);
      foreach (array_keys($convertible) as $langcode) {
        $revision->getTranslation($langcode)->setRevisionTranslationAffected(in_array($langcode, $converted, TRUE));
      }
    }
    if ($moderated) {
      $source->set('moderation_state', $state);
    }
    if ($source instanceof NodeInterface) {
      $source->setRevisionUserId((int) $this->currentUser->id());
      $source->setRevisionLogMessage($log);
    }
    // A swap is the owner's studio action, not a chat or studio co-authored edit.
    $this->stampCoauthors($source, NULL);
    // The caller's last check before the write (swap-all re-reads the edit
    // lock here); it throws to refuse, and nothing is saved.
    if ($beforeSave !== NULL) {
      $beforeSave();
    }
    $source->save();
    if ($becomesDefault) {
      $this->syncAllTranslationAliases($source);
    }
    $switched = array_column($plan['sections'], 'id');
    foreach ($own as $ownPlan) {
      $switched = array_merge($switched, array_column($ownPlan['sections'], 'id'));
    }
    return [
      'vid' => (int) $source->getRevisionId(),
      'state' => $state,
      'sections' => count(array_unique($switched)),
      'pending_draft' => $pending,
      'translations' => $converted,
      'left' => $left,
    ];
  }

  /**
   * The short name of the first `unresolved:` section (a component no longer
   * installed) in the structure THIS translation owns, or NULL — also NULL for
   * a translation that inherits the source's structure (check the source).
   */
  public function unresolvedSection(ContentEntityInterface $node): ?string {
    if (!$node->hasField('field_page_structure') || !$this->ownsStructure($node)) {
      return NULL;
    }
    $structure = json_decode((string) $node->get('field_page_structure')->value, TRUE);
    foreach (is_array($structure['slots'] ?? NULL) ? $structure['slots'] : [] as $slot) {
      $component = is_array($slot) ? (string) ($slot['component'] ?? '') : '';
      if (str_starts_with($component, ComponentId::UNRESOLVED . ':')) {
        return ComponentId::short($component);
      }
    }
    return NULL;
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
   * Validate, split, and persist a schema as a new aincient_page node.
   *
   * New content starts as a DRAFT (the core decoupling: a page is no longer
   * auto-live on first save). content_moderation derives `status=FALSE` from the
   * draft state; publishing is a separate, explicit transition ({@see publish}).
   *
   * A `$langcode` sets the new node's SOURCE language (the `+` birth form sends
   * one drawn from the site's own language manifest). It is honoured only for a
   * real configured language; anything else falls through to the site default,
   * so an unknown/stale value can never mint an untranslatable node.
   *
   * @return string
   *   The new node's id.
   */
  public function store(array $schema, ?array $coauthors = NULL, ?string $langcode = NULL): string {
    $values = [
      'type' => 'aincient_page',
      'uid' => $this->currentUser->id(),
      'moderation_state' => 'draft',
    ];
    if ($langcode !== NULL && $langcode !== '' && $this->languageManager->getLanguage($langcode)) {
      $values['langcode'] = $langcode;
    }
    $node = $this->storage()->create($values);
    $this->writeSchema($node, $schema);
    $this->stampCoauthors($node, $coauthors);
    $node->save();
    return (string) $node->id();
  }

  /**
   * Stamp a revision's non-human co-authors (Studio + Agent) onto
   * `field_revision_coauthors`, alongside the human `revision_user` set by every
   * write. Provenance: the revision history then reads as the page's path (edited
   * by <human>, with <studio> · <agent>). Each entry is one JSON record
   * `{actor, id, thread?, run?}`; the set REPLACES (it describes THIS revision,
   * not an accumulation). A NULL/empty list clears it (a plain human edit with no
   * studio/agent context carries no co-authors). Non-translatable, so it's set on
   * the base entity and shared across the revision's translations.
   */
  private function stampCoauthors(ContentEntityInterface $node, ?array $coauthors): void {
    if (!$node->hasField('field_revision_coauthors')) {
      return;
    }
    $values = [];
    foreach ($coauthors ?? [] as $entry) {
      if (!is_array($entry) || !isset($entry['actor'], $entry['id'])) {
        continue;
      }
      // Keep only the known, non-empty keys so a hallucinated blob can't bloat
      // the record; actor/id are required, thread/run are optional metadata.
      $record = ['actor' => (string) $entry['actor'], 'id' => (string) $entry['id']];
      foreach (['thread', 'run'] as $k) {
        if (isset($entry[$k]) && $entry[$k] !== '') {
          $record[$k] = (string) $entry[$k];
        }
      }
      $values[] = json_encode($record);
    }
    $node->getUntranslated()->set('field_revision_coauthors', $values);
  }

  /**
   * Validate, split, and write a merged schema onto a node's structure +
   * content fields. The single write path — every persist (store/update, the
   * demo seed) routes through here so the split rule lives in one place.
   *
   * Writes to whichever translation $node represents (the active one). The
   * SOURCE language owns the canonical structure; a non-source translation
   * inherits it (SYMMETRIC) by leaving its own structure field EMPTY, so a
   * source layout edit propagates to every language. A translation that has
   * diverged (ASYMMETRIC — Phase 3b, signalled by its layout mode) writes its
   * own structure instead. Content is always per-language. Does NOT save.
   */
  public function writeSchema(ContentEntityInterface $node, array $schema): void {
    // The page TYPE is fixed at birth (DECISIONS 0378). A page is born landing
    // or blog in the create form, and no later write may flip it: the two types
    // are different content regimes, so a flip silently DISCARDS the other
    // regime's work (validate() drops sections on a blog, blog fields on a
    // landing). Pinning here — the single write path — is what makes the lock
    // authoritative: the client badge and the agent-facing rejection in
    // applyOps() are legibility, this is the fence.
    $schema['type'] = $this->pinnedType($node, $schema['type'] ?? NULL);
    // The stored layout is the keep set: a slot that already exists survives a
    // narrowed catalog (DECISIONS 0455, P0). A new node has nothing stored.
    $keep = $node->isNew() ? [] : $this->storedKeepSet($node);
    // A draft loaded before a same-name pair existed says `testimonials` and
    // meant the component the slot stores. Where the stored slot (same id)
    // holds the other one of the pair, keep it: a save never switches a
    // section the owner did not agree to switch (0539 review).
    foreach ($schema['sections'] ?? [] as $i => $section) {
      $id = is_array($section) ? ($section['id'] ?? NULL) : NULL;
      $name = is_array($section) ? (string) ($section['component'] ?? '') : '';
      $held = is_string($id) ? (string) ($keep[$id]['component'] ?? '') : '';
      if ($name !== '' && !str_contains($name, ':') && str_contains($held, ':') && ComponentId::short($held) === $name) {
        $schema['sections'][$i]['component'] = $held;
      }
    }
    // A row list saved with no ids at all (an old draft, an importer) takes
    // the stored rows' ids where it matches them (0568), so a save never
    // re-mints a row's identity and orphans its translations.
    if (!$node->isNew() && is_array($schema['sections'] ?? NULL)) {
      $stored = $this->layeredContent($node)['slots'] ?? [];
      foreach ($schema['sections'] as $i => $section) {
        $id = is_array($section) ? ($section['id'] ?? NULL) : NULL;
        if (!is_string($id) || !is_array($stored[$id] ?? NULL) || !is_array($section['props'] ?? NULL)) {
          continue;
        }
        foreach ($section['props'] as $prop => $rows) {
          if (RowIdentity::isRowList($rows) && RowIdentity::isRowList($stored[$id][$prop] ?? NULL)) {
            $schema['sections'][$i]['props'][$prop] = RowIdentity::adoptIds($stored[$id][$prop], $rows);
          }
        }
      }
    }
    $clean = $this->validate($schema, $keep);
    $split = PageSchemaCodec::split($clean, $this->isRecipe($clean['type']));
    // The entity's own label key: `title` for a page node, `name` for a block
    // media entity (DECISIONS 0138) — so the same schema write drives both.
    $node->set($node->getEntityType()->getKey('label'), $clean['title']);
    // Storage holds full component ids (DECISIONS 0536); a short name means
    // what the page's kind offers under it, else the site's (0539).
    $components = $this->components($clean['type']);
    $mixes = $components->mixes($clean['sections'] ?? []);
    if ($mixes !== []) {
      throw new ComponentMixException($mixes);
    }
    // A symmetric translation stores only what differs from the source
    // (0568): a prop or row field it left as the source's keeps following the
    // source, so a new picture or fit there reaches this language too.
    if (!$this->ownsStructure($node) && !$this->isRecipe($clean['type'])) {
      $split['content'] = $this->translationDelta($node, $split['content']);
    }
    $node->set('field_page_content', json_encode(ComponentId::mapContent($split['content'], $components->resolve(...))));
    // Source translation, or a translation that owns its layout, persists the
    // structure; a symmetric translation leaves it empty to inherit the source.
    if ($this->ownsStructure($node)) {
      $node->set('field_page_structure', json_encode(ComponentId::mapStructure($split['structure'], $components->resolve(...))));
    }
    else {
      $node->set('field_page_structure', '');
    }
    // The page TYPE, projected onto a real indexed field. The schema stays
    // canonical — this is a derived mirror, written here because writeSchema
    // is the single write path — and exists solely so an entity query can
    // filter on it: the type lives inside the structure JSON, where a query
    // cannot reach it (DECISIONS 0329). Language-independent like the
    // structure it comes from, so it writes onto the source translation.
    $this->writePageType($node, $clean['type']);
    // Which components / variants / tones the layout uses, projected onto the
    // derived `field_component_usage` index the Components studio counts from
    // (DECISIONS 0455) — the same derived-mirror pattern as the page type.
    // Written from the layout's OWNER (the source translation), never from a
    // symmetric translation that carries no structure of its own.
    if ($node->getUntranslated()->language()->getId() === $node->language()->getId()) {
      $this->writeUsage($node, $clean);
    }
    // A blog post's authored date likewise mirrors onto the node's own
    // `created` — the sort axis a listing needs, and what "Authored on" means.
    // Per translation: each language keeps its own post date.
    if ($this->isRecipe($clean['type'])) {
      $this->writePostDate($node, (string) ($clean['date'] ?? ''));
    }
    // SEO/meta is per-language content (like field_page_content), so it always
    // writes onto THIS translation — the override the studio staged.
    $this->writeMeta($node, $clean['meta'] ?? []);
    // The teaser is likewise per-language content — persists onto THIS
    // translation's dedicated teaser fields.
    $this->writeTeaser($node, $clean['teaser'] ?? []);
  }

  /**
   * A symmetric translation's content layer reduced to what differs from the
   * source's (0568): per slot, props equal to the source's are dropped and a
   * row list keeps only changed rows, as the source row id + changed fields.
   */
  private function translationDelta(ContentEntityInterface $node, array $content): array {
    $source = $this->withRowIds($this->decode($node->getUntranslated(), 'field_page_content'));
    $sourceSlots = is_array($source['slots'] ?? NULL) ? $source['slots'] : [];
    // What this translation stored before: a row list it stored without ids
    // (a full copy from before 0568) stays a full copy, ids left out, so an
    // old translation keeps exactly what it shows and is never re-paired by
    // position against a source that has changed since.
    $own = $node->isNew() ? [] : $this->decode($node, 'field_page_content');
    $ownSlots = is_array($own['slots'] ?? NULL) ? $own['slots'] : [];
    foreach (is_array($content['slots'] ?? NULL) ? $content['slots'] : [] as $id => $props) {
      if (!is_array($props) || !is_array($sourceSlots[$id] ?? NULL)) {
        continue;
      }
      $whole = [];
      foreach ($props as $prop => $rows) {
        $stored = $ownSlots[$id][$prop] ?? NULL;
        if (RowIdentity::isRowList($rows) && RowIdentity::isRowList($stored) && !self::hasRowIds($stored)) {
          $whole[$prop] = array_map(static fn(array $row): array => array_diff_key($row, ['id' => TRUE]), $rows);
        }
      }
      $content['slots'][$id] = $whole + RowIdentity::diffProps($sourceSlots[$id], array_diff_key($props, $whole));
    }
    return $content;
  }

  /**
   * Whether any row of a list carries a well-formed id.
   */
  private static function hasRowIds(array $rows): bool {
    foreach ($rows as $row) {
      if (RowIdentity::idOf($row) !== NULL) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Mirror the schema's page type onto the derived `field_page_type` index.
   *
   * The type (`landing|blog`) is canonically a key inside the structure JSON,
   * which an entity query cannot filter or sort on — so a listing would have
   * to load every node and filter in PHP. This projection is what makes
   * `collection` listings queryable (DECISIONS 0329). Derived, never an
   * editing surface: hidden in both the form and view display, and rewritten
   * from the schema on every save, so it cannot drift.
   *
   * Written on the UNTRANSLATED node — the field is language-independent, like
   * the structure it mirrors, and a symmetric translation carries no structure
   * of its own. No-op on a bundle without the field (e.g. a global block), so
   * writeSchema stays universal.
   */
  /**
   * The type a write is allowed to use: the one the page was BORN with.
   *
   * A page that already exists keeps its stored `field_page_type` no matter what
   * the incoming schema says — the hard lock (DECISIONS 0378). A brand-new node
   * (or a bundle without the field, e.g. a global block) has nothing to be
   * pinned to, so the requested type stands and birth is the one moment the
   * choice is made. An existing node with an empty field predates the mirror;
   * fall back to the requested type rather than forcing it to landing.
   */
  private function pinnedType(ContentEntityInterface $node, mixed $requested): string {
    $want = $this->clampKind($requested);
    // A fragment kind is never a page type; a non-node (a block) always is one
    // when the block kind exists (DECISIONS 0455).
    if ($node->getEntityTypeId() === 'node' && !isset($this->catalog->kinds()[$want])) {
      $want = 'landing';
    }
    if ($node->isNew() || !$node->hasField('field_page_type')) {
      return $want;
    }
    $stored = (string) ($node->getUntranslated()->get('field_page_type')->value ?? '');
    return $stored !== '' && isset($this->catalog->kinds()[$stored]) ? $stored : $want;
  }

  /**
   * Mirror the layout's component usage onto `field_component_usage`.
   *
   * Keys: `c:<component>`, `v:<component>:<variant>`, `t:<component>:<tone>` —
   * one per distinct use, top-level slots only (accordion children are a fixed
   * vocabulary no catalog narrows). Language-independent, on the untranslated
   * entity; no-op on a bundle without the field.
   */
  private function writeUsage(ContentEntityInterface $node, array $schema): void {
    if (!$node->hasField(UsageIndex::FIELD)) {
      return;
    }
    $node->getUntranslated()->set(UsageIndex::FIELD, UsageIndex::keys($schema));
  }

  private function writePageType(ContentEntityInterface $node, string $type): void {
    if (!$node->hasField('field_page_type')) {
      return;
    }
    $node->getUntranslated()->set('field_page_type', $type);
  }

  /**
   * Mirror a blog post's authored date onto the node's own `created` timestamp.
   *
   * The schema's `date` is free-text the author types and `article-header`
   * renders verbatim — it stays the editing surface and the canonical value.
   * But a listing has to SORT by it, and a string inside the content JSON is
   * not a sort axis, so the parsed value lands on `created` ("Authored on"),
   * which is exactly what that base field means (DECISIONS 0329).
   *
   * Deliberately conservative: an empty or unparseable date leaves `created`
   * alone rather than resetting it to now. A post whose date the author has
   * not filled in keeps its real creation time and still sorts sensibly, and
   * a typo can never silently reorder the blog.
   *
   * Written on THIS translation ($node is the translation being written):
   * node `created` is translatable, so each language keeps its own post date —
   * a DE date edit never moves EN's date, and goes live only with DE's publish.
   */
  private function writePostDate(ContentEntityInterface $node, string $date): void {
    if ($date === '' || !$node->hasField('created')) {
      return;
    }
    $parsed = strtotime($date);
    if ($parsed === FALSE) {
      return;
    }
    $node->set('created', $parsed);
  }

  /**
   * Persist a page's SEO/meta override block onto its `field_metatag`.
   *
   * The block's keys ARE Metatag plugin ids, so it maps straight onto the field
   * (stored as one JSON value). Metatag's field preSave then drops any key whose
   * value equals the resolved site default — so what lands is a genuine PER-PAGE
   * OVERRIDE and a value matching the default silently inherits instead. An empty
   * block clears the field (the page inherits every default). No-op on a bundle
   * without the field (e.g. a global block), so writeSchema stays universal.
   */
  private function writeMeta(ContentEntityInterface $node, array $meta): void {
    if (!$node->hasField('field_metatag')) {
      return;
    }
    // A scalar set maps to the field's main `value` property; the metatag field
    // decodes both JSON (v2) and legacy serialized strings, so JSON is canonical.
    $node->set('field_metatag', $meta === [] ? NULL : json_encode($meta));
  }

  /**
   * Persist a page's teaser block onto its three dedicated teaser fields.
   *
   * The inverse of {@see readTeaser}: each {@see TEASER_KEYS} entry maps to
   * `field_teaser_{key}`, a value present in the block is written and an absent
   * key clears its field (NULL) so a removed teaser value doesn't linger. No-op
   * on a bundle without the fields (e.g. a global block), so writeSchema stays
   * universal.
   */
  private function writeTeaser(ContentEntityInterface $node, array $teaser): void {
    foreach (self::TEASER_KEYS as $key) {
      $field = 'field_teaser_' . $key;
      if (!$node->hasField($field)) {
        continue;
      }
      $value = $teaser[$key] ?? '';
      $node->set($field, $value === '' ? NULL : $value);
    }
  }

  /**
   * Whether THIS translation persists its own structure (vs inheriting the
   * source layout). True for the source language always; for a non-source
   * translation only when it has diverged to asymmetric layout (Phase 3b).
   * Until the layout-mode field exists every non-source translation is
   * symmetric, so the source is the sole structure owner.
   */
  private function ownsStructure(ContentEntityInterface $node): bool {
    if ($node->getUntranslated()->language()->getId() === $node->language()->getId()) {
      return TRUE;
    }
    return $this->modeOf($node) === self::MODE_ASYMMETRIC;
  }

  /**
   * The structure layer a translation renders: the source owns it; a
   * translation uses its own only when it has diverged to asymmetric layout,
   * otherwise it inherits the source.
   */
  private function storedStructure(ContentEntityInterface $node): array {
    return $this->ownsStructure($node)
      ? $this->decode($node, 'field_page_structure')
      : $this->decode($node->getUntranslated(), 'field_page_structure');
  }

  /**
   * Validate + persist a schema onto an EXISTING aincient_page node.
   *
   * The page studio's Publish for an already-saved page. The bundle has
   * new_revision on, so each save records an attributed revision (the page's
   * edit history, mirroring brand revisions). Returns FALSE if the id isn't an
   * aincient_page node, or if $langcode names a language this site doesn't have.
   *
   * @param string $id
   *   The node id.
   * @param array $schema
   *   The merged page-schema to persist.
   * @param string|null $langcode
   *   Persist a specific translation — auto-created if absent. NULL (or the
   *   source langcode) writes the source. A non-source translation is written
   *   per its layout mode (symmetric inherits the source structure).
   */
  public function update(string $id, array $schema, ?string $langcode = NULL): bool {
    // Edit THIS language's head (the studio's), not the published default — a
    // write must never fork from a stale default and drop a pending draft, and
    // the result must be the revision the studio reads back ({@see loadLatest}).
    // Other translations come from the default revision ({@see
    // NodeModeration::createRevision}), never from another language's draft.
    $head = $this->loadHead($id, $langcode);
    if ($head === NULL) {
      return FALSE;
    }
    $revision = $this->moderation->createRevision($head);
    $target = $this->translationToWrite($revision, $langcode);
    if ($target === NULL) {
      return FALSE;
    }
    $this->writeSchema($target, $schema);
    $saved = $this->savedObject($revision, $target);
    if ($this->moderation->isolatesTranslations($revision) && $this->moderation->isModerated($saved)) {
      // No state change here: the written translation keeps its head's state
      // (a translation this write creates takes the page's — the source head's —
      // state, as the whole-entity save did). Set explicitly: content_moderation
      // would otherwise derive a NEW translation's state from its status.
      $saved->set('moderation_state', $this->moderation->state($head));
    }
    if ($saved instanceof NodeInterface) {
      $saved->setRevisionUserId((int) $this->currentUser->id());
      $saved->setRevisionLogMessage('Updated via the page studio.');
    }
    $this->moderation->pinAffectedTranslation($saved);
    // Saving persists every translation the revision carries.
    $saved->save();
    $this->syncTranslationAlias($saved, $langcode);
    return TRUE;
  }

  /**
   * Save the working schema as a DRAFT — a forward revision that does NOT change
   * the live page. The decoupled "Update": create-or-update, never publishes.
   *
   * On a brand-new page this is {@see store} (new draft node). On an existing
   * node it writes the schema onto a NEW revision of the editable head and sets
   * `moderation_state=draft`; if the node's default is already published, that
   * yields a pending (forward) revision and the live page is untouched. The
   * write is pinned to $baseVid (optimistic concurrency) — see {@see editRevision}.
   *
   * @return array|null
   *   The state-legibility envelope ({@see NodeModeration::legibility} + url), or
   *   NULL if the id isn't an aincient_page / the langcode is unconfigured.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   *   When $baseVid is stale (the node advanced since it was loaded).
   */
  public function saveDraft(array $schema, ?string $id = NULL, ?string $langcode = NULL, ?int $baseVid = NULL, ?array $coauthors = NULL, ?array $origin = NULL): ?array {
    if ($id === NULL) {
      $newId = $this->store($schema, $coauthors, $langcode);
      return $this->stateEnvelope($newId);
    }
    return $this->editRevision($id, $schema, 'draft', $langcode, $baseVid, 'Saved draft via the page studio.', $coauthors, $origin);
  }

  /**
   * Write the latest schema (if given) then PUBLISH — the one-click save+go-live.
   *
   * Sets `moderation_state=published`, which makes the saved revision the default
   * published revision (content_moderation flips `status` + the default-revision
   * pointer). The same path serves Approve (needs_review → published): both land
   * on `published`, and the transition the user actually holds is validated by
   * {@see NodeModeration::canReachState}.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   *   When $baseVid is stale.
   */
  public function publish(string $id, ?array $schema = NULL, ?string $langcode = NULL, ?int $baseVid = NULL, ?array $coauthors = NULL, ?array $origin = NULL): ?array {
    return $this->editRevision($id, $schema, 'published', $langcode, $baseVid, 'Published via the page studio.', $coauthors, $origin);
  }

  /**
   * Apply a pure editorial transition (submit-for-review / reject / archive /
   * restore) — no schema write, just a state change on a new revision.
   *
   * The target state is derived from the transition id against the node's
   * workflow; the change is refused (returns NULL) if the transition isn't legal
   * for the current user from the node's current state.
   *
   * $langcode names the translation whose state changes (each translation is
   * moderated independently); NULL infers it from $baseVid
   * ({@see NodeModeration::langcodeForBase}), else the source translation.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   *   When $baseVid is stale.
   */
  public function transition(string $id, string $transitionId, ?int $baseVid = NULL, ?array $coauthors = NULL, ?string $langcode = NULL): ?array {
    // Translations are moderated independently, so a transition is about ONE
    // language: the given one, else the one whose studio head $baseVid is
    // (the console sends no langcode on a transition), else the source.
    if ($langcode === NULL && $baseVid !== NULL) {
      $langcode = $this->moderation->langcodeForBase($id, $baseVid);
    }
    $node = $this->moderation->loadHead($id, 'aincient_page', $langcode);
    if ($node === NULL) {
      return NULL;
    }
    $target = $this->moderation->targetState($node, $transitionId);
    if ($target === NULL) {
      return NULL;
    }
    return $this->editRevision($id, NULL, $target, $langcode, $baseVid, sprintf('Editorial transition: %s.', $transitionId), $coauthors);
  }

  /**
   * The shared moderation-aware write: pin to the base revision, optionally write
   * the schema onto the editable head, set the target state (validating the
   * transition is legal for the current user when the state actually changes),
   * stamp a revision, and save.
   *
   * @return array|null
   *   The post-write state envelope, or NULL if the node/langcode is invalid or
   *   the state change is not a legal transition for the current user.
   */
  private function editRevision(string $id, ?array $schema, string $targetState, ?string $langcode, ?int $baseVid, string $log, ?array $coauthors = NULL, ?array $origin = NULL): ?array {
    // Translations are moderated independently: the write is about $langcode
    // ONLY (NULL = the source). Pin it to THAT language's head (409 on a stale
    // base — another language saving meanwhile is not a conflict) and build on
    // it, so a publish here never carries another language's pending draft.
    $this->moderation->assertHead($id, $baseVid, 'node', $langcode);
    $node = $this->moderation->loadHead($id, 'aincient_page', $langcode);
    if (!$node instanceof NodeInterface) {
      return NULL;
    }
    // A state change must be a transition the current user legally holds — direct
    // $node->save() does NOT enforce content_moderation's constraint, so we gate
    // it here (never trust the caller; the agent never reaches this path).
    if ($this->moderation->state($node) !== $targetState
      && !$this->moderation->canReachState($node, $targetState)) {
      return NULL;
    }
    // The new revision: this translation from its head, every other translation
    // from the current default revision (core createRevision()).
    $revision = $this->moderation->createRevision($node, $targetState);
    if ($schema === NULL) {
      // A pure state change never creates a translation.
      $target = $this->existingTranslation($revision, $langcode);
      if ($target === NULL) {
        return NULL;
      }
    }
    else {
      $target = $this->translationToWrite($revision, $langcode);
      if ($target === NULL) {
        return NULL;
      }
      // Say what changed: diff the base revision's resolved schema (NULL for a
      // translation this write creates) against the one written. Best-effort —
      // an empty diff or any failure keeps the caller's constant message.
      $before = $this->summariser->before(fn (): ?array => $target->isNewTranslation() ? NULL : $this->resolve($target));
      $this->writeSchema($target, $schema);
      $log = $this->summariser->revisionLog(
        $before,
        fn (): array => $this->resolve($target),
        $target->isDefaultTranslation() ? NULL : $target->language()->getId(),
        $log,
        $origin,
      );
    }
    // The moderation state is per translation: set it on (and save) the
    // translation being written, so content_moderation moderates THAT language.
    $saved = $this->savedObject($revision, $target);
    $saved->set('moderation_state', $targetState);
    $saved->setRevisionUserId((int) $this->currentUser->id());
    $saved->setRevisionLogMessage($log);
    $this->stampCoauthors($saved, $coauthors);
    $this->moderation->pinAffectedTranslation($saved);
    $saved->save();
    $node = $saved;
    if ($langcode === NULL) {
      // A pure state change (transition(), or a source-language publish) has no
      // single translation in play — but it may have just made a forward draft
      // the DEFAULT revision, which is the moment pathauto will first alias
      // its translations. Sync them all; the generator is idempotent.
      $this->syncAllTranslationAliases($node);
    }
    else {
      $this->syncTranslationAlias($node, $langcode);
    }
    return $this->stateEnvelope($id, $langcode);
  }

  /**
   * The object a write sets its moderation state + revision metadata on and
   * saves: the written translation when translations are moderated
   * independently, else (whole-entity model) the source, as before.
   */
  private function savedObject(ContentEntityInterface $revision, ContentEntityInterface $target): ContentEntityInterface {
    return $this->moderation->isolatesTranslations($revision) ? $target : $revision->getUntranslated();
  }

  /**
   * The existing translation a language-scoped state change applies to — the
   * source for a NULL/source langcode — or NULL if $langcode has none.
   */
  private function existingTranslation(ContentEntityInterface $node, ?string $langcode): ?ContentEntityInterface {
    if ($langcode === NULL || $langcode === $node->getUntranslated()->language()->getId()) {
      return $node->getUntranslated();
    }
    return $node->hasTranslation($langcode) ? $node->getTranslation($langcode) : NULL;
  }

  /**
   * Load the LATEST revision of a page for editing — the editable head, which may
   * be a forward draft ahead of the published default — as the merged schema plus
   * its moderation/legibility envelope and the base `vid` to pin the next write.
   *
   * This is the studio's load path (vs {@see load}, the published-default read the
   * public route uses). Returns NULL if the id isn't an aincient_page.
   *
   * @return array|null
   *   `{ node_id, langcode, schema, url, ...legibility, base_vid }` or NULL.
   */
  public function loadLatest(string $id, ?string $langcode = NULL): ?array {
    $node = $this->moderation->loadLatestRevision($id, 'aincient_page', $langcode);
    if ($node === NULL) {
      return NULL;
    }
    $envelope = $this->moderation->legibility($node, (bool) $node->access('update'));
    return [
      'node_id' => $id,
      'langcode' => $langcode,
      'schema' => $this->resolve($node),
      'url' => $this->url($id, FALSE),
    ] + $envelope;
  }

  /**
   * The post-write state envelope for a node id (state + legal transitions + base
   * vid + live url) in $langcode (NULL = source), reloaded fresh so it reflects
   * the just-saved revision.
   */
  private function stateEnvelope(string $id, ?string $langcode = NULL): ?array {
    // The written language's head, so the returned base_vid pins its next save.
    $node = $this->moderation->loadLatestRevision($id, 'aincient_page', $langcode);
    if ($node === NULL) {
      return NULL;
    }
    return [
      'node_id' => $id,
      'url' => $this->url($id),
    ] + $this->moderation->legibility($node, (bool) $node->access('update'));
  }

  /**
   * Give a just-written NON-SOURCE translation its own URL alias.
   *
   * Pathauto's entity hooks only ever alias the entity OBJECT they are handed,
   * and every store write saves the SOURCE-language node object (saving it
   * persists all its translations). So without this, a German translation kept
   * only the English alias row and `/de/<alias>` 404'd — the page was reachable
   * at `/de/node/N` alone. Core's `path` field handles translations itself;
   * pathauto does not.
   *
   * Only the named non-source translation is touched — the source alias is never
   * regenerated. The generator itself skips non-default revisions (so a forward
   * draft correctly gets no alias; publishing it later — by langcode here, or by
   * an editorial transition via {@see syncAllTranslationAliases}) — aliases it),
   * honours a manual/disabled pathauto state, and consults
   * aincient_pages_pathauto_is_alias_reserved() ({@see ReservedAliases}).
   */
  private function syncTranslationAlias(ContentEntityInterface $node, ?string $langcode): void {
    if ($this->pathautoGenerator === NULL || $langcode === NULL || $langcode === '') {
      return;
    }
    if ($langcode === $node->getUntranslated()->language()->getId()) {
      return;
    }
    if (!$node->hasTranslation($langcode)) {
      return;
    }
    $this->pathautoGenerator->updateEntityAlias($node->getTranslation($langcode), 'update');
  }

  /**
   * {@see syncTranslationAlias} for every non-source translation of $node.
   *
   * Used when a write names no translation: an editorial transition (approve /
   * publish through the review workflow) saves the node with `langcode = NULL`,
   * yet it is exactly that save which turns a forward-draft translation into the
   * default revision pathauto is willing to alias.
   */
  private function syncAllTranslationAliases(ContentEntityInterface $node): void {
    $source = $node->getUntranslated()->language()->getId();
    foreach (array_keys($node->getTranslationLanguages(FALSE)) as $langcode) {
      if ($langcode !== $source) {
        $this->syncTranslationAlias($node, $langcode);
      }
    }
  }

  /**
   * Resolve the translation a write should land on, creating it if needed.
   *
   * Returns the source entity for a NULL/source langcode; an existing or freshly
   * added translation otherwise; NULL if $langcode isn't a configured language
   * (so a typo can't silently spawn a bogus translation).
   *
   * A NEW translation starts with the source's `created` (its post date)
   * instead of core's "now" default; from then on it is that language's own
   * ({@see writePostDate}).
   */
  private function translationToWrite(ContentEntityInterface $node, ?string $langcode): ?ContentEntityInterface {
    $source = $node->getUntranslated()->language()->getId();
    if ($langcode === NULL || $langcode === $source) {
      return $node->getUntranslated();
    }
    if (!$this->languageManager->getLanguage($langcode)) {
      return NULL;
    }
    if ($node->hasTranslation($langcode)) {
      return $node->getTranslation($langcode);
    }
    $translation = $node->addTranslation($langcode);
    if ($translation->hasField('created')) {
      $translation->set('created', $node->getUntranslated()->get('created')->value);
    }
    return $translation;
  }

  /**
   * The resolved (merged) schema for a stored page, or NULL if not a page.
   *
   * @param string $id
   *   The node id.
   * @param string|null $langcode
   *   Resolve a specific translation (defaults to the node's default language).
   */
  public function load(string $id, ?string $langcode = NULL): ?array {
    $node = $this->storage()->load($id);
    if (!$node || $node->bundle() !== 'aincient_page') {
      return NULL;
    }
    if ($langcode !== NULL && $node instanceof ContentEntityInterface && $node->hasTranslation($langcode)) {
      $node = $node->getTranslation($langcode);
    }
    return $node instanceof ContentEntityInterface ? $this->resolve($node) : NULL;
  }

  /**
   * Resolve a (possibly translated) page node into its merged schema.
   *
   * The language-aware READ — the inverse of {@see writeSchema}. The split
   * fields enable symmetric translation: a translation that hasn't diverged
   * structurally leaves `field_page_structure` EMPTY and inherits the source
   * layout, while `field_page_content` overlays only the words it localised
   * (untranslated slots/fields fall back to the source copy). For the source /
   * default language — and any monolingual site — this is a plain merge of the
   * node's own two fields (identity round-trip with what was stored).
   *
   * A SYMMETRIC translation (Phase 3a default) inherits the source structure; an
   * ASYMMETRIC one (Phase 3b — copy-on-write) uses its own. The mode flag is the
   * source of truth, so a symmetric translation inherits even if a stale
   * structure value lingers. Content always overlays the source copy per-slot.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $node
   *   The aincient_page node, in the translation to resolve.
   */
  public function resolve(ContentEntityInterface $node): array {
    $structure = $this->storedStructure($node);
    $content = $this->layeredContent($node);

    $merged = PageSchemaCodec::merge($structure, $content, $this->isRecipe($this->clampKind($structure['type'] ?? '')));
    // Surface THIS translation's own SEO/meta override (raw — not merged with
    // site defaults) so the studio's SEO editor shows what's set on the page and
    // round-trips it. Inherited defaults stay implicit (the audit reports those).
    $meta = $this->readMeta($node);
    if ($meta !== []) {
      $merged['meta'] = $meta;
    }
    // Teaser: THIS translation's own dedicated teaser fields (raw, like meta —
    // each language carries its own teaser copy; no source overlay).
    $teaser = $this->readTeaser($node);
    if ($teaser !== []) {
      $merged['teaser'] = $teaser;
    }
    return $merged;
  }

  /**
   * The page's OWN SEO/meta override map ({@see META_KEYS} only), decoded from
   * `field_metatag` — the inverse of {@see writeMeta}. Empty when the field is
   * unset (the page inherits every default) or the bundle has no such field.
   * Reads only the allow-listed keys, so a stray stored tag can't leak into the
   * draft. Decodes Metatag v2 JSON and legacy v1 serialized values alike.
   *
   * @return array<string, string>
   */
  private function readMeta(ContentEntityInterface $node): array {
    if (!$node->hasField('field_metatag')) {
      return [];
    }
    $raw = (string) $node->get('field_metatag')->value;
    if (trim($raw) === '') {
      return [];
    }
    $data = str_starts_with($raw, 'a:')
      ? @unserialize($raw, ['allowed_classes' => FALSE])
      : json_decode($raw, TRUE);
    if (!is_array($data)) {
      return [];
    }
    $out = [];
    foreach (self::META_KEYS as $key) {
      if (isset($data[$key]) && is_scalar($data[$key]) && (string) $data[$key] !== '') {
        $out[$key] = (string) $data[$key];
      }
    }
    return $out;
  }

  /**
   * The page's OWN teaser block, read from its dedicated teaser fields — the
   * inverse of {@see writeTeaser}. Empty keys are omitted, so a page with no
   * teaser yields the empty block. No-op keys on a bundle without the fields.
   *
   * @return array<string, string>
   */
  private function readTeaser(ContentEntityInterface $node): array {
    $out = [];
    foreach (self::TEASER_KEYS as $key) {
      $field = 'field_teaser_' . $key;
      if (!$node->hasField($field)) {
        continue;
      }
      $value = trim((string) $node->get($field)->value);
      if ($value !== '') {
        $out[$key] = $value;
      }
    }
    return $out;
  }

  /**
   * The studio's translation bootstrap: the site's languages (source first) plus
   * the governance flags it needs to render the language switcher + the
   * inherit/diverge affordance. Sourced once with the component manifest.
   *
   * @return array{languages: array<int, array{id: string, label: string, default: bool}>, multilingual: bool, allow_divergence: bool}
   */
  public function translationContext(): array {
    $default = $this->languageManager->getDefaultLanguage()->getId();
    $languages = [];
    foreach ($this->languageManager->getLanguages() as $language) {
      $languages[] = [
        'id' => $language->getId(),
        'label' => $language->getName(),
        'default' => $language->getId() === $default,
      ];
    }
    return [
      'languages' => $languages,
      'multilingual' => count($languages) > 1,
      'allow_divergence' => (bool) $this->configFactory->get('aincient_pages.settings')->get('translation.allow_divergence'),
    ];
  }

  /**
   * The non-source langcodes a page already has a translation for — so the studio
   * can mark which languages exist vs. would be created on first save. Empty for
   * a missing page or a monolingual site.
   *
   * @return string[]
   */
  public function translationsOf(string $id): array {
    // Reflect each language's own head (a translation may exist only as a
    // pending draft, absent from the default and from other languages' heads),
    // matching the studio reads.
    $node = $this->loadHead($id);
    if ($node === NULL) {
      return [];
    }
    $source = $node->getUntranslated()->language()->getId();
    $out = [];
    foreach (array_keys($this->languageManager->getLanguages()) as $lc) {
      if ($lc === $source) {
        continue;
      }
      $head = $this->loadHead($id, $lc);
      if ($head !== NULL && $head->hasTranslation($lc)) {
        $out[] = $lc;
      }
    }
    return $out;
  }

  /**
   * The effective layout mode of a translation: 'symmetric' (inherits the source
   * layout) or 'asymmetric' (owns its own). The source language is always
   * structurally canonical and reports symmetric. Absent flag → symmetric.
   */
  public function layoutMode(string $id, string $langcode): string {
    // Read the translation's editable head so the mode reflects a pending
    // diverge/converge the studio just made (consistent with loadLatest), not
    // the published default.
    $node = $this->loadHead($id, $langcode);
    if ($node === NULL) {
      return self::MODE_SYMMETRIC;
    }
    if ($node->getUntranslated()->language()->getId() === $langcode || !$node->hasTranslation($langcode)) {
      return self::MODE_SYMMETRIC;
    }
    return $this->modeOf($node->getTranslation($langcode));
  }

  /**
   * Diverge a translation to its OWN (asymmetric) layout — copy-on-write.
   *
   * Snapshots the *resolved* source skeleton into the translation's structure
   * field and flips its mode to asymmetric, so the translation detaches: later
   * source layout edits no longer propagate, and the studio may now restructure
   * this language independently. Sticky until {@see converge}. Governed by the
   * `translation.allow_divergence` setting. Returns FALSE if the page/language
   * isn't valid, divergence is disabled, or it's the source language.
   */
  public function diverge(string $id, string $langcode): bool {
    if (!$this->configFactory->get('aincient_pages.settings')->get('translation.allow_divergence')) {
      return FALSE;
    }
    $head = $this->loadHead($id, $langcode);
    if ($head === NULL) {
      return FALSE;
    }
    $source = $head->getUntranslated()->language()->getId();
    if ($langcode === $source || !$head->hasTranslation($langcode)) {
      return FALSE;
    }
    // A layout change of THIS translation only (the source comes from the
    // default revision — the skeleton it inherits today).
    $node = $this->moderation->createRevision($head);
    $translation = $node->getTranslation($langcode);
    // Copy-on-write: seed the translation's structure from the source skeleton so
    // it starts identical, then owns it. Its content becomes the full layered
    // copy it shows now (0568): a symmetric translation stores only what
    // differs from the source, and an asymmetric one's rows are its own list.
    $full = $this->layeredContent($translation);
    $translation->set('field_page_content', json_encode(ComponentId::mapContent($full, $this->components($this->kindOf($translation))->resolve(...))));
    $translation->set('field_page_structure', $node->getUntranslated()->get('field_page_structure')->value);
    $translation->set('field_layout_mode', self::MODE_ASYMMETRIC);
    $saved = $this->savedObject($node, $translation);
    $this->stampRevision($saved, sprintf('Diverged %s layout to asymmetric.', $langcode));
    $this->moderation->pinAffectedTranslation($saved);
    $saved->save();
    return TRUE;
  }

  /**
   * Re-inherit the source layout for a translation (asymmetric → symmetric).
   *
   * The reverse of {@see diverge}: discards the translation's own structure and
   * flips its mode back to symmetric, so source layout edits propagate again.
   * Always permitted (re-inheriting is never a governance risk). The translation
   * keeps its localised CONTENT — only the structural divergence is dropped.
   */
  public function converge(string $id, string $langcode): bool {
    $head = $this->loadHead($id, $langcode);
    if ($head === NULL) {
      return FALSE;
    }
    if ($head->getUntranslated()->language()->getId() === $langcode || !$head->hasTranslation($langcode)) {
      return FALSE;
    }
    $node = $this->moderation->createRevision($head);
    $translation = $node->getTranslation($langcode);
    $translation->set('field_page_structure', '');
    $translation->set('field_layout_mode', self::MODE_SYMMETRIC);
    $saved = $this->savedObject($node, $translation);
    $this->stampRevision($saved, sprintf('Converged %s layout back to symmetric (inherit source).', $langcode));
    $this->moderation->pinAffectedTranslation($saved);
    $saved->save();
    return TRUE;
  }

  /**
   * The stored layout mode of a (translation) entity — asymmetric only when the
   * flag explicitly says so; absent/blank/unknown → symmetric.
   */
  private function modeOf(ContentEntityInterface $node): string {
    $mode = $node->hasField('field_layout_mode') ? $node->get('field_layout_mode')->value : NULL;
    return $mode === self::MODE_ASYMMETRIC ? self::MODE_ASYMMETRIC : self::MODE_SYMMETRIC;
  }

  /**
   * Record a new attributed revision on the node (shared by diverge/converge).
   */
  private function stampRevision(ContentEntityInterface $node, string $message): void {
    if ($node instanceof NodeInterface) {
      $node->setNewRevision(TRUE);
      $node->setRevisionUserId((int) $this->currentUser->id());
      $node->setRevisionLogMessage($message);
    }
  }

  /**
   * What component references mean on a page of this kind (0539).
   */
  public function components(string $type): PageComponents {
    return new PageComponents($this->catalog->for($type), $this->catalog->discovered());
  }

  /**
   * The kind a stored page or block belongs to.
   */
  private function kindOf(ContentEntityInterface $node): string {
    if ($node->getEntityTypeId() !== 'node') {
      return BlockStore::KIND;
    }
    $stored = $node->hasField('field_page_type') ? (string) ($node->getUntranslated()->get('field_page_type')->value ?? '') : '';
    return $stored !== '' ? $stored : 'landing';
  }

  /**
   * Decode a node's JSON field value to an array (empty array if absent/blank).
   */
  private function decode(ContentEntityInterface $node, string $field): array {
    if (!$node->hasField($field)) {
      return [];
    }
    $data = json_decode((string) $node->get($field)->value, TRUE);
    if (!is_array($data)) {
      return [];
    }
    // Stored ids are full (DECISIONS 0536). A stored id reads short when the
    // short name means exactly it on this page, else it keeps its full id —
    // the other one of a same-name pair (0539). A pair-free site reads short.
    $components = $this->components($this->kindOf($node));
    return match ($field) {
      'field_page_structure' => ComponentId::mapStructure($data, $components->canonical(...)),
      'field_page_content' => ComponentId::mapContent($data, $components->canonical(...)),
      default => $data,
    };
  }

  /**
   * The content layer this translation renders, every repeatable row with an id.
   *
   * Content: a non-source translation overlays the source copy (per-slot,
   * per-key, per-row fallback); the source translation IS the base. Rows
   * stored without an id get one derived from their slot and position on
   * both sides (0568), so a page saved before row ids lines up as it did.
   */
  private function layeredContent(ContentEntityInterface $node): array {
    $source = $node->getUntranslated();
    $content = $this->withRowIds($this->decode($source, 'field_page_content'));
    if ($node->language()->getId() !== $source->language()->getId()) {
      $content = $this->withRowIds($this->overlayContent($content, $this->decode($node, 'field_page_content'), !$this->ownsStructure($node)));
    }
    return $content;
  }

  /**
   * A content layer with every repeatable row carrying an id (derived where
   * the stored row has none — {@see RowIdentity::derive}).
   */
  private function withRowIds(array $content): array {
    if (!is_array($content['slots'] ?? NULL)) {
      return $content;
    }
    foreach ($content['slots'] as $id => $props) {
      if (is_array($props)) {
        $content['slots'][$id] = RowIdentity::derive($props, (string) $id);
      }
    }
    return $content;
  }

  /**
   * Overlay a translation's content onto the source content.
   *
   * The translation wins WHERE it provides a value; the source fills the rest.
   * Handles both the landing shape ({title, slots:{id:{…}}}) and the flat blog
   * shape ({title, category, …}). Empty translation values fall back to source,
   * so an untranslated field shows the source copy rather than a blank. A row
   * list layers per row by id (0568): in a symmetric translation the source
   * decides which rows exist, in an asymmetric one the translation does.
   */
  private function overlayContent(array $source, array $lang, bool $symmetric = TRUE): array {
    $out = $source;
    foreach ($lang as $key => $value) {
      if ($key === 'slots' && is_array($value)) {
        $slots = is_array($source['slots'] ?? NULL) ? $source['slots'] : [];
        foreach ($value as $id => $props) {
          $base = is_array($slots[$id] ?? NULL) ? $slots[$id] : [];
          $own = $this->present(is_array($props) ? $props : []);
          foreach ($own as $prop => $rows) {
            if (RowIdentity::isRowList($rows) && RowIdentity::isRowList($base[$prop] ?? NULL)) {
              $own[$prop] = RowIdentity::overlay($base[$prop], $rows, $symmetric);
            }
            elseif ($symmetric && RowIdentity::isRowList($rows) && self::hasRowIds($rows)) {
              // Stored differences for rows the source no longer has: in a
              // symmetric translation the source decides the rows, so none.
              unset($own[$prop]);
            }
          }
          $slots[$id] = array_merge($base, $own);
        }
        $out['slots'] = $slots;
      }
      elseif ($this->isPresent($value)) {
        $out[$key] = $value;
      }
    }
    return $out;
  }

  /**
   * Keep only present (non-empty) values from a map — so a blank localised prop
   * falls back to the source rather than overriding it with "".
   */
  private function present(array $props): array {
    return array_filter($props, [$this, 'isPresent']);
  }

  /**
   * A value is "present" (worth overriding the source with) when it's not null,
   * not an empty string, and not an empty array.
   */
  private function isPresent(mixed $value): bool {
    return $value !== NULL && $value !== '' && $value !== [];
  }

  /**
   * A list of stored pages for the studio's page picker, newest-edited first.
   *
   * Each entry is `{ id, title, changed, url }` — enough to populate the picker
   * and the datatable presenter without loading every schema. Sorted by the
   * node's changed timestamp so the most recently touched pages surface first.
   *
   * @return array<int, array{id: string, title: string, changed: int, url: string}>
   */
  public function list(int $limit = 50): array {
    $ids = $this->storage()->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'aincient_page')
      ->sort('changed', 'DESC')
      ->range(0, $limit)
      ->execute();
    $out = [];
    foreach ($this->storage()->loadMultiple($ids) as $node) {
      $out[] = [
        'id' => (string) $node->id(),
        'title' => (string) $node->label(),
        'changed' => (int) $node->get('changed')->value,
        'url' => $node->toUrl('canonical')->toString(),
      ];
    }
    return $out;
  }

  /**
   * Total number of stored pages, for "showing N of M" affordances.
   *
   * A bare count query (no entity load), so it stays cheap no matter how many
   * pages a site accumulates — {@see self::list()} only ever hydrates a page.
   */
  public function count(): int {
    return (int) $this->storage()->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'aincient_page')
      ->count()
      ->execute();
  }

  /**
   * A paginated, optionally-filtered page directory for the studio content
   * browser (the pick-from-the-canvas surface in Content + Checks).
   *
   * Unlike {@see list} (a flat, capped quick-picker feed), this windows the
   * full set with `offset`/`limit` and reports the matching `total` so the
   * browser can render "N–M of T" + Prev/Next no matter how many pages a site
   * accumulates. Each item also carries the editorial state (badge), resolved
   * from the {@see NodeModeration} service on the default revision.
   *
   * @param int $offset
   *   Zero-based offset into the (changed-DESC) result set.
   * @param int $limit
   *   Page size (callers clamp; a defensive 1–50 clamp is applied here too).
   * @param string|null $q
   *   Optional case-insensitive title filter (CONTAINS).
   * @param string|null $state
   *   Optional state facet (the ledger toolbar's segmented filter, study 02,
   *   Plate 10): 'live' = published default revision, 'drafts' = not live
   *   (working drafts, in-review, archived). Anything else means no filter.
   *
   * @return array{items: array<int, array{id: string, title: string, changed: int, url: string, sections: int, state: string, state_label: string, has_pending_draft: bool}>, total: int, offset: int, limit: int}
   */
  public function directory(int $offset = 0, int $limit = 12, ?string $q = NULL, ?string $state = NULL): array {
    $offset = max(0, $offset);
    $limit = max(1, min(50, $limit));
    $q = $q !== NULL && trim($q) !== '' ? trim($q) : NULL;

    // The state facet queries the stored `status` flag (the moderation state
    // itself is a computed field and can't be windowed server-side): live =
    // published default revision; drafts = everything not live.
    $predicate = function () use ($q, $state) {
      $query = $this->storage()->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'aincient_page');
      if ($q !== NULL) {
        $query->condition('title', $q, 'CONTAINS');
      }
      if ($state === 'live' || $state === 'drafts') {
        $query->condition('status', $state === 'live' ? 1 : 0);
      }
      return $query;
    };

    $total = (int) $predicate()->count()->execute();
    $ids = $predicate()->sort('changed', 'DESC')->range($offset, $limit)->execute();

    $items = [];
    foreach ($this->storage()->loadMultiple($ids) as $node) {
      $moderated = $this->moderation->isModerated($node);
      // The ledger row's mono fact line is "path · N sections" (study 02,
      // Plate 10) — the section count comes off the already-loaded node's
      // structure field (its `slots` are the page's sections), so it costs no
      // extra query. Blog pages have no slots and read 0 → the fact line just
      // shows the path.
      $structure = $this->decode($node, 'field_page_structure');
      $items[] = [
        'id' => (string) $node->id(),
        'title' => (string) $node->label(),
        'changed' => (int) $node->get('changed')->value,
        'url' => $node->toUrl('canonical')->toString(),
        'sections' => is_array($structure['slots'] ?? NULL) ? count($structure['slots']) : 0,
        'state' => $moderated ? $this->moderation->state($node) : '',
        'state_label' => $moderated ? $this->moderation->stateLabel($node) : '',
        'has_pending_draft' => $moderated && $this->moderation->hasPendingDraft($node),
      ];
    }

    return ['items' => $items, 'total' => $total, 'offset' => $offset, 'limit' => $limit];
  }

  public function url(string $id, bool $absolute = TRUE): string {
    $node = $this->storage()->load($id);
    if (!$node || $node->bundle() !== 'aincient_page') {
      return '';
    }
    // The node canonical IS the chrome-less page (PageRouteSubscriber), so this
    // resolves to the pathauto alias once one is generated.
    return $node->toUrl('canonical', ['absolute' => $absolute])->toString();
  }

  /**
   * Load the editable HEAD of one translation of an aincient_page (NULL = the
   * source) — the raw revision a write builds on (a forward draft may be ahead
   * of the published default). NULL if the id isn't an aincient_page. The
   * studio-facing write path uses this; {@see load} (default revision) is the
   * public render path. See {@see NodeModeration::loadHead}.
   */
  private function loadHead(string $id, ?string $langcode = NULL): ?ContentEntityInterface {
    return $this->moderation->loadHead($id, 'aincient_page', $langcode);
  }

  private function storage(): \Drupal\Core\Entity\EntityStorageInterface {
    return $this->entityTypeManager->getStorage('node');
  }

}
