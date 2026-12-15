<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandResult;
use Drupal\aincient_flows\Eval\AdapterSmoke;
use Drupal\aincient_flows\Eval\AgentEvalCase;
use Drupal\aincient_flows\Eval\AgentEvalLastRun;
use Drupal\aincient_flows\Eval\AgentEvalRunner;
use Drupal\Core\Extension\ModuleExtensionList;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * `drush aincient:agent-eval <suite> [case]` and `aincient:adapter-smoke`.
 *
 * Real console turns against an agent workflow, graded on OUTCOMES (saved page
 * schema, tools called, Checks, media created). Real model calls — not part of
 * phpunit-parallel. Baseline before a symfony/ai bump, re-run after, case by case.
 */
final class AgentEvalCommands extends DrushCommands {

  public function __construct(
    private readonly AgentEvalRunner $runner,
    private readonly AdapterSmoke $smoke,
    private readonly ModuleExtensionList $moduleList,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('aincient_flows.agent_eval_runner'),
      $container->get('aincient_flows.adapter_smoke'),
      $container->get('extension.list.module'),
    );
  }

  /**
   * Run an agent-eval suite (real model calls).
   */
  #[CLI\Command(name: 'aincient:agent-eval', aliases: ['aae'])]
  #[CLI\Argument(name: 'suite', description: 'pages, operator, image, chrome, components, audit, redirects or onboarding.')]
  #[CLI\Argument(name: 'case', description: 'One case (file stem, e.g. 05-remove-a-section). Omit for the whole suite.')]
  #[CLI\Option(name: 'runs', description: 'Runs per case (default 1). A case passes N/runs.')]
  #[CLI\Option(name: 'json', description: 'Write every run\'s observations (ops, tools, reply, failures) to this path.')]
  #[CLI\Option(name: 'estimate', description: 'Print cases x runs x turns and a cost estimate; call no model.')]
  #[CLI\Option(name: 'evals-dir', description: 'Directory holding the suites (default: aincient_flows/evals/agents).')]
  #[CLI\Usage(name: 'ddev drush aincient:agent-eval pages --runs=3 --json=/tmp/pages.json', description: 'Baseline the pages suite.')]
  public function agentEval(
    string $suite,
    string $case = '',
    array $options = ['runs' => 1, 'json' => '', 'estimate' => FALSE, 'evals-dir' => ''],
  ): CommandResult {
    $dir = (string) ($options['evals-dir'] ?: $this->moduleList->getPath('aincient_flows') . '/evals/agents');
    try {
      $cases = AgentEvalCase::loadSuite($dir, $suite);
    }
    catch (\Throwable $e) {
      $this->logger()->error($e->getMessage());
      return CommandResult::exitCode(self::EXIT_FAILURE);
    }
    $all = $cases;
    if ($case !== '') {
      $cases = array_values(array_filter($cases, static fn(AgentEvalCase $c) => $c->key() === $case || $c->name === $case));
    }
    if ($cases === []) {
      $this->logger()->error(dt('No case found for @suite @case in @dir.', ['@suite' => $suite, '@case' => $case, '@dir' => $dir]));
      return CommandResult::exitCode(self::EXIT_FAILURE);
    }
    $runs = max(1, (int) $options['runs']);

    if ($options['estimate']) {
      return $this->estimate($dir, $suite, $cases, $runs);
    }
    $blocked = $this->runner->preflight($cases[0]);
    if ($blocked !== NULL) {
      $this->logger()->error($blocked);
      return CommandResult::exitCode(self::EXIT_FAILURE);
    }

    $perCase = [];
    $rows = [];
    $dump = [];
    $total = 0.0;
    foreach ($cases as $c) {
      $perCase[$c->key()] = ['passes' => 0, 'runs' => 0, 'cost' => 0.0];
      $failures = [];
      $seconds = 0.0;
      for ($i = 1; $i <= $runs; $i++) {
        $this->io()->writeln(sprintf('<comment>> %s %s</comment> run %d/%d', $suite, $c->key(), $i, $runs));
        $o = $this->runner->run($c);
        $perCase[$c->key()]['runs']++;
        $perCase[$c->key()]['passes'] += $o['pass'] ? 1 : 0;
        $perCase[$c->key()]['cost'] += (float) ($o['cost_usd'] ?? 0);
        $seconds += (float) $o['seconds'];
        foreach ($o['failures'] as $f) {
          $failures[] = $f;
          $this->io()->writeln('     x ' . $f);
        }
        $dump[] = $o;
      }
      $total += $perCase[$c->key()]['cost'];
      $rows[] = [
        $c->key(),
        $perCase[$c->key()]['passes'] . '/' . $perCase[$c->key()]['runs'],
        '$' . number_format($perCase[$c->key()]['cost'], 3),
        round($seconds) . 's',
        $failures === [] ? '' : mb_substr(implode(' | ', array_unique($failures)), 0, 140),
      ];
    }
    $this->io()->writeln('');
    $this->io()->table(['case', 'pass', 'cost', 'time', 'failures'], $rows);
    $passed = count(array_filter($perCase, static fn(array $c) => $c['passes'] === $c['runs']));
    $this->io()->writeln(sprintf('%s: %d/%d cases clean · total cost $%.3f', $suite, $passed, count($cases), $total));

    if ($case === '' && count($cases) === count($all)) {
      AgentEvalLastRun::write($dir, $suite, $runs, $perCase, $total);
    }
    if ((string) $options['json'] !== '') {
      file_put_contents((string) $options['json'], json_encode([
        'suite' => $suite,
        'cms_head' => AgentEvalLastRun::head(),
        'symfony_ai_platform' => AgentEvalLastRun::platformVersion(),
        'timestamp' => date('c'),
        'runs' => $dump,
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
      $this->io()->writeln('wrote ' . $options['json']);
    }
    return CommandResult::exitCode($passed === count($cases) ? self::EXIT_SUCCESS : self::EXIT_FAILURE);
  }

  /**
   * @param list<AgentEvalCase> $cases
   */
  private function estimate(string $dir, string $suite, array $cases, int $runs): CommandResult {
    $turns = array_sum(array_map(static fn(AgentEvalCase $c) => count($c->turns), $cases));
    $this->io()->writeln(sprintf('%s: %d cases x %d runs, %d turns per pass = %d turns', $suite, count($cases), $runs, $turns, $turns * $runs));
    $last = AgentEvalLastRun::read($dir, $suite);
    if ($last === NULL) {
      $this->io()->writeln('No .last-run yet: no cost estimate (run the suite once).');
      return CommandResult::exitCode(self::EXIT_SUCCESS);
    }
    $perCase = (array) ($last['cases'] ?? []);
    $estimate = 0.0;
    $known = (float) ($last['cost_per_run_usd'] ?? 0);
    foreach ($cases as $c) {
      $estimate += (float) ($perCase[$c->key()]['cost_usd'] ?? $known) * $runs;
    }
    $this->io()->writeln(sprintf('Estimate from the last run (%s, platform %s): about $%.2f.', $last['timestamp'] ?? '?', $last['symfony_ai_platform'] ?? '?', $estimate));
    return CommandResult::exitCode(self::EXIT_SUCCESS);
  }

  /**
   * Smoke every connected adapter: chat, tool call, streaming (+ one image).
   */
  #[CLI\Command(name: 'aincient:adapter-smoke', aliases: ['aas'])]
  #[CLI\Option(name: 'provider', description: 'Only this provider id.')]
  #[CLI\Option(name: 'json', description: 'Write the results to this path.')]
  #[CLI\Usage(name: 'ddev drush aincient:adapter-smoke --provider=anthropic', description: 'One adapter.')]
  public function adapterSmoke(array $options = ['provider' => '', 'json' => '']): CommandResult {
    $results = $this->smoke->run((string) $options['provider']);
    $rows = [];
    $ok = TRUE;
    $cost = 0.0;
    foreach ($results as $r) {
      $rows[] = [$r['provider'], $r['model'], $r['chat'], $r['tool'], $r['stream'], $r['image'], $r['cost'] === NULL ? '' : '$' . number_format($r['cost'], 4)];
      $cost += (float) ($r['cost'] ?? 0);
      foreach (['chat', 'tool', 'stream', 'image'] as $k) {
        if (str_starts_with($r[$k], 'FAIL')) {
          $ok = FALSE;
        }
      }
    }
    $this->io()->table(['provider', 'model', 'chat', 'tool call', 'stream', 'image', 'cost'], $rows);
    $this->io()->writeln(sprintf('Total cost $%.4f', $cost));
    if ((string) $options['json'] !== '') {
      file_put_contents((string) $options['json'], json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    return CommandResult::exitCode($ok ? self::EXIT_SUCCESS : self::EXIT_FAILURE);
  }

}
