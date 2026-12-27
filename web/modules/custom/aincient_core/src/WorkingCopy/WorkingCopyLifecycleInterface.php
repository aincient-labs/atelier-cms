<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * Where the documents of one kind live: found, read, written, deleted
 * (docs/shared-drafts.md, layer 3). The engine never reads a target's own
 * storage: it asks here. Who may draft is
 * {@see WorkingCopyAccessInterface}, asked before; a write runs as the sender
 * and can still be refused by the storage's own rules (a workflow state).
 */
interface WorkingCopyLifecycleInterface {

  /**
   * The fingerprint of a target that no longer exists.
   */
  public const GONE = 'gone';

  /**
   * What {@see self::explain()} is asked about: the target was deleted, is
   * paused, or was never written.
   */
  public const DELETED = 'deleted';

  public const PAUSED = 'paused';

  public const UNWRITTEN = 'unwritten';

  /**
   * The one name of $target, or NULL when it cannot have a draft.
   *
   * A target can be named more than one way (a page's source language as ''
   * or as its code, an id with leading zeros); the page lock is one row per
   * name, so the engine only ever stores and locks canonical targets. NULL
   * when the target does not exist or names a language the site lacks. Asks
   * no account: access is a separate question.
   */
  public function canonical(WorkingCopyTarget $target): ?WorkingCopyTarget;

  /**
   * The document a new draft of $target starts from, with its fingerprint.
   *
   * @throws \InvalidArgumentException
   *   When the target does not exist.
   */
  public function loadBase(WorkingCopyTarget $target): WorkingCopyBase;

  /**
   * The target's current base fingerprint, or {@see self::GONE}.
   *
   * Record compares it with the draft's base: a difference means the target
   * was saved outside shared drafts, and Record merges first (0626).
   */
  public function fingerprint(WorkingCopyTarget $target): string;

  /**
   * Whether the target was deleted, asked of the target's own storage: its
   * draft ends (plans/shared-drafts.md m3-4). A target that only cannot be
   * drafted right now (its language off) is {@see paused()}, never gone
   * (0628).
   *
   * @param string $baseFingerprint
   *   The draft's base fingerprint, or '' to ask about the target itself. A
   *   part that can be deleted and written again (a page's translation) is
   *   gone for a draft only when it was deleted after that draft's base.
   */
  public function gone(WorkingCopyTarget $target, string $baseFingerprint = ''): bool;

  /**
   * Whether the target exists but cannot take changes now (0628): a page's
   * language was removed, locked, or translation turned off. Its draft is
   * kept and refuses changes ("this language is off") until the target is
   * usable again; it never ends for this. FALSE for a deleted target.
   *
   * Takes the stored (once canonical) name: {@see canonical()} no longer
   * answers for it while it is paused.
   */
  public function paused(WorkingCopyTarget $target): bool;

  /**
   * The document whose access says who may edit $target while it is {@see
   * paused()}: {@see canonical()} has no name for it then. A page asks its
   * source language; a kind without variants names the document itself.
   */
  public function accessWhilePaused(WorkingCopyTarget $target): ?WorkingCopyTarget;

  /**
   * Whether the target has a saved version of its own to draft from: FALSE
   * for a language the page was never written in, or whose translation was
   * deleted. No draft opens on it before {@see create()} (0633).
   */
  public function written(WorkingCopyTarget $target): bool;

  /**
   * The target's saved versions before the current one that the current user
   * may see, newest first (0675).
   *
   * @return list<array{id: int, saved: int, uid: int, state: string, what: string}>
   *   `saved` in seconds; `state` and `what` in people's words, '' where there
   *   is nothing to say.
   */
  public function versions(WorkingCopyTarget $target): array;

  /**
   * One of {@see self::versions()} as a document, or NULL. What that version
   * does not hold itself is taken from $current, the draft's document.
   */
  public function version(WorkingCopyTarget $target, int $id, array $current): ?array;

  /**
   * The sentence people read about a target in this state, in the kind's own
   * words: why its draft ended, takes no changes, or cannot start.
   *
   * @param string $state
   *   {@see self::DELETED}, {@see self::PAUSED} or {@see self::UNWRITTEN}.
   */
  public function explain(string $state): string;

  /**
   * Save the target's first version, from the source as it is live (never
   * published). A target written meanwhile is left as it is. Run as {@see
   * record()} is: inside the caller's transaction, under the page lock, with
   * the sender as the current user.
   */
  public function create(WorkingCopyTarget $target, array $context = []): WorkingCopyRecordResult;

  /**
   * Write $document as the target's next saved (never published) version,
   * pinned to $baseFingerprint: a save in between is refused, never
   * overwritten (0626, D-05). Run inside the caller's transaction, under the
   * page lock, with the sender as the current user.
   *
   * @param array{machine?: bool, took_part?: list<array{sender: int, machine: bool, type: string}>, edits?: iterable<array{machine: bool, changes: list<array>}>} $context
   *   Whether an agent records, for a kind that leaves that to people; who took
   *   part in what is written, to be kept with the version (0650),
   *   and their edits when machines made some
   *   ({@see \Drupal\aincient_core\WorkingCopy\Engine\DraftStore::tookPart()}).
   */
  public function record(WorkingCopyTarget $target, array $document, string $baseFingerprint, array $context = []): WorkingCopyRecordResult;

}
