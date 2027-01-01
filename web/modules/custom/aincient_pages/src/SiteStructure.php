<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Aincient\PageModel\ReservedAliases;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\path_alias\AliasRepositoryInterface;
use Drupal\pathauto\AliasCleanerInterface;
use Drupal\pathauto\AliasUniquifierInterface;
use Drupal\pathauto\PathautoGeneratorInterface;
use Drupal\redirect\RedirectPrefixList;

/**
 * The site structure: one place for every page, and the address rule.
 *
 * DECISIONS 0556 (study "Page addresses and breadcrumbs"). Every page has
 * exactly one link in the hidden `structure` menu (E-01); its parents there
 * give its address: the parents' segments plus its own (D-01, D-02). A segment
 * is per language (C-07) and kept on the structure link (`ain_segments`, a
 * langcode => segment map), so editing it or moving a page never saves the
 * page itself (no revision, no review). An empty segment follows the page's
 * title in that language until the owner types one.
 *
 * Pathauto stays the engine: the page pattern is `/[node:ain-address]`, whose
 * value {@see address()} computes. Changing the structure re-aliases the moved
 * subtree through pathauto, and the redirect module's auto_redirect leaves a
 * 301 from every old address (D-03). The header menu stays curated by hand and
 * is never read or written here, except once to seed the structure (C-02).
 *
 * Existing sites keep their flat addresses after the update (D-06): addresses
 * are `nested` only once the owner runs the one-time Update addresses action
 * ({@see applyNested()}). Until then the address is the page's own segment,
 * exactly what the old `/[node:title]` pattern produced.
 */
final class SiteStructure {

  public const MENU = 'structure';

  public const BUNDLE = 'aincient_page';

  /** The structure link field holding the per-language segments. */
  public const SEGMENTS_FIELD = 'ain_segments';

  /**
   * State: addresses follow the structure. Absent = TRUE (new sites); the
   * 0.35.0 update hook sets FALSE on existing sites (D-06).
   */
  public const STATE_NESTED = 'aincient_pages.addresses_nested';

  /** Longest segment an owner may type. */
  public const SEGMENT_MAX = 100;

