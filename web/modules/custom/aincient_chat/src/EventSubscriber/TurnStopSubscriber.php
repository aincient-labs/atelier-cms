<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\EventSubscriber;

use Drupal\aincient_chat\Chat\TurnControl;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop_runtime\Event\PipelineSignalPollEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Ends a console turn at its next step once the person pressed Stop.
 *
 * FlowDrop asks between two steps, for the turn's own run and for every run
 * below it. Subscribes by literal name: without FlowDrop it never fires.
 */
final class TurnStopSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly TurnControl $control,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After FlowDrop's own subscriber: only one signal may be attached.
    return ['flowdrop_runtime.pipeline.poll_signal' => ['onPoll', -100]];
  }

  /**
   * Attach the cancel.
   */
  public function onPoll(PipelineSignalPollEvent $event): void {
    if ($event->getSignal() === NULL && $this->control->stopping()) {
      $event->attachCancel('aincient_chat.stop', 'Stopped in the console.', (int) $this->currentUser->id());
    }
  }

}
