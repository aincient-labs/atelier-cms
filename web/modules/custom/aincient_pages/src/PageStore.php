<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Aincient\PageModel\Catalog\PageComponents;
use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\ComponentId;
use Aincient\PageModel\PageSchemaCodec;
use Aincient\PageModel\RowIdentity;
use Drupal\aincient_pages\Exception\PageSaveRefusedException;
use Drupal\aincient_pages\Exception\RevisionConflictException;
use Drupal\aincient_pages\WorkingCopy\PageSaveGuard;
use Drupal\aincient_pages\WorkingCopy\VersionAuthors;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionLogInterface;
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

  // The component vocabulary (allow-list + enums) is sourced from ComponentCatalog
  // so the validator, renderer and agent prompt can never drift. Pages carry NO
  // colour/font scheme of their own — they always render with the live brand
  // tokens (the studio-only brand convention), so there is no page-level preset.

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountProxyInterface $currentUser,
    private readonly PageContent $content,
    private readonly LanguageManagerInterface $languageManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly NodeModeration $moderation,
    private readonly ComponentCatalogInterface $catalog,
    private readonly PageSchemaSummariser $summariser,
    // OPTIONAL (@?): NULL when pathauto is uninstalled (kernel tests, a site
    // that opted out) — the alias sync then no-ops. See syncTranslationAlias().
    private readonly ?PathautoGeneratorInterface $pathautoGenerator = NULL,
    // Shared drafts (0632): takes the node row before a pinned write reads
    // the page. NULL outside the container (no guard).
    private readonly ?PageSaveGuard $saveGuard = NULL,
    private readonly ?TimeInterface $time = NULL,
  ) {}

  /**
   * {@see PageContent::validate()}.
   */
  public function validate(array $schema, array $keep = [], bool $checked = FALSE): array {
    return $this->content->validate($schema, $keep, $checked);
  }

  /**
   * {@see PageContent::applyOps()}.
   */
  public function applyOps(array $schema, array $ops, bool $typeLocked = FALSE, bool $agent = TRUE, ?array $keep = NULL): array {
    return $this->content->applyOps($schema, $ops, $typeLocked, $agent, $keep);
  }

  /**
   * {@see PageContent::keepSet()}.
   */
  public static function keepSet(array $schema): array {
    return PageContent::keepSet($schema);
  }

  /**
   * {@see PageContent::switchPlan()}.
   */
  public function switchPlan(array $schema, string $name): array {
    return $this->content->switchPlan($schema, $name);
  }

  /**
   * {@see PageContent::installed()}.
   */
  public function installed(array $schema): array {
    return $this->content->installed($schema);
  }

  /**
   * {@see PageContent::normalizeOpShape()}.
   */
  public static function normalizeOpShape(array $op): array {
    return PageContent::normalizeOpShape($op);
  }

  /**
   * {@see PageContent::components()}.
   */
  public function components(string $type): PageComponents {
    return $this->content->components($type);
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
   * plus what lives in the content layer: each slot's props, and a
   * container's child-block fingerprints.
   */
  private function storedKeepSet(ContentEntityInterface $entity): array {
    $keep = $this->limited(PageContent::keepSet($this->storedStructure($entity)), $entity, !$this->ownsStructure($entity));
    foreach (PageContent::keepSet($this->resolve($entity)) as $id => $slot) {
      if (isset($keep[$id])) {
        $keep[$id] = array_intersect_key($slot, ['blocks' => TRUE, 'props' => TRUE]) + $keep[$id];
      }
    }
    return $keep;
  }

  /**
   * The keep set of a draft's document in this language of a page.
   *
   * @param array $document
   *   The draft's document: it holds only what was checked when it was typed.
   * @param \Drupal\Core\Entity\ContentEntityInterface|null $head
   *   The page's latest revision in the draft's language.
   * @param bool $follows
   *   Whether the draft's language takes its section list from the source.
   * @param array|null $onto
   *   What $document was merged onto, when it is a merge: text for a field a
   *   section's component does not have stays only where $onto holds it too,
   *   in the same component. The other side may have typed it for another one.
   */
  public function draftKeepSet(array $document, ?ContentEntityInterface $head, bool $follows, ?array $onto = NULL): array {
    $keep = PageContent::keepSet($document);
    if ($onto === NULL) {
      // An edit: the rest of the document stays as it is. A merge is checked
      // as a whole.
      $keep = array_map(static fn(array $slot): array => $slot + ['as_is' => TRUE], $keep);
    }
    if ($head !== NULL) {
      $keep = $this->limited($keep, $head, $follows);
    }
    $components = $this->content->components($this->content->clampKind($document['type'] ?? ''));
    foreach ($onto === NULL ? [] : PageContent::keepSet($onto) as $id => $slot) {
      if (isset($keep[$id])) {
        $same = $components->resolve($slot['component']) === $components->resolve($keep[$id]['component']);
        $keep[$id]['fields'] = $same ? array_intersect_key($keep[$id]['fields'] ?? $slot['props'], $slot['props']) : [];
      }
    }
    return $keep;
  }

  /**
   * $keep with, for a translation, the only `fields` whose text a slot keeps
   * when its component does not have them.
   *
   * A translation reads the source's text where it has none, and its own text
   * can be from before the source's section became another component. So one
   * that follows the source's layout keeps what the source's slot holds too,
   * and one with its own layout, where it shows another component than the
   * source, what it stored itself.
   */
  private function limited(array $keep, ContentEntityInterface $entity, bool $follows): array {
    $source = $entity->getUntranslated();
    if (!$follows && $source->language()->getId() === $entity->language()->getId()) {
      return $keep;
    }
    $texts = $this->decode($follows ? $source : $entity, 'field_page_content')['slots'] ?? [];
    $components = $this->content->components($this->content->clampKind($this->storedStructure($entity)['type'] ?? ''));
    $own = $follows ? [] : PageContent::keepSet($this->storedStructure($entity));
    foreach (PageContent::keepSet($this->decode($source, 'field_page_structure')) as $id => $slot) {
      $here = $follows ? $slot : ($own[$id] ?? NULL);
      if (!isset($keep[$id]) || $here === NULL || $components->resolve($here['component']) !== $components->resolve($keep[$id]['component'])) {
        continue;
      }
      if ($follows || $components->resolve($slot['component']) !== $components->resolve($here['component'])) {
        $keep[$id]['fields'] = is_array($texts[$id] ?? NULL) ? $texts[$id] : [];
      }
    }
    return $keep;
  }

  /**
   * Swap-all's write for ONE page (D-07, plan B S3): the in-chat switch —
   * `switch_components` narrowed to $name — applied to the page's editable
   * head and saved through {@see writeSchema()} as a new revision that
   * keeps the head's moderation state (a draft stays a draft; a published
   * head gets a published revision). Slot ids are kept; props are clamped to
   * the new component as the in-chat switch clamps them.
   *
   * Translations: the structure is shared, so every symmetric translation
   * follows; each translation's content is re-clamped in a revision of its
   * own (one save, one language: 0633), in the state it had, when that is
   * safe — the source's revision becomes the default and the translation has
   * no pending draft of its own. All these saves happen or none does. Otherwise the translation is
   * left as it is (its next save clamps it) and named in `left`. A
   * translation that owns its layout (asymmetric) is switched like the source,
   * on its own plan — the page switches when ANY structure it owns holds
   * something to switch.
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
   *   Called right before the first save; throw to refuse (nothing is written).
   *
   * @return array{vid: int, state: string, sections: int, pending_draft: bool, translations: list<string>, left: list<string>}
   *   `vid` = the source's head now; `translations` = the languages converted.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   *   When $baseVid is no longer the source head.
   * @throws \InvalidArgumentException
   *   When the page is gone or holds nothing of $name to switch.
   */
  public function switchPage(string $id, int $baseVid, string $name, string $log, ?\Closure $beforeSave = NULL): array {
    // All languages or none, and nothing else saves the page in between.
    $transaction = $this->saveGuard?->transaction((int) $id);
    try {
      $result = $this->switchLanguages($id, $baseVid, $name, $log, $beforeSave);
    }
    catch (\Throwable $e) {
      if ($transaction !== NULL) {
        $this->saveGuard->undo($transaction, (int) $id);
      }
      throw $e;
    }
    $transaction?->commitOrRelease();
    return $result;
  }

  /**
   * {@see switchPage()}'s saves: the source, then each translation on top.
   */
  private function switchLanguages(string $id, int $baseVid, string $name, string $log, ?\Closure $beforeSave): array {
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

    $revision = $this->moderation->createRevision($head);
    $source = $revision->getUntranslated();
    $plan = $this->content->switchPlan($this->resolve($source), $name);
    // Which translations this revision may convert (decided before the
    // source write changes what they inherit).
    $convertible = [];
    foreach (array_keys($revision->getTranslationLanguages(FALSE)) as $langcode) {
      $convertible[$langcode] = !$isolated
        || ($becomesDefault && !$this->moderation->hasPendingTranslation($id, $langcode));
    }
    // One that is only a draft is not in this revision at all.
    if ($isolated) {
      $convertible += array_fill_keys($this->moderation->draftOnlyTranslations($id), FALSE);
    }
    // A translation that owns its layout switches on its own plan — even when
    // the source holds nothing to switch (S3.1).
    $own = [];
    foreach ($convertible as $langcode => $ok) {
      if ($ok && $this->ownsStructure($translation = $revision->getTranslation($langcode))) {
        $ownPlan = $this->content->switchPlan($this->resolve($translation), $name);
        if ($ownPlan['schema'] !== NULL) {
          $own[$langcode] = $ownPlan;
        }
      }
    }
    if ($plan['schema'] === NULL && $own === []) {
      throw new \InvalidArgumentException(sprintf('nothing to switch — the page holds no older "%s".', $name));
    }
    // The caller's last check before the first write (swap-all re-reads the
    // edit lock here); it throws to refuse, and nothing is saved.
    if ($beforeSave !== NULL) {
      $beforeSave();
    }
    $vid = $baseVid;
    if ($plan['schema'] !== NULL) {
      $this->writeSchema($source, $plan['schema']);
      $this->saveSwitched($source, $state, $log);
      $vid = (int) $source->getRevisionId();
      if ($becomesDefault) {
        $this->syncAllTranslationAliases($source);
      }
    }

    // Each translation in a revision of its own (0633), built on the source
    // just saved.
    $converted = [];
    $left = [];
    foreach ($convertible as $langcode => $ok) {
      if (!$ok) {
        $left[] = $langcode;
        continue;
      }
      $translationHead = $this->loadHead($id, $langcode);
      if (!$translationHead instanceof NodeInterface) {
        continue;
      }
      $translationState = $moderated ? $this->moderation->state($translationHead) : '';
      $translation = $this->moderation->createRevision($translationHead)->getTranslation($langcode);
      $before = $this->storedLayout($translation);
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
      if ($this->storedLayout($translation) === $before) {
        continue;
      }
      $this->saveSwitched($translation, $translationState, $log);
      $this->syncTranslationAlias($translation, $langcode);
      $converted[] = $langcode;
    }
    $switched = array_column($plan['sections'], 'id');
    foreach ($own as $ownPlan) {
      $switched = array_merge($switched, array_column($ownPlan['sections'], 'id'));
    }
    return [
      'vid' => $vid,
      'state' => $state,
      'sections' => count(array_unique($switched)),
      'pending_draft' => $pending,
      'translations' => $converted,
      'left' => $left,
    ];
  }

  /**
   * Save one language of a switched page, in the state it had. A swap is the
   * owner's studio action, not a chat or studio co-authored edit.
   */
  private function saveSwitched(ContentEntityInterface $translation, string $state, string $log): void {
    if ($state !== '') {
      $translation->set('moderation_state', $state);
    }
    if ($translation instanceof NodeInterface) {
      $translation->setRevisionUserId((int) $this->currentUser->id());
      $translation->setRevisionLogMessage($log);
    }
    $this->stampCoauthors($translation, NULL);
    $this->moderation->pinAffectedTranslation($translation);
    $this->persist($translation);
  }

  /**
   * What a language stores of its page: content, and layout where it has one.
   *
   * @return array{string, string}
   */
  private function storedLayout(ContentEntityInterface $translation): array {
    return [
      (string) $translation->get('field_page_content')->value,
      $translation->hasField('field_page_structure') ? (string) $translation->get('field_page_structure')->value : '',
    ];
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
   * Stamp who took part in a revision (people, agents, the studio) onto
   * `field_revision_coauthors`, alongside the `revision_user` set by every
   * write, who saved it. Each entry is one JSON record
   * `{actor, id, for?, at?, thread?, run?}` ({@see VersionAuthors} writes and
   * reads those of shared drafts); the set REPLACES (it describes THIS revision,
   * not an accumulation). A NULL/empty list clears it. Call it after the
   * revision's date is set: `at` repeats it. Non-translatable, so it's set on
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
      foreach (['for', 'thread', 'run'] as $k) {
        if (isset($entry[$k]) && $entry[$k] !== '') {
          $record[$k] = (string) $entry[$k];
        }
      }
      if ($node instanceof RevisionLogInterface && VersionAuthors::namesAccount($record)) {
        $record['at'] = (string) $node->getRevisionCreationTime();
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
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $node
   *   The page or block, in the translation to write.
   * @param array $schema
   *   The merged schema.
   * @param bool $checked
   *   Whether $schema is the server's own (a shared draft), its fields checked
   *   when they were typed: then a section whose component is not installed,
   *   and the text of a field its component no longer has, are taken as it
   *   says, else as they are stored (0645).
   */
  public function writeSchema(ContentEntityInterface $node, array $schema, bool $checked = FALSE): void {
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
    // section the owner did not agree to switch (0539 review). Unless the
    // slot's component is not installed and the sender says it knew (`from`):
    // then somebody chose its namesake to replace it (0645).
    foreach ($schema['sections'] ?? [] as $i => $section) {
      $id = is_array($section) ? ($section['id'] ?? NULL) : NULL;
      $name = is_array($section) ? (string) ($section['component'] ?? '') : '';
      $held = is_string($id) ? (string) ($keep[$id]['component'] ?? '') : '';
      if ($name !== '' && !str_contains($name, ':') && str_contains($held, ':') && ComponentId::short($held) === $name
        && (($section['from'] ?? NULL) !== $held || $this->catalog->discovered()->isPlaceable($held))) {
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
    if ($checked) {
      foreach (PageContent::keepSet($schema) as $id => $slot) {
        if (!$this->catalog->discovered()->isPlaceable($slot['component'])) {
          $keep[$id] = $slot;
        }
      }
    }
    $clean = $this->content->validate($schema, $keep, $checked);
    $split = PageSchemaCodec::split($clean, $this->content->isRecipe($clean['type']));
    // The entity's own label key: `title` for a page node, `name` for a block
    // media entity (DECISIONS 0138) — so the same schema write drives both.
    $node->set($node->getEntityType()->getKey('label'), $clean['title']);
    // Storage holds full component ids (DECISIONS 0536); a short name means
    // what the page's kind offers under it, else the site's (0539).
    $components = $this->content->components($clean['type']);
    $mixes = $components->mixes($clean['sections'] ?? []);
    if ($mixes !== []) {
      throw new ComponentMixException($mixes);
    }
    // A symmetric translation stores only what differs from the source
    // (0568): a prop or row field it left as the source's keeps following the
    // source, so a new picture or fit there reaches this language too.
    if (!$this->ownsStructure($node) && !$this->content->isRecipe($clean['type'])) {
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
    if ($this->content->isRecipe($clean['type'])) {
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
    $want = $this->content->clampKind($requested);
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
   * The inverse of {@see readTeaser}: each {@see PageContent::TEASER_KEYS} entry maps to
   * `field_teaser_{key}`, a value present in the block is written and an absent
   * key clears its field (NULL) so a removed teaser value doesn't linger. No-op
   * on a bundle without the fields (e.g. a global block), so writeSchema stays
   * universal.
   */
  private function writeTeaser(ContentEntityInterface $node, array $teaser): void {
    foreach (PageContent::TEASER_KEYS as $key) {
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
   * Whether the page in this language takes its section list from the
   * original language. Such a list cannot be changed in the translation.
   */
  public function followsLayout(string $id, string $langcode): bool {
    $head = $langcode === '' ? NULL : $this->loadHead($id, $langcode);
    if ($head === NULL || $head->getUntranslated()->language()->getId() === $langcode) {
      return FALSE;
    }
    return !$head->hasTranslation($langcode) || !$this->ownsStructure($head->getTranslation($langcode));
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
    $this->persist($saved);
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
   * @param bool $newTranslation
   *   Write $langcode as a NEW translation of the default revision, pinned to
   *   the default revision ($baseVid), never from that language's own older
   *   revisions: a deleted translation written again (0613, shared drafts
   *   Record). Refused as a conflict when the default moved or holds
   *   $langcode again.
   * @param bool $checked
   *   As for {@see writeSchema()}.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   *   When $baseVid is stale (the node advanced since it was loaded).
   */
  public function saveDraft(array $schema, ?string $id = NULL, ?string $langcode = NULL, ?int $baseVid = NULL, ?array $coauthors = NULL, ?array $origin = NULL, bool $newTranslation = FALSE, bool $checked = FALSE): ?array {
    if ($id === NULL) {
      $newId = $this->store($schema, $coauthors, $langcode);
      return $this->stateEnvelope($newId);
    }
    return $this->editRevision($id, $schema, 'draft', $langcode, $baseVid, 'Saved draft via the page studio.', $coauthors, $origin, $newTranslation, $checked);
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
    // A page that moved on is a conflict, whatever its new state allows.
    $this->moderation->assertHead($id, $baseVid, 'node', $langcode);
    $target = $this->moderation->targetState($node, $transitionId);
    if ($target === NULL || !$this->moderation->canTransition($node, $transitionId)) {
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
  private function editRevision(string $id, ?array $schema, string $targetState, ?string $langcode, ?int $baseVid, string $log, ?array $coauthors = NULL, ?array $origin = NULL, bool $newTranslation = FALSE, bool $checked = FALSE): ?array {
    // Shared drafts on (0632): hold the node row from before the pin check
    // to after the save, so a save that commits meanwhile (a Record) makes
    // this one the usual 409 instead of a stale write the guard refuses.
    $transaction = $this->saveGuard?->begin((int) $id);
    try {
      $result = $this->writeRevision($id, $schema, $targetState, $langcode, $baseVid, $log, $coauthors, $origin, $newTranslation, $checked);
    }
    catch (\Throwable $e) {
      if ($transaction !== NULL) {
        $this->saveGuard->undo($transaction, (int) $id);
      }
      throw $e;
    }
    $transaction?->commitOrRelease();
    return $result;
  }

  /**
   * {@see editRevision()}'s write, under the node row when the guard is on.
   */
  private function writeRevision(string $id, ?array $schema, string $targetState, ?string $langcode, ?int $baseVid, string $log, ?array $coauthors = NULL, ?array $origin = NULL, bool $newTranslation = FALSE, bool $checked = FALSE): ?array {
    if ($newTranslation && $langcode !== NULL && $schema !== NULL) {
      // A translation written anew (a deleted one, 0613): build on the
      // default revision, where it is absent, exactly as a translation never
      // written is; its own older revisions bring nothing back (no alias,
      // layout mode or metatags of the deleted one).
      $node = $this->storage()->load($id);
      if (!$node instanceof NodeInterface || $node->bundle() !== 'aincient_page') {
        return NULL;
      }
      $current = (int) $node->getRevisionId();
      if (($baseVid !== NULL && $baseVid !== $current) || $node->hasTranslation($langcode)) {
        throw new RevisionConflictException($baseVid ?? $current, $current);
      }
    }
    else {
      // Translations are moderated independently: the write is about
      // $langcode ONLY (NULL = the source). Pin it to THAT language's head
      // (409 on a stale base — another language saving meanwhile is not a
      // conflict) and build on it, so a publish here never carries another
      // language's pending draft.
      $this->moderation->assertHead($id, $baseVid, 'node', $langcode);
      $node = $this->moderation->loadHead($id, 'aincient_page', $langcode);
    }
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
      $this->writeSchema($target, $schema, $checked);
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
    if ($this->time !== NULL) {
      $saved->setRevisionCreationTime($this->time->getRequestTime());
    }
    $saved->setRevisionLogMessage($log);
    $this->stampCoauthors($saved, $coauthors);
    $this->moderation->pinAffectedTranslation($saved);
    $this->persist($saved);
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
   * Save a page revision. A stale save refused under the node row (0632)
   * surfaces as the studio's usual conflict, not a storage error.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   */
  private function persist(ContentEntityInterface $entity): void {
    try {
      $entity->save();
    }
    catch (EntityStorageException $e) {
      $cause = $e->getPrevious();
      throw $cause instanceof RevisionConflictException || $cause instanceof PageSaveRefusedException ? $cause : $e;
    }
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
      'front_page' => $this->isFrontPage($id),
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
      'front_page' => $this->isFrontPage($id),
    ] + $this->moderation->legibility($node, (bool) $node->access('update'));
  }

  /**
   * Whether visitors who open the site land on this page.
   */
  private function isFrontPage(string $id): bool {
    $front = (string) $this->configFactory->get('system.site')->get('page.front');
    // Set by hand it can be an address of the page instead of `/node/<id>`.
    return $front === '/node/' . $id || ($front !== '' && $front === $this->url($id, FALSE));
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

    $merged = PageSchemaCodec::merge($structure, $content, $this->content->isRecipe($this->content->clampKind($structure['type'] ?? '')));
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
   * What a translation holds itself, in the shape of {@see resolve()}: without
   * the text it shows from its source. NULL for the source language, which
   * borrows nothing.
   */
  public function resolveOwn(ContentEntityInterface $node): ?array {
    if ($node->language()->getId() === $node->getUntranslated()->language()->getId()) {
      return NULL;
    }
    $structure = $this->storedStructure($node);
    $content = $this->withRowIds($this->decode($node, 'field_page_content'));
    $own = PageSchemaCodec::merge($structure, $content, $this->content->isRecipe($this->content->clampKind($structure['type'] ?? '')));
    if (!$this->isPresent($content['title'] ?? NULL)) {
      unset($own['title']);
    }
    return $own;
  }

  /**
   * The page's OWN SEO/meta override map ({@see PageContent::META_KEYS} only), decoded from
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
    foreach (PageContent::META_KEYS as $key) {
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
    foreach (PageContent::TEASER_KEYS as $key) {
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
   *
   * Saved as a draft, like {@see converge}: live only after Publish.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   *   When $baseVid is stale.
   */
  public function diverge(string $id, string $langcode, ?int $baseVid = NULL): bool {
    if (!$this->configFactory->get('aincient_pages.settings')->get('translation.allow_divergence')) {
      return FALSE;
    }
    return $this->changeLayout($id, $langcode, $baseVid, sprintf('Diverged %s layout to asymmetric.', $langcode), $this->ownLayout(...));
  }

  /**
   * Give a translation the source's skeleton as its own.
   */
  private function ownLayout(ContentEntityInterface $node, ContentEntityInterface $translation): void {
    // Copy-on-write: seed the translation's structure from the source skeleton so
    // it starts identical, then owns it. Its content becomes the full layered
    // copy it shows now (0568): a symmetric translation stores only what
    // differs from the source, and an asymmetric one's rows are its own list.
    $full = $this->layeredContent($translation);
    $translation->set('field_page_content', json_encode(ComponentId::mapContent($full, $this->content->components($this->kindOf($translation))->resolve(...))));
    $translation->set('field_page_structure', $node->getUntranslated()->get('field_page_structure')->value);
    $translation->set('field_layout_mode', self::MODE_ASYMMETRIC);
  }

  /**
   * Re-inherit the source layout for a translation (asymmetric → symmetric).
   *
   * The reverse of {@see diverge}: discards the translation's own structure and
   * flips its mode back to symmetric, so source layout edits propagate again.
   * Always permitted (re-inheriting is never a governance risk). The translation
   * keeps its localised CONTENT — only the structural divergence is dropped.
   *
   * It can take whole sections off the page, so it is a draft like any other
   * edit: visitors see it once somebody published it.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   *   When $baseVid is stale.
   */
  public function converge(string $id, string $langcode, ?int $baseVid = NULL): bool {
    return $this->changeLayout($id, $langcode, $baseVid, sprintf('Converged %s layout back to symmetric (inherit source).', $langcode), static function (ContentEntityInterface $node, ContentEntityInterface $translation): void {
      $translation->set('field_page_structure', '');
      $translation->set('field_layout_mode', self::MODE_SYMMETRIC);
    });
  }

  /**
   * Save a layout change of one translation as its next draft, under the
   * page's row like any other edit.
   *
   * @param callable(\Drupal\Core\Entity\ContentEntityInterface, \Drupal\Core\Entity\ContentEntityInterface): void $change
   *   Changes the translation of the new version (the page, the translation).
   */
  private function changeLayout(string $id, string $langcode, ?int $baseVid, string $log, callable $change): bool {
    $transaction = $this->saveGuard?->begin((int) $id);
    try {
      $done = $this->writeLayout($id, $langcode, $baseVid, $log, $change);
    }
    catch (\Throwable $e) {
      if ($transaction !== NULL) {
        $this->saveGuard->undo($transaction, (int) $id);
      }
      throw $e;
    }
    $transaction?->commitOrRelease();
    return $done;
  }

  /**
   * {@see changeLayout()}'s write.
   */
  private function writeLayout(string $id, string $langcode, ?int $baseVid, string $log, callable $change): bool {
    $this->moderation->assertHead($id, $baseVid, 'node', $langcode);
    $head = $this->loadHead($id, $langcode);
    if ($head === NULL) {
      return FALSE;
    }
    if ($head->getUntranslated()->language()->getId() === $langcode || !$head->hasTranslation($langcode)) {
      return FALSE;
    }
    if ($this->moderation->state($head) !== 'draft' && !$this->moderation->canReachState($head, 'draft')) {
      return FALSE;
    }
    // A layout change of THIS translation only (the source comes from the
    // default revision: the skeleton it inherits today).
    $node = $this->moderation->createRevision($head, 'draft');
    $translation = $node->getTranslation($langcode);
    $change($node, $translation);
    $saved = $this->savedObject($node, $translation);
    $saved->set('moderation_state', 'draft');
    $this->stampRevision($saved, $log);
    $this->moderation->pinAffectedTranslation($saved);
    $this->persist($saved);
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
    // Those who took part in the version it is made from did not in this one.
    $this->stampCoauthors($node, NULL);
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
    $components = $this->content->components($this->kindOf($node));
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
