<?php

declare(strict_types=1);

namespace Aincient\PageModel;

/**
 * Stable identity for repeatable rows (DECISIONS 0568).
 *
 * A repeatable row is one object in a list-shaped prop (slides, pricing tiers,
 * grid cards, accordion panels…). Each row carries an `id` so an edit or a
 * translation can address THAT row instead of replacing the whole list:
 *
 *  - a chat edit ({@see mergeRows}) changes only the fields it sends; fields it
 *    left out (the studio-only `overlay`/`fit` of a slide) stay;
 *  - a translation reads as the source rows with its own fields on top
 *    ({@see overlay}), and a symmetric translation stores only what differs
 *    from the source ({@see diffProps}), so a source picture change reaches it.
 *
 * Old rows have no id. On read they get one derived from the slot id, the prop
 * and their position ({@see derive}), the same for the source and every
 * translation, so stored pages line up the way they did before ids existed and
 * the first save persists them. New rows get a random id on save
 * ({@see mint}). A pure value transform: no Drupal, no I/O.
 */
final class RowIdentity {

  /**
   * A row id: like a slot id, never token-shaped (no `media:` colon).
   */
  public const PATTERN = '/^[a-z0-9]{4,32}$/';

  /**
   * The row field a match by picture reads.
   */
  private const IMAGE_FIELD = 'image';

  /**
   * Row fields that name a row, tried in order when a picture can't match it:
   * a reordered list of tiers or questions sent without ids still pairs up.
   */
  private const KEY_FIELDS = ['name', 'question', 'heading', 'label', 'title', 'quote', 'value'];

