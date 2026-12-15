<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Exception;

/**
 * Thrown when another editor holds a page's edit lock at the moment of a write
 * that never takes or breaks a lock (swap-all, D-07 S3.4).
 */
final class PageLockedException extends \RuntimeException {

  public function __construct(
    public readonly string $holder,
    public readonly string $langcode,
  ) {
    parent::__construct(sprintf('Being edited by %s.', $holder));
  }

}
