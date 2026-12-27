<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Aincient\PageModel\ComponentId;
use Drupal\aincient_core\WorkingCopy\Access\DraftProgress;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_pages\Exception\PageLockedException;
use Drupal\aincient_pages\Exception\PageSaveRefusedException;
use Drupal\aincient_pages\Exception\RevisionConflictException;
use Drupal\aincient_pages\WorkingCopy\LanguageRemoval;
use Drupal\aincient_pages\WorkingCopy\PageDraftLifecycle;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Theme\ComponentPluginManager;
use Psr\Log\LoggerInterface;

/**
 * Swap-all for a same-name pair (D-07, plan B S3).
 *
 * When the owner changes which member of a pair a kind offers, placed
 * sections stay as they are (kept slots). This moves them, on the owner's
 * click: {@see usage()} counts, {@see preview()} lists what would change and
 * what blocks it, {@see apply()} switches the previewed pages — each through
 * {@see PageStore::switchPage()} (the in-chat `switch_components`, one new
 * revision per language that changes, slot ids kept). Never a raw table write (B3).
 *
 * Scope is read from the STORED structure of each page's editable head (the
 * source's, and that of every translation that owns its layout) with
 * {@see \Aincient\PageModel\Catalog\PageComponents::outdated()} — the same
 * rule the switch itself uses — so the count is the set apply touches: a page
 * is in scope only when its kind now offers the other member under the name.
 */
final class ComponentSwap {

  /**
   * Most pages one apply/preview call handles; the client loops (S3.13).
   */
  public const BATCH = 50;

  /**
   * Scans already read in this request, by name + a fingerprint of what they
   * read ({@see scanKey()}): preview's batches and usage share one.
   *
   * @var array<string, array<int, array{vid: int, held: array<string, true>, from: list<string>, in_scope: bool}>>
   */
  private array $scans = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly PageStore $store,
    private readonly NodeModeration $moderation,
    private readonly ComponentCatalogInterface $catalog,
    private readonly ComponentPluginManager $sdc,
    private readonly LoggerInterface $logger,
    private readonly DraftStore $drafts,
    private readonly DraftProgress $progress,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * The two full ids of the pair named $short, or [] when it is no pair.
   *
   * @return list<string>
   */
  public function pair(string $short): array {
    $discovered = $this->catalog->discovered();
    $offered = $discovered->pluginId($short);
    foreach ($discovered->hiddenIds() as $hidden) {
      if (ComponentId::short($hidden) === $short && $offered !== NULL && $offered !== $hidden) {
        $ids = [$hidden, $offered];
        sort($ids);
        return $ids;
      }
    }
    return [];
  }

  /**
   * How many pages hold each member, and how many are to switch.
   *
   * @return array{name: string, pair: list<string>, members: array<string, array{pages: int, to_switch: int}>, to_switch: int, kinds: array<string, ?string>}
   */
  public function usage(string $short): array {
    $pair = $this->pair($short);
    $members = [];
    foreach ($pair as $id) {
      $members[$id] = ['pages' => 0, 'to_switch' => 0];
    }
    $toSwitch = 0;
    foreach ($pair === [] ? [] : $this->scan($short, $pair) as $page) {
      foreach (array_keys($page['held']) as $id) {
        $members[$id]['pages']++;
      }
      if ($page['in_scope']) {
        $toSwitch++;
        foreach (array_unique($page['from']) as $id) {
          $members[$id]['to_switch']++;
        }
      }
    }
    $kinds = [];
    foreach (array_keys($this->catalog->kinds(TRUE)) as $kind) {
      $kinds[(string) $kind] = $this->catalog->for((string) $kind)->pluginId($short);
    }
    return ['name' => $short, 'pair' => $pair, 'members' => $members, 'to_switch' => $toSwitch, 'kinds' => $kinds];
  }

