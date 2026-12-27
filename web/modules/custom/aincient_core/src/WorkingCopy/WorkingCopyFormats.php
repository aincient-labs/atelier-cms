<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * Every format of one kind, oldest first (0649): the one list that holds the
 * notes and the steps, so neither can be forgotten. The last is what the code
 * reads and writes now.
 */
final class WorkingCopyFormats {

  /**
   * @param list<\Drupal\aincient_core\WorkingCopy\WorkingCopyFormat> $all
   */
  public function __construct(string $kind, public readonly array $all) {
    if ($all === []) {
      throw new \LogicException("The kind $kind has no format.");
    }
    foreach ($all as $i => $format) {
      if ($format->id !== $kind . '/' . ($i + 1)) {
        throw new \LogicException(sprintf('Format %d of the kind %s is called %s/%d, not %s.', $i + 1, $kind, $kind, $i + 1, $format->id));
      }
      if (trim($format->since) === '' || trim($format->changed) === '') {
        throw new \LogicException($format->id . ' does not say since when it is and what changed.');
      }
      if (($format->step === NULL) !== ($i === 0)) {
        throw new \LogicException($i === 0 ? $format->id . ' is the first: there is nothing to upgrade from.' : $format->id . ' has no step from the format before.');
      }
    }
  }

  /**
   * The format the code reads and writes now.
   */
  public function current(): string {
    return $this->all[count($this->all) - 1]->id;
  }

  /**
   * A document of the format $from, in today's.
   *
   * @throws \Drupal\aincient_core\WorkingCopy\WorkingCopyFormatException
   *   When $from is newer than the code or not known at all, or a step fails.
   */
  public function upgrade(array $document, string $from): array {
    $at = array_search($from, array_column($this->all, 'id'), TRUE);
    if ($at === FALSE) {
      throw WorkingCopyFormatException::unknown($from);
    }
    // A field that is not there is only a warning to PHP, and the text would be
    // gone: here it stops the step.
    set_error_handler(static fn(int $level, string $message, string $file, int $line): bool => throw new \ErrorException($message, 0, $level, $file, $line));
    try {
      foreach (array_slice($this->all, $at + 1) as $format) {
        $document = ($format->step)($document);
      }
      return $document;
    }
    catch (\Throwable $e) {
      throw WorkingCopyFormatException::failed($from, $e);
    }
    finally {
      restore_error_handler();
    }
  }

}
