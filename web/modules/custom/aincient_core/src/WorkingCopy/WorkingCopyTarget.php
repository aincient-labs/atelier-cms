<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * The document a draft is of (0648): a kind, a name in it, and a variant.
 *
 * The three together are its key. Only the kind knows what they mean: a page's
 * name is its node id and its variant a language; a kind without variants
 * leaves it ''. Two variants are two documents, each with its own draft and
 * lock. The engine compares them and never reads them, and it stores and locks
 * only the canonical() target, so each document has one spelling
 * (docs/shared-drafts.md).
 */
final class WorkingCopyTarget {

  public function __construct(
    public readonly string $kind,
    public readonly string $name,
    public readonly string $variant = '',
  ) {
    if ($name === '') {
      throw new \InvalidArgumentException('A draft target needs a name.');
    }
  }

  /**
   * For logs: "page 9 (en)", or "brand default" without a variant.
   */
  public function label(): string {
    return $this->kind . ' ' . $this->name . ($this->variant === '' ? '' : ' (' . $this->variant . ')');
  }

}
