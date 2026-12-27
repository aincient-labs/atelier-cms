<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * A kind's answer to a Record: the new base (fingerprint and document,
 * as the target now stores it), or why it was refused.
 */
final class WorkingCopyRecordResult {

  private function __construct(
    public readonly ?WorkingCopyBase $base,
    public readonly ?WorkingCopyRefusal $refusal = NULL,
  ) {}

  public static function recorded(WorkingCopyBase $base): self {
    return new self($base);
  }

  public static function refused(WorkingCopyRefusal $refusal): self {
    return new self(NULL, $refusal);
  }

  public function isRecorded(): bool {
    return $this->base !== NULL;
  }

}
