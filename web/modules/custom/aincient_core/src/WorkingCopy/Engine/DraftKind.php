<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

/**
 * What a batch in the pool does (plans/shared-drafts.md M3, 0624, 0626).
 *
 * Every change to a page's drafts is a batch, judged under the document's lock in
 * the pool's order, so one set of checks covers them all: edits, Start new,
 * Record, update from page, and the page's deletion (a system batch no
 * client can send). Tying the pen is not a batch: {@see \Drupal\aincient_core\WorkingCopy\Access\DraftPens}.
 */
final class DraftKind {

  /**
   * Changes to the draft's document (the default).
   */
  public const EDIT = 'edit';

  /**
   * Lock the active draft (permission, people only; optional reason).
   */
  public const START_NEW = 'start_new';

  /**
   * Save the draft as the page's next draft revision (never publish).
   */
  public const RECORD = 'record';

  /**
   * Merge the page's current revision into the draft; the page wins.
   */
  public const UPDATE = 'update';

  /**
   * Put an earlier saved version into the draft (0675): an ordinary change of
   * the draft, by a person; nothing is saved or live before Record.
   */
  public const VERSION = 'version';

  /**
   * The document was deleted: the draft ends (system only).
   */
  public const DELETED = 'deleted';

  /**
   * The channel id of system batches (never a UUID, so no client owns it).
   */
  public const SYSTEM_CHANNEL = 'system';

  /**
   * The kinds a client may send.
   */
  public const CLIENT = [self::EDIT, self::START_NEW, self::RECORD, self::UPDATE, self::VERSION];

  /**
   * The kinds by which somebody works on the document.
   */
  public const WORK = [self::EDIT, self::VERSION];

}
