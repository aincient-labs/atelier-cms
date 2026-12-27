<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * A target's base: the document a new working copy starts from, and its
 * fingerprint.
 */
final class WorkingCopyBase {

  /**
   * @param list<string> $borrowed
   *   The paths whose values are shown here but belong to another document (a
   *   page's translation shows its source's text until it has its own). One that
   *   changed is no change of this document (0666).
   * @param array<string, mixed> $blank
   *   What a path means that an older document does not have: the value it has
   *   here while nobody set one. A token that came with an update, say.
   */
  public function __construct(
    public readonly array $document,
    public readonly string $fingerprint,
    public readonly array $borrowed = [],
    public readonly array $blank = [],
  ) {}

  /**
   * $old, what a working copy started from, with the borrowed values it wrote
   * its own text for as they are now: those are no conflict then.
   *
   * @return array{0: array, 1: list<array{path: string, value: mixed}>}
   *   That document, and the values that changed.
   */
  public function under(array $old, array $copy): array {
    $was = WorkingCopyPatch::flatten($old);
    $mine = WorkingCopyPatch::flatten($copy);
    $now = WorkingCopyPatch::flatten($this->document);
    $added = array_diff_key(array_intersect_key($this->blank, $mine, $now), $was);
    $was += $added;
    $changed = [];
    foreach ($this->borrowed as $path) {
      if (!array_key_exists($path, $mine) || !array_key_exists($path, $now) || WorkingCopyPatch::same($now[$path], $mine[$path])) {
        continue;
      }
      // Not there at all: the other document had nothing here yet.
      if (array_key_exists($path, $was) && (WorkingCopyPatch::same($was[$path], $now[$path]) || WorkingCopyPatch::same($was[$path], $mine[$path]))) {
        continue;
      }
      $was[$path] = $now[$path];
      $changed[] = ['path' => $path, 'value' => $now[$path]];
    }
    return [$changed === [] && $added === [] ? $old : WorkingCopyPatch::unflatten($was), $changed];
  }

}
