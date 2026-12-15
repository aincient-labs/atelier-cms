<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval\Suite;

use Drupal\aincient_flows\Eval\AgentEvalAssertions;
use Drupal\aincient_flows\Eval\AgentEvalCase;
use Drupal\aincient_flows\Eval\AgentEvalContext;

/**
 * The Library studio sends `media_context` (the open item's token) as
 * `current_image`, and `site_context` brings the brand brief.
 */
final class ImageSuite extends BaseSuite {

  public function variables(AgentEvalCase $case, AgentEvalContext $ctx, array $draft): array {
    $vars = [];
    $current = (string) AgentEvalAssertions::expand((string) ($case->fixture['media_context'] ?? ''), $ctx->tokens);
    if (preg_match('/^media:\d+$/', $current)) {
      $vars['current_image'] = $current;
    }
    $identity = trim((string) ($case->fixture['site']['identity'] ?? ''));
    if ($identity !== '') {
      $vars['site_identity'] = $identity;
    }
    return $vars;
  }

}
