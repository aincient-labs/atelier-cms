<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Aincient\PageModel\PageSchemaCodec;
use Aincient\PageModel\RowIdentity;
use Drupal\aincient_core\WorkingCopy\WorkingCopyApplyResult;
use Drupal\aincient_core\WorkingCopy\WorkingCopyContentInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormats;
use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\PageContent;
use Drupal\aincient_pages\PageSchemaSummariser;
use Drupal\aincient_pages\PageStore;

/**
 * What a valid page is in shared drafts, and how a change is applied to it
 * (docs/shared-drafts.md).
 *
 * Wraps the agent's apply path unchanged: {@see PageStore::applyOps} on the
 * draft kept on the server instead of a schema the browser posts. The document
 * is the resolved page-schema the studio already edits.
 */
final class PageDraftContent implements WorkingCopyContentInterface {

  /**
   * What the columns of the title and the teaser title hold.
   */
  private const MAX_TITLE = 255;

  public function __construct(
    private readonly PageContent $content,
    private readonly PageStore $pages,
    private readonly PageDraftLifecycle $lifecycle,
    private readonly PageSchemaSummariser $summariser,
    private readonly PageDraftNames $names,
  ) {}

  public function formats(): WorkingCopyFormats {
    return PageFormats::all();
  }

  /**
   * One {@see PageStore::applyOps} over the batch, as the agent runs it today.
   *
   * When it rejects anything nothing is stored (a batch is all or
   * nothing), so the ops are replayed one at a time on a scratch copy only to
   * say WHICH op was refused, with applyOps' own reason.
   */
  public function apply(WorkingCopyTarget $target, array $document, array $ops, bool $machine = FALSE): WorkingCopyApplyResult {
    // The page exists, so its type is fixed: ops may not change it. An agent
    // has to ask the owner before it edits a page with an outdated component.
    $document = $this->names->present($document);
    $follows = $this->pages->followsLayout($target->name, $target->variant);
    $head = $this->lifecycle->head($target);
    $keep = $this->pages->draftKeepSet($document, $head, $follows);
    $result = $this->content->applyOps($document, $ops, TRUE, $machine, $keep);
    // As the ops leave it when there are none: what a clamp changes is not
    // this batch's doing.
    $before = $follows ? self::layout($this->content->applyOps($document, [], TRUE, TRUE, $keep)['schema']) : [];
    // A page cannot be saved with it, and a Record would not say why.
    $titles = static fn(array $schema): array => [(string) ($schema['title'] ?? ''), (string) ($schema['teaser']['title'] ?? '')];
    $long = static fn(array $schema): bool => array_filter(array_diff_assoc($titles($schema), $titles($document)), static fn(string $title): bool => mb_strlen($title) > self::MAX_TITLE) !== [];
    $cut = $follows ? self::cutRows($ops, $document, $result['schema']) : [];
    if ($follows) {
      $layout = self::layout($result['schema']);
      $result['schema'] = self::settled($result['schema'], $document);
    }
    if ($result['rejected'] === [] && $cut === [] && !$long($result['schema']) && !($follows && $layout !== $before)) {
      return new WorkingCopyApplyResult($this->names->stored($result['schema']), [], self::exact($ops, $document, $result['schema']));
    }
    $refused = [];
    $work = $document;
    foreach (array_values($ops) as $i => $op) {
      $one = $this->content->applyOps($work, [$op], TRUE, $machine, $this->pages->draftKeepSet($work, $head, $follows));
      if ($one['rejected'] !== []) {
        $refused[$i] = self::rejected($one['rejected'][0]);
        continue;
      }
      if (isset($cut[$i])) {
        $refused[$i] = new WorkingCopyRefusal('over_limit', self::OVER_LIMIT);
        continue;
      }
      if ($long($one['schema'])) {
        $refused[$i] = new WorkingCopyRefusal('title_too_long', sprintf('A title can have at most %d characters.', self::MAX_TITLE), ['max' => self::MAX_TITLE]);
        continue;
      }
      if ($follows && self::layout($one['schema']) !== $before) {
        $refused[$i] = self::follows();
        continue;
      }
      $work = $one['schema'];
    }
    if ($refused === []) {
      // Only the batch as a whole was refused; report it on the first op.
      $refused[0] = isset($result['rejected'][0]) ? self::rejected($result['rejected'][0]) : self::follows();
    }
    return new WorkingCopyApplyResult($this->names->stored($document), $refused);
  }

