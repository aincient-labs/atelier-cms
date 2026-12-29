<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_content\Controller;

use Aincient\PageModel\Catalog\AdmissionGate;
use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Aincient\PageModel\Catalog\EffectiveCatalog;
use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\FieldTable;
use Aincient\PageModel\PropSchema;
use Drupal\aincient_core\EventSubscriber\BodyEntityIdSubscriber;
use Drupal\aincient_pages\ComponentMixException;
use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\aincient_pages\BrandRepository;
use Drupal\aincient_pages\Exception\PageSaveRefusedException;
use Drupal\aincient_pages\Exception\RevisionConflictException;
use Drupal\aincient_pages\NodeModeration;
use Drupal\aincient_pages\PageContent;
use Drupal\aincient_pages\PageSchemaSummariser;
use Drupal\aincient_pages\PageStore;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * JSON/HTML API for the page studio (consumed by the chat console).
 *
 * The page parallel of {@see BrandController}: the studio edits a preview-only
 * page-schema draft client-side, renders it live through {@see preview()}, and
 * persists it only when the user clicks Publish ({@see save()}). The page AGENT
 * never writes — it proposes ops the studio previews; this Publish is the only
 * path to a live page (mirroring the studio-only brand convention).
 */
final class PageController implements ContainerInjectionInterface {

  /**
   * Transitions that carry the author's edits on to someone else (review), so
   * they need update access on top of holding the transition. Every other
   * transition is gated by its content_moderation permission alone (a reviewer
   * approves without being able to edit).
   */
  private const UPDATE_GATED_TRANSITIONS = ['submit_for_review'];

