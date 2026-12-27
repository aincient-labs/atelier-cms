<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * A stored document cannot be read: its format is not known to this code, or
 * the way to today's failed (0649). The message is for people.
 */
final class WorkingCopyFormatException extends \RuntimeException {

  private function __construct(string $message, private readonly string $format, private readonly bool $newer, ?\Throwable $why = NULL) {
    parent::__construct($message, 0, $why);
  }

  public static function unknown(string $format): self {
    return new self(sprintf('This draft was saved by a newer version of Atelier (format %s), so it can\'t be opened here. Update Atelier to go on with it.', $format === '' ? 'unknown' : $format), $format, TRUE);
  }

  public static function failed(string $format, \Throwable $why): self {
    return new self(sprintf('This draft is in an older format (%s) and could not be converted. Nothing in it was changed.', $format), $format, FALSE, $why);
  }

  /**
   * @param array<string, mixed> $facts
   *   More than the format and whether it is newer than this code.
   */
  public function refusal(array $facts = []): WorkingCopyRefusal {
    return new WorkingCopyRefusal(WorkingCopyRefusal::UNREADABLE, $this->getMessage(), ['format' => $this->format, 'newer' => $this->newer] + $facts);
  }

}
