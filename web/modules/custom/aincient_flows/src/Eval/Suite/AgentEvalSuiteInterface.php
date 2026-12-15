<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval\Suite;

use Drupal\aincient_flows\Eval\AgentEvalCase;
use Drupal\aincient_flows\Eval\AgentEvalContext;

/**
 * One suite's setup, turn inputs and teardown, so the runner has no
 * per-workflow if-chain. A suite = a directory under evals/agents/.
 */
interface AgentEvalSuiteInterface {

  public function id(): string;

  /**
   * Extra setup after the fixture's media/pages are seeded.
   */
  public function setUp(AgentEvalCase $case, AgentEvalContext $ctx, array $draft): void;

  /**
   * The draft the first turn starts from (placeholders already expanded).
   *
   * @return array<string, mixed>
   */
  public function initialDraft(AgentEvalCase $case, AgentEvalContext $ctx): array;

  /**
   * The `variables` the studio would send with this turn.
   *
   * @return array<string, mixed>
   */
  public function variables(AgentEvalCase $case, AgentEvalContext $ctx, array $draft): array;

  /**
   * Fold a turn's `page_preview` ops into the draft, as the studio would.
   *
   * @return array{schema: array<string, mixed>, rejected: list<array<string, mixed>>}
   */
  public function advance(array $draft, array $ops): array;

  /**
   * The flow override the console passes (`onboarding`), or NULL.
   */
  public function flowOverride(AgentEvalCase $case): ?string;

  public function tearDown(AgentEvalContext $ctx): void;

}
