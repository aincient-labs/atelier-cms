<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

/**
 * One thing a person asks of a conversation: a message, or an answer to a card.
 */
final class TurnRequest {

  /**
   * @param string $number
   *   The browser's number for it: a new one for every press.
   * @param int $uid
   *   Who asks.
   * @param string $thread
   *   The conversation.
   * @param string $words
   *   The message as typed; '' for an answer.
   * @param list<string> $refs
   *   Its attachments.
   * @param string|null $card
   *   The id of the card this answers.
   * @param string|null $insteadOf
   *   The id of the open card this message replaces.
   * @param bool $numbered
   *   FALSE when the number is ours: a console page from before 0.45.0, or a
   *   drush command. Those hear what they always heard (until 0.46.0).
   */
  public function __construct(
    public readonly string $number,
    public readonly int $uid,
    public readonly string $thread,
    public readonly string $words = '',
    public readonly array $refs = [],
    public readonly ?string $card = NULL,
    public readonly ?string $insteadOf = NULL,
    public readonly bool $numbered = TRUE,
  ) {}

  /**
   * Whether this is a number a browser may give.
   */
  public static function isNumber(mixed $number): bool {
    return is_string($number) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $number) === 1;
  }

}
