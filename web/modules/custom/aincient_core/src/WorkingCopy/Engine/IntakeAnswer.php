<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;

/**
 * The front door's answer: refused (an HTTP status and why, nothing
 * stored) or stored (the batch's pool row, new or the one a resend names).
 */
final class IntakeAnswer {

  private function __construct(
    public readonly int $status,
    public readonly ?WorkingCopyRefusal $refusal,
    public readonly ?int $op,
    public readonly bool $resend,
    public readonly ?WorkingCopyTarget $target,
  ) {}

  public static function refused(int $status, WorkingCopyRefusal $refusal): self {
    return new self($status, $refusal, NULL, FALSE, NULL);
  }

  public static function stored(int $op, WorkingCopyTarget $target, bool $resend = FALSE): self {
    return new self(200, NULL, $op, $resend, $target);
  }

  public function isStored(): bool {
    return $this->op !== NULL;
  }

}
