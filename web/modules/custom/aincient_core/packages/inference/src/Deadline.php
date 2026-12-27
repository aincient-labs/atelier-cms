<?php

declare(strict_types=1);

namespace Aincient\Inference;

/**
 * Until when the work of this process has to be over; none by default.
 *
 * PHP's own limit counts computing, not waiting for an answer, so it does not
 * end a call that hangs.
 */
final class Deadline {

  private ?float $at = NULL;

  /**
   * Run something that gets this many seconds; less, when less is left already.
   */
  public function within(float $seconds, callable $work): mixed {
    $before = $this->start($seconds);
    try {
      return $work();
    }
    finally {
      $this->at = $before;
    }
  }

  /**
   * Set it. Returns what to give to {@see self::restore()} afterwards.
   */
  public function start(float $seconds): ?float {
    $before = $this->at;
    $this->at = min($before ?? INF, microtime(TRUE) + $seconds);
    return $before;
  }

  /**
   * Back to the one before.
   */
  public function restore(?float $before): void {
    $this->at = $before;
  }

  /**
   * Seconds left, never below 0; NULL without a deadline.
   */
  public function left(): ?float {
    return $this->at === NULL ? NULL : max(0.0, $this->at - microtime(TRUE));
  }

}