  public function __construct(
    private readonly PageStore $store,
    private readonly ClassResolverInterface $classResolver,
    private readonly NodeModeration $moderation,
    private readonly ComponentCatalogInterface $catalog,
    private readonly BrandRepository $brand,
    private readonly PageSchemaSummariser $summariser,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('aincient_pages.store'),
      $container->get('class_resolver'),
      $container->get('aincient_pages.moderation'),
      $container->get('aincient_pages.catalog'),
      $container->get('aincient_pages.brand'),
      $container->get('aincient_pages.schema_summariser'),
    );
  }

  /**
   * POST /atelier/page/apply — apply the agent's ops to the working draft.
   *
   * Body: `{ "schema": {…current draft…}, "ops": [ {op:…}, … ], "node_id"?: … }`.
   * Runs the ops through {@see PageStore::applyOps} (the single source of ops +
   * clamp logic) and returns `{ schema, base, rejected }`; `base` is the sent
   * schema with the clamp but without the ops, so the browser can tell the
   * agent's changes from tidying when the person typed on meanwhile. The page_preview widget
   * calls this when the agent emits ops — the browser holds the authoritative
   * draft (a capability tool can't read turn state), so the apply happens here,
   * not in the tool, and the result feeds back into the studio draft. Stateless:
   * nothing is stored.
   *
   * `node_id` says the draft belongs to a page that already exists, whose type
   * is locked (DECISIONS 0378) — so a type flip is refused here with a reason
   * the agent reads, rather than staged and then silently pinned by the save.
   * Its absence is an unborn draft, where choosing the type is still legal. This
   * endpoint stages a preview and persists nothing, so the client's word is
   * enough; the authoritative fence is {@see PageStore::writeSchema}.
   */
  public function apply(Request $request): JsonResponse {
    $data = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($data) || !is_array($data['ops'] ?? NULL)) {
      return new JsonResponse(['error' => 'Expected { "schema": {…}, "ops": [ … ] }.'], 400);
    }
    $schema = is_array($data['schema'] ?? NULL) ? $data['schema'] : [];
    $locked = ($data['node_id'] ?? NULL) !== NULL && $data['node_id'] !== '';
    $result = $this->store->applyOps($schema, $data['ops'], $locked);
    return new JsonResponse([
      'schema' => $result['schema'],
      'base' => $this->store->applyOps($schema, [], $locked)['schema'],
      'rejected' => $result['rejected'],
    ]);
  }

  /**
   * POST /atelier/page/preview — render a draft page-schema, WITHOUT persisting.
   *
   * Body: `{ "schema": { …page-schema… }, "langcode"? }`. The schema is clamped
   * through the same guardrail Publish uses, then rendered to the chrome-less
   * HTML the studio iframe shows (via `srcdoc`). `langcode` is the translation
   * being edited, so internal hrefs preview with the same prefix + alias the
   * published translation gets. Stateless: nothing is stored.
   */
  public function preview(Request $request): Response {
    $data = json_decode((string) $request->getContent(), TRUE);
    $schema = is_array($data) && is_array($data['schema'] ?? NULL) ? $data['schema'] : [];
    $langcode = is_array($data) && is_string($data['langcode'] ?? NULL) && $data['langcode'] !== '' ? $data['langcode'] : NULL;
    $clean = $this->store->validate($schema, $this->previewKeepSet($data, $langcode));
    return $this->spike()->renderSchema($clean, $langcode);
  }

  /**
   * The keep set for a preview of an OPEN document (`doc: {kind, id}`): its
   * stored head's slots, so a kept "No longer offered" section still previews
   * (DECISIONS 0455, P0). Empty for a new draft or a head the user can't view.
   */
  private function previewKeepSet(mixed $data, ?string $langcode): array {
    $doc = is_array($data) && is_array($data['doc'] ?? NULL) ? $data['doc'] : [];
    $id = $doc['id'] ?? NULL;
    // A digit string past int4 used to reach loadHead() and 500 on PostgreSQL
    // (contract suite); the same range rule as a body's node_id (KI-1).
    if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id) || !BodyEntityIdSubscriber::valid($id)) {
      return [];
    }
    $head = ($doc['kind'] ?? 'page') === 'block'
      ? $this->moderation->loadHead((string) $id, 'block', $langcode, 'media')
      : $this->moderation->loadHead((string) $id, 'aincient_page', $langcode);
    return $head !== NULL && $head->access('view') ? $this->store->keepSetOf($head) : [];
  }

  /**
   * POST /atelier/page/save — SAVE the studio's working schema as a DRAFT.
   *
   * Semantics changed with the editorial workflow: this no longer publishes. It
   * creates a new draft page from the schema. A page that exists is written in its
   * shared draft instead ({@see \Drupal\aincient_core\Controller\DraftsController}).
   * Body: `{ schema, langcode? }`.
   * Going live is the separate, explicit {@see publish} click.
   */
  public function save(Request $request): JsonResponse {
    $data = $this->body($request);
    if (!is_array($data['schema'] ?? NULL)) {
      return new JsonResponse(['error' => 'Expected { "schema": { … } }.'], 400);
    }
    if (self::blankTitle($data['schema'])) {
      return new JsonResponse(['error' => 'A page needs a title.'], 400);
    }
    if (($long = PageContent::titleTooLong($data['schema'])) !== NULL) {
      return new JsonResponse(['error' => $long], 400);
    }
    [$nodeId, $langcode] = $this->writeArgs($data);
    // Everybody works on a page that exists in its shared draft (0656).
    if ($nodeId !== NULL) {
      return $this->denyIfNoUpdate($nodeId, $langcode) ?? self::reload();
    }
    if (!$this->moderation->mayCreatePage()) {
      return new JsonResponse(['error' => 'You don’t have permission to create pages.'], 403);
    }
    try {
      $result = $this->store->saveDraft($data['schema'], NULL, $langcode, NULL, $this->coauthorsFrom($data), $this->originFrom($data));
    }
    catch (ComponentMixException $e) {
      // One component per short name per page (0539): refused, never repaired.
      return new JsonResponse(['error' => $e->getMessage(), 'code' => 'component_mix', 'mixes' => $e->mixes], 422);
    }
    return $result === NULL
      ? new JsonResponse(['error' => 'That page does not exist, or the language is not configured.'], 404)
      : new JsonResponse($result);
  }

  /**
   * POST /atelier/page/publish — PUBLISH a saved version (go live).
   *
   * Makes that revision the published default. Requires update access; the
   * publish/approve transition the user holds is validated in the store. Body:
   * `{ node_id, langcode?, base_vid }`.
   */
  public function publish(Request $request): JsonResponse {
    $data = $this->body($request);
    [$nodeId, $langcode, $baseVid] = $this->writeArgs($data);
    if ($nodeId === NULL) {
      return new JsonResponse(['error' => 'Publish needs a node_id (save a draft first).'], 400);
    }
    if (($denied = $this->denyIfNoUpdate($nodeId, $langcode)) !== NULL) {
      return $denied;
    }
    // The page's draft is saved as a version already, and publishing that one
    // writes no content. The pin refuses it when the page moved on.
    if (isset($data['schema']) || $baseVid === NULL) {
      return self::reload();
    }
    try {
      $result = $this->store->publish($nodeId, NULL, $langcode, $baseVid, $this->coauthorsFrom($data), $this->originFrom($data));
    }
    catch (RevisionConflictException $e) {
      return $this->conflict($e);
    }
    catch (PageSaveRefusedException $e) {
      return $this->refused($e);
    }
    catch (ComponentMixException $e) {
      // One component per short name per page (0539): refused, never repaired.
      return new JsonResponse(['error' => $e->getMessage(), 'code' => 'component_mix', 'mixes' => $e->mixes], 422);
    }
    // NULL here means the publish/approve transition isn't legal for this user.
    return $result === NULL
      ? new JsonResponse(['error' => "You don’t have permission to publish this page."], 403)
      : new JsonResponse($result);
  }

  /**
   * POST /atelier/page/transition — run ANY transition of the page's workflow.
   * Body: `{ transition, node_id, base_vid, langcode? }`.
   *
   * The generic path the lifecycle bar uses for a site-built workflow
   * (DECISIONS 0454): the store still refuses a transition the user doesn't
   * hold from the current state, so this widens nothing. The shipped
   * transitions keep their named routes; a transition that hands the doc on
   * for review needs update access, exactly as there.
   */
  public function runTransition(Request $request): JsonResponse {
    $data = $this->body($request);
    $id = isset($data['transition']) && is_string($data['transition']) ? $data['transition'] : '';
    if ($id === '' || !preg_match('/^[a-z0-9_]+$/', $id)) {
      return new JsonResponse(['error' => 'Expected a transition id.'], 400);
    }
    // Publish and Save draft have routes of their own, with checks a bare
    // state change here would skip.
    if (in_array($id, ['publish', 'create_new_draft'], TRUE)) {
      return new JsonResponse(['error' => "Use /atelier/page/" . ($id === 'publish' ? 'publish' : 'save') . " for that transition."], 400);
    }
    return $this->transition($request, $id, requireUpdate: in_array($id, self::UPDATE_GATED_TRANSITIONS, TRUE));
  }

  /**
   * POST /atelier/page/submit-review — move a draft to Needs review.
   */
  public function submitReview(Request $request): JsonResponse {
    return $this->transition($request, 'submit_for_review', requireUpdate: TRUE);
  }

  /**
   * POST /atelier/page/approve — Needs review → Published (reviewer-gated).
   * A reviewer needs the approve transition, NOT update access (they review,
   * they don't edit), so this does not gate on update.
   */
  public function approve(Request $request): JsonResponse {
    return $this->transition($request, 'approve', requireUpdate: FALSE);
  }

  /**
   * POST /atelier/page/reject — Needs review → Draft (reviewer sends it back).
   */
  public function reject(Request $request): JsonResponse {
    return $this->transition($request, 'reject', requireUpdate: FALSE);
  }

  /**
   * POST /atelier/page/archive — Published → Archived (take the page down).
   */
  public function archive(Request $request): JsonResponse {
    return $this->transition($request, 'archive', requireUpdate: FALSE);
  }

  /**
   * POST /atelier/page/restore — Archived → Draft (bring it back to edit).
   */
  public function restore(Request $request): JsonResponse {
    return $this->transition($request, 'restore', requireUpdate: FALSE);
  }

  /**
   * Shared handler for a pure editorial transition: validate the node + (when the
   * transition writes content, i.e. never here) update access, run it pinned to
   * `base_vid`, and return the new state envelope. A NULL store result means the
   * transition isn't legal for the current user → 403.
   */
  private function transition(Request $request, string $transitionId, bool $requireUpdate): JsonResponse {
    $data = $this->body($request);
    $nodeId = isset($data['node_id']) && $data['node_id'] !== '' ? (string) $data['node_id'] : NULL;
    if ($nodeId === NULL) {
      return new JsonResponse(['error' => 'Expected a node_id.'], 400);
    }
    $baseVid = isset($data['base_vid']) && is_numeric($data['base_vid']) ? (int) $data['base_vid'] : NULL;
    // Translations are moderated independently: an optional `langcode` names
    // the one whose state changes (absent → inferred from base_vid, else source).
    $langcode = isset($data['langcode']) && $data['langcode'] !== '' ? (string) $data['langcode'] : NULL;
    if ($requireUpdate && ($denied = $this->denyIfNoUpdate($nodeId, $langcode)) !== NULL) {
      return $denied;
    }
    if ($baseVid === NULL) {
      return self::reload();
    }
    try {
      $result = $this->store->transition($nodeId, $transitionId, $baseVid, $this->coauthorsFrom($data), $langcode);
    }
    catch (RevisionConflictException $e) {
      return $this->conflict($e);
    }
    catch (PageSaveRefusedException $e) {
      return $this->refused($e);
    }
    return $result === NULL
      ? new JsonResponse(['error' => "That change isn’t available — the page may have moved on, or you don’t hold this transition."], 403)
      : new JsonResponse($result);
  }

  /**
   * A present-but-blank title. An absent title defaults ('AIncient page'); a
   * blank one reached the node save and failed the NOT NULL title column as a
   * 500 (contract suite, lean m1-3).
   */
  private static function blankTitle(array $schema): bool {
    $title = $schema['title'] ?? NULL;
    return $title !== NULL && is_scalar($title) && trim((string) $title) === '';
  }

  /**
   * Parse a JSON request body to an array (empty array if absent/malformed).
   */
  private function body(Request $request): array {
    $data = json_decode((string) $request->getContent(), TRUE);
    return is_array($data) ? $data : [];
  }

  /**
   * Extract the common write args (node_id, langcode, base_vid) from a body.
   *
   * @return array{0: ?string, 1: ?string, 2: ?int}
   */
  private function writeArgs(array $data): array {
    return [
      isset($data['node_id']) && $data['node_id'] !== '' ? (string) $data['node_id'] : NULL,
      isset($data['langcode']) && $data['langcode'] !== '' ? (string) $data['langcode'] : NULL,
      isset($data['base_vid']) && is_numeric($data['base_vid']) ? (int) $data['base_vid'] : NULL,
    ];
  }

  /**
   * Who staged which field (`{agent: [path…], user: [path…]}`, DECISIONS 0453)
   * — the revision message's last line. Labelled server-side, so only the
   * shape is checked here.
   */
  private function originFrom(array $data): ?array {
    return is_array($data['origin'] ?? NULL) ? $data['origin'] : NULL;
  }

  /**
   * Build the revision co-author records from a write request — the non-human
   * contributors (Studio + Agent) the console reports for this save, stamped
   * alongside the human revision author (see {@see PageStore::stampCoauthors}).
   * The console sends `studio`, and (when an agent produced the change) `agent`
   * + the `thread` it happened in. Returns NULL when neither is present (a plain
   * human edit carries no co-authors).
   *
   * @return array<int, array{actor: string, id: string, thread?: string}>|null
   */
  private function coauthorsFrom(array $data): ?array {
    $out = [];
    if (isset($data['studio']) && $data['studio'] !== '') {
      $out[] = ['actor' => 'studio', 'id' => (string) $data['studio']];
    }
    if (isset($data['agent']) && $data['agent'] !== '') {
      $agent = ['actor' => 'agent', 'id' => (string) $data['agent']];
      if (isset($data['thread']) && $data['thread'] !== '') {
        $agent['thread'] = (string) $data['thread'];
      }
      $out[] = $agent;
    }
    return $out === [] ? NULL : $out;
  }

  /**
   * 403 (or 404) JsonResponse if the current user can't UPDATE the head revision
   * of $nodeId — the security floor for any schema write, checked on the EXACT
   * revision the studio edits (a forward draft can differ from the published
   * default). Returns NULL when the write may proceed.
   */
  private function denyIfNoUpdate(string $nodeId, ?string $langcode): ?JsonResponse {
    $head = $this->moderation->loadLatestRevision($nodeId, 'aincient_page', $langcode);
    if ($head === NULL) {
      return new JsonResponse(['error' => 'That page does not exist.'], 404);
    }
    if (!$head->access('update')) {
      return new JsonResponse(['error' => "You don’t have access to edit this page."], 403);
    }
    return NULL;
  }

  /**
   * A tab from before the site's update saves the page as a whole. Not a 409:
   * the console of 0.44.0 takes every one for a newer version of the page and
   * offers a button that drops what was typed; any other error it shows as it
   * is, and the text stays.
   */
  private static function reload(): JsonResponse {
    return new JsonResponse(['error' => 'This site was updated. Copy what you typed, then load the page again.', 'code' => 'reload'], 422);
  }

  /**
   * 409 Conflict for a stale write — the page advanced since the studio loaded
   * it. Carries the current head vid so the studio can offer "Reload latest".
   */
  private function conflict(RevisionConflictException $e): JsonResponse {
    return new JsonResponse([
      'error' => 'This page changed since you opened it — saving would overwrite newer work.',
      'conflict' => TRUE,
      'base_vid' => $e->expectedVid,
      'current_vid' => $e->currentVid,
    ], 409);
  }

  /**
   * 422 for a save that does more than one save may do (0634), or while
   * somebody else holds the pen. Reloading does not help, so it is not a
   * conflict.
   */
  private function refused(PageSaveRefusedException $e): JsonResponse {
    return new JsonResponse(['error' => $e->getMessage(), 'code' => $e->reason], 422);
  }

  /**
   * GET /atelier/page/manifest — the component catalog for the studio editor.
   *
   * The single source the studio's structured section editor renders from: the
   * placeable sections, each prop (with its enum values where it's enumerated or
   * a repeatable shape), plus the shared tone/variant enums and the
   * locked prop vocabulary. Sourced from the compiled {@see EffectiveCatalog}
   * so the editor, the validator and the agent prompt can never drift.
   *
   * PER-KIND (W6): ?kind=<id> compiles that kind's effective palette (an
   * unknown kind degrades to landing, the never-fatal floor); the payload
   * also carries `kinds` — the create-page picker's server-driven option
   * list — and `kind` echoing what was compiled.
   */
  public function manifest(Request $request): JsonResponse {
    $kind = trim((string) $request->query->get('kind', 'landing'));
    $catalog = $this->catalog->for($kind === '' ? 'landing' : $kind);
    return new JsonResponse([
      'kind' => $catalog->kind(),
      'kinds' => $this->catalog->kinds(),
      'sections' => array_map([$this, 'manifestEntry'], array_keys($catalog->sections()), $catalog->sections()),
      'layout' => array_map([$this, 'manifestEntry'], array_keys($catalog->layout()), $catalog->layout()),
      // Reference placeables (embed / block) — surfaced so the studio can offer +
      // edit them; their `entity`/`ref` props carry a picker flag (see below).
      'reference' => array_map([$this, 'manifestEntry'], array_keys($catalog->reference()), $catalog->reference()),
      // Components this kind no longer offers (site or kind narrowed them) but
      // that existing slots may still use: PageStore keeps such a slot, so the
      // studio still needs its prop schema to edit it — and marks it "No longer
      // offered" with a Replace action. Never offered in the add picker
      // (DECISIONS 0455, P0).
      'retired' => $this->retiredEntries($catalog),
      // The discovered (un-narrowed) variant + tone enums per component, so a
      // kept slot's stored variant/tone stays selectable while it is set.
      'discovered_variants' => $this->catalog->discovered()->variants() === [] ? new \stdClass() : $this->catalog->discovered()->variants(),
      'tones' => $catalog->tones(),
      // What each tone looks like here, for the background swatches.
      'tone_colors' => $this->brand->toneColors(),
      'hero_variants' => $catalog->variantsFor('hero') ?? [],
      'variants' => $catalog->variants() === [] ? new \stdClass() : $catalog->variants(),
      'prop_vocab' => ComponentCatalog::PROP_VOCAB,
      // Form entries of the props every section takes without declaring them.
      'universal_fields' => array_combine(ComponentCatalog::UNIVERSAL_PROPS, array_map([FieldTable::class, 'field'], ComponentCatalog::UNIVERSAL_PROPS)),
      // The image-bearing prop / row-field names, so the studio renders a media
      // picker for them (top-level props are also flagged per-prop below).
      'image_props' => ComponentCatalog::IMAGE_PROPS,
      // The link-bearing prop / row-field names, so the studio renders the
      // URL｜Page target control for them inside repeatables too (top-level
      // props are also flagged per-prop below).
      'link_props' => ComponentCatalog::LINK_PROPS,
      // The bounded child allow-list for accordion panels — the components the
      // studio's panels editor offers in its per-block component picker. Their
      // prop schemas are read from `sections` (the children are leaf sections).
      'accordion_blocks' => ComponentCatalog::ACCORDION_BLOCKS,
      // The studio's translation bootstrap (languages + governance) for the
      // language switcher + inherit/diverge affordance.
      'translation' => $this->store->translationContext(),
    ]);
  }

  /**
   * Manifest entries for the discovered placeables this kind does not offer.
   *
   * @return list<array>
   */
  private function retiredEntries(EffectiveCatalog $catalog): array {
    $discovered = $this->catalog->discovered();
    $out = [];
    foreach (array_diff($discovered->placeableNames(), $catalog->placeableNames()) as $name) {
      $def = $discovered->placeable($name);
      if ($def !== NULL) {
        $out[] = $this->manifestEntry($name, $def) + ['retired' => TRUE];
      }
    }
    return $out;
  }

  /**
   * Build one studio-editor manifest entry (component + use + described props)
   * for a placeable def — shared by the section and layout tiers.
   */
  private function manifestEntry(string $name, array $def): array {
    $entryMeta = [
      'title' => $this->summariser->componentLabel($name),
      // W6: the studio's icon glyph (falls back client-side), the tier, and
      // the PROVENANCE — which module (pack) contributed the component, so
      // the picker can group by pack with a provenance chip.
      'icon' => (string) ($def['icon'] ?? ''),
      'tier' => (string) ($def['tier'] ?? ''),
      'provider' => (string) ($def['provider'] ?? ''),
    ];
    $props = [];
    $builtin = ($def['provider'] ?? '') === ComponentCatalog::BUILTIN_PROVIDER;
    foreach ($def['props'] as $prop => $hint) {
      $schema = $def['schema'][$prop] ?? [];
      $own = static fn(string $key): array => is_array($def['fields'][$key] ?? NULL) ? $def['fields'][$key] : [];
      if ($hint === '' && ($schema['type'] ?? '') === 'rows') {
        // Rows only the SDC schema describes.
        $hint = '[{' . implode(',', array_diff(array_keys($schema['fields']), ['id'])) . '}]';
      }
      // label / help / control are for people (FieldTable); `meaning` is the
      // assistant's wording and is not shown in the form.
      $entry = ['name' => $prop, 'meaning' => ComponentCatalog::PROP_VOCAB[$prop] ?? ''] + FieldTable::field($prop, NULL, $own($prop), $schema);
      if ($builtin) {
        // Our own bounds, where the SDC schema states none (collection).
        $entry += array_intersect_key(FieldTable::FIELDS[$prop] ?? [], ['min' => 1, 'max' => 1]);
      }
      if (ComponentCatalog::isImageProp($prop)) {
        // Render a media picker for this prop (it holds a media:<id> token).
        $entry['image'] = TRUE;
      }
      if (ComponentCatalog::isLinkProp($prop)) {
        // Render the URL｜Page target control (the menu editor's), so a link can
        // be a picked page (an entity:node:<id> token) instead of a URL the
        // author would have to visit the page to copy.
        $entry['link'] = TRUE;
      }
      if ($prop === 'entity') {
        // Render an embed picker (it holds an entity:<…> reference token).
        $entry['embed'] = TRUE;
      }
      if ($prop === 'ref') {
        // Render a global-block picker (it holds an aincient_block node id).
        $entry['block'] = TRUE;
      }
      if (ComponentCatalog::isBooleanProp($prop) || ($schema['type'] ?? '') === 'boolean') {
        // Render a checkbox (a typed boolean), not a single-line text input.
        $entry['boolean'] = TRUE;
        if (($schema['default'] ?? FALSE) === TRUE) {
          $entry['default'] = 'true';
        }
        else {
          $entry['default'] = 'false';
        }
      }
      elseif (($schema['type'] ?? '') === 'list') {
        // A list of strings: one per line.
        $entry['list'] = TRUE;
        $entry['control'] = FieldTable::MULTILINE;
      }
      // card_tone draws on the same (per-site narrowed) tones as tone.
      if ($prop === 'tone' || $prop === 'card_tone') {
        $entry['enum'] = $this->catalog->for('landing')->tonesFor($name);
      }
      elseif ($name === 'collection' && $prop === 'source') {
        $entry['enum'] = $this->catalog->collectionSources();
        $entry['options'] = array_map(static fn(array $kind): string => $kind['label'], array_intersect_key($this->catalog->kinds(), array_flip($entry['enum'])));
      }
      elseif (ComponentCatalog::isPanelProp($prop)) {
        // A nested panels list (accordion) — two levels deep, so the flat rows
        // editor can't model it. Flag it for the studio's dedicated panels
        // editor and do NOT also set `shape` (they're mutually exclusive).
        $entry['panels'] = TRUE;
      }
      elseif (is_array($def['studio_enums'][$prop] ?? NULL)) {
        // The studio's own choices (0567) where the agent hint is prompt-only.
        $entry['enum'] = array_values(array_map('strval', $def['studio_enums'][$prop]));
      }
      elseif (str_contains($hint, '|')) {
        // `omit` in a hint tells the chat to leave the prop out; it is never
        // a value, so the studio never offers it.
        $entry['enum'] = array_values(array_diff(explode('|', $hint), ['omit']));
      }
      elseif (str_starts_with($hint, '[')) {
        // Row metadata (slides, 0567): fields only the studio edits (the chat
        // writes content only, D-06), a row cap, new-row defaults and
        // per-field choices.
        $rowMeta = is_array($def['rows'][$prop] ?? NULL) ? $def['rows'][$prop] : [];
        $extra = array_values(array_filter(array_map('strval', (array) ($rowMeta['studio_fields'] ?? []))));
        if ($extra !== [] && preg_match('/^\[\{([^}]*)\}\]$/', $hint, $m)) {
          $hint = '[{' . implode(',', array_unique(array_merge(array_map('trim', explode(',', $m[1])), $extra))) . '}]';
        }
        if ((int) ($rowMeta['max'] ?? 0) > 0) {
          $entry['max_rows'] = (int) $rowMeta['max'];
        }
        if (is_array($rowMeta['defaults'] ?? NULL) && $rowMeta['defaults'] !== []) {
          $entry['row_defaults'] = $rowMeta['defaults'];
        }
        if (is_array($rowMeta['enums'] ?? NULL) && $rowMeta['enums'] !== []) {
          $entry['enum_fields'] = array_map(static fn($values): array => array_values(array_map('strval', (array) $values)), $rowMeta['enums']);
        }
        // A repeatable row shape, e.g. "[{value,label}]".
        $entry['shape'] = $hint;
        // Typed row fields (atelier-cms#47): a list → one-per-line textarea,
        // a boolean → checkbox, instead of a text box that stores a string.
        $fields = preg_match('/^\[\{([^}]*)\}\]$/', $hint, $m) ? array_map('trim', explode(',', $m[1])) : [];
        $entry['fields'] = array_combine($fields, array_map(static fn(string $field): array => array_diff_key(FieldTable::field($field, $prop, $own("$prop.$field"), $schema['fields'][$field] ?? []), ['default' => 1]), $fields));
        $typed = static fn(string $type): array => array_keys(array_filter($schema['fields'] ?? [], static fn(array $field): bool => $field['type'] === $type));
        foreach ($fields as $field) {
          // A pack's row menu comes from its schema; ours are declared above.
          $choices = $schema['fields'][$field]['enum'] ?? [];
          if ($builtin || $choices === []) {
            continue;
          }
          $default = (string) ($schema['fields'][$field]['default'] ?? '');
          $named = in_array($default, $choices, TRUE);
          $entry['enum_fields'][$field] ??= $named ? $choices : ['', ...$choices];
          if ($named) {
            $entry['fields'][$field]['default'] = $default;
          }
        }
        if ($list = array_values(array_intersect($fields, [...ComponentCatalog::ROW_LIST_FIELDS, ...$typed('list')]))) {
          $entry['list_fields'] = $list;
        }
        if ($bool = array_values(array_intersect($fields, [...ComponentCatalog::ROW_BOOLEAN_FIELDS, ...$typed('boolean')]))) {
          $entry['boolean_fields'] = $bool;
        }
      }
      elseif (isset($schema['enum'])) {
        // Choices only the SDC schema lists.
        $entry['enum'] = $schema['enum'];
      }
      if ($prop === 'variant' && $builtin && isset(FieldTable::VARIANTS[$name])) {
        $entry['options'] = FieldTable::VARIANTS[$name];
      }
      // What the prop comes out as while it is not set. An unset variant is
      // the first one offered (PageContent::clampProps()).
      $default = $prop === 'variant' ? $entry['enum'][0] ?? NULL : $schema['default'] ?? ($builtin || $prop === 'fit' ? $entry['default'] ?? NULL : NULL);
      if (empty($entry['boolean'])) {
        unset($entry['default']);
      }
      if ($prop === 'tone' && in_array($name, ComponentCatalog::TONE_RHYTHM, TRUE)) {
        $default = NULL;
        $entry['empty_label'] = 'Automatic (Plain and Soft in turn)';
      }
      if (isset($entry['enum'])) {
        if ($default !== NULL) {
          $entry['default'] = (string) $default;
        }
        // An empty choice only where it gives something no other choice does:
        // a look worked out from the page, or a default the site took away.
        if ($default === NULL) {
          $entry += ['empty_label' => 'Automatic'];
        }
        elseif (!in_array((string) $default, $entry['enum'], TRUE)) {
          $entry['empty_label'] = 'Automatic (' . ($entry['options'][(string) $default] ?? $default) . ')';
        }
      }
      if ($prop === 'fit' && !PropSchema::hasOwnChoices($schema, PageContent::FITS)) {
        // A new section is saved with this, not with the default (0552, D7).
        $entry['initial'] = PageContent::NEW_FIT;
      }
      // Shown only while another prop has one of these values (the Centered
      // hero has no image, D-04).
      foreach ((array) ($def['show_when'][$prop] ?? []) as $other => $values) {
        $entry['show_when'][$other] = AdmissionGate::words($values);
      }
      $props[] = $entry;
    }
    return ['component' => $name, 'use' => $def['use'], 'props' => $props] + $entryMeta;
  }

  /**
   * GET /atelier/page/list — existing pages for the studio's page picker /
   * content browser.
   *
   * Two shapes from one route. With no query params it returns the legacy
   * lightweight feed ({ id, title, changed, url } per page, newest first, capped)
   * the dropdown "Open…" picker reads. With `offset`/`limit`/`q` it pages the
   * full set for the content browser — same `pages` key (so the dropdown stays
   * backward-compatible), plus `total`/`offset`/`limit` for the pager and a
   * moderation badge per item. The schema itself is fetched on pick via
   * {@see pageSchema}.
   */
  public function list(Request $request): JsonResponse {
    $q = $request->query;
    // No paging params → the legacy quick-picker feed (capped, no total).
    if (!$q->has('offset') && !$q->has('limit') && !$q->has('q')) {
      return new JsonResponse(['pages' => $this->store->list()]);
    }
    $dir = $this->store->directory(
      (int) $q->get('offset', 0),
      (int) $q->get('limit', 12),
      $q->get('q'),
      $q->get('state'),
    );
    return new JsonResponse([
      'pages' => $dir['items'],
      'total' => $dir['total'],
      'offset' => $dir['offset'],
      'limit' => $dir['limit'],
    ]);
  }

  /**
   * GET /atelier/page/{node}/schema — the stored schema for an existing page.
   *
   * The "edit this page" entry point: the studio seeds its initial draft from
   * here, then drives the agent/preview loop against it. An optional `?langcode=`
   * resolves a specific translation (the merged, inheritance-resolved schema for
   * that language) so the studio can edit a translation's copy.
   */
  public function pageSchema(NodeInterface $node, Request $request): JsonResponse {
    if ($node->bundle() !== 'aincient_page') {
      return new JsonResponse(['error' => 'Not an AIncient page.'], 404);
    }
    $langcode = $request->query->get('langcode') ?: NULL;
    $id = (string) $node->id();
    // The studio edits the LATEST revision (a forward draft may be ahead of the
    // published default), so the per-node gate runs on THAT revision, not the
    // default. VIEW is the floor to open the studio at all — no view → the
    // access-denied end-state pane (deep links can outlive accessibility). View
    // WITHOUT update isn't a 403: it opens read-only (can_edit:false below).
    $head = $this->moderation->loadLatestRevision($id, 'aincient_page', $langcode);
    if ($head === NULL) {
      return new JsonResponse(['error' => 'That page has no schema.'], 404);
    }
    if (!$head->access('view')) {
      return new JsonResponse(['error' => "You don’t have access to view this page."], 403);
    }
    $data = $this->store->loadLatest($id, $langcode);
    if ($data === NULL) {
      return new JsonResponse(['error' => 'That page has no schema.'], 404);
    }
    // Page-specific translation governance, alongside the moderation envelope
    // (moderation_state, state_label, has_pending_draft, can_edit, transitions,
    // base_vid) loadLatest already returns.
    $data['layout_mode'] = $langcode !== NULL ? $this->store->layoutMode($id, $langcode) : NULL;
    $data['translations'] = $this->store->translationsOf($id);
    return new JsonResponse($data);
  }

  /**
   * POST /atelier/page/{node}/diverge — flip a translation to asymmetric layout.
   *
   * Body: `{ "langcode": "<lc>" }`. Copy-on-write: snapshots the source skeleton
   * into the translation and detaches it from source layout edits. Permission-
   * gated (`diverge aincient page layout`) and governed by the
   * `translation.allow_divergence` setting. Returns the new mode.
   */
  public function diverge(NodeInterface $node, Request $request): JsonResponse {
    return $this->modeTransition($node, $request, TRUE);
  }

  /**
   * POST /atelier/page/{node}/converge — re-inherit the source layout.
   *
   * Body: `{ "langcode": "<lc>", "base_vid": <n> }`. Discards the translation's
   * own structure and flips it back to symmetric (keeps localised content), as
   * a draft. Needs no permission beyond the right to edit the page.
   */
  public function converge(NodeInterface $node, Request $request): JsonResponse {
    return $this->modeTransition($node, $request, FALSE);
  }

  /**
   * Shared diverge/converge handler: validate the bundle + langcode, run the
   * transition, and report the resulting mode (or the reason it was refused).
   */
  private function modeTransition(NodeInterface $node, Request $request, bool $diverge): JsonResponse {
    if ($node->bundle() !== 'aincient_page') {
      return new JsonResponse(['error' => 'Not an AIncient page.'], 404);
    }
    $data = json_decode((string) $request->getContent(), TRUE);
    $langcode = is_array($data) && isset($data['langcode']) ? (string) $data['langcode'] : '';
    if ($langcode === '') {
      return new JsonResponse(['error' => 'Expected { "langcode": "<lc>" }.'], 400);
    }
    $id = (string) $node->id();
    if (($denied = $this->denyIfNoUpdate($id, $langcode)) !== NULL) {
      return $denied;
    }
    $baseVid = is_numeric($data['base_vid'] ?? NULL) ? (int) $data['base_vid'] : NULL;
    if ($baseVid === NULL) {
      return self::reload();
    }
    try {
      $ok = $diverge ? $this->store->diverge($id, $langcode, $baseVid) : $this->store->converge($id, $langcode, $baseVid);
    }
    catch (RevisionConflictException $e) {
      return $this->conflict($e);
    }
    catch (PageSaveRefusedException $e) {
      return $this->refused($e);
    }
    if (!$ok) {
      return new JsonResponse([
        'error' => $diverge
          ? 'Cannot diverge that translation (unknown language, the source language, or divergence is disabled).'
          : 'Cannot converge that translation (unknown language or the source language).',
      ], 409);
    }
    return new JsonResponse([
      'node_id' => $id,
      'langcode' => $langcode,
      'layout_mode' => $this->store->layoutMode($id, $langcode),
    ]);
  }

  /**
   * The page renderer, resolved lazily (it's a controller, not a service).
   */
  private function spike(): PageSpikeController {
    return $this->classResolver->getInstanceFromDefinition(PageSpikeController::class);
  }

}
