<?php

declare(strict_types=1);

namespace Aincient\PageModel;

/**
 * What a component's own SDC schema says about its props (DECISIONS 0667): the
 * form takes its controls from it, and values are brought to the declared type
 * before they reach the SDC, which throws on a wrong one.
 */
final class PropSchema {

  /**
   * The parts of an SDC's `props.properties` the form and the clamp use.
   *
   * @return array<string, array{type: string, title?: string, enum?: list<string>, options?: array<string, string>, default?: scalar, min?: int|float, max?: int|float, fields?: array<string, array>}>
   *   By prop name. `type` is string, boolean, integer, number, list (of
   *   strings), rows (of objects, with their `fields`) or '' (anything else).
   */
  public static function describe(array $properties): array {
    $out = [];
    foreach ($properties as $name => $schema) {
      if (!is_array($schema)) {
        continue;
      }
      // `[string, 'null']` is a string that may be left out.
      $types = array_values(array_diff((array) ($schema['type'] ?? []), ['null']));
      $type = count($types) === 1 ? (string) $types[0] : '';
      $entry = ['type' => in_array($type, ['string', 'boolean', 'integer', 'number'], TRUE) ? $type : ''];
      if ($type === 'array') {
        $items = is_array($schema['items'] ?? NULL) ? $schema['items'] : [];
        if (is_array($items['properties'] ?? NULL)) {
          $entry = ['type' => 'rows', 'fields' => self::describe($items['properties'])];
        }
        elseif (($items['type'] ?? '') === 'string') {
          $entry = ['type' => 'list'];
        }
      }
      if (is_string($schema['title'] ?? NULL) && trim($schema['title']) !== '') {
        $entry['title'] = trim($schema['title']);
      }
      if (is_array($schema['enum'] ?? NULL)) {
        $entry['enum'] = array_values(array_map('strval', array_filter($schema['enum'], static fn($value): bool => is_scalar($value) && $value !== '')));
      }
      // Core's own key for the words of an enum.
      if (is_array($schema['meta:enum'] ?? NULL)) {
        $entry['options'] = array_map('strval', array_filter($schema['meta:enum'], 'is_scalar'));
      }
      if (is_scalar($schema['default'] ?? NULL)) {
        $entry['default'] = $schema['default'];
      }
      foreach (['minimum' => 'min', 'maximum' => 'max'] as $from => $to) {
        if (is_int($schema[$from] ?? NULL) || is_float($schema[$from] ?? NULL)) {
          $entry[$to] = $schema[$from];
        }
      }
      if ($entry['type'] === 'string' && in_array($schema['format'] ?? NULL, ['uri', 'uri-reference', 'iri', 'iri-reference'], TRUE)) {
        $entry['link'] = TRUE;
      }
      $out[(string) $name] = $entry;
    }
    return $out;
  }

  /**
   * Whether a component gives a word it shares with the built-ins choices of
   * its own (a pack's `size`: 1, 2, 3): then the built-ins' list is not its.
   *
   * @param array $entry
   *   The prop's describe() entry.
   * @param list<string> $ours
   *   The built-ins' choices.
   */
  public static function hasOwnChoices(array $entry, array $ours): bool {
    return array_diff($entry['enum'] ?? [], $ours) !== [] || in_array($entry['type'] ?? '', ['integer', 'number', 'boolean', 'list', 'rows'], TRUE);
  }

