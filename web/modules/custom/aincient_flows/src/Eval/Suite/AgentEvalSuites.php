<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval\Suite;

/**
 * Suite name => strategy. A new suite is one directory under evals/agents/
 * and, if it needs its own setup, one class registered here.
 */
final class AgentEvalSuites {

  /** Suites that are full coverage; the rest are smoke (2–3 cases). */
  public const FULL = ['pages', 'operator', 'image'];

  public static function for(string $suite): AgentEvalSuiteInterface {
    return match ($suite) {
      'pages' => new PagesSuite('pages'),
      'audit' => new AuditSuite('audit'),
      'image' => new ImageSuite('image'),
      'chrome' => new ChromeSuite('chrome'),
      'onboarding' => new OnboardingSuite('onboarding'),
      'operator', 'components', 'redirects' => new BaseSuite($suite),
      default => throw new \InvalidArgumentException("No agent-eval suite \"$suite\"."),
    };
  }

  /**
   * @return list<string>
   */
  public static function ids(): array {
    return ['pages', 'operator', 'image', 'chrome', 'components', 'audit', 'redirects', 'onboarding'];
  }

}
