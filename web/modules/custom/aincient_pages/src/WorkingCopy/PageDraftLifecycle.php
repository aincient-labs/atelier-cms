<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Aincient\PageModel\ComponentId;
use Drupal\aincient_core\WorkingCopy\WorkingCopyBase;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRecordResult;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\ComponentMixException;
use Drupal\aincient_pages\Exception\PageSaveRefusedException;
use Drupal\aincient_pages\Exception\RevisionConflictException;
use Drupal\aincient_pages\NodeModeration;
use Drupal\aincient_pages\PageSchemaSummariser;
use Drupal\aincient_pages\PageStore;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Where pages in shared drafts live (docs/shared-drafts.md): the node, its
 * language and its Drupal revisions.
 *
 * A draft starts from the page's latest Drupal revision in its language. Only
 * pages that exist have drafts: a new page is created first, then drafted.
 */
final class PageDraftLifecycle implements WorkingCopyLifecycleInterface {

  public const KIND = 'page';

  public const BUNDLE = 'aincient_page';

  public function __construct(
    private readonly PageStore $pages,
    private readonly NodeModeration $moderation,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly LanguageManagerInterface $languageManager,
    private readonly PageSchemaSummariser $summariser,
    private readonly PageDraftNames $names,
  ) {}

  /**
   * The largest node id: `nid` is a 32-bit integer column, and PostgreSQL
   * refuses (rather than misses) a bigger value in a query.
   */
  private const MAX_ID = 2147483647;

  /**
   * The node id without leading zeros and the language as its code: the
   * source language too, never ''. NULL for an id that is no page, a language
   * the site does not have or that is locked (`und`, `zxx`: every site has
   * them), and any language but the source when the page cannot be
   * translated (its bundle has translation off, or its own language is
   * locked): such a page has one draft, in its source language. A language
   * the page has no translation in yet is a target too, for {@see create()}.
   */
  public function canonical(WorkingCopyTarget $target): ?WorkingCopyTarget {
    if ($target->kind !== self::KIND || !self::validId($target->name)) {
      return NULL;
    }
    $node = $this->entityTypeManager->getStorage('node')->load((int) $target->name);
    if (!$node instanceof ContentEntityInterface || $node->bundle() !== self::BUNDLE) {
      return NULL;
    }
    $source = $node->getUntranslated()->language()->getId();
    $langcode = $target->variant === '' ? $source : $target->variant;
    if ($langcode !== $source) {
      $language = $this->languageManager->getLanguage($langcode);
      if ($language === NULL || $language->isLocked() || !$this->translatable($node)) {
        return NULL;
      }
    }
    return new WorkingCopyTarget(self::KIND, (string) (int) $target->name, $langcode);
  }

  /**
   * Whether the page can be edited in a language that is not its source: its
   * translation is on, or that language is the only one the site has left (the
   * caller checked that the site has it). The studio writes both.
   */
  private function translatable(ContentEntityInterface $node): bool {
    return $node->isTranslatable() || (!$this->languageManager->isMultilingual() && !$node->getUntranslated()->language()->isLocked());
  }

  /**
   * Digits only, and within the `nid` column's range.
   */
  private static function validId(string $id): bool {
    $digits = ltrim($id, '0');
    return ctype_digit($id) && strlen($digits) <= 10 && (int) $digits <= self::MAX_ID;
  }

  /**
   * Whether $target is already its own canonical name. The engine only passes
   * canonical targets (the front door canonicalises first); loadBase,
   * fingerprint and access refuse any other name, so a caller that skipped
   * canonical() fails loudly instead of reading or locking a second name.
   */
  public function isCanonical(WorkingCopyTarget $target): bool {
    $canonical = $this->canonical($target);
    return $canonical !== NULL && $canonical->name === $target->name && $canonical->variant === $target->variant;
  }

  public function loadBase(WorkingCopyTarget $target): WorkingCopyBase {
    $head = $this->isCanonical($target) ? $this->head($target) : NULL;
    if ($head === NULL) {
      throw new \InvalidArgumentException('That page does not exist.');
    }
    $document = $this->names->stored($this->pages->resolve($head));
    return new WorkingCopyBase($document, self::print((int) $head->getRevisionId(), $document), $this->borrowed($head, $document));
  }