  /**
   * Why a value cannot go into a field, or NULL when it can.
   *
   * Only what no reading of the value could bring to the field's type: "99"
   * is a number, a list is not a text. A choice the field does not have is
   * coerce()'s business.
   *
   * @param mixed $value
   *   The value sent.
   * @param array $entry
   *   The field's describe() entry.
   * @param mixed $stored
   *   What the field holds now. A part that is not changed is never a reason:
   *   it was let in before.
   * @param string $name
   *   The field's name, which says when it holds a link.
   *
   * @return array{field: string, must: string}|null
   *   The field inside a row ('' for the value itself), and what it must be.
   */
  public static function misfit(mixed $value, array $entry, mixed $stored = NULL, string $name = ''): ?array {
    if ($value === NULL || $value === '' || $value === $stored) {
      return NULL;
    }
    $must = match ($entry['type']) {
      'string' => is_string($value) || is_int($value) || is_float($value) ? NULL : 'text',
      'boolean' => is_scalar($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== NULL ? NULL : 'on or off (true or false)',
      'integer', 'number' => is_numeric($value) ? NULL : 'a number',
      'list' => is_scalar($value) || (is_array($value) && array_filter($value, static fn($item): bool => !is_scalar($item)) === []) ? NULL : 'a list of texts',
      'rows' => is_array($value) && array_filter($value, static fn($row): bool => !is_array($row)) === [] ? NULL : 'a list of rows',
      default => NULL,
    };
    if ($must === NULL && is_string($value) && (!empty($entry['link']) || ComponentCatalog::isLinkProp($name)) && !LinkAddress::isSafe($value)) {
      $must = 'a link: a web address (https://…), a path on this site (/contact), a #place on the page, or an email or phone link (mailto:, tel:)';
    }
    if ($must !== NULL) {
      return ['field' => '', 'must' => $must];
    }
    if ($entry['type'] === 'rows') {
      $before = self::byId($stored);
      foreach ($value as $row) {
        $was = $before[RowIdentity::idOf($row) ?? ''] ?? [];
        foreach ($row as $field => $part) {
          // A field the file does not describe is only looked at for a link.
          $found = self::misfit($part, $entry['fields'][$field] ?? ['type' => ''], $was[$field] ?? NULL, (string) $field);
          if ($found !== NULL) {
            return ['field' => (string) $field, 'must' => $found['must']];
          }
        }
      }
    }
    return NULL;
  }

  /**
   * @return array<string, array>
   */
  private static function byId(mixed $rows): array {
    $out = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
      if (is_array($row) && ($id = RowIdentity::idOf($row)) !== NULL) {
        $out[$id] = $row;
      }
    }
    return $out;
  }

  /**
   * The values with every declared type kept: a value that can't be brought to
   * its type is left out, so the component's own default applies.
   *
   * @param array<string, mixed> $values
   *   Props of a section, or fields of a row.
   * @param array<string, array> $schema
   *   What describe() returned for them.
   * @param array<string, mixed> $stored
   *   What they are now. A value nobody changed stays as it is, also one that
   *   does not fit: it is somebody's work, and an edit elsewhere on the page
   *   is no reason to take it away. The page leaves it out when it is shown.
   */
  public static function coerce(array $values, array $schema, array $stored = []): array {
    foreach ($schema as $name => $entry) {
      if (!array_key_exists($name, $values) || (array_key_exists($name, $stored) && $stored[$name] === $values[$name])) {
        continue;
      }
      $value = self::value($values[$name], $entry, $stored[$name] ?? NULL);
      if ($value === NULL) {
        unset($values[$name]);
      }
      else {
        $values[$name] = $value;
      }
    }
    return $values;
  }

  /**
   * One value in its declared type, or NULL when it has none.
   */
  private static function value(mixed $value, array $entry, mixed $stored = NULL): mixed {
    switch ($entry['type']) {
      case 'string':
        // Rendered markup stays what it is.
        if (!is_string($value) && !$value instanceof \Stringable) {
          $value = is_int($value) || is_float($value) ? (string) $value : NULL;
        }
        break;

      case 'boolean':
        return is_bool($value) ? $value : (is_scalar($value) && $value !== '' ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : NULL);

      case 'integer':
      case 'number':
        if (!is_numeric($value)) {
          return NULL;
        }
        $value = $entry['type'] === 'integer' ? (int) $value : $value + 0;
        $value = isset($entry['min']) ? max($entry['min'], $value) : $value;
        $value = isset($entry['max']) ? min($entry['max'], $value) : $value;
        break;

      case 'list':
        $items = is_array($value) ? $value : (is_scalar($value) ? preg_split('/\R/', (string) $value) : []);
        $items = array_map(static fn($item): string => is_scalar($item) ? trim((string) $item) : '', $items);
        return array_values(array_filter($items, static fn(string $item): bool => $item !== ''));

      case 'rows':
        if (!is_array($value)) {
          return NULL;
        }
        $before = self::byId($stored);
        return array_map(static fn(array $row): array => self::coerce($row, $entry['fields'], $before[RowIdentity::idOf($row) ?? ''] ?? []), array_values(array_filter($value, 'is_array')));
    }
    if (isset($entry['enum'])) {
      if (!is_scalar($value) || in_array((string) $value, $entry['enum'], TRUE)) {
        return is_scalar($value) ? $value : NULL;
      }
      // "Calm" is the choice `calm`; anything else is no choice at all.
      foreach ($entry['enum'] as $choice) {
        if (mb_strtolower((string) $choice) === mb_strtolower(trim((string) $value))) {
          return $choice;
        }
      }
      return NULL;
    }
    return $value;
  }

}
