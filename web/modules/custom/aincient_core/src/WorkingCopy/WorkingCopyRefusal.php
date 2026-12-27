<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * A "no" from shared drafts: a code a program acts on, its facts, and the same
 * in one English sentence for agents and logs (h-4a2).
 *
 * Nobody may read the sentence to find out what happened: it can be reworded
 * at any time. The console words the engine's codes itself (chat-ui
 * `draft-words.ts`) and shows the sentence only for the ones it leaves to the
 * server. The engine's sentences name no kind of document; a kind's own may.
 *
 * A kind can use codes of its own beside these, for what its content rules
 * refuse. What the facts hold per code: docs/shared-drafts.md, "Refusals".
 */
final readonly class WorkingCopyRefusal implements \JsonSerializable {

  // The request: send it another way.
  public const MALFORMED = 'malformed';
  public const PROTOCOL = 'protocol';
  public const FORMAT = 'format';
  public const TOO_BIG = 'too_big';
  public const RATE = 'rate';

  // The channel: this very batch, or the next, can go out again.
  public const CHANNEL = 'channel';
  public const WAITING = 'waiting';
  public const BUSY = 'busy';

  // Who asks.
  public const SIGNED_OUT = 'signed_out';
  public const NOT_ALLOWED = 'not_allowed';
  public const NOT_GRANTED = 'not_granted';
  public const WATCHING = 'watching';

  // The document and its draft.
  public const MISSING = 'missing';
  public const PAUSED = WorkingCopyLifecycleInterface::PAUSED;
  public const UNWRITTEN = WorkingCopyLifecycleInterface::UNWRITTEN;
  public const LOCKED = 'locked';
  public const REOPEN = 'reopen';
  public const UNREADABLE = 'unreadable';

  // The changes.
  public const CONFLICT = 'conflict';
  public const MISFIT = 'misfit';
  public const WITH_OTHERS = 'with_others';
  public const RULE = 'rule';

  // Record and update from page.
  public const UPDATE_FIRST = 'update_first';
  public const NO_BASE = 'no_base';
  public const NOT_AS_SHOWN = 'not_as_shown';
  public const SAVED_MEANWHILE = 'saved_meanwhile';

  public const INTERNAL = 'internal';

  /**
   * @param string $code
   *   One of the constants, or a kind's own.
   * @param string $reason
   *   The sentence.
   * @param array<string, mixed> $facts
   *   What the sentence says, by name: who, which field, which version.
   */
  public function __construct(
    public string $code,
    public string $reason,
    public array $facts = [],
  ) {}

  /**
   * As it is stored and answered; without facts the key is left out.
   *
   * @return array{code: string, reason: string, facts?: array<string, mixed>}
   */
  public function toArray(): array {
    return ['code' => $this->code, 'reason' => $this->reason] + ($this->facts === [] ? [] : ['facts' => $this->facts]);
  }

  public function jsonSerialize(): array {
    return $this->toArray();
  }

}