  /**
   * The pages to switch, a page of them at a time, each with what changes
   * and what blocks it.
   *
   * @return array{name: string, total: int, offset: int, limit: int, pages: list<array<string, mixed>>}
   */
  public function preview(string $short, ?int $limit = NULL, int $offset = 0): array {
    $limit = max(1, min($limit ?? self::BATCH, self::BATCH));
    $offset = max(0, $offset);
    $pair = $this->pair($short);
    $scope = $pair === [] ? [] : array_keys(array_filter($this->scan($short, $pair), static fn(array $p): bool => $p['in_scope']));
    $pages = [];
    foreach (array_slice($scope, $offset, $limit) as $nid) {
      try {
        $pages[] = $this->details((string) $nid, $short);
      }
      catch (\Throwable $e) {
        $this->logger->error('Swap-all preview of "@name" failed on page @nid: @type: @error', [
          '@name' => $short,
          '@nid' => $nid,
          '@type' => get_class($e),
          '@error' => $e->getMessage(),
        ]);
        $pages[] = ['nid' => (int) $nid, 'error' => "Couldn't read this page; the error is in the site log.", 'can_apply' => FALSE];
      }
    }
    return ['name' => $short, 'total' => count($scope), 'offset' => $offset, 'limit' => $limit, 'pages' => $pages];
  }

  /**
   * Switch the previewed pages, each in its own save.
   *
   * @param string $short
   *   The pair's short name.
   * @param array<int|string, int|string> $pages
   *   nid => the latest vid the preview showed (the fingerprint).
   *
   * @return array{done: list<array<string, mixed>>, skipped: list<array{nid: int, reason: string, message: string}>, failed: list<array{nid: int, error: string}>}
   *
   * @throws \InvalidArgumentException
   *   When more than {@see BATCH} pages are sent.
   */
  public function apply(string $short, array $pages): array {
    if (count($pages) > self::BATCH) {
      throw new \InvalidArgumentException(sprintf('At most %d pages per call.', self::BATCH));
    }
    $result = ['done' => [], 'skipped' => [], 'failed' => []];
    foreach ($pages as $nid => $vid) {
      $nid = (int) $nid;
      $vid = (int) $vid;
      try {
        $current = $this->moderation->latestVid((string) $nid);
        if ($current === NULL || $this->entityTypeManager->getStorage('node')->load($nid)?->bundle() !== 'aincient_page') {
          $result['skipped'][] = ['nid' => $nid, 'reason' => 'gone', 'message' => 'The page no longer exists.'];
          continue;
        }
        if ($current !== $vid) {
          $result['skipped'][] = ['nid' => $nid, 'reason' => 'changed', 'message' => 'Changed since preview.'];
          continue;
        }
        $details = $this->details((string) $nid, $short);
        if ($details['blockers'] !== []) {
          $first = $details['blockers'][0];
          $result['skipped'][] = ['nid' => $nid, 'reason' => $first['code'], 'message' => $first['message']];
          continue;
        }
        $to = (string) $details['sections'][0]['to'];
        $count = count($details['sections']);
        $log = sprintf('Switched %d "%s" section%s to %s (swap-all, Components studio).', $count, $short, $count === 1 ? '' : 's', $to);
        // Again, right before the save: somebody may have begun to work in the
        // page's shared draft since the check above.
        $guard = function () use ($nid): void {
          $shared = $this->sharedWork($nid);
          if ($shared !== NULL) {
            throw new PageLockedException($shared['names'], $shared['langcode']);
          }
        };
        $written = $this->store->switchPage((string) $nid, $vid, $short, $log, $guard);
        $result['done'][] = ['nid' => $nid] + $written;
      }
      catch (RevisionConflictException) {
        $result['skipped'][] = ['nid' => $nid, 'reason' => 'changed', 'message' => 'Changed since preview.'];
      }
      catch (PageLockedException | PageSaveRefusedException $e) {
        $result['skipped'][] = ['nid' => $nid, 'reason' => 'locked', 'message' => $e->getMessage()];
      }
      catch (\Throwable $e) {
        // The owner gets a plain sentence; the cause goes to the site log.
        $this->logger->error('Swap-all of "@name" failed on page @nid: @type: @error', [
          '@name' => $short,
          '@nid' => $nid,
          '@type' => get_class($e),
          '@error' => $e->getMessage(),
          'exception' => $e,
        ]);
        $result['failed'][] = ['nid' => $nid, 'error' => "Couldn't save this page; the error is in the site log."];
      }
    }
    if ($result['done'] !== []) {
      $this->scans = [];
    }
    return $result;
  }

