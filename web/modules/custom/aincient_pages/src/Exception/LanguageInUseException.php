<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Exception;

/**
 * A language cannot be removed: unpublished page work waits in it (0638).
 */
final class LanguageInUseException extends \RuntimeException {

  /**
   * @param list<int> $nids
   */
  public function __construct(string $language, public readonly array $nids) {
    parent::__construct(sprintf('%s cannot be removed: %d page(s) have an unpublished draft in it. Publish or delete those drafts first. Page IDs: %s.', $language, count($nids), implode(', ', array_slice($nids, 0, 20))));
  }

}
