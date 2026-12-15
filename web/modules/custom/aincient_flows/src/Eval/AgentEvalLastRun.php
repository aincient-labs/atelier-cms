<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

use Symfony\Component\Yaml\Yaml;

/**
 * `evals/agents/<suite>/.last-run`: when the suite last ran, against which cms
 * commit and symfony/ai, with per-case pass counts and cost. The baseline a
 * later run (after the 0.15 upgrade) is diffed against, and the source of
 * `--estimate`.
 */
final class AgentEvalLastRun {

  public static function path(string $evalsDir, string $suite): string {
    return rtrim($evalsDir, '/') . '/' . $suite . '/.last-run';
  }

  /**
   * @return array<string, mixed>|null
   */
  public static function read(string $evalsDir, string $suite): ?array {
    $file = self::path($evalsDir, $suite);
    if (!is_file($file)) {
      return NULL;
    }
    $data = Yaml::parseFile($file);
    return is_array($data) ? $data : NULL;
  }

  /**
   * @param array<string, array{passes: int, runs: int, cost: float}> $perCase
   */
  public static function write(string $evalsDir, string $suite, int $runs, array $perCase, float $cost): void {
    $totalRuns = array_sum(array_column($perCase, 'runs'));
    $data = [
      'suite' => $suite,
      'timestamp' => date('c'),
      'cms_head' => self::head(),
      'symfony_ai_platform' => self::platformVersion(),
      'runs_per_case' => $runs,
      'cost_usd' => round($cost, 4),
      'cost_per_run_usd' => $totalRuns > 0 ? round($cost / $totalRuns, 4) : 0,
      'cases' => array_map(static fn(array $c): array => [
        'pass' => $c['passes'] . '/' . $c['runs'],
        'cost_usd' => round($c['cost'], 4),
      ], $perCase),
    ];
    @file_put_contents(self::path($evalsDir, $suite), Yaml::dump($data, 3, 2));
  }

  public static function head(): string {
    $hash = trim((string) @shell_exec('git -C ' . escapeshellarg(DRUPAL_ROOT . '/..') . ' rev-parse HEAD 2>/dev/null'));
    return $hash !== '' ? $hash : 'unknown';
  }

  /**
   * The installed symfony/ai platform package version (what 0.15 will change).
   */
  public static function platformVersion(): string {
    try {
      return (string) \Composer\InstalledVersions::getPrettyVersion('symfony/ai-platform');
    }
    catch (\Throwable) {
      return 'unknown';
    }
  }

}