  private static function follows(): WorkingCopyRefusal {
    return new WorkingCopyRefusal('follows_layout', self::FOLLOWS);
  }

  /**
   * What {@see PageContent::applyOps()} says of an op it did not take: its code
   * when it has one, and whatever it tells beside the sentence.
   */
  private static function rejected(array $entry): WorkingCopyRefusal {
    return new WorkingCopyRefusal((string) ($entry['code'] ?? WorkingCopyRefusal::RULE), (string) ($entry['reason'] ?? ''), array_diff_key($entry, ['op' => 1, 'code' => 1, 'reason' => 1]));
  }

  /**
   * Whether $after is exactly what the ops say on $before, so a client that
   * applied them to its own copy holds the same document.
   *
   * Replays the sections' order by id (an added section must name its own id
   * and an `after` that exists, or none; an update or removal by index is
   * resolved where the op runs; a reorder is a permutation of ids), keeps
   * the last value each op sets per section and prop (an added section: its
   * id, component and every prop it sent, none NULL), and then requires the
   * whole diff of $before → $after to be exactly those paths: anything else
   * (a default prop the server fills in on a new section, a title decoded,
   * row ids made up, another section clamped to today's catalog) means the
   * server changed something the client cannot know. Meta, teaser, content
   * and component switches count as not exact.
   */
  private static function exact(array $ops, array $before, array $after): bool {
    // Ids are also array keys below, where PHP turns "40213377" into an int:
    // cast back wherever an id leaves a key.
    $item = static fn(string|int $id): string => 'sections/@' . str_replace(['~', '/'], ['~0', '~1'], (string) $id);
    $order = [];
    foreach ($before['sections'] ?? [] as $section) {
      if (!is_array($section) || !is_string($section['id'] ?? NULL)) {
        return FALSE;
      }
      $order[] = $section['id'];
    }
    $final = [];
    foreach ($after['sections'] ?? [] as $section) {
      if (!is_array($section) || !is_string($section['id'] ?? NULL)) {
        return FALSE;
      }
      $final[(string) $section['id']] = $section;
    }
    $resolve = static function (array $op) use (&$order): ?string {
      if (is_string($op['id'] ?? NULL)) {
        return in_array($op['id'], $order, TRUE) ? $op['id'] : NULL;
      }
      return is_int($op['index'] ?? NULL) ? ($order[$op['index']] ?? NULL) : NULL;
    };
    // id => [component (added sections only), props key => value|NULL].
    $expect = [];
    $added = [];
    $removed = [];
    $structural = FALSE;
    foreach ($ops as $op) {
      switch ($op['op'] ?? '') {
        case 'add_section':
          $id = $op['id'] ?? NULL;
          $props = $op['props'] ?? [];
          if (!is_string($id) || in_array($id, $order, TRUE) || isset($removed[$id]) || ($op['replaces'] ?? NULL) !== NULL || !is_array($props) || in_array(NULL, $props, TRUE) || !is_string($op['component'] ?? NULL)) {
            return FALSE;
          }
          $at = $op['after'] ?? NULL;
          if ($at === NULL) {
            $order[] = $id;
          }
          elseif (is_string($at) && ($pos = array_search($at, $order, TRUE)) !== FALSE) {
            array_splice($order, $pos + 1, 0, [$id]);
          }
          else {
            return FALSE;
          }
          $added[$id] = $op['component'];
          $expect[$id] = $props;
          $structural = TRUE;
          break;

        case 'update_section':
          $id = $resolve($op);
          if ($id === NULL || array_key_exists('component', $op) || !is_array($op['props'] ?? NULL)) {
            return FALSE;
          }
          foreach ($op['props'] as $key => $value) {
            $expect[$id][$key] = $value;
            if ($value === NULL && isset($added[$id])) {
              unset($expect[$id][$key]);
            }
          }
          break;

        case 'remove_section':
          $id = $resolve($op);
          if ($id === NULL) {
            return FALSE;
          }
          $order = array_values(array_diff($order, [$id]));
          $removed[$id] = TRUE;
          unset($expect[$id], $added[$id]);
          $structural = TRUE;
          break;

        case 'reorder':
          $new = $op['order'] ?? NULL;
          if (!is_array($new) || !array_is_list($new) || count($new) !== count($order) || array_diff($order, $new) !== [] || array_filter($new, 'is_string') !== $new) {
            return FALSE;
          }
          $order = $new;
          $structural = TRUE;
          break;

        default:
          return FALSE;
      }
    }
    if (array_map('strval', array_keys($final)) !== $order) {
      return FALSE;
    }

    // The paths the ops account for, each exactly (not as a prefix).
    $own = [];
    $mine = static function (string $path) use (&$own): void {
      $own[$path] = TRUE;
    };
    if ($structural) {
      $mine('sections/#');
      // An empty list is one leaf: the first section added, or the last
      // removed, changes it.
      $mine('sections');
    }
    $flatAfter = WorkingCopyPatch::flatten($after);
    $flatBefore = WorkingCopyPatch::flatten($before);
    foreach (array_map('strval', array_keys($removed)) as $id) {
      if (!isset($added[$id])) {
        foreach (array_keys($flatBefore) as $path) {
          if (str_starts_with((string) $path, $item($id) . '/')) {
            $mine((string) $path);
          }
        }
      }
    }
    foreach ($expect as $id => $props) {
      $id = (string) $id;
      $section = $final[$id] ?? NULL;
      if (!is_array($section)) {
        return FALSE;
      }
      $stored = is_array($section['props'] ?? NULL) ? $section['props'] : [];
      if (isset($added[$id])) {
        if ($section['component'] !== $added[$id] || count($section) !== 3 || array_diff_key($stored, $props) !== []) {
          return FALSE;
        }
        $mine($item($id) . '/id');
        $mine($item($id) . '/component');
      }
      if (!self::propsAsSent($props, $stored)) {
        return FALSE;
      }
      // A props object that was or became empty is one leaf.
      $mine($item($id) . '/props');
      foreach (array_keys($props) as $key) {
        $prop = $item($id) . '/props/' . WorkingCopyPatch::segment((string) $key);
        $mine($prop);
        foreach ([$flatBefore, $flatAfter] as $flat) {
          foreach (array_keys($flat) as $path) {
            if (str_starts_with((string) $path, $prop . '/')) {
              $mine((string) $path);
            }
          }
        }
      }
    }
    foreach (WorkingCopyPatch::diff($before, $after) as $change) {
      if (!isset($own[(string) $change['p']])) {
        return FALSE;
      }
    }
    return TRUE;
  }