  /**
   * The texts a translation shows from its source, because it has none of its
   * own there. SEO and teaser texts are each language's own.
   *
   * @return list<string>
   */
  private function borrowed(ContentEntityInterface $head, array $document): array {
    $own = $this->pages->resolveOwn($head);
    if ($own === NULL) {
      return [];
    }
    $own = array_filter(WorkingCopyPatch::flatten($this->names->stored($own)), static fn(mixed $v): bool => $v !== NULL && $v !== '' && $v !== []);
    unset($document['type'], $document['meta'], $document['teaser']);
    $borrowed = [];
    foreach (WorkingCopyPatch::flatten($document) as $path => $value) {
      $path = (string) $path;
      if (!array_key_exists($path, $own) && !preg_match('~(^|/)(#|id|component)$~', $path)) {
        $borrowed[] = $path;
      }
    }
    return $borrowed;
  }

  /**
   * `vid:<head revision>:<hash of the resolved schema>`.
   *
   * The hash catches writers that change stored values in place without a
   * new revision or entity events (ComponentIdRewrite).
   */
  public function fingerprint(WorkingCopyTarget $target): string {
    $canonical = $this->canonical($target);
    if ($canonical !== NULL && ($canonical->name !== $target->name || $canonical->variant !== $target->variant)) {
      // A second spelling of a live page: a caller bug, never "deleted". A
      // name that can no longer have a draft (its language removed, or
      // translation turned off) is GONE, as a deleted page is.
      throw new \InvalidArgumentException('Not the canonical name of the page.');
    }
    $head = $this->isCanonical($target) ? $this->head($target) : NULL;
    return $head === NULL ? self::GONE : self::print((int) $head->getRevisionId(), $this->names->stored($this->pages->resolve($head)));
  }

  /**
   * Deleted, from Drupal's own tables (0613): the page's node no longer
   * exists (or is no page), or the translation was deleted after $since
   * ({@see translationDeletedAfter()}). $since is the draft's base Drupal
   * revision, or with no base fingerprint the language's latest
   * translation-affected revision (what the studio loads). So a draft
   * started after the delete (from the source) is not gone: it writes the
   * translation anew. A language that is only off (removed, locked,
   * translation turned off) is {@see paused()}, not gone (0628).
   */
  public function gone(WorkingCopyTarget $target, string $baseFingerprint = ''): bool {
    if (!$this->exists($target)) {
      return TRUE;
    }
    if ($target->variant === '') {
      return FALSE;
    }
    $since = preg_match('/^vid:(\d+):/', $baseFingerprint, $m) === 1 ? (int) $m[1] : NULL;
    return $this->translationDeletedAfter($target->name, $target->variant, $since);
  }

  /**
   * The page exists but this language cannot have a draft now (0628).
   */
  public function paused(WorkingCopyTarget $target): bool {
    return $target->kind === self::KIND && $this->exists($target) && $this->canonical($target) === NULL;
  }

  /**
   * Whether the page's node exists and is a page, read from its base table.
   */
  private function exists(WorkingCopyTarget $target): bool {
    if (!self::validId($target->name)) {
      return FALSE;
    }
    $t = $this->tables();
    $type = $this->database->select($t['base'], 'n')
      ->fields('n', [$t['bundle']])
      ->condition($t['id'], (int) $target->name)
      ->execute()
      ->fetchField();
    return $type === self::BUNDLE;
  }

  /**
   * {@inheritdoc}
   */
  public function accessWhilePaused(WorkingCopyTarget $target): ?WorkingCopyTarget {
    return $this->canonical(new WorkingCopyTarget($target->kind, $target->name));
  }

  /**
   * The source always is. A language is when some revision was saved for it
   * and it was not deleted since; a translation still only a pending draft is.
   */
  public function written(WorkingCopyTarget $target): bool {
    $node = $this->entityTypeManager->getStorage('node')->load((int) $target->name);
    if (!$node instanceof ContentEntityInterface || $target->variant === '' || $target->variant === $node->getUntranslated()->language()->getId()) {
      return $node instanceof ContentEntityInterface;
    }
    $own = $this->moderation->hasOwnVersion($target->name, $target->variant);
    if ($own !== NULL) {
      return $own;
    }
    $t = $this->tables();
    $found = $this->database->select($t['data'], 'fr')
      ->fields('fr', [$t['revision']])
      ->condition('fr.' . $t['id'], (int) $target->name)
      ->condition('fr.' . $t['langcode'], $target->variant)
      ->condition('fr.' . $t['affected'], 1)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    return $found !== FALSE && !$this->translationDeletedAfter($target->name, $target->variant, NULL);
  }

