<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandResult;
use Drupal\aincient_flows\Eval\PromptEvalAssertions;
use Drupal\aincient_flows\Eval\PromptEvalCase;
use Drupal\Core\Extension\ModuleExtensionList;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * `drush aincient:prompt-eval <suite>` — the prompts that live in PHP (0581).
 *
 * `agent-eval` drives workflows; the docs answer verifier and the thread namer
 * are single model calls inside `aincient_chat`, so this runs them directly:
 * one call per case, graded by {@see PromptEvalAssertions}. Real model calls,
 * not part of phpunit-parallel. Run after a change to either prompt or to the
 * role model they use (verifier: reasoning, namer: fast).
 */
final class PromptEvalCommands extends DrushCommands {

  /** Suite => the aincient_chat service it calls. */
  private const SERVICES = [
    'verifier' => 'aincient_chat.docs_answer_verifier',
    'namer' => 'aincient_chat.thread_namer',
  ];

  public function __construct(
    private readonly ContainerInterface $container,
    private readonly ModuleExtensionList $moduleList,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container, $container->get('extension.list.module'));
  }

  /**
   * Run a prompt-eval suite (real model calls).
   */
  #[CLI\Command(name: 'aincient:prompt-eval')]
  #[CLI\Argument(name: 'suite', description: 'verifier or namer.')]
  #[CLI\Argument(name: 'case', description: 'One case name (file stem) to run. Omit to run the whole suite.')]
  #[CLI\Option(name: 'runs', description: 'Runs per case; a case passes only if every run passes (default 1).')]
  #[CLI\Option(name: 'json', description: 'Write every run (input, output, failures, cost) to this file.')]
  #[CLI\Option(name: 'cases-dir', description: 'Directory holding <suite>/ case folders (default: aincient_flows/evals/prompts).')]
  #[CLI\Usage(name: 'ddev drush aincient:prompt-eval verifier --runs=3', description: 'The verifier suite, three runs each.')]
  public function promptEval(
    string $suite,
    string $case = '',
    array $options = ['runs' => 1, 'json' => '', 'cases-dir' => ''],
  ): CommandResult {
    if (!isset(PromptEvalCase::SUITES[$suite])) {
      $this->logger()->error(dt('Unknown suite @s (verifier, namer).', ['@s' => $suite]));
      return CommandResult::exitCode(self::EXIT_FAILURE);
    }
    $dir = (string) ($options['cases-dir'] ?: $this->moduleList->getPath('aincient_flows') . '/evals/prompts');
    $cases = PromptEvalCase::loadSuite($dir, $suite);
    if ($case !== '') {
      $cases = array_values(array_filter($cases, static fn(PromptEvalCase $c) => $c->name === $case || basename($c->file, '.yml') === $case));
    }
    if ($cases === []) {
      $this->logger()->error(dt('No case found in @dir/@suite.', ['@dir' => $dir, '@suite' => $suite]));
      return CommandResult::exitCode(self::EXIT_FAILURE);
    }
    foreach ([self::SERVICES[$suite], 'aincient_core.usage_query'] as $sid) {
      if (!$this->container->has($sid)) {
        $this->logger()->error("Service $sid is missing — is aincient_chat enabled?");
        return CommandResult::exitCode(self::EXIT_FAILURE);
      }
    }
    $service = $this->container->get(self::SERVICES[$suite]);
    $usage = $this->container->get('aincient_core.usage_query');
    // Usage rows carry REQUEST time (one stamp per drush process), so a run's
    // cost is the difference of two totals over the same window.
    $since = min(time(), (int) \Drupal::time()->getRequestTime()) - 5;

    $runs = max(1, (int) $options['runs']);
    $casePasses = 0;
    $cost = 0.0;
    $dump = [];
    foreach ($cases as $c) {
      $this->io()->writeln(sprintf('<comment>▶ %s</comment>', $c->name));
      $allPass = TRUE;
      for ($i = 1; $i <= $runs; $i++) {
        $before = $usage->totals($since)['spend'];
        $started = microtime(TRUE);
        try {
          $observed = $suite === 'namer'
            ? ['title' => $service->title($c->input['user'], $c->input['assistant'])]
            : $service->verify($c->input['answer'], [$c->input['evidence']], array_filter([$c->input['tools']]));
          $failed = PromptEvalAssertions::failures($suite, $c->expect, $c->input, $observed);
        }
        catch (\Throwable $e) {
          $observed = [];
          $failed = ['ERROR ' . get_class($e) . ': ' . $e->getMessage()];
        }
        $after = $usage->totals($since)['spend'];
        $spent = $before === NULL || $after === NULL ? NULL : round($after - $before, 4);
        $cost += (float) $spent;
        $pass = $failed === [];
        $allPass = $allPass && $pass;
        $this->io()->writeln(sprintf('   run %d: %s · %s · $%s · %ss',
          $i,
          $pass ? '<info>PASS</info>' : '<error>FAIL</error>',
          $suite === 'namer' ? var_export($observed['title'] ?? NULL, TRUE) : ($observed['status'] ?? '?'),
          $spent ?? '?',
          round(microtime(TRUE) - $started, 1),
        ));
        foreach ($failed as $f) {
          $this->io()->writeln('     ✗ ' . $f);
        }
        $dump[] = ['case' => $c->name, 'run' => $i, 'pass' => $pass, 'failures' => $failed, 'observed' => $observed, 'cost_usd' => $spent];
      }
      $casePasses += $allPass ? 1 : 0;
    }

    $this->io()->writeln('');
    $this->io()->writeln(sprintf('%s: cases %d/%d clean · %d run(s) each · ≈ $%.4f', $suite, $casePasses, count($cases), $runs, $cost));
    if ($options['json']) {
      file_put_contents((string) $options['json'], json_encode(['suite' => $suite, 'runs' => $runs, 'cost_usd' => round($cost, 4), 'results' => $dump], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    return CommandResult::exitCode($casePasses === count($cases) ? self::EXIT_SUCCESS : self::EXIT_FAILURE);
  }

}