  /**
   * Whose work in the page's shared drafts no version of the page holds yet:
   * switching under it would leave them to sort it out. NULL when there is
   * none.
   *
   * @return array{names: string, langcode: string}|null
   */
  private function sharedWork(int $nid): ?array {
    foreach ($this->drafts->unrecordedOf(PageDraftLifecycle::KIND, (string) $nid) as $langcode => $draft) {
      if ($langcode !== $this->source($nid) && !LanguageRemoval::siteHas($this->entityTypeManager, (string) $langcode)) {
        continue;
      }
      $people = $this->progress->of($this->drafts->target($draft), $this->currentUser, DraftChannels::PERSON)['active']['people'] ?? [];
      $names = array_column($people, 'name');
      return ['names' => $names === [] ? 'someone' : implode(', ', array_unique($names)), 'langcode' => (string) $langcode];
    }
    return NULL;
  }

  /**
   * The page's own language: a site with one language has no language entity.
   */
  private function source(int $nid): string {
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    return $node instanceof ContentEntityInterface ? $node->getUntranslated()->language()->getId() : '';
  }

  /**
   * One page's preview: what switches, what each language drops, blockers.
   *
   * @return array<string, mixed>
   */
  private function details(string $nid, string $short): array {
    $node = $this->moderation->loadLatestRevision($nid, 'aincient_page');
    if (!$node instanceof ContentEntityInterface) {
      throw new \InvalidArgumentException('The page no longer exists.');
    }
    $node = $node->getUntranslated();
    $source = $node->language()->getId();
    // The source head may predate a translation (another language saved
    // since): the translations the swap revision carries come from the
    // default revision, as PageStore::switchPage builds it.
    $default = $this->entityTypeManager->getStorage('node')->load($nid);
    $langcodes = array_values(array_unique(array_merge(
      array_keys($node->getTranslationLanguages()),
      $default instanceof ContentEntityInterface ? array_keys($default->getTranslationLanguages()) : [],
      $this->moderation->isolatesTranslations($node) ? $this->moderation->draftOnlyTranslations($nid) : [],
    )));
    $vid = (int) $this->moderation->latestVid($nid);
    $isolated = $this->moderation->isolatesTranslations($node);
    $pending = $this->moderation->isModerated($node) && $this->moderation->hasPendingDraft($node);

    $sections = [];
    $dropped = [];
    $blockers = [];
    $left = [];
    foreach ($langcodes as $langcode) {
      $isSource = $langcode === $source;
      // A translation this revision would not convert (see PageStore::switchPage).
      if (!$isSource && $isolated && ($pending || $this->moderation->hasPendingTranslation($nid, $langcode))) {
        $left[] = $langcode;
        continue;
      }
      $latest = $this->store->loadLatest($nid, $isSource ? NULL : $langcode);
      $plan = $this->store->switchPlan($latest['schema'] ?? [], $short);
      // The source's sections, then any a translation's own layout adds (a
      // symmetric translation shares the source's slot ids).
      foreach ($plan['sections'] as $s) {
        if (!in_array($s['id'], array_column($sections, 'id'), TRUE)) {
          $sections[] = ['id' => $s['id'], 'from' => $s['from'], 'to' => $s['to']];
        }
      }
      foreach ($plan['sections'] as $section) {
        if ($section['dropped'] !== []) {
          $dropped[$langcode][$section['id']] = $section['dropped'];
        }
        foreach ($this->unfilled($section, $plan['schema']) as $prop) {
          $blockers[] = [
            'code' => 'required',
            'message' => sprintf('"%s" needs "%s", which the section cannot fill%s.', $section['to'], $prop, $isSource ? '' : sprintf(' (%s)', $langcode)),
          ];
        }
      }
    }
    if ($sections === []) {
      $blockers[] = ['code' => 'nothing_to_switch', 'message' => sprintf('Nothing to switch: the page holds no older "%s".', $short)];
    }
    if ($this->heldInAccordion($default instanceof ContentEntityInterface ? [$node, $default] : [$node], $short)) {
      $blockers[] = ['code' => 'accordion', 'message' => sprintf('An accordion on this page holds the other "%s"; the switch cannot reach it.', $short)];
    }
    if (!$node->access('update')) {
      array_unshift($blockers, ['code' => 'no_access', 'message' => 'You cannot edit this page.']);
    }
    $shared = $this->sharedWork((int) $nid);
    if ($shared !== NULL) {
      array_unshift($blockers, [
        'code' => 'locked',
        'message' => sprintf('Work in its shared draft is not saved as a version yet (%s).', $shared['names']),
        'holder' => $shared['names'],
        'langcode' => $shared['langcode'],
      ]);
    }
    $notes = [];
    if ($pending) {
      $notes[] = ['code' => 'pending_draft', 'message' => 'Draft swapped; the published version changes when you publish.'];
    }
    if ($left !== []) {
      $notes[] = ['code' => 'translations_left', 'langcodes' => $left, 'message' => sprintf('%s: converted when that language is next saved.', implode(', ', $left))];
    }
    return [
      'nid' => (int) $nid,
      'title' => (string) $node->label(),
      'kind' => $node->hasField('field_page_type') ? (string) ($node->get('field_page_type')->value ?? '') : '',
      'langcodes' => $langcodes,
      'vid' => $vid,
      'pending_draft' => $pending,
      'sections' => $sections,
      'dropped' => $dropped,
      'blockers' => $blockers,
      'notes' => $notes,
      'can_apply' => $blockers === [],
    ];
  }

