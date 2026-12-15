<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval\Suite;

use Drupal\aincient_flows\Eval\AgentEvalAssertions;
use Drupal\aincient_flows\Eval\AgentEvalCase;
use Drupal\aincient_flows\Eval\AgentEvalContext;

/**
 * A suite whose agent needs nothing but the conversation (operator,
 * components, redirects, onboarding). Subclasses override only what differs.
 */
class BaseSuite implements AgentEvalSuiteInterface {

  public function __construct(private readonly string $id) {}

  public function id(): string {
    return $this->id;
  }

  public function setUp(AgentEvalCase $case, AgentEvalContext $ctx, array $draft): void {}

  public function initialDraft(AgentEvalCase $case, AgentEvalContext $ctx): array {
    $draft = (array) ($case->fixture['draft'] ?? []);
    return (array) AgentEvalAssertions::expand($draft, $ctx->tokens);
  }

  public function variables(AgentEvalCase $case, AgentEvalContext $ctx, array $draft): array {
    return [];
  }

  public function advance(array $draft, array $ops): array {
    return ['schema' => $draft, 'rejected' => []];
  }

  public function flowOverride(AgentEvalCase $case): ?string {
    return NULL;
  }

  public function tearDown(AgentEvalContext $ctx): void {}

}