  /**
   * {@inheritdoc}
   */
  public function explain(string $state): string {
    return match ($state) {
      self::DELETED => 'The page (or this translation of it) was deleted.',
      self::PAUSED => 'This language is off on this site. The draft is kept and takes changes again once the language is back.',
      self::UNWRITTEN => 'This page has no translation in this language yet. Create the translation first.',
    };
  }

  /**
   * The translation's first revision, on the default revision, where it is
   * absent: it follows the live source, and nothing of a translation deleted
   * before comes back (0613).
   */
  public function create(WorkingCopyTarget $target, array $context = []): WorkingCopyRecordResult {
    $this->holdNode($target);
    if (!$this->isCanonical($target)) {
      return self::refused(WorkingCopyRefusal::MISSING, 'That page does not exist.');
    }
    if ($this->written($target)) {
      return WorkingCopyRecordResult::recorded($this->loadBase($target));
    }
    $base = $this->loadBase($target);
    return $this->save($target, $base->document, NULL, $context, TRUE);
  }

  /**
   * Save the draft as the page's next draft revision through the studio's own
   * write path (never publish, D-05), pinned to the base the engine merged
   * against: a save in between is refused, never overwritten. Never writes a
   * language the page does not have: that is {@see create()}'s alone (0633).
   */
  public function record(WorkingCopyTarget $target, array $document, string $baseFingerprint, array $context = []): WorkingCopyRecordResult {
    if (!$this->isCanonical($target)) {
      return self::refused(WorkingCopyRefusal::MISSING, 'That page does not exist.');
    }
    // The engine compared the fingerprint under the page lock, but a save
    // outside shared drafts takes no page lock. Lock the node's row: every
    // save and delete of a page takes it first (SharedDraftsPageHooks'
    // presave/predelete; core itself writes it only for a default-revision
    // save), so no save can commit between this check and the write; then
    // ask again on fresh entities. Lock order is always page row, then node
    // row: a node save or delete never waits for a page lock (its draft
    // hooks take it NOWAIT).
    $this->holdNode($target);
    if (!$this->written($target)) {
      return self::refused(WorkingCopyRefusal::UNWRITTEN, 'This page no longer has a translation in this language.');
    }
    if ($this->fingerprint($target) !== $baseFingerprint) {
      return self::refused(WorkingCopyRefusal::SAVED_MEANWHILE, 'The page was saved by someone else in between. Record again.');
    }
    $baseVid = preg_match('/^vid:(\d+):/', $baseFingerprint, $m) === 1 ? (int) $m[1] : NULL;
    return $this->save($target, $document, $baseVid, $context, FALSE);
  }

  private static function refused(string $code, string $reason, array $facts = []): WorkingCopyRecordResult {
    return WorkingCopyRecordResult::refused(new WorkingCopyRefusal($code, $reason, $facts));
  }

  /**
   * Take the page's {node} row, and forget what was read before it.
   */
  private function holdNode(WorkingCopyTarget $target): void {
    $t = $this->tables();
    $this->database->query('SELECT [' . $t['id'] . '] FROM {' . $t['base'] . '} WHERE [' . $t['id'] . '] = :id FOR UPDATE', [':id' => (int) $target->name]);
    $this->entityTypeManager->getStorage('node')->resetCache([(int) $target->name]);
  }

  /**
   * The write of {@see record()} and {@see create()}, under the node's row.
   */
  private function save(WorkingCopyTarget $target, array $document, ?int $baseVid, array $context, bool $new): WorkingCopyRecordResult {
    $node = $this->entityTypeManager->getStorage('node')->load((int) $target->name);
    $source = $node instanceof ContentEntityInterface ? $node->getUntranslated()->language()->getId() : NULL;
    $lang = $target->variant === $source ? NULL : $target->variant;
    $paths = self::machinePaths($context['edits'] ?? []);
    $coauthors = VersionAuthors::entries($context['took_part'] ?? []);
    $before = $new ? NULL : $this->loadBase($target)->document;
    // Undone when the page does not hold what the draft says.
    $savepoint = $this->database->startTransaction();
    try {
      $saved = $this->pages->saveDraft($this->writable($document, $before), $target->name, $lang, $baseVid, $coauthors, $paths === [] ? NULL : ['agent' => $paths], $new, TRUE);
    }
    catch (RevisionConflictException) {
      return self::refused(WorkingCopyRefusal::SAVED_MEANWHILE, 'The page was saved by someone else in between. Record again.');
    }
    catch (PageSaveRefusedException | ComponentMixException $e) {
      return self::refused(WorkingCopyRefusal::RULE, $e->getMessage());
    }
    if ($saved === NULL) {
      return self::refused('workflow', 'Saving a draft revision is not open to you from the page’s current state.');
    }
    $written = $this->loadBase($target);
    if ($before !== NULL && self::loses($before, $document, $written->document, $this->pages->followsLayout($target->name, $target->variant))) {
      $savepoint->rollBack();
      unset($savepoint);
      $this->entityTypeManager->getStorage('node')->resetCache([(int) $target->name]);
      $parts = array_slice(array_column($this->summariser->written($this->names->present($written->document), $this->names->present($document)), 'label'), 0, 3);
      return self::refused('loses_parts', sprintf(self::LOSES, implode(', ', $parts)), ['parts' => $parts]);
    }
    return WorkingCopyRecordResult::recorded($written);
  }

