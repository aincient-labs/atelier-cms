<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Exception;

use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;

/**
 * A page save that does more than one save may do.
 *
 * Unlike {@see RevisionConflictException}, reloading the page does not help:
 * the writer has to save one language at a time.
 */
final class PageSaveRefusedException extends \RuntimeException {

  /**
   * The title of the page whose save was refused, where that is known.
   */
  public ?string $page = NULL;

  /**
   * What a program reads: the save is not for one language only, or somebody
   * else holds the pen.
   */
  public string $reason = 'one_language';

  /**
   * @param list<string> $langcodes
   */
  public static function otherLanguages(string $langcode, array $langcodes): self {
    return new self(sprintf('This save is for "%s" but also changes: %s. Save one language at a time.', $langcode, implode(', ', $langcodes)));
  }

  /**
   * @param list<string> $langcodes
   */
  public static function pendingDraft(array $langcodes): self {
    return new self(sprintf('This save deletes a language that has a newer draft: %s. Publish or delete that draft first.', implode(', ', $langcodes)));
  }

  /**
   * @param list<string> $langcodes
   */
  public static function sharedWork(array $langcodes): self {
    return new self(sprintf('This save deletes a language with unsaved work in its shared draft: %s. Publish that work first, or start a new draft there to set it aside.', implode(', ', $langcodes)));
  }

  /**
   * @param list<string> $langcodes
   */
  public static function holdsLiveText(array $langcodes): self {
    return new self(sprintf('This version wrote the text that is live now: %s. It cannot be deleted until a newer version is live.', implode(', ', $langcodes)));
  }

  /**
   * @param string $reason
   *   Who holds the pen.
   */
  public static function penTied(string $reason): self {
    $refused = new self($reason . ' The page can be saved and published again at most a few minutes after their last change.');
    $refused->reason = WorkingCopyRefusal::WATCHING;
    return $refused;
  }

  /**
   * A script rewrote a version; which language is it a change of?
   */
  public static function inPlace(): self {
    return new self('This save changes what an existing version says. Save a new version, one language at a time.');
  }

  /**
   * @param list<string> $fields
   */
  public static function sharedFields(string $langcode, array $fields): self {
    return new self(sprintf('This save is for "%s" but changes fields all languages share: %s. Change those in the page\'s original language.', $langcode, implode(', ', $fields)));
  }

}
