<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Access;

use Drupal\Core\Session\AccountInterface;

/**
 * Who sends a change. Only the access layer opens it; the engine passes it on
 * and knows its number.
 *
 * At the front door it holds the very account the request signed in as, never
 * one loaded again by its id: a token's account can be allowed less than the
 * user it is for. For a stored batch, which let that login through, it holds
 * the user as the site has it now ({@see DraftGate::senderOf()}).
 */
final class DraftSender {

  public function __construct(public readonly AccountInterface $account) {}

  /**
   * The sender's number; 0 for nobody signed in.
   */
  public function id(): int {
    return (int) $this->account->id();
  }

}
