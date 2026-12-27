<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * One form in which a kind's documents are, or once were, stored (0649).
 */
final class WorkingCopyFormat {

  /**
   * @param string $id
   *   `kind/number`: `page/1`.
   * @param string $since
   *   The Atelier version that brought it.
   * @param string $changed
   *   What is different from the one before, in plain words: the docs page is
   *   made from it (docs/document-formats.md).
   * @param (\Closure(array): array)|null $step
   *   Turns a document of the format before into this one; NULL for the first.
   */
  public function __construct(
    public readonly string $id,
    public readonly string $since,
    public readonly string $changed,
    public readonly ?\Closure $step = NULL,
  ) {}

}
