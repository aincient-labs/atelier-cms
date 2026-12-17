<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_content\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandResult;
use Drupal\aincient_studio_content\Eval\PagesEvalRunner;
use Drupal\Core\Extension\ModuleExtensionList;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * `drush aincient:pages-eval` — does the pages agent pick real images and
 * pages, and never invent a token (0563 m8)? Real model calls; not part of
 * phpunit. Run after any change to the pages agent's prompt or reference tools.
 */
final class PagesEvalCommands extends DrushCommands {

  public function __construct(
    private readonly PagesEvalRunner $runner,
    private readonly ModuleExtensionList $moduleList,
  ) {
    parent::__construct();
  }

  public static function create(ContainerInterface $container): self {
    return new self(
      new PagesEvalRunner($container->get('entity_type.manager'), $container->get('account_switcher'), $container->get('file_system')),
      $container->get('extension.list.module'),
    );
  }

  /**
   * Run the pages agent's reference eval corpus (real model calls).
   */
  #[CLI\Command(name: 'aincient:pages-eval')]
  #[CLI\Argument(name: 'case', description: 'One case name to run. Omit for all.')]
  #[CLI\Option(name: 'runs', description: 'Runs per case; a case passes only if every run passes (default 1).')]
  #[CLI\Usage(name: 'ddev drush aincient:pages-eval --runs=3', description: 'Every case, three runs each.')]
  public function pagesEval(string $case = '', array $options = ['runs' => 1]): CommandResult {
    $cases = PagesEvalRunner::loadCases($this->moduleList->getPath('aincient_studio_content') . '/evals/pages');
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
          $failed = PagesEvalRunner::failures($c, $o);
        }
        catch (\Throwable $e) {
          $o = ['props' => [], 'tools' => [], 'warnings' => [], 'cost_usd' => NULL, 'seconds' => 0, 'answer' => ''];
          $failed = ['ERROR ' . get_class($e) . ': ' . $e->getMessage()];
        }
        $pass = $failed === [];
        $runPasses += $pass ? 1 : 0;
        $all = $all && $pass;
        $cost += (float) ($o['cost_usd'] ?? 0);
        $this->io()->writeln(sprintf('   run %d: %s · tools %s · $%s · %ss', $i, $pass ? '<info>PASS</info>' : '<error>FAIL</error>', implode(', ', $o['tools']) ?: 'none', $o['cost_usd'] ?? '?', $o['seconds']));
        $this->io()->writeln('     props: ' . json_encode($o['props'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        foreach ((array) ($o['calls'] ?? []) as $call) {
          $this->io()->writeln(sprintf('     → %s %s', $call['name'], json_encode($call['args'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        }
        foreach ($o['warnings'] as $w) {
          $this->io()->writeln('     ⚠ ' . $w);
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
