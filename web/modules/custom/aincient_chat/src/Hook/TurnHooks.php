<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Hook;

use Drupal\aincient_chat\Chat\StaleTurnRecovery;
use Drupal\aincient_chat\Chat\StreamRelay;
use Drupal\aincient_chat\Chat\TurnControl;
use Drupal\aincient_chat\Chat\TurnDoor;
use Drupal\aincient_chat\Chat\TurnRecords;
use Drupal\aincient_chat\Event\ChatEvent;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;

/**
 * Notes that a console turn's message, or its answer to a card, is stored: in
 * FlowDrop's own transaction, so that both are kept or neither
 * (docs/chat-turns.md). Does nothing while no console turn runs.
 */
final class TurnHooks {

  public function __construct(
    private readonly TurnControl $control,
    private readonly TurnRecords $records,
    private readonly TurnDoor $door,
    private readonly StaleTurnRecovery $recovery,
    private readonly StreamRelay $relay,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_presave() for flowdrop_session_message.
   *
   * The message holds what the model reads. Beside it: its number, the words as
   * typed, and its files.
   */
  #[Hook('flowdrop_session_message_presave')]
  public function messagePresave(FlowDropSessionMessageInterface $message): void {
    $request = $this->control->request();
    if ($request === NULL || !$this->isTheirs($message)) {
      return;
    }
    $message->setMessageMetadata($message->getMessageMetadata() + [
      'ain_turn' => array_filter([
        'number' => $request->number,
        'words' => trim((string) $message->getContent()) === $request->words ? NULL : $request->words,
        'refs' => $request->refs,
      ]),
    ]);
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() for flowdrop_session_message.
   */
  #[Hook('flowdrop_session_message_insert')]
  public function messageInsert(FlowDropSessionMessageInterface $message): void {
    if ($this->isTheirs($message)) {
      // The question this message is sent instead of.
      $this->recovery->cancelCards($message->getSessionId());
      $this->control->stored((int) $message->id(), $this->tell());
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for flowdrop_interrupt.
   */
  #[Hook('flowdrop_interrupt_update')]
  public function interruptUpdate(FlowDropInterruptInterface $interrupt): void {
    if ($this->control->isFresh() && $this->control->request()?->card === $interrupt->uuid() && $interrupt->isResolved()) {
      $this->control->stored(NULL, $this->tell());
    }
  }

  /**
   * Implements hook_cron(). Before FlowDrop's, which would start a dead turn
   * again.
   */
  #[Hook('cron', order: Order::First)]
  public function cron(): void {
    $this->door->sweep();
    $this->door->finishDeleting();
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for user.
   */
  #[Hook('user_delete')]
  public function userDelete(EntityInterface $user): void {
    $this->records->forgetUser((int) $user->id());
  }

  /**
   * The message of the turn this request runs: the first one of the person.
   */
  private function isTheirs(FlowDropSessionMessageInterface $message): bool {
    return $this->control->isFresh() && $message->isUserMessage() && $message->getSessionId() === $this->control->session();
  }

  /**
   * Says so to whoever listens, once it is certain.
   */
  private function tell(): callable {
    $number = (string) $this->control->request()?->number;
    return fn() => $this->relay->emit(ChatEvent::turn(['state' => TurnRecords::STORED, 'number' => $number]));
  }

}
