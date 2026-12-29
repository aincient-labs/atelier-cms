<?php

declare(strict_types=1);

namespace Drupal\aincient_export;

/**
 * A file could not be written, or not whole.
 */
final class NotWrittenException extends \RuntimeException {

  public function __construct(string $file) {
    // The folder itself may be what could not be made.
    for ($there = dirname($file); !is_dir($there) && $there !== dirname($there);) {
      $there = dirname($there);
    }
    $free = @disk_free_space($there);
    parent::__construct(sprintf('Could not write %s completely. The disk may be full%s.', $file, $free === FALSE ? '' : sprintf(': %d MB are free', (int) floor($free / 1048576))));
  }

}
