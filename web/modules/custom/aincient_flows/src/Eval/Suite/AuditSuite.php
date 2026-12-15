<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval\Suite;

use Drupal\aincient_flows\Eval\AgentEvalCase;
use Drupal\aincient_flows\Eval\AgentEvalContext;

/**
 * Checks: the open page is a SAVED node, so its id rides as
 * `working_node_id` and the agent can audit "this page" without asking.
 * The fixture draft is saved as a draft page titled "Eval …" for the run.
 */
final class AuditSuite extends PagesSuite {

  public function setUp(AgentEvalCase $case, AgentEvalContext $ctx, array $draft): void {
    if (empty($case->fixture['working_node'])) {
      return;
    }
    $draft['title'] = str_starts_with((string) $draft['title'], 'Eval') ? $draft['title'] : 'Eval ' . $draft['title'];
    $saved = \Drupal::service('aincient_pages.store')->saveDraft($draft);
    $nid = (int) ($saved['node_id'] ?? 0);
    if ($nid === 0) {
      throw new \RuntimeException('Could not save the fixture page for the audit case.');
    }
    $ctx->savedPages[] = $nid;
    $ctx->workingNid = $nid;
    $ctx->tokens['page:working'] = 'entity:node:' . $nid;
  }

}
