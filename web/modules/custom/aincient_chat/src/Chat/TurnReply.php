<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * An answer this module writes itself into a conversation, once per run: how a
 * turn ended when the model did not say it, and the reply of a run FlowDrop
 * writes none for.
 */
final class TurnReply {

  public const FAILED = 'That didn\'t work: the request ran into a problem. Please try again.';
  public const PAUSED = 'The operator paused before finishing (it hit its run budget). Send a follow-up message to pick the task back up.';
  public const BROKE_OFF = 'This answer was interrupted. We can\'t tell for sure what was changed.';
  public const PARTLY = 'That ran into a problem partway through, but the changes above were applied to your preview. Check them over, and send another message if something is missing.';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Store it as the assistant's message.
   *
   * FlowDrop's session service is resolved here: the module installs without it.
   *
   * @return list<string>
   *   The ids of the messages that carry it; empty when there is no session.
   */
  public function store(int $sessionId, string $text, ?string $pipelineId = NULL, string $interruptId = ''): array {
    if ($sessionId === 0 || $text === '' || !\Drupal::hasService('flowdrop_session.service')) {
      return [];
    }
    $sessions = \Drupal::service('flowdrop_session.service');
    $storage = $this->entityTypeManager->getStorage('flowdrop_session_message');
    if ($pipelineId !== NULL && $pipelineId !== '') {
      foreach ($sessions->getAssistantMessageIdsForExecution((string) $sessionId, $pipelineId) as $id) {
        if (trim((string) $storage->load($id)?->getContent()) === $text) {
          return [(string) $id];
        }
      }
    }
    $session = $sessions->getSession($sessionId);
    if ($session === NULL) {
      $this->logger->warning('Session @id is gone; its last answer is not kept.', ['@id' => $sessionId]);
      return [];
    }
    $message = $sessions->addAssistantMessage($session, $text, 'chat_output', array_filter([
      'source' => 'aincient_console',
      'interrupt_id' => $interruptId,
      'execution_id' => (string) $pipelineId,
    ]));
    if ($pipelineId !== NULL && $pipelineId !== '') {
      $message->setExecutionId($pipelineId);
    }
    $message->setStatus('completed');
    $message->save();
    return [(string) $message->id()];
  }

}
