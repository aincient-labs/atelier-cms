<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Exception;

/**
 * A language cannot be removed: unpublished work in pages or blocks waits in it (0638).
 */
final class LanguageInUseException extends \RuntimeException {

  /**
   * @param list<int> $nids
   *   The pages.
   * @param list<int> $blocks
   *   The reusable blocks, as media ids.
   */
  public function __construct(string $language, public readonly array $nids, public readonly array $blocks = []) {
    $waiting = [];
    foreach (['page' => $nids, 'block' => $blocks] as $what => $ids) {
      if ($ids !== []) {
        $waiting[] = sprintf('%d %s(s) (IDs: %s)', count($ids), $what, implode(', ', array_slice($ids, 0, 20)));
      }
    }
    parent::__construct(sprintf('%s cannot be removed: %s have an unpublished draft in it. Publish or delete those drafts first.', $language, implode(' and ', $waiting)));
  }

}
