<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

/**
 * Dotted paths into a page-schema array ("sections.0.props.quotes.2.author").
 *
 * A `*` segment fans out over every key at that level, so one path can name
 * every slide's image. Pure: no Drupal, no I/O.
 */
final class AgentEvalPath {

  /**
   * The concrete paths a (possibly wildcard) path names in $data.
   *
   * A wildcard that matches nothing yields no paths; a plain path always
   * yields itself, so "is it absent" is asked of the path, not of the walk.
   *
   * @return list<string>
   */
  public static function expand(array $data, string $path): array {
    $segments = explode('.', $path);
    $out = [''];
    foreach ($segments as $segment) {
      $next = [];
      foreach ($out as $prefix) {
        if ($segment === '*') {
          $node = $prefix === '' ? $data : self::get($data, $prefix);
          if (is_array($node)) {
            foreach (array_keys($node) as $key) {
              $next[] = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            }
          }
        }
        else {
          $next[] = $prefix === '' ? $segment : $prefix . '.' . $segment;
        }
      }
      $out = $next;
    }
    return $out;
  }

  public static function has(array $data, string $path): bool {
    $node = $data;
    foreach (explode('.', $path) as $segment) {
      if (!is_array($node) || !array_key_exists($segment, $node)) {
        return FALSE;
      }
      $node = $node[$segment];
    }
    return TRUE;
  }

  public static function get(array $data, string $path, mixed $default = NULL): mixed {
    $node = $data;
    foreach (explode('.', $path) as $segment) {
      if (!is_array($node) || !array_key_exists($segment, $node)) {
        return $default;
      }
      $node = $node[$segment];
    }
    return $node;
  }

  /**
   * Set a value, creating the path as it goes. A NULL value removes the key.
   */
  public static function set(array &$data, string $path, mixed $value): void {
    $segments = explode('.', $path);
    $last = array_pop($segments);
    $node = &$data;
    foreach ($segments as $segment) {
      if (!isset($node[$segment]) || !is_array($node[$segment])) {
        $node[$segment] = [];
      }
      $node = &$node[$segment];
    }
    if ($value === NULL) {
      unset($node[$last]);
    }
    else {
      $node[$last] = $value;
    }
  }

  /**
   * Apply a studio edit map ({path: value}) to a draft, as a person would.
   *
   * @param array<string, mixed> $edits
   */
  public static function applyEdits(array $draft, array $edits): array {
    foreach ($edits as $path => $value) {
      self::set($draft, (string) $path, $value);
    }
    return $draft;
  }

}