  private static function propsAsSent(mixed $sent, array $stored): bool {
    if (!is_array($sent)) {
      return FALSE;
    }
    foreach ($sent as $key => $value) {
      if ($value === NULL ? array_key_exists($key, $stored) : (!array_key_exists($key, $stored) || self::canonicalJson($stored[$key]) !== self::canonicalJson($value))) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * JSON with every object's keys sorted: the order of an object's keys is
   * no difference (a row the studio rebuilds may list its fields in another
   * order than the stored one).
   */
  private static function canonicalJson(mixed $value): string {
    $sort = static function (mixed $v) use (&$sort): mixed {
      if (!is_array($v)) {
        return $v;
      }
      if (!array_is_list($v)) {
        ksort($v, SORT_STRING);
      }
      return array_map($sort, $v);
    };
    return (string) json_encode($sort($value), JSON_PRESERVE_ZERO_FRACTION);
  }

  public function validate(WorkingCopyTarget $target, array $document, ?array $like = NULL): array {
    $document = $this->names->present($document);
    $follows = $this->pages->followsLayout($target->name, $target->variant);
    $head = $this->lifecycle->head($target);
    // What $document was merged onto: the draft's latest version, or the page.
    $like = $like !== NULL ? $this->names->present($like) : ($head === NULL ? NULL : $this->pages->resolve($head));
    $clean = $this->content->validate($document, $this->pages->draftKeepSet($document, $head, $follows, $like));
    if (!isset($clean['sections']) || !$follows) {
      return $this->names->stored($clean);
    }
    // The page's sections (or $like's) in their order, with this document's
    // text.
    $like ??= $clean;
    return $this->names->stored(self::settled($clean, $like));
  }

  /**
   * A following translation's document on the layout of $like: its sections,
   * list rows and layout settings are the source's, whatever a clamp filled
   * in or dropped (a list over its limit).
   */
  private static function settled(array $document, array $like): array {
    $settings = array_flip(PageSchemaCodec::STRUCTURAL_PROPS);
    $own = array_column($document['sections'] ?? [], NULL, 'id');
    foreach ($like['sections'] ?? [] as $i => $from) {
      $section = $own[$from['id'] ?? ''] ?? NULL;
      if ($section === NULL || ($section['component'] ?? NULL) !== ($from['component'] ?? NULL)) {
        continue;
      }
      $held = $from['props'] ?? [];
      $props = array_intersect_key($held, $settings) + array_diff_key($section['props'] ?? [], $settings);
      foreach ($held as $name => $rows) {
        if (RowIdentity::isRowList($rows) && count(array_filter(array_map(RowIdentity::idOf(...), $rows))) === count($rows)) {
          $mine = is_array($props[$name] ?? NULL) ? array_column($props[$name], NULL, 'id') : [];
          $props[$name] = array_map(static fn(array $row): array => $mine[$row['id']] ?? $row, $rows);
        }
      }
      $like['sections'][$i]['props'] = $props;
    }
    if (isset($like['sections'])) {
      $document['sections'] = $like['sections'];
    }
    return $document;
  }

  /**
   * Why an entry past a list's limit cannot be edited in a translation.
   */
  public const OVER_LIMIT = 'This list has more entries than its component takes now, so its last ones cannot be edited. Shorten it in the page’s original language first.';

  /**
   * The ops that change an entry the clamp cut from a list over its limit:
   * a following translation keeps the entry, but as it was.
   *
   * @return array<int, true>
   *   Keyed by op.
   */
  private static function cutRows(array $ops, array $document, array $clamped): array {
    $held = array_column($document['sections'] ?? [], NULL, 'id');
    $left = array_column($clamped['sections'] ?? [], NULL, 'id');
    $cut = [];
    foreach (array_values($ops) as $i => $op) {
      $id = is_string($op['id'] ?? NULL) ? $op['id'] : '';
      foreach (isset($held[$id], $left[$id]) && is_array($op['props'] ?? NULL) ? $op['props'] : [] as $name => $rows) {
        if (!RowIdentity::isRowList($rows) || !RowIdentity::isRowList($held[$id]['props'][$name] ?? NULL)) {
          continue;
        }
        $was = array_column($held[$id]['props'][$name], NULL, 'id');
        $now = array_column(is_array($left[$id]['props'][$name] ?? NULL) ? $left[$id]['props'][$name] : [], NULL, 'id');
        foreach ($rows as $row) {
          $key = RowIdentity::idOf($row) ?? '';
          if (isset($was[$key]) && !isset($now[$key]) && array_replace($was[$key], $row) != $was[$key]) {
            $cut[$i] = TRUE;
          }
        }
      }
    }
    return $cut;
  }

  /**
   * Why a translation's section list cannot be changed.
   */
  public const FOLLOWS = "This translation follows the layout of the page's original language: add, remove or move sections and list entries and change layout settings there, or give this translation its own layout first.";

  /**
   * A document's sections by id and component, its rows by id, in order, and
   * its sections' layout settings.
   */
  private static function layout(array $document): array {
    $order = array_filter(WorkingCopyPatch::flatten(['sections' => $document['sections'] ?? []]), static fn($path): bool => str_ends_with((string) $path, '/' . WorkingCopyPatch::ORDER), ARRAY_FILTER_USE_KEY);
    ksort($order);
    $settings = array_flip(PageSchemaCodec::STRUCTURAL_PROPS);
    $set = array_map(static function (array $section) use ($settings): array {
      $props = array_intersect_key($section['props'] ?? [], $settings);
      ksort($props);
      return $props;
    }, $document['sections'] ?? []);
    return [array_column($document['sections'] ?? [], 'component'), $order, $set];
  }

  /**
   * An agent may say "section 2", or add one without an id; the page's own ids
   * are what is kept.
   */
  public function named(array $ops, array $typed, array $was, array $now): array {
    $ids = static fn(array $document): array => array_column(array_filter($document['sections'] ?? [], 'is_array'), 'id');
    $order = $ids($typed);
    $given = array_column(array_filter($ops, static fn(array $op): bool => ($op['op'] ?? '') === 'add_section'), 'id');
    $new = array_values(array_diff($ids($now), $ids($was), $given));
    foreach ($ops as $i => $op) {
      $kind = $op['op'] ?? '';
      if ($kind === 'reorder' && is_array($op['order'] ?? NULL)) {
        if (array_filter($op['order'], 'is_int') === $op['order'] && !array_diff($op['order'], array_keys($order))) {
          $ops[$i]['order'] = $op['order'] = array_map(static fn(int $at): string => $order[$at], $op['order']);
        }
        $order = array_values(array_filter($op['order'], 'is_string'));
      }
      if (!in_array($kind, ['add_section', 'update_section', 'remove_section'], TRUE)) {
        continue;
      }
      if (is_int($op['after'] ?? NULL) && isset($order[$op['after']])) {
        $ops[$i]['after'] = $op['after'] = $order[$op['after']];
      }
      $id = is_string($op['id'] ?? NULL) ? $op['id'] : NULL;
      if ($id === NULL) {
        $id = $kind === 'add_section' ? array_shift($new) : ($order[$op['index'] ?? -1] ?? NULL);
        if ($id === NULL) {
          continue;
        }
        $ops[$i] = ['id' => $id] + array_diff_key($op, ['index' => 0]);
      }
      if ($kind === 'add_section') {
        $at = is_string($op['after'] ?? NULL) ? array_search($op['after'], $order, TRUE) : FALSE;
        array_splice($order, $at === FALSE ? count($order) : $at + 1, 0, [$id]);
      }
      elseif ($kind === 'remove_section') {
        $order = array_values(array_diff($order, [$id]));
      }
    }
    return $ops;
  }

  public function describe(array $before, array $after): array {
    return $this->summariser->written($this->names->present($before), $this->names->present($after));
  }

  /**
   * An article's text and what is written in sections. A field of one line has
   * no paragraphs, so it stays one value. Same rule: `isLongText()` in
   * `draft-ops.ts`.
   */
  public function isLongText(string $path): bool {
    return $path === 'body_md' || preg_match('~^sections/[^/]+/props/~', $path) === 1;
  }

  public function writtenFor(string $path): ?string {
    return preg_match('~^(sections/[^/]+)/props(/|$)~', $path, $m) === 1 ? $m[1] . '/component' : NULL;
  }

  public function fieldName(array $document, string $path): ?string {
    return $this->summariser->fieldName($this->names->present($document), $path);
  }

  public function present(array $document): array {
    return $this->names->present($document);
  }

}