  /**
   * Why a Record that would drop part of the draft is refused.
   */
  public const LOSES = 'The page cannot take this part of the draft: %s. Its component may have been turned off or replaced since. Change or remove that part, then save again.';

  /**
   * The document as the page store takes it: the names of today, but in full
   * where the draft switched a section to the other one of a same-name pair.
   * There a short name reads as "from before the pair", and the store keeps
   * the component the page has.
   */
  private function writable(array $document, ?array $before): array {
    $held = array_column($before['sections'] ?? [], 'component', 'id');
    $out = $this->names->present($document);
    foreach ($document['sections'] ?? [] as $i => $section) {
      $was = $held[$section['id'] ?? ''] ?? $section['component'];
      if ($was !== $section['component'] && ComponentId::short($was) === ComponentId::short($section['component'])) {
        $out['sections'][$i]['component'] = $section['component'];
      }
    }
    return $out;
  }

  /**
   * Whether $written, the page after a save of $document, lacks something the
   * draft changed on $before. The store clamps what it writes to the site's
   * rules of today, and says nothing.
   *
   * Values that were cleared are not asked about (a translation then shows
   * its source's), nor how a value is spelled: only whether its text is there.
   * Nor about a meta value that is gone: Metatag stores none that equals the
   * site's default. The layout of a following translation ($follows) is its
   * source's, and not the draft's to change.
   */
  private static function loses(array $before, array $document, array $written, bool $follows): bool {
    $flat = WorkingCopyPatch::flatten($written);
    $plain = static fn(mixed $v): mixed => is_string($v) ? trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(html_entity_decode($v)))) : $v;
    foreach (WorkingCopyPatch::diff($before, $document) as $change) {
      $path = (string) $change['p'];
      $value = $change['a'] ?? NULL;
      if ($value === NULL || $value === [] || $plain($value) === '') {
        continue;
      }
      if ($follows && preg_match('~(^|/)#$|^sections/[^/]+/(id|component)$~', $path) === 1) {
        continue;
      }
      $has = $flat[$path] ?? NULL;
      if ($has === NULL && str_starts_with($path, 'meta/')) {
        continue;
      }
      if ($has === NULL || $has === '') {
        return TRUE;
      }
      // Meta and teaser values may be normalised (an address, an image).
      if (!str_starts_with($path, 'meta/') && !str_starts_with($path, 'teaser/') && !self::holds($has, $value, $plain)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether $has holds all of $value. The store may add to a value kept as one
   * (a new image in an accordion panel gets its `fit`): nothing is lost then.
   */
  private static function holds(mixed $has, mixed $value, callable $plain): bool {
    if (!is_array($value) || !is_array($has)) {
      return WorkingCopyPatch::same($plain($has), $plain($value));
    }
    if (array_is_list($value) && count($has) !== count($value)) {
      return FALSE;
    }
    foreach ($value as $key => $one) {
      if ($one !== NULL && $one !== '' && !self::holds($has[$key] ?? NULL, $one, $plain)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * The fields whose last edit was a machine's, named as the revision message
   * names them ({@see \Drupal\aincient_pages\PageSchemaSummariser::originLine()}).
   *
   * People are not listed: who changed which field is not kept about them
   * (0650), only that they took part. A section addressed by position is left out, since
   * the position may have been another section's by now.
   *
   * @param iterable<array{machine: bool, changes: list<array>}> $edits
   *   In the order they were applied.
   *
   * @return list<string>
   */
  private static function machinePaths(iterable $edits): array {
    $last = [];
    foreach ($edits as $edit) {
      foreach (self::paths($edit['changes']) as $path) {
        $last[$path] = $edit['machine'];
      }
    }
    return array_map('strval', array_keys(array_filter($last)));
  }

  /**
   * The fields a list of ops writes, as the studio names them.
   *
   * @return list<string>
   */
  public static function paths(array $changes): array {
    $out = [];
    foreach ($changes as $op) {
      $id = is_scalar($op['id'] ?? NULL) ? (string) $op['id'] : '';
      $fields = array_keys(array_diff_key($op, ['op' => 0]));
      array_push($out, ...match ($op['op'] ?? '') {
        'set_meta' => array_map(static fn($f): string => $f === 'title' ? 'title' : "meta.$f", $fields),
        'set_teaser' => array_map(static fn($f): string => "teaser.$f", $fields),
        'set_content' => array_map('strval', $fields),
        'reorder' => ['sections'],
        'add_section', 'remove_section' => $id === '' ? [] : ["sections.$id"],
        'update_section' => $id === '' ? [] : (isset($op['component'])
          ? ["sections.$id"]
          : array_map(static fn($p): string => "sections.$id.props.$p", array_keys(is_array($op['props'] ?? NULL) ? $op['props'] : []))),
        default => [],
      });
    }
    return $out;
  }

  /**
   * Whether $langcode was deleted from the page after revision $since.
   *
   * Drupal's revision history only (0613): there is a default revision r with
   * vid > $since that lacks the language (no revision data row for it) while
   * the default revision immediately before r had it. With $since NULL it is
   * the language's latest translation-affected revision; a language with
   * none was never written and is not gone. So: a deleted translation is
   * gone; a pending-only translation is not gone when another language
   * publishes (no default revision ever had it); nor is a translation deleted
   * and written again as a pending revision (that revision is newer than the
   * delete, and no default revision after it lost the language).
   *
   * Two queries: the latest affected revision (only when $since is NULL), and
   * the default revisions from the last one at or before $since, each with
   * whether it holds the language.
   */
  private function translationDeletedAfter(string $id, string $langcode, ?int $since): bool {
    $t = $this->tables();
    if ($since === NULL) {
      $q = $this->database->select($t['data'], 'fr');
      $q->addExpression('MAX(fr.' . $t['revision'] . ')', 'latest');
      $latest = $q->condition('fr.' . $t['id'], (int) $id)
        ->condition('fr.' . $t['langcode'], $langcode)
        ->condition('fr.' . $t['affected'], 1)
        ->execute()
        ->fetchField();
      if ($latest === NULL || $latest === FALSE) {
        return FALSE;
      }
      $since = (int) $latest;
    }
    $floor = $this->database->select($t['revisions'], 'r2');
    $floor->addExpression('COALESCE(MAX(r2.' . $t['revision'] . '), 0)');
    $floor->condition('r2.' . $t['id'], (int) $id)
      ->condition('r2.' . $t['default'], 1)
      ->condition('r2.' . $t['revision'], $since, '<=');
    $q = $this->database->select($t['revisions'], 'r');
    $q->addField('r', $t['revision'], 'vid');
    $q->leftJoin($t['data'], 'fr', 'fr.' . $t['revision'] . ' = r.' . $t['revision'] . ' AND fr.' . $t['langcode'] . ' = :wc_lang', [':wc_lang' => $langcode]);
    $q->addField('fr', $t['langcode'], 'lang');
    $rows = $q->condition('r.' . $t['id'], (int) $id)
      ->condition('r.' . $t['default'], 1)
      ->condition('r.' . $t['revision'], $floor, '>=')
      ->orderBy('r.' . $t['revision'])
      ->execute()
      ->fetchAll(FetchAs::Associative);
    $before = NULL;
    foreach ($rows as $row) {
      $has = $row['lang'] !== NULL;
      if ((int) $row['vid'] > $since && !$has && $before === TRUE) {
        return TRUE;
      }
      $before = $has;
    }
    return FALSE;
  }

  /**
   * The node tables and columns, from the entity type.
   *
   * @return array{base: string, revisions: string, data: string, id: string, revision: string, langcode: string, bundle: string, default: string, affected: string}
   */
  private function tables(): array {
    $type = $this->entityTypeManager->getDefinition('node');
    return [
      'base' => (string) $type->getBaseTable(),
      'revisions' => (string) $type->getRevisionTable(),
      'data' => (string) $type->getRevisionDataTable(),
      'id' => (string) $type->getKey('id'),
      'revision' => (string) $type->getKey('revision'),
      'langcode' => (string) $type->getKey('langcode'),
      'bundle' => (string) $type->getKey('bundle'),
      'default' => (string) $type->getRevisionMetadataKey('revision_default'),
      'affected' => (string) $type->getKey('revision_translation_affected'),
    ];
  }

  /**
   * What a draft of $target starts from: the page studio's head of that
   * language, or for a deleted translation the default revision, as for a
   * translation never written (P-7, 0613). The language's own latest revision
   * still holds the deleted text, which a new draft must not start
   * from.
   */
  public function head(WorkingCopyTarget $target): ?ContentEntityInterface {
    if ($target->variant !== '' && $this->translationDeletedAfter($target->name, $target->variant, NULL)) {
      $default = $this->entityTypeManager->getStorage('node')->load((int) $target->name);
      if (!$default instanceof ContentEntityInterface || $default->bundle() !== self::BUNDLE) {
        return NULL;
      }
      return $default->hasTranslation($target->variant) ? $default->getTranslation($target->variant) : $default;
    }
    return $this->moderation->loadLatestRevision($target->name, self::BUNDLE, self::lang($target));
  }

  public function versions(WorkingCopyTarget $target): array {
    $head = $this->isCanonical($target) ? $this->head($target) : NULL;
    if ($head === NULL) {
      return [];
    }
    $t = $this->tables();
    $vids = $this->database->select($t['data'], 'fr')
      ->fields('fr', [$t['revision']])
      ->condition('fr.' . $t['id'], (int) $target->name)
      ->condition('fr.' . $t['langcode'], $head->language()->getId())
      ->condition('fr.' . $t['affected'], 1)
      ->condition('fr.' . $t['revision'], (int) $head->getRevisionId(), '<')
      ->orderBy('fr.' . $t['revision'], 'DESC')
      ->range(0, self::VERSIONS)
      ->execute()
      ->fetchCol();
    $out = [];
    // Publish and a step in the workflow save the same text once more: of
    // versions in a row that say the same, the newest stands for all.
    $newer = $this->pages->resolve($head);
    foreach ($vids as $vid) {
      $version = $this->revision($target, (int) $vid);
      $document = $version === NULL ? NULL : $this->pages->resolve($version);
      if ($document !== NULL && WorkingCopyPatch::diff($newer, $document) !== []) {
        $newer = $document;
        $out[] = [
          'id' => (int) $vid,
          'saved' => (int) $version->getRevisionCreationTime(),
          'uid' => (int) $version->getRevisionUserId(),
          'state' => $this->moderation->stateLabel($version),
          'what' => (string) $version->label(),
        ];
      }
    }
    return $out;
  }

  /**
   * How many earlier versions are offered.
   */
  private const VERSIONS = 50;

  /**
   * An earlier version of the page in the target's language that the current
   * user may see.
   */
  private function revision(WorkingCopyTarget $target, int $vid): ?NodeInterface {
    $version = $this->entityTypeManager->getStorage('node')->loadRevision($vid);
    $langcode = $target->variant === '' ? $version?->getUntranslated()->language()->getId() : $target->variant;
    if (!$version instanceof NodeInterface || (string) $version->id() !== $target->name || $version->bundle() !== self::BUNDLE || !$version->hasTranslation($langcode)) {
      return NULL;
    }
    $version = $version->getTranslation($langcode);
    return $version->access('view revision') ? $version : NULL;
  }

  /**
   * The type is the page's, not the version's. A translation keeps the page's
   * sections as they are now, and text it only showed from the source is the
   * source's of today.
   */
  public function version(WorkingCopyTarget $target, int $id, array $current): ?array {
    $version = $this->revision($target, $id);
    if ($version === NULL) {
      return NULL;
    }
    $document = $this->names->stored($this->pages->resolve($version));
    if (isset($current['type'])) {
      $document['type'] = $current['type'];
    }
    $now = WorkingCopyPatch::flatten($this->loadBase($target)->document);
    $was = WorkingCopyPatch::flatten($document);
    $source = [];
    foreach ($this->borrowed($version, $document) as $path) {
      if (array_key_exists($path, $now)) {
        $source[] = ['p' => $path, 'b' => $was[$path], 'a' => $now[$path]];
      }
    }
    return WorkingCopyPatch::apply($document, $source);
  }

  private static function print(int $vid, array $document): string {
    return 'vid:' . $vid . ':' . substr(hash('sha256', json_encode($document, JSON_THROW_ON_ERROR)), 0, 16);
  }

  private static function lang(WorkingCopyTarget $target): ?string {
    return $target->variant === '' ? NULL : $target->variant;
  }

}