  /**
   * Required props of the target component the switched section leaves empty.
   *
   * @return list<string>
   */
  private function unfilled(array $section, ?array $schema): array {
    try {
      $definition = $this->sdc->getDefinition($section['to']);
    }
    catch (\Throwable) {
      return [];
    }
    $required = is_array($definition['props']['required'] ?? NULL) ? $definition['props']['required'] : [];
    if ($required === []) {
      return [];
    }
    $props = [];
    foreach ($schema['sections'] ?? [] as $candidate) {
      if (($candidate['id'] ?? NULL) === $section['id']) {
        $props = is_array($candidate['props'] ?? NULL) ? $candidate['props'] : [];
      }
    }
    $missing = [];
    foreach ($required as $prop) {
      $value = $props[$prop] ?? NULL;
      if ($value === NULL || $value === '' || $value === []) {
        $missing[] = (string) $prop;
      }
    }
    return $missing;
  }

  /**
   * Whether an accordion child on the page (any translation of the given
   * revisions — the head and the default) holds the member its kind does
   * not offer — the switch only walks top-level sections. The gate keeps
   * accordion-child names out of pairs today (RENDERER_RESERVED), so this
   * reports stored data the switch path cannot reach rather than dropping it.
   */
  private function heldInAccordion(array $revisions, string $short): bool {
    $components = $this->store->components($this->kindOf($revisions[0]));
    $offered = $components->offered($short);
    foreach ($revisions as $node) {
      foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
        $raw = json_decode((string) $node->getTranslation($langcode)->get('field_page_content')->value, TRUE);
        foreach ($this->children(is_array($raw) ? $raw : []) as $ref) {
          $id = $components->resolve($ref);
          if (ComponentId::short($id) === $short && !str_starts_with($id, ComponentId::UNRESOLVED . ':') && $id !== $offered) {
            return TRUE;
          }
        }
      }
    }
    return FALSE;
  }

  /**
   * Every accordion child component reference in a stored content layer.
   *
   * @return list<string>
   */
  private function children(array $content): array {
    $out = [];
    foreach (is_array($content['slots'] ?? NULL) ? $content['slots'] : [] as $slot) {
      foreach (is_array($slot['panels'] ?? NULL) ? $slot['panels'] : [] as $panel) {
        foreach (is_array($panel['blocks'] ?? NULL) ? $panel['blocks'] : [] as $block) {
          if (is_array($block) && is_string($block['component'] ?? NULL)) {
            $out[] = $block['component'];
          }
        }
      }
    }
    return $out;
  }

  private function kindOf(ContentEntityInterface $node): string {
    $kind = $node->hasField('field_page_type') ? (string) ($node->getUntranslated()->get('field_page_type')->value ?? '') : '';
    return $kind !== '' ? $kind : 'landing';
  }

  /**
   * Every page whose editable head holds a member of the pair, read from the
   * stored structure + content rows of that revision — the source's structure
   * and the structure of each translation that owns its layout (asymmetric):
   * a page is in scope when ANY structure it owns holds an outdated section.
   *
   * Heads come from one SQL read per batch ({@see NodeModeration::latestNodeVids()}),
   * not a node load per page. A page only a translation's own layout puts in
   * scope is confirmed with {@see details()} (whether that translation is one
   * the switch converts), so the count stays the set apply changes. The result
   * is kept for the request ({@see scanKey()}), so preview's batches and usage
   * read the site once.
   *
   * @param list<string> $pair
   *
   * @return array<int, array{vid: int, held: array<string, true>, from: list<string>, in_scope: bool}>
   *   By nid, ascending. `from` = the member each outdated section holds.
   */
  private function scan(string $short, array $pair): array {
    $key = $this->scanKey($short, $pair);
    if (isset($this->scans[$key])) {
      return $this->scans[$key];
    }
    $nids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'aincient_page')
      ->sort('nid')
      ->execute();
    $out = [];
    foreach (array_chunk(array_values(array_map('intval', $nids)), 200) as $chunk) {
      $vids = $this->moderation->latestNodeVids($chunk);
      if ($vids === []) {
        continue;
      }
      $structures = $this->sourceValues('field_page_structure', $vids);
      $types = $this->sourceValues('field_page_type', $vids);
      $contents = $this->allValues('field_page_content', $vids);
      $owned = $this->ownedStructures(array_keys($vids), $vids);
      foreach ($vids as $nid => $vid) {
        $structure = json_decode((string) ($structures[$vid] ?? ''), TRUE);
        $structure = is_array($structure) ? $structure : [];
        $kind = (string) ($types[$vid] ?? '');
        $kind = $kind !== '' ? $kind : 'landing';
        $components = $this->store->components($kind);
        $slots = array_values(array_filter(is_array($structure['slots'] ?? NULL) ? $structure['slots'] : [], 'is_array'));
        $refs = array_column($slots, 'component');
        $translationSlots = [];
        foreach ($owned[$nid] ?? [] as $json) {
          $own = json_decode($json, TRUE);
          $ownSlots = array_values(array_filter(is_array($own['slots'] ?? NULL) ? $own['slots'] : [], 'is_array'));
          $translationSlots[] = $ownSlots;
          $refs = array_merge($refs, array_column($ownSlots, 'component'));
        }
        foreach ($contents[$vid] ?? [] as $json) {
          $content = json_decode((string) $json, TRUE);
          $refs = array_merge($refs, $this->children(is_array($content) ? $content : []));
        }
        $held = [];
        foreach ($refs as $ref) {
          $id = $components->resolve((string) $ref);
          if (in_array($id, $pair, TRUE)) {
            $held[$id] = TRUE;
          }
        }
        if ($held === []) {
          continue;
        }
        $mine = static fn(array $r): bool => $r['name'] === $short;
        $from = array_column(array_filter($components->outdated($slots), $mine), 'from');
        $offered = $components->offered($short);
        $childOutdated = FALSE;
        foreach ($contents[$vid] ?? [] as $json) {
          $content = json_decode((string) $json, TRUE);
          foreach ($this->children(is_array($content) ? $content : []) as $ref) {
            $id = $components->resolve($ref);
            if (in_array($id, $pair, TRUE) && $id !== $offered && $this->catalog->for($kind)->placeable($short) !== NULL) {
              $childOutdated = TRUE;
              $from[] = $id;
            }
          }
        }
        $inScope = $from !== [] || $childOutdated;
        $translationFrom = [];
        foreach ($translationSlots as $ownSlots) {
          $translationFrom = array_merge($translationFrom, array_column(array_filter($components->outdated($ownSlots), $mine), 'from'));
        }
        if ($translationFrom !== [] && !$inScope) {
          // Only a translation's own layout is outdated: in scope only when
          // the switch converts that translation in this revision.
          try {
            $inScope = $this->details((string) $nid, $short)['sections'] !== [];
          }
          catch (\Throwable) {
            $inScope = FALSE;
          }
          if (!$inScope) {
            $translationFrom = [];
          }
        }
        $from = array_merge($from, $translationFrom);
        $out[$nid] = ['vid' => $vid, 'held' => $held, 'from' => $from, 'in_scope' => $inScope];
      }
    }
    return $this->scans[$key] = $out;
  }

  /**
   * What a scan of $short reads, cheaply: the pair, each kind's offer under
   * the name, and the page set + its newest revision. Any save, page create
   * or delete, or choice change makes a new key.
   *
   * @param list<string> $pair
   */
  private function scanKey(string $short, array $pair): string {
    $kinds = [];
    foreach (array_keys($this->catalog->kinds(TRUE)) as $kind) {
      $kinds[(string) $kind] = $this->catalog->for((string) $kind)->pluginId($short);
    }
    $query = $this->database->select('node', 'n');
    $query->leftJoin('node_revision', 'r', 'r.nid = n.nid');
    $query->condition('n.type', 'aincient_page');
    $query->addExpression('COUNT(DISTINCT n.nid)', 'pages');
    $query->addExpression('MAX(r.vid)', 'vid');
    $row = (array) $query->execute()->fetchAssoc();
    return hash('xxh128', json_encode([$short, $pair, $kinds, $row]));
  }

  /**
   * The structure each translation that owns its layout (asymmetric) stores,
   * for the given pages. Read on the source head (the revision a non-isolated
   * switch builds on) and on the default revision (the one an isolated switch
   * takes a translation from); {@see details()} settles which one converts.
   *
   * @param list<int> $nids
   * @param array<int, int> $heads
   *   Source head vid by nid.
   *
   * @return array<int, list<string>>
   *   By nid.
   */
  private function ownedStructures(array $nids, array $heads): array {
    $schema = $this->database->schema();
    if (!$schema->tableExists('node_revision__field_page_structure') || !$schema->tableExists('node_revision__field_layout_mode')) {
      return [];
    }
    $defaults = $this->database->select('node', 'n')
      ->fields('n', ['nid', 'vid'])
      ->condition('n.nid', $nids, 'IN')
      ->execute()
      ->fetchAllKeyed();
    $vids = array_values(array_unique(array_merge(array_values($heads), array_map('intval', array_values($defaults)))));
    $query = $this->database->select('node_revision__field_page_structure', 's');
    $query->innerJoin('node_revision__field_layout_mode', 'm', 'm.revision_id = s.revision_id AND m.langcode = s.langcode');
    $query->innerJoin('node_field_revision', 'r', 'r.vid = s.revision_id AND r.langcode = s.langcode AND r.default_langcode = 0');
    $query->addField('s', 'entity_id');
    $query->addField('s', 'field_page_structure_value', 'value');
    $query->condition('s.revision_id', $vids, 'IN');
    $query->condition('m.field_layout_mode_value', PageStore::MODE_ASYMMETRIC);
    $out = [];
    foreach ($query->execute() as $row) {
      if ((string) $row->value !== '') {
        $out[(int) $row->entity_id][] = (string) $row->value;
      }
    }
    return $out;
  }

  /**
   * One field's value on the SOURCE translation of each revision.
   *
   * @param array<int, int> $vids
   *
   * @return array<int, string>
   *   By vid.
   */
  private function sourceValues(string $field, array $vids): array {
    $table = 'node_revision__' . $field;
    if (!$this->database->schema()->tableExists($table)) {
      return [];
    }
    $query = $this->database->select($table, 'f');
    $query->innerJoin('node_field_revision', 'r', 'r.vid = f.revision_id AND r.langcode = f.langcode AND r.default_langcode = 1');
    $query->addField('f', 'revision_id');
    $query->addField('f', $field . '_value', 'value');
    $query->condition('f.revision_id', array_values($vids), 'IN');
    return $query->execute()->fetchAllKeyed();
  }

  /**
   * One field's values on every translation of each revision.
   *
   * @param array<int, int> $vids
   *
   * @return array<int, list<string>>
   *   By vid.
   */
  private function allValues(string $field, array $vids): array {
    $table = 'node_revision__' . $field;
    if (!$this->database->schema()->tableExists($table)) {
      return [];
    }
    $out = [];
    $rows = $this->database->select($table, 'f')
      ->fields('f', ['revision_id', $field . '_value'])
      ->condition('f.revision_id', array_values($vids), 'IN')
      ->execute();
    foreach ($rows as $row) {
      $out[(int) $row->revision_id][] = (string) $row->{$field . '_value'};
    }
    return $out;
  }

}
