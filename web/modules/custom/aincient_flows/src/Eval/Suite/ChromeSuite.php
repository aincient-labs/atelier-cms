<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval\Suite;

use Drupal\aincient_flows\Eval\AgentEvalAssertions;
use Drupal\aincient_flows\Eval\AgentEvalCase;
use Drupal\aincient_flows\Eval\AgentEvalContext;

/**
 * The Navigation & Pages studio sends `chrome_context`, which the controller
 * compacts into `live_chrome_state` lines. The case carries those lines.
 */
final class ChromeSuite extends BaseSuite {

  public function variables(AgentEvalCase $case, AgentEvalContext $ctx, array $draft): array {
    $state = (string) AgentEvalAssertions::expand((string) ($case->fixture['live_chrome_state'] ?? ''), $ctx->tokens);
    return $state === '' ? [] : ['live_chrome_state' => $state];
  }

}