  /** @var array<int, ?\Drupal\menu_link_content\MenuLinkContentInterface>|null */
  private ?array $linksByPage = NULL;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly StateInterface $state,
    private readonly ?PathautoGeneratorInterface $pathautoGenerator = NULL,
    private readonly ?AliasCleanerInterface $aliasCleaner = NULL,
    private readonly ?AliasUniquifierInterface $aliasUniquifier = NULL,
    private readonly ?AliasRepositoryInterface $aliasRepository = NULL,
    private readonly ?Connection $database = NULL,
    private readonly ?RedirectPrefixList $redirectPrefixes = NULL,
  ) {}

  /**
   * Whether the structure exists on this site (menu_link_content + the menu).
   */
  public function available(): bool {
    if (!$this->entityTypeManager->hasDefinition('menu_link_content') || !$this->entityTypeManager->hasDefinition('menu') || !$this->entityTypeManager->hasDefinition('node')) {
      return FALSE;
    }
    return $this->entityTypeManager->getStorage('menu')->load(self::MENU) !== NULL;
  }

  public function nested(): bool {
    return (bool) $this->state->get(self::STATE_NESTED, TRUE);
  }

  /** Forget cached lookups (after a write, or between test steps). */
  public function reset(): void {
    $this->linksByPage = NULL;
  }

  private function links(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('menu_link_content');
  }

  private function nodes(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('node');
  }

  // ---------------------------------------------------------------------------
  // Reading the structure.
  // ---------------------------------------------------------------------------

  /**
   * Every structure link keyed by the page it points at.
   *
   * @return array<int, \Drupal\menu_link_content\MenuLinkContentInterface>
   */
  public function linkIndex(): array {
    if ($this->linksByPage !== NULL) {
      return $this->linksByPage;
    }
    $this->linksByPage = [];
    if (!$this->available()) {
      return $this->linksByPage;
    }
    $ids = $this->links()->getQuery()
      ->accessCheck(FALSE)
      ->condition('menu_name', self::MENU)
      ->sort('weight')
      ->sort('id')
      ->execute();
    foreach ($this->links()->loadMultiple($ids) as $link) {
      $nid = self::pageOfUri((string) $link->get('link')->uri);
      // One link per page: a duplicate (hand-made) is ignored, the first wins.
      if ($nid !== NULL && !isset($this->linksByPage[$nid])) {
        $this->linksByPage[$nid] = $link;
      }
    }
    return $this->linksByPage;
  }

  public static function pageOfUri(string $uri): ?int {
    return preg_match('#^entity:node/(\d+)$#', $uri, $m) ? (int) $m[1] : NULL;
  }

  /**
   * The structure as a nested tree in menu order.
   *
   * Each node is `{page, link, segments, children}`; `segments` holds only
   * the typed segments (langcode => segment; empty = follows the title).
   *
   * @return list<array{page: int, link: int, segments: array<string, string>, children: list<array<string, mixed>>}>
   */
  public function tree(): array {
    $index = $this->linkIndex();
    $byPlugin = [];
    foreach ($index as $nid => $link) {
      $byPlugin['menu_link_content:' . $link->uuid()] = $nid;
    }
    $childrenOf = [];
    foreach ($index as $nid => $link) {
      $parent = (string) $link->get('parent')->value;
      $parentNid = $byPlugin[$parent] ?? 0;
      $childrenOf[$parentNid][] = $nid;
    }
    $build = function (int $parent) use (&$build, $childrenOf, $index): array {
      $out = [];
      foreach ($childrenOf[$parent] ?? [] as $nid) {
        $out[] = [
          'page' => $nid,
          'link' => (int) $index[$nid]->id(),
          'segments' => $this->typedSegments($index[$nid]),
          'children' => $build($nid),
        ];
      }
      return $out;
    };
    return $build(0);
  }

  /**
   * @return array<string, string>
   */
  private function typedSegments(ContentEntityInterface $link): array {
    if (!$link->hasField(self::SEGMENTS_FIELD) || $link->get(self::SEGMENTS_FIELD)->isEmpty()) {
      return [];
    }
    $value = $link->get(self::SEGMENTS_FIELD)->first()->getValue();
    $out = [];
    foreach ((array) $value as $langcode => $segment) {
      if (is_string($langcode) && is_string($segment) && $segment !== '') {
        $out[$langcode] = $segment;
      }
    }
    ksort($out);
    return $out;
  }

  /**
   * The structure as the console's Structure view reads it.
   *
   * Each item adds what the owner sees: the page title, whether it is
   * published, its effective segment and live address in $langcode, and
   * every language it has. `segments` keeps only typed segments; an empty
   * one follows the title.
   *
   * @return array{nested: bool, langcode: string, version: string, tree: list<array<string, mixed>>}
   */
  public function view(string $langcode): array {
    $tree = $this->tree();
    $nids = [];
    $walk = static function (array $level) use (&$walk, &$nids): void {
      foreach ($level as $item) {
        $nids[] = $item['page'];
        $walk($item['children']);
      }
    };
    $walk($tree);
    $nodes = $this->nodes()->loadMultiple($nids);
    $decorate = function (array $level) use (&$decorate, $nodes, $langcode): array {
      $out = [];
      foreach ($level as $item) {
        $node = $nodes[$item['page']] ?? NULL;
        if (!$node instanceof ContentEntityInterface) {
          continue;
        }
        $translation = $node->hasTranslation($langcode) ? $node->getTranslation($langcode) : $node;
        $out[] = [
          'page' => $item['page'],
          'title' => (string) $translation->label(),
          'published' => method_exists($translation, 'isPublished') ? $translation->isPublished() : TRUE,
          'languages' => array_keys($node->getTranslationLanguages()),
          'segments' => (object) $item['segments'],
          'segment' => $this->segmentFor($node, $langcode, $item['segments']),
          'title_segment' => $this->clean((string) $translation->label()),
          'address' => $this->currentAlias($item['page'], $translation->language()->getId()) ?? '/node/' . $item['page'],
          'children' => $decorate($item['children']),
        ];
      }
      return $out;
    };
    return [
      'nested' => $this->nested(),
      'langcode' => $langcode,
      'version' => $this->version(),
      'tree' => $decorate($tree),
    ];
  }

  /**
   * Which pages sit where, under which typed segments: changes with them.
   */
  public function version(): string {
    return hash('xxh128', (string) json_encode($this->tree()));
  }

  /**
   * Every page in structure order (depth first, parents before children):
   * the order the sitemap lists them in (plan m2-5).
   *
   * @return array<int, int> page => position
   */
  public function order(): array {
    $out = [];
    $walk = static function (array $level) use (&$walk, &$out): void {
      foreach ($level as $item) {
        $out[$item['page']] = count($out);
        $walk($item['children']);
      }
    };
    $walk($this->tree());
    return $out;
  }

  /**
   * Sort node ids into structure order; pages outside it keep their order, after.
   *
   * @param list<int|string> $nids
   *
   * @return list<int|string>
   */
  public function sortNids(array $nids): array {
    $order = $this->order();
    $indexed = [];
    foreach (array_values($nids) as $i => $nid) {
      $indexed[] = [$order[(int) $nid] ?? PHP_INT_MAX, $i, $nid];
    }
    usort($indexed, static fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return array_column($indexed, 2);
  }

  /**
   * The page ids from the root down to $nid's parent (empty for a top page).
   *
   * @return list<int>
   */
  public function parents(int $nid): array {
    return $this->parentsIn($this->parentMap($this->tree()), $nid);
  }

  /**
   * Every page under $nid, at any depth, in tree order.
   *
   * @return list<int>
   */
  public function descendants(int $nid): array {
    $find = static function (array $level) use (&$find, $nid): ?array {
      foreach ($level as $item) {
        if ($item['page'] === $nid) {
          return $item['children'];
        }
        $hit = $find($item['children']);
        if ($hit !== NULL) {
          return $hit;
        }
      }
      return NULL;
    };
    $out = [];
    $walk = static function (array $level) use (&$walk, &$out): void {
      foreach ($level as $item) {
        $out[] = $item['page'];
        $walk($item['children']);
      }
    };
    $walk($find($this->tree()) ?? []);
    return $out;
  }

  /**
   * @param list<array<string, mixed>> $tree
   *
   * @return array<int, int> page => parent page (0 = top level)
   */
  private function parentMap(array $tree): array {
    $map = [];
    $walk = static function (array $level, int $parent) use (&$walk, &$map): void {
      foreach ($level as $item) {
        $map[(int) $item['page']] = $parent;
        $walk($item['children'] ?? [], (int) $item['page']);
      }
    };
    $walk($tree, 0);
    return $map;
  }

  /**
   * @param array<int, int> $parentMap
   *
   * @return list<int>
   */
  private function parentsIn(array $parentMap, int $nid): array {
    $chain = [];
    $seen = [$nid => TRUE];
    $cursor = $parentMap[$nid] ?? 0;
    while ($cursor !== 0 && !isset($seen[$cursor])) {
      $seen[$cursor] = TRUE;
      array_unshift($chain, $cursor);
      $cursor = $parentMap[$cursor] ?? 0;
    }
    return $chain;
  }

  /**
   * The breadcrumb trail of a page: Home, then each parent, in the page's
   * language (D-04). Empty for a top-level page (D-05: nested pages only) and
   * for the front page. A parent that is not published in that language has an
   * empty url: the trail names it, but there is nothing to open.
   *
   * @return list<array{label: string, url: string, page: int}> parents only;
   *   the caller adds Home and the current page
   */
  public function trail(ContentEntityInterface $node): array {
    $nid = (int) $node->id();
    if (!$nid || !isset($this->linkIndex()[$nid])) {
      return [];
    }
    $langcode = $node->language()->getId();
    $out = [];
    foreach ($this->nodes()->loadMultiple($this->parents($nid)) as $parent) {
      if (!$parent instanceof ContentEntityInterface) {
        continue;
      }
      $translation = $parent->hasTranslation($langcode) ? $parent->getTranslation($langcode) : $parent;
      $out[] = [
        'label' => (string) $translation->label(),
        'url' => $translation instanceof EntityPublishedInterface && !$translation->isPublished() ? '' : $translation->toUrl()->toString(),
        'page' => (int) $parent->id(),
      ];
    }
    return $out;
  }

  // ---------------------------------------------------------------------------
  // Segments and addresses.
  // ---------------------------------------------------------------------------

  /**
   * Clean a title or typed text into one address segment ('Web design' → 'web-design').
   */
  public function clean(string $text): string {
    if ($this->aliasCleaner !== NULL) {
      return $this->aliasCleaner->cleanString($text);
    }
    $text = strtolower(trim($text));
    $text = (string) preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-');
  }

  /**
   * The segment a page uses in $langcode: the typed one, else its title's.
   *
   * @param array<string, string> $typed
   */
  private function segmentFor(ContentEntityInterface $node, string $langcode, array $typed): string {
    if (($typed[$langcode] ?? '') !== '') {
      return $this->clean($typed[$langcode]);
    }
    $translation = $node->hasTranslation($langcode) ? $node->getTranslation($langcode) : $node->getUntranslated();
    return $this->clean((string) $translation->label());
  }

  /**
   * The segment of page $nid in $langcode, as the address uses it.
   */
  public function segment(int $nid, string $langcode): string {
    $node = $this->nodes()->load($nid);
    if (!$node instanceof ContentEntityInterface) {
      return '';
    }
    $link = $this->linkIndex()[$nid] ?? NULL;
    return $this->segmentFor($node, $langcode, $link ? $this->typedSegments($link) : []);
  }

  /**
   * The value of `[node:ain-address]` for a page translation, without the
   * leading slash: 'services/web-design' when nested, 'web-design' when flat.
   */
  public function address(ContentEntityInterface $node): string {
    $langcode = $node->language()->getId();
    $nid = (int) $node->id();
    $index = $this->linkIndex();
    $own = $this->segmentFor($node, $langcode, isset($index[$nid]) ? $this->typedSegments($index[$nid]) : []);
    if (!$this->nested() || !$nid || !isset($index[$nid])) {
      return $own;
    }
    $parts = [];
    foreach ($this->parents($nid) as $parent) {
      $parentNode = $this->nodes()->load($parent);
      if ($parentNode instanceof ContentEntityInterface) {
        $parts[] = $this->segmentFor($parentNode, $langcode, $this->typedSegments($index[$parent]));
      }
    }
    $parts[] = $own;
    return implode('/', array_filter($parts, static fn($p) => $p !== ''));
  }

  /**
   * Addresses a structure tree WOULD give, per page and language.
   *
   * Computed by the same rule as {@see address()} but over a tree that need
   * not be saved, so the console can list what a draft will move before the
   * owner publishes it (D-03 preview).
   *
   * @param list<array<string, mixed>> $tree
   *
   * @return array<int, array<string, string>> page => langcode => '/a/b'
   */
  public function addressesFor(array $tree, bool $nested): array {
    $parentMap = $this->parentMap($tree);
    $typed = [];
    $walk = static function (array $level) use (&$walk, &$typed): void {
      foreach ($level as $item) {
        $typed[(int) $item['page']] = array_filter((array) ($item['segments'] ?? []), static fn($s) => is_string($s) && $s !== '');
        $walk($item['children'] ?? []);
      }
    };
    $walk($tree);
    $nodes = $this->nodes()->loadMultiple(array_keys($parentMap));
    $out = [];
    foreach ($nodes as $nid => $node) {
      if (!$node instanceof ContentEntityInterface) {
        continue;
      }
      foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
        $parts = [];
        if ($nested) {
          foreach ($this->parentsIn($parentMap, (int) $nid) as $parent) {
            if (isset($nodes[$parent])) {
              $parts[] = $this->segmentFor($nodes[$parent], $langcode, $typed[$parent] ?? []);
            }
          }
        }
        $parts[] = $this->segmentFor($node, $langcode, $typed[(int) $nid] ?? []);
        $out[(int) $nid][$langcode] = '/' . implode('/', array_filter($parts, static fn($p) => $p !== ''));
      }
    }
    return $out;
  }

  /**
   * The page's live alias in $langcode, or NULL when it has none.
   */
  public function currentAlias(int $nid, string $langcode): ?string {
    if ($this->aliasRepository === NULL) {
      return NULL;
    }
    $row = $this->aliasRepository->lookupBySystemPath('/node/' . $nid, $langcode);
    return $row['alias'] ?? NULL;
  }

  /**
   * Why a typed segment is refused, or NULL when it may be used.
   *
   * Reserved words ({@see ReservedAliases}) and live routes are refused at
   * the top level, where a page address could shadow them; text that cleans
   * to nothing is refused everywhere.
   */
  public function segmentError(string $segment, bool $topLevel, int $nid = 0, string $langcode = 'en'): ?string {
    $segment = trim($segment);
    if ($segment === '') {
      return NULL;
    }
    if (mb_strlen($segment) > self::SEGMENT_MAX) {
      return sprintf('A segment can be at most %d characters.', self::SEGMENT_MAX);
    }
    $clean = $this->clean($segment);
    if ($clean === '') {
      return 'Use letters or numbers in the segment.';
    }
    if ($topLevel) {
      if (ReservedAliases::match('/' . $clean) !== NULL) {
        return sprintf('"%s" is reserved for the site itself. Choose another segment.', $clean);
      }
      if ($this->aliasUniquifier !== NULL && $this->aliasUniquifier->isReserved('/' . $clean, '/node/' . $nid, $langcode)) {
        return sprintf('"%s" is already in use on this site. Choose another segment.', $clean);
      }
    }
    return NULL;
  }

  // ---------------------------------------------------------------------------
  // Writing the structure.
  // ---------------------------------------------------------------------------

  /**
   * Give a page its structure link at the top level, last (D-08).
   *
   * A no-op when the page already has one or the structure is unavailable.
   */
  public function place(ContentEntityInterface $node): void {
    if ($node->getEntityTypeId() !== 'node' || $node->bundle() !== self::BUNDLE || !$this->available()) {
      return;
    }
    $nid = (int) $node->id();
    if (isset($this->linkIndex()[$nid])) {
      return;
    }
    $weights = array_map(static fn($l) => (int) $l->get('weight')->value, array_filter(
      $this->linkIndex(),
      static fn($l) => (string) $l->get('parent')->value === '',
    ));
    $link = $this->links()->create([
      'menu_name' => self::MENU,
      'title' => $this->linkTitle($node),
      'link' => ['uri' => 'entity:node/' . $nid],
      'parent' => '',
      'weight' => $weights ? max($weights) + 1 : 0,
      'expanded' => TRUE,
    ]);
    $link->save();
    $this->reset();
  }

  /**
   * Put a page last under $parent (0 = top level). Used for a brand-new page,
   * which has no address to move yet ("Add page here"). FALSE: there is no such
   * parent.
   */
  public function placeUnder(ContentEntityInterface $node, int $parent): bool {
    $this->place($node);
    $index = $this->linkIndex();
    $link = $index[(int) $node->id()] ?? NULL;
    $parentLink = $parent ? ($index[$parent] ?? NULL) : NULL;
    if ($link === NULL || ($parent && $parentLink === NULL)) {
      return FALSE;
    }
    $plugin = $parentLink ? 'menu_link_content:' . $parentLink->uuid() : '';
    $weights = array_map(static fn($l) => (int) $l->get('weight')->value, array_filter(
      $index,
      static fn($l) => (string) $l->get('parent')->value === $plugin,
    ));
    $link->set('parent', $plugin);
    $link->set('weight', $weights ? max($weights) + 1 : 0);
    $link->save();
    $this->reset();
    $this->realias([(int) $node->id()]);
    return TRUE;
  }

  private function linkTitle(ContentEntityInterface $node): string {
    $title = trim((string) $node->getUntranslated()->label());
    return $title !== '' ? mb_substr($title, 0, 255) : 'Page ' . $node->id();
  }

  /**
   * Keep a structure link's title in step with its page (display only).
   */
  public function retitle(ContentEntityInterface $node): void {
    $link = $this->linkIndex()[(int) $node->id()] ?? NULL;
    if ($link !== NULL && $link->getTitle() !== $this->linkTitle($node)) {
      $link->set('title', $this->linkTitle($node));
      $link->save();
    }
  }

  /**
   * Before a page is deleted: lift its children to its own parent.
   *
   * @return list<int> the pages whose address changes (every descendant)
   */
  public function detach(int $nid): array {
    $index = $this->linkIndex();
    $link = $index[$nid] ?? NULL;
    if ($link === NULL) {
      return [];
    }
    $affected = $this->descendants($nid);
    $parent = (string) $link->get('parent')->value;
    $plugin = 'menu_link_content:' . $link->uuid();
    foreach ($index as $child) {
      if ((string) $child->get('parent')->value === $plugin) {
        $child->set('parent', $parent);
        $child->save();
      }
    }
    $link->delete();
    $this->reset();
    return $affected;
  }

  /**
   * Which addresses a structure draft would change, one line per page+language.
   *
   * Compares the draft's computed addresses with the live tree's, so only what
   * this draft moves is listed (not what the Update addresses action would).
   *
   * @param list<array<string, mixed>> $draft
   *
   * @return list<array{page: int, langcode: string, title: string, from: string, to: string}>
   */
  public function preview(array $draft): array {
    $nested = $this->nested();
    $before = $this->addressesFor($this->tree(), $nested);
    $after = $this->addressesFor($this->normalise($draft), $nested);
    return $this->diff($before, $after);
  }

  /**
   * @param array<int, array<string, string>> $before
   * @param array<int, array<string, string>> $after
   *
   * @return list<array{page: int, langcode: string, title: string, from: string, to: string}>
   */
  private function diff(array $before, array $after): array {
    $out = [];
    $nodes = $this->nodes()->loadMultiple(array_keys($after));
    foreach ($after as $nid => $byLang) {
      foreach ($byLang as $langcode => $to) {
        $from = $before[$nid][$langcode] ?? NULL;
        if ($from === NULL || $from === $to) {
          continue;
        }
        $node = $nodes[$nid] ?? NULL;
        $title = $node instanceof ContentEntityInterface
          ? (string) ($node->hasTranslation($langcode) ? $node->getTranslation($langcode) : $node)->label()
          : '';
        $out[] = ['page' => $nid, 'langcode' => $langcode, 'title' => $title, 'from' => $from, 'to' => $to];
      }
    }
    return $out;
  }

  /**
   * Keep only well-formed draft items for pages that exist, each page once.
   *
   * A page missing from the draft keeps its place: the console only ever
   * sends the whole tree, but a page created meanwhile must not be lost.
   *
   * @param list<mixed> $draft
   *
   * @return list<array{page: int, segments: array<string, string>, children: list<array<string, mixed>>}>
   */
  public function normalise(array $draft): array {
    $pages = array_flip(array_map('intval', $this->nodes()->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', self::BUNDLE)
      ->execute()));
    $seen = [];
    $clean = function (array $level) use (&$clean, &$seen, $pages): array {
      $out = [];
      foreach ($level as $item) {
        if (!is_array($item) || !isset($item['page'])) {
          continue;
        }
        $nid = (int) $item['page'];
        if (!isset($pages[$nid]) || isset($seen[$nid])) {
          continue;
        }
        $seen[$nid] = TRUE;
        $segments = [];
        foreach ((array) ($item['segments'] ?? []) as $langcode => $segment) {
          if (is_string($langcode) && is_string($segment) && trim($segment) !== '') {
            $segments[$langcode] = trim($segment);
          }
        }
        ksort($segments);
        $out[] = [
          'page' => $nid,
          'segments' => $segments,
          'children' => $clean(is_array($item['children'] ?? NULL) ? $item['children'] : []),
        ];
      }
      return $out;
    };
    $tree = $clean($draft);
    // Pages the draft left out keep their live place at the end of the top level.
    foreach ($this->tree() as $live) {
      $this->appendMissing($live, $tree, $seen);
    }
    return $tree;
  }

  /**
   * @param array<string, mixed> $live
   * @param list<array<string, mixed>> $tree
   * @param array<int, true> $seen
   */
  private function appendMissing(array $live, array &$tree, array &$seen): void {
    if (!isset($seen[$live['page']])) {
      $seen[$live['page']] = TRUE;
      $tree[] = ['page' => $live['page'], 'segments' => $live['segments'], 'children' => []];
    }
    foreach ($live['children'] as $child) {
      $this->appendMissing($child, $tree, $seen);
    }
  }

  /**
   * Publish a structure draft: save the links, then move the addresses.
   *
   * Throws \InvalidArgumentException naming the first refused segment. Every
   * page whose address changes is re-aliased through pathauto, which leaves a
   * 301 from each old address via redirect's auto_redirect (D-03).
   *
   * @param list<array<string, mixed>> $draft
   *
   * @return list<array{page: int, langcode: string, title: string, from: string, to: string}> what moved
   */
  public function publish(array $draft): array {
    $tree = $this->normalise($draft);
    $this->assertSegments($tree, TRUE);
    $nested = $this->nested();
    $before = $this->addressesFor($this->tree(), $nested);
    $after = $this->addressesFor($tree, $nested);

    $index = $this->linkIndex();
    $nodes = $this->nodes()->loadMultiple(array_keys($after));
    $save = function (array $level, string $parent) use (&$save, $index, $nodes): void {
      $weight = 0;
      foreach ($level as $item) {
        $nid = $item['page'];
        $link = $index[$nid] ?? NULL;
        if ($link === NULL) {
          $node = $nodes[$nid] ?? NULL;
          $link = $this->links()->create([
            'menu_name' => self::MENU,
            'link' => ['uri' => 'entity:node/' . $nid],
            'title' => $node instanceof ContentEntityInterface ? $this->linkTitle($node) : 'Page ' . $nid,
            'expanded' => TRUE,
          ]);
        }
        $changed = $link->isNew()
          || (string) $link->get('parent')->value !== $parent
          || (int) $link->get('weight')->value !== $weight
          || $this->typedSegments($link) !== $item['segments'];
        $link->set('parent', $parent);
        $link->set('weight', $weight++);
        $link->set(self::SEGMENTS_FIELD, $item['segments'] ? [$item['segments']] : []);
        if ($changed) {
          $link->save();
        }
        $save($item['children'], 'menu_link_content:' . $link->uuid());
      }
    };
    $save($tree, '');
    $this->reset();

    $moved = $this->diff($before, $after);
    $this->realias(array_values(array_unique(array_column($moved, 'page'))));
    $this->redirectsAfterCommit($moved);
    return $moved;
  }

  /**
   * The first refused segment of a draft, or NULL when every one may be used.
   *
   * @param list<mixed> $draft
   */
  public function firstSegmentError(array $draft): ?string {
    try {
      $this->assertSegments($this->normalise($draft), TRUE);
    }
    catch (\InvalidArgumentException $e) {
      return $e->getMessage();
    }
    return NULL;
  }

  /**
   * @param list<array<string, mixed>> $level
   */
  private function assertSegments(array $level, bool $topLevel): void {
    foreach ($level as $item) {
      foreach ($item['segments'] as $langcode => $segment) {
        $error = $this->segmentError($segment, $topLevel, $item['page'], $langcode);
        if ($error !== NULL) {
          throw new \InvalidArgumentException($error);
        }
      }
      $this->assertSegments($item['children'], FALSE);
    }
  }

  /**
   * Re-alias pages in every language they have, through pathauto.
   *
   * A page whose alias the owner set by hand (pathauto off) is left alone.
   *
   * @param list<int> $nids
   */
  public function realias(array $nids): void {
    if ($this->pathautoGenerator === NULL || !$nids) {
      return;
    }
    $this->reset();
    $this->nodes()->resetCache($nids);
    foreach ($this->nodes()->loadMultiple($nids) as $node) {
      if (!$node instanceof ContentEntityInterface) {
        continue;
      }
      foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
        $this->pathautoGenerator->updateEntityAlias($node->getTranslation($langcode), 'update');
      }
    }
  }

  // ---------------------------------------------------------------------------
  // The one-time Update addresses action (D-06).
  // ---------------------------------------------------------------------------

  /**
   * Every address the Update addresses action would change: live alias → nested.
   *
   * Pages whose alias was set by hand are left out; the action never touches
   * them.
   *
   * @return list<array{page: int, langcode: string, title: string, from: string, to: string}>
   */
  public function previewNested(): array {
    if ($this->pathautoGenerator === NULL) {
      return [];
    }
    $pages = array_map('intval', $this->nodes()->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', self::BUNDLE)
      ->sort('nid')
      ->execute());
    // Ask pathauto what each page would get with nested addresses on, so the
    // list carries its uniquifying and reserved-word suffixes too.
    $was = $this->state->get(self::STATE_NESTED);
    $this->state->set(self::STATE_NESTED, TRUE);
    $before = $after = [];
    try {
      foreach ($this->nodes()->loadMultiple($pages) as $nid => $node) {
        if (!$node instanceof ContentEntityInterface || !$this->followsPattern($node)) {
          continue;
        }
        foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
          $from = $this->currentAlias((int) $nid, $langcode);
          $to = $this->pathautoGenerator->createEntityAlias($node->getTranslation($langcode), 'return');
          if ($from !== NULL && is_string($to) && $to !== '') {
            $before[(int) $nid][$langcode] = $from;
            $after[(int) $nid][$langcode] = $to;
          }
        }
      }
    }
    finally {
      $was === NULL ? $this->state->delete(self::STATE_NESTED) : $this->state->set(self::STATE_NESTED, $was);
    }
    return $this->diff($before, $after);
  }

  private function followsPattern(ContentEntityInterface $node): bool {
    if (!$node->hasField('path')) {
      return FALSE;
    }
    $state = $node->get('path')->pathauto ?? NULL;
    return $state === NULL || (int) $state === 1;
  }

  /**
   * Switch the site to nested addresses and move every page to its address.
   *
   * @return list<array{page: int, langcode: string, title: string, from: string, to: string}> what moved
   */
  public function applyNested(): array {
    $moved = $this->previewNested();
    $was = $this->nested();
    $this->state->set(self::STATE_NESTED, TRUE);
    try {
      $this->realias(array_values(array_unique(array_column($moved, 'page'))));
    }
    catch (\Throwable $e) {
      // Offered again, for the pages that are left.
      $this->state->set(self::STATE_NESTED, $was);
      throw $e;
    }
    return $moved;
  }

  /**
   * Say that the old addresses redirect once every visitor can see that.
   *
   * One who came during the publish noted "no redirects under this prefix",
   * and that note never expires.
   *
   * @param list<array{page: int, langcode: string, title: string, from: string, to: string}> $moved
   */
  private function redirectsAfterCommit(array $moved): void {
    $prefixes = $this->redirectPrefixes;
    if ($prefixes === NULL || !$moved || !$this->database?->inTransaction()) {
      return;
    }
    $this->database->transactionManager()->addPostTransactionCallback(static function (bool $success) use ($prefixes, $moved): void {
      foreach ($success ? $moved : [] as $move) {
        $prefixes->registerNewSource(ltrim($move['from'], '/'));
      }
    });
  }

  // ---------------------------------------------------------------------------
  // Seeding (the 0.35.0 update, C-02).
  // ---------------------------------------------------------------------------

  /**
   * Build the structure once: pages nested as the header nests them, every
   * other page at the top level. The header is only read, never changed, and
   * no address moves (D-06).
   *
   * @return int the number of structure links created
   */
  public function seedFromHeader(): int {
    if (!$this->available()) {
      return 0;
    }
    $pages = array_map('intval', $this->nodes()->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', self::BUNDLE)
      ->sort('nid')
      ->execute());
    $pageSet = array_flip($pages);

    // The header's links, as a tree of pages: a link to a page sits under the
    // nearest header ancestor that is itself a page.
    $header = $this->links()->loadByProperties(['menu_name' => 'main']);
    uasort($header, static fn($a, $b) => [(int) $a->get('weight')->value, (int) $a->id()] <=> [(int) $b->get('weight')->value, (int) $b->id()]);
    $headerPage = [];
    $headerParent = [];
    foreach ($header as $link) {
      $plugin = 'menu_link_content:' . $link->uuid();
      $headerPage[$plugin] = $this->pageOfLink((string) $link->get('link')->uri);
      $headerParent[$plugin] = (string) $link->get('parent')->value;
    }
    $parentOf = [];
    $order = [];
    foreach ($headerPage as $plugin => $nid) {
      if ($nid === NULL || !isset($pageSet[$nid]) || isset($parentOf[$nid])) {
        continue;
      }
      $cursor = $headerParent[$plugin];
      $parent = 0;
      $hops = 0;
      while ($cursor !== '' && isset($headerPage[$cursor]) && $hops++ < 50) {
        $candidate = $headerPage[$cursor];
        if ($candidate !== NULL && isset($pageSet[$candidate]) && $candidate !== $nid) {
          $parent = $candidate;
          break;
        }
        $cursor = $headerParent[$cursor];
      }
      $parentOf[$nid] = $parent;
      $order[] = $nid;
    }
    foreach ($pages as $nid) {
      if (!isset($parentOf[$nid])) {
        $parentOf[$nid] = 0;
        $order[] = $nid;
      }
    }
    // A cycle (A under B under A in two header branches) falls back to the top.
    foreach (array_keys($parentOf) as $nid) {
      $seen = [$nid => TRUE];
      $cursor = $parentOf[$nid];
      while ($cursor !== 0) {
        if (isset($seen[$cursor])) {
          $parentOf[$nid] = 0;
          break;
        }
        $seen[$cursor] = TRUE;
        $cursor = $parentOf[$cursor] ?? 0;
      }
    }

    $existing = $this->linkIndex();
    $nodes = $this->nodes()->loadMultiple($pages);
    $created = 0;
    $uuidOf = [];
    foreach ($existing as $nid => $link) {
      $uuidOf[$nid] = $link->uuid();
    }
    $weights = [];
    $pending = $order;
    // Parents before children: repeat until every page is placed.
    for ($pass = 0; $pending && $pass < 100; $pass++) {
      $next = [];
      foreach ($pending as $nid) {
        $parent = $parentOf[$nid];
        if ($parent !== 0 && !isset($uuidOf[$parent])) {
          $next[] = $nid;
          continue;
        }
        if (!isset($existing[$nid])) {
          $node = $nodes[$nid] ?? NULL;
          $link = $this->links()->create([
            'menu_name' => self::MENU,
            'title' => $node instanceof ContentEntityInterface ? $this->linkTitle($node) : 'Page ' . $nid,
            'link' => ['uri' => 'entity:node/' . $nid],
            'parent' => $parent ? 'menu_link_content:' . $uuidOf[$parent] : '',
            'weight' => $weights[$parent] = ($weights[$parent] ?? -1) + 1,
            'expanded' => TRUE,
          ]);
          $link->save();
          $uuidOf[$nid] = $link->uuid();
          $created++;
        }
      }
      $pending = $next;
    }
    $this->reset();
    return $created;
  }

  /**
   * The page a header link points at: `entity:node/N`, or an internal path
   * that is a page's node path or alias.
   */
  private function pageOfLink(string $uri): ?int {
    $nid = self::pageOfUri($uri);
    if ($nid !== NULL) {
      return $nid;
    }
    if (!str_starts_with($uri, 'internal:/')) {
      return NULL;
    }
    $path = '/' . ltrim(substr($uri, strlen('internal:')), '/');
    if (preg_match('#^/node/(\d+)$#', $path, $m)) {
      return (int) $m[1];
    }
    if ($this->aliasRepository !== NULL) {
      foreach (['en', 'und'] as $langcode) {
        $row = $this->aliasRepository->lookupByAlias($path, $langcode);
        if ($row && preg_match('#^/node/(\d+)$#', $row['path'], $m)) {
          return (int) $m[1];
        }
      }
    }
    return NULL;
  }

}
