<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * A kind's answer to a batch: the new document and the refused ops.
 */
final class WorkingCopyApplyResult {

  /**
   * @param array $document
   *   The document after the batch (meaningless when $refused is not empty).
   * @param array<int, \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal> $refused
   *   Why, keyed by the op's position in the batch.
   * @param bool $exact
   *   Whether the document is exactly what the ops said: no id the server
   *   made up, no value clamped. When not, a client that applied the same
   *   ops to its own copy holds something else, and is told to fetch again.
   */
  public function __construct(
    public readonly array $document,
    public readonly array $refused = [],
    public readonly bool $exact = TRUE,
  ) {}

}
