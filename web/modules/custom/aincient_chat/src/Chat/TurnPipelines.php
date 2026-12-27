<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\ConditionInterface;
use Drupal\Core\Entity\Query\QueryInterface;

/**
 * The pipelines one console turn ran in: its root and every sub-workflow run.
 *
 * A studio places the shared agent engine (DECISIONS 0463), which runs as its
 * own pipeline under the studio's (FlowDrop stamps `parent_pipeline_id` and
 * `root_pipeline_id`). So a turn is a TREE of pipelines: the studio's own run
 * holds the chat_output, the engine's run holds the tool jobs (and their widget
 * envelopes), the scratchpad, and any interrupt raised inside the loop. Every
 * reader of "what this turn did" has to look at the whole tree, or it sees only
 * the root and drops the work done below it.
 *
 * Tolerant by contract: a site without FlowDrop's pipeline entity, or an id
 * that no longer loads, answers with the id it was given.
 */
final class TurnPipelines {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The root of a (possibly nested) pipeline; itself when top-level.
   */
  public function root(?string $pipelineId): ?string {
    if ($pipelineId === NULL || $pipelineId === '' || !$this->available()) {
      return $pipelineId;
    }
    $pipeline = $this->entityTypeManager->getStorage('flowdrop_pipeline')->load($pipelineId);
    if ($pipeline === NULL || !$pipeline->hasField('root_pipeline_id')) {
      return $pipelineId;
    }
    $root = $pipeline->get('root_pipeline_id')->getString();
    return $root !== '' ? $root : $pipelineId;
  }

  /**
   * A pipeline id followed by every pipeline below it, oldest first.
   *
   * @return list<string>
   *   The tree's pipeline ids; [$pipelineId] when nothing runs below it.
   */
  public function withDescendants(string $pipelineId): array {
    if ($pipelineId === '' || !$this->available()) {
      return $pipelineId === '' ? [] : [$pipelineId];
    }
    $ids = $this->entityTypeManager->getStorage('flowdrop_pipeline')->getQuery()
      ->accessCheck(FALSE)
      ->condition('root_pipeline_id', $pipelineId)
      ->condition('id', $pipelineId, '<>')
      ->sort('id')
      ->execute();
    return array_merge([$pipelineId], array_map('strval', array_values($ids)));
  }

  /**
   * The console session a pipeline ran on, or NULL.
   */
  public function sessionId(?string $pipelineId): ?int {
    if ($pipelineId === NULL || $pipelineId === '' || !$this->available()) {
      return NULL;
    }
    $pipeline = $this->entityTypeManager->getStorage('flowdrop_pipeline')->load($pipelineId);
    $id = $pipeline !== NULL && method_exists($pipeline, 'getSessionId') ? $pipeline->getSessionId() : NULL;
    return $id !== NULL && $id !== '' ? (int) $id : NULL;
  }

  /**
   * What FlowDrop asks a person. It keeps rows of its own too, for a run that
   * waits for the one below it: those are no questions.
   */
  public const QUESTIONS = ['confirmation', 'choice', 'text', 'form', 'schema_form'];

  /**
   * The oldest question of a session that waits for an answer, or NULL.
   *
   * One raised inside the agent engine belongs to a run below the session's own
   * and does not name the session itself.
   */
  public function openCard(int $sessionId): ?object {
    return $this->waiting($sessionId, self::QUESTIONS);
  }

  /**
   * The oldest of whatever a session waits for, FlowDrop's own rows included.
   *
   * @param list<string> $types
   *   Only of these types; all by default.
   */
  public function waiting(int $sessionId, array $types = []): ?object {
    if (!$this->available() || !$this->entityTypeManager->hasDefinition('flowdrop_interrupt')) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('flowdrop_interrupt');
    $query = $storage->getQuery()->accessCheck(FALSE)->condition('status', 'pending')->condition('direction', 'outward');
    if ($types !== []) {
      $query->condition('type', $types, 'IN');
    }
    $ids = $query->condition($this->raisedBy($query, $sessionId))->sort('id')->range(0, 1)->execute();
    return $ids === [] ? NULL : $storage->load(reset($ids));
  }

  /**
   * The questions of a session, those of the runs below its own included.
   */
  public function raisedBy(QueryInterface $query, int $sessionId): ConditionInterface {
    $runs = $this->ofSession($sessionId);
    $whose = $query->orConditionGroup()->condition('session_id', $sessionId);
    return $runs === [] ? $whose : $whose->condition('pipeline_id', $runs, 'IN');
  }

  /**
   * Every run of a session, those below its own included.
   *
   * @return list<string>
   */
  public function ofSession(int $sessionId): array {
    if (!$this->available()) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $own = $storage->getQuery()->accessCheck(FALSE)->condition('session_id', $sessionId)->execute();
    $below = $own === [] ? [] : $storage->getQuery()->accessCheck(FALSE)->condition('root_pipeline_id', array_values($own), 'IN')->execute();
    return array_map('strval', array_values($own + $below));
  }

  /**
   * Whether FlowDrop's pipeline entity exists on this site.
   */
  private function available(): bool {
    return $this->entityTypeManager->hasDefinition('flowdrop_pipeline');
  }

}
