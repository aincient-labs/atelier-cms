<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Reads WHICH TOOLS a console turn called from the FlowDrop job trail.
 *
 * The chat stream only carries widget tools (`page_preview`, `studio_tour`),
 * so tools that return plain text (find_reference, generate_image, read_docs…)
 * are invisible on it. The Reason nodes' `tool_calls` outputs carry every
 * call the model made, with its arguments, whatever the tool returned.
 */
final class AgentEvalTrail {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The newest pipeline id; the next turn's pipelines are all above it.
   */
  public function mark(): int {
    $ids = $this->entityTypeManager->getStorage('flowdrop_pipeline')->getQuery()
      ->accessCheck(FALSE)->sort('id', 'DESC')->range(0, 1)->execute();
    return $ids === [] ? 0 : (int) max($ids);
  }

  /**
   * Tool calls made in the pipelines of one session since a mark.
   *
   * @return list<array{name: string, args: array<string, mixed>, result: string}>
   */
  public function toolCalls(int $sessionId, int $mark): array {
    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('id', $mark, '>')->sort('id')->execute();
    $roots = [];
    foreach ($storage->loadMultiple($ids) as $pipeline) {
      if ((int) ($pipeline->get('parent_pipeline_id')->value ?? 0) !== 0) {
        continue;
      }
      $ctx = json_decode((string) ($pipeline->get('execution_context')->value ?? ''), TRUE) ?: [];
      if ((int) ($ctx['session']['session_id'] ?? $ctx['playground']['session_id'] ?? 0) === $sessionId) {
        $roots[] = (int) $pipeline->id();
      }
    }
    if ($roots === []) {
      return [];
    }
    $all = $roots;
    foreach ($storage->getQuery()->accessCheck(FALSE)->condition('root_pipeline_id', $roots, 'IN')->sort('id')->execute() as $id) {
      $all[] = (int) $id;
    }
    $calls = [];
    $results = [];
    foreach ($storage->loadMultiple(array_values(array_unique($all))) as $pipeline) {
      foreach ($pipeline->getJobs() as $job) {
        $out = $job->getOutputData();
        if (!is_array($out)) {
          continue;
        }
        foreach ((array) ($out['tool_calls'] ?? []) as $call) {
          if (is_array($call) && is_string($call['name'] ?? NULL) && $call['name'] !== '') {
            $key = (string) ($call['tool_call_id'] ?? $call['id'] ?? ('n' . count($calls)));
            $calls[$key] = ['name' => $call['name'], 'args' => is_array($call['args'] ?? NULL) ? $call['args'] : [], 'result' => ''];
          }
        }
        foreach ((array) ($out['tool_results'] ?? $out['tool_messages'] ?? []) as $row) {
          if (is_array($row) && isset($row['tool_call_id']) && is_string($row['content'] ?? NULL)) {
            $results[(string) $row['tool_call_id']] = mb_substr($row['content'], 0, 400);
          }
        }
      }
    }
    foreach ($calls as $key => &$call) {
      $call['result'] = $results[$key] ?? '';
    }
    return array_values($calls);
  }

}
