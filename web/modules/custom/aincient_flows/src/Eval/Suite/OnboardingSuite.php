<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval\Suite;

use Drupal\aincient_flows\Eval\AgentEvalCase;

/**
 * The wizard workflow is pinned by the console (flow `onboarding`). It only
 * renders a connect card; saving a key happens on the card's own route, which
 * a turn never calls, so provider keys and role bindings are untouched.
 */
final class OnboardingSuite extends BaseSuite {

  public function flowOverride(AgentEvalCase $case): ?string {
    return 'onboarding';
  }

}