  /**
   * TRUE for a non-empty list whose every item is an object row.
   */
  public static function isRowList(mixed $value): bool {
    if (!is_array($value) || $value === [] || !array_is_list($value)) {
      return FALSE;
    }
    foreach ($value as $row) {
      if (!is_array($row) || ($row !== [] && array_is_list($row))) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * A row's own id when it is well formed, else NULL.
   */
  public static function idOf(mixed $row): ?string {
    $id = is_array($row) ? ($row['id'] ?? NULL) : NULL;
    return is_string($id) && preg_match(self::PATTERN, $id) === 1 ? $id : NULL;
  }

  /**
   * Give every row of every row list in $props an id, derived (read path).
   *
   * A row without a valid, unique id gets `hash(slot, prop, position)`, so the
   * source and each translation of an old page derive the same id for the same
   * position.
   *
   * @param array<string, mixed> $props
   *
   * @return array<string, mixed>
   */
  public static function derive(array $props, string $slotId): array {
    return self::assign($props, static fn(string $prop, int $i, int $n): string => substr(md5($slotId . '|' . $prop . '|' . $i . '|' . $n), 0, 8));
  }

  /**
   * Give every row of every row list in $props an id, random (save path).
   *
   * Random, not derived: a row added where a removed one stood must not take
   * its id, or the removed row's translation would land on it.
   *
   * @param array<string, mixed> $props
   *
   * @return array<string, mixed>
   */
  public static function mint(array $props): array {
    return self::assign($props, static fn(): string => bin2hex(random_bytes(4)));
  }

  /**
   * Match incoming rows to base rows.
   *
   * In order: (1) the same id; (2) the same picture, when that picture is in
   * exactly one unmatched row on each side; (3) the same name (KEY_FIELDS, in
   * order), on the same terms; (4) when both lists have the same number of
   * rows, the same position. Each base row matches at most once.
   *
   * @param array<int, mixed> $base
   * @param array<int, mixed> $incoming
   *
   * @return array<int, int>
   *   incoming index => base index, for the rows that matched.
   */
  public static function match(array $base, array $incoming): array {
    $map = [];
    $taken = [];
    // (1) id.
    $byId = [];
    foreach ($base as $j => $row) {
      $id = self::idOf($row);
      if ($id !== NULL && !isset($byId[$id])) {
        $byId[$id] = $j;
      }
    }
    foreach ($incoming as $i => $row) {
      $id = self::idOf($row);
      if ($id !== NULL && isset($byId[$id]) && !isset($taken[$byId[$id]])) {
        $map[$i] = $byId[$id];
        $taken[$byId[$id]] = TRUE;
      }
    }
    // (2) a picture, then (3) a name, that names one row on each side.
    foreach (array_merge([self::IMAGE_FIELD], self::KEY_FIELDS) as $field) {
      $baseValues = self::uniqueValues($base, $taken, $field);
      foreach (self::uniqueValues($incoming, $map, $field) as $value => $i) {
        if (isset($baseValues[$value])) {
          $map[$i] = $baseValues[$value];
          $taken[$baseValues[$value]] = TRUE;
        }
      }
    }
    // (4) position, only when the lists are the same length.
    if (count($base) === count($incoming)) {
      foreach (array_keys($incoming) as $i) {
        if (!isset($map[$i]) && array_key_exists($i, $base) && !isset($taken[$i])) {
          $map[$i] = $i;
          $taken[$i] = TRUE;
        }
      }
    }
    ksort($map);
    return $map;
  }

  /**
   * Merge a chat edit's row list onto the stored one.
   *
   * The incoming list decides which rows exist and their order. A row that
   * matches a stored one ({@see match}) is the stored row with the incoming
   * fields on top (`null` clears a field), keeping the stored id. A row that
   * matches nothing is new: its id is dropped so the save mints one.
   *
   * @param array<int, mixed> $stored
   * @param array<int, mixed> $incoming
   *
   * @return array<int, array<string, mixed>>
   */
  public static function mergeRows(array $stored, array $incoming): array {
    $map = self::match($stored, $incoming);
    $out = [];
    foreach ($incoming as $i => $row) {
      if (!is_array($row)) {
        continue;
      }
      $merged = isset($map[$i]) && is_array($stored[$map[$i]]) ? $stored[$map[$i]] : [];
      $id = isset($map[$i]) ? self::idOf($stored[$map[$i]]) : NULL;
      foreach ($row as $field => $value) {
        if ($field === 'id') {
          continue;
        }
        if ($value === NULL) {
          unset($merged[$field]);
        }
        else {
          $merged[$field] = $value;
        }
      }
      unset($merged['id']);
      $out[] = $id !== NULL ? ['id' => $id] + $merged : $merged;
    }
    return $out;
  }

  /**
   * Give a saved row list the stored ids it lost (a client that dropped them).
   *
   * Only for a list where NO row carries an id (a draft or importer from
   * before row ids): its rows take the ids of the stored rows they match
   * ({@see match}). A list with some ids is left as is — its id-less rows are
   * new, and a position match there could hand a removed row's id (and its
   * translation) to a new one.
   *
   * @param array<int, mixed> $stored
   * @param array<int, mixed> $incoming
   *
   * @return array<int, mixed>
   */
  public static function adoptIds(array $stored, array $incoming): array {
    foreach ($incoming as $row) {
      if (self::idOf($row) !== NULL) {
        return $incoming;
      }
    }
    foreach (self::match($stored, $incoming) as $i => $j) {
      $id = self::idOf($stored[$j]);
      if ($id !== NULL && is_array($incoming[$i])) {
        $incoming[$i] = ['id' => $id] + $incoming[$i];
      }
    }
    return $incoming;
  }

  /**
   * Layer a translation's row list over the source's, by id.
   *
   * Symmetric: the source rows set which rows exist and their order; each is
   * the source row with the translation row's stored fields on top (a field
   * the translation stores wins, even blank — the translator cleared it).
   * Asymmetric: the translation owns its list, which wins whole. A list with
   * no ids at all was stored before row ids (a full copy) and wins whole, as
   * it always did.
   *
   * @param array<int, mixed> $source
   * @param array<int, mixed> $lang
   *
   * @return array<int, mixed>
   */
  public static function overlay(array $source, array $lang, bool $symmetric): array {
    $langById = [];
    foreach ($lang as $row) {
      $id = self::idOf($row);
      if ($id !== NULL) {
        $langById[$id] ??= $row;
      }
    }
    if ($langById === [] || !$symmetric) {
      return $lang;
    }
    $out = [];
    foreach ($source as $row) {
      $id = self::idOf($row);
      $own = $id !== NULL && is_array($langById[$id] ?? NULL) ? $langById[$id] : NULL;
      if ($own !== NULL && is_array($row)) {
        unset($own['id']);
        $row = array_merge($row, array_filter($own, static fn($v): bool => $v !== NULL));
      }
      $out[] = $row;
    }
    return $out;
  }

  /**
   * What a symmetric translation's slot stores: only what differs from the
   * source slot (DECISIONS 0568).
   *
   * A prop equal to the source's is left out (it inherits). A row list keeps
   * only the rows with a field that differs, each as its source id plus those
   * fields; rows matching no source row are dropped (the source decides which
   * rows a symmetric translation has).
   *
   * @param array<string, mixed> $source
   * @param array<string, mixed> $lang
   *
   * @return array<string, mixed>
   */
  public static function diffProps(array $source, array $lang): array {
    $out = [];
    foreach ($lang as $prop => $value) {
      if (array_key_exists($prop, $source) && self::same($source[$prop], $value)) {
        continue;
      }
      if (self::isRowList($value) && self::isRowList($source[$prop] ?? NULL)) {
        $rows = self::diffRows($source[$prop], $value);
        if ($rows !== []) {
          $out[$prop] = $rows;
        }
        continue;
      }
      $out[$prop] = $value;
    }
    return $out;
  }

  /**
   * Whether two values are the same, ignoring row ids and key order.
   */
  public static function same(mixed $a, mixed $b): bool {
    return self::canonical($a) === self::canonical($b);
  }

  /**
   * A value with row ids removed and object keys sorted, for comparing.
   */
  public static function canonical(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if (array_is_list($value)) {
      return array_map(static fn($item) => is_array($item) && !array_is_list($item)
        ? self::canonical(array_diff_key($item, ['id' => TRUE]))
        : self::canonical($item), $value);
    }
    ksort($value);
    return array_map([self::class, 'canonical'], $value);
  }

  /**
   * @param array<string, mixed> $props
   * @param callable(string, int, int): string $idFor
   *
   * @return array<string, mixed>
   */
  private static function assign(array $props, callable $idFor): array {
    foreach ($props as $prop => $rows) {
      if (!self::isRowList($rows)) {
        continue;
      }
      $used = [];
      $missing = [];
      foreach ($rows as $i => $row) {
        $id = self::idOf($row);
        if ($id !== NULL && !isset($used[$id])) {
          $used[$id] = TRUE;
        }
        else {
          $missing[] = $i;
        }
      }
      foreach ($missing as $i) {
        $n = 0;
        do {
          $id = $idFor((string) $prop, $i, $n++);
        } while (isset($used[$id]));
        $used[$id] = TRUE;
        unset($rows[$i]['id']);
        $rows[$i] = ['id' => $id] + $rows[$i];
      }
      $props[$prop] = $rows;
    }
    return $props;
  }

  /**
   * Rows of $lang that differ from their source row, as id + the differing
   * fields.
   *
   * @param array<int, mixed> $source
   * @param array<int, mixed> $lang
   *
   * @return array<int, array<string, mixed>>
   */
  private static function diffRows(array $source, array $lang): array {
    $map = self::match($source, $lang);
    $out = [];
    foreach ($lang as $i => $row) {
      if (!isset($map[$i]) || !is_array($row)) {
        continue;
      }
      $base = $source[$map[$i]];
      $id = self::idOf($base);
      if ($id === NULL) {
        continue;
      }
      $delta = [];
      foreach ($row as $field => $value) {
        if ($field === 'id') {
          continue;
        }
        if (!array_key_exists($field, $base) || !self::same($base[$field], $value)) {
          $delta[$field] = $value;
        }
      }
      if ($delta !== []) {
        $out[] = ['id' => $id] + $delta;
      }
    }
    return $out;
  }

  /**
   * Unmatched rows by a field's value, for values that name exactly one row.
   *
   * @param array<int, mixed> $rows
   * @param array<int, mixed> $skip
   *   Indices already matched.
   *
   * @return array<string, int>
   */
  private static function uniqueValues(array $rows, array $skip, string $field): array {
    $seen = [];
    foreach ($rows as $i => $row) {
      if (isset($skip[$i]) || !is_array($row)) {
        continue;
      }
      $value = $row[$field] ?? NULL;
      if (!is_string($value) || trim($value) === '') {
        continue;
      }
      $seen[trim($value)][] = $i;
    }
    $out = [];
    foreach ($seen as $image => $indices) {
      if (count($indices) === 1) {
        $out[(string) $image] = $indices[0];
      }
    }
    return $out;
  }

}
