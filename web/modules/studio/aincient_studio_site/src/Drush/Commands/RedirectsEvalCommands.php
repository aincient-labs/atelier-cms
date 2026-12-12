<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_site\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandResult;
use Drupal\aincient_studio_site\Eval\RedirectsEvalRunner;
use Drupal\Core\Extension\ModuleExtensionList;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * `drush aincient:redirects-eval` — does the Redirects agent propose the right
 * card and write nothing? Real model calls; not part of phpunit. Run after any
 * change to the agent's prompt or tools.
 */
final class RedirectsEvalCommands extends DrushCommands {

  public function __construct(
    private readonly RedirectsEvalRunner $runner,
    private readonly ModuleExtensionList $moduleList,
  ) {
    parent::__construct();
  }

  public static function create(ContainerInterface $container): self {
    return new self($container->get('aincient_studio_site.redirects_eval_runner'), $container->get('extension.list.module'));
  }

  /**
   * Run the Redirects agent eval corpus (real model calls).
   */
  #[CLI\Command(name: 'aincient:redirects-eval')]
  #[CLI\Argument(name: 'case', description: 'One case name to run. Omit for all.')]
  #[CLI\Option(name: 'runs', description: 'Runs per case; a case passes only if every run passes (default 1).')]
  #[CLI\Usage(name: 'ddev drush aincient:redirects-eval --runs=3', description: 'Every case, three runs each.')]
  public function redirectsEval(string $case = '', array $options = ['runs' => 1]): CommandResult {
    $cases = RedirectsEvalRunner::loadCases($this->moduleList->getPath('aincient_studio_site') . '/evals/redirects');
    if ($case !== '') {
      $cases = array_values(array_filter($cases, static fn(array $c) => $c['name'] === $case));
    }
    if ($cases === [] || ($blocked = $this->runner->preflight()) !== NULL) {
      $this->logger()->error($blocked ?? 'No case found.');
      return CommandResult::exitCode(self::EXIT_FAILURE);
    }
    $runs = max(1, (int) $options['runs']);
    [$casePasses, $runTotal, $runPasses, $cost] = [0, 0, 0, 0.0];
    foreach ($cases as $c) {
      $this->io()->writeln(sprintf('<comment>▶ %s</comment> — %s', $c['name'], $c['ask']));
      $all = TRUE;
      for ($i = 1; $i <= $runs; $i++) {
        $runTotal++;
        try {
          $o = $this->runner->run($c);
          $failed = RedirectsEvalRunner::failures($c, $o);
        }
        catch (\Throwable $e) {
          $o = ['proposed' => [], 'tools' => [], 'cost_usd' => NULL, 'seconds' => 0, 'answer' => ''];
          $failed = ['ERROR ' . get_class($e) . ': ' . $e->getMessage()];
        }
        $pass = $failed === [];
        $runPasses += $pass ? 1 : 0;
        $all = $all && $pass;
        $cost += (float) ($o['cost_usd'] ?? 0);
        $this->io()->writeln(sprintf('   run %d: %s · %d proposed · $%s · %ss', $i, $pass ? '<info>PASS</info>' : '<error>FAIL</error>', count($o['proposed']), $o['cost_usd'] ?? '?', $o['seconds']));
        foreach ($o['proposed'] as $row) {
          $this->io()->writeln(sprintf('     · %s %s → %s%s', $row['action'] ?? '?', $row['from'] ?? '', ($row['page'] ?? NULL) ? 'page ' . $row['page'] : ($row['to'] ?? ''), isset($row['error']) ? ' [refused: ' . $row['error'] . ']' : ''));
        }
        foreach ($failed as $f) {
          $this->io()->writeln('     ✗ ' . $f);
        }
        if (!$pass && $o['answer'] !== '') {
          $this->io()->writeln('     reply: ' . mb_substr(trim($o['answer']), 0, 300));
        }
      }
      $casePasses += $all ? 1 : 0;
    }
    $this->io()->writeln(sprintf('%d/%d cases, %d/%d runs pass · $%.4f', $casePasses, count($cases), $runPasses, $runTotal, $cost));
    return CommandResult::exitCode($casePasses === count($cases) ? self::EXIT_SUCCESS : self::EXIT_FAILURE);
  }

}
