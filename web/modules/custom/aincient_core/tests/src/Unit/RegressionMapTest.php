<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\Routing\SharedDraftsRoutes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Keeps docs/regression-map.md true: every request that changes something is
 * named there, every route and test it names exists.
 *
 * @group aincient_core
 */
final class RegressionMapTest extends TestCase {

  /**
   * Lets every method in, and changes nothing.
   */
  private const NOT_AN_ACTION = [
    'aincient_core.usage' => 'shows what was spent',
    'aincient_core.usage_log' => 'shows what was spent',
    'aincient_core.usage_export_csv' => 'downloads what was spent',
    'aincient_core.usage_export_json' => 'downloads what was spent',
    'aincient_pages.landing' => 'shows an example page',
    'aincient_pages.blog' => 'shows an example page',
    'aincient_pages.showcase' => 'shows an example page',
    'aincient_pages.brand_demo' => 'shows an example page',
    'aincient_export.snapshots' => 'lists snapshots',
    'aincient_export.snapshot_file' => 'shows a page of a snapshot',
  ];

  public function testTheMapIsComplete(): void {
    $root = dirname(__DIR__, 7);
    if (!is_file("$root/docs/regression-map.md")) {
      $this->markTestSkipped('The map stays in the source repository.');
    }
    $named = $tested = [];
    foreach (file("$root/docs/regression-map.md") ?: [] as $line) {
      preg_match_all('/`([^`\s]+)`/', $line, $words);
      $named += array_fill_keys($words[1], TRUE);
      // A route counts only in a row of a table that names a test as well.
      if (str_starts_with($line, '| ') && preg_match('/`[^`]+\.(php|tsx?|sh|bats)`/', $line)) {
        $tested += array_fill_keys($words[1], TRUE);
      }
    }

    $routes = [];
    foreach (glob("$root/web/modules/{custom,studio}/*/*.routing.yml", GLOB_BRACE) ?: [] as $file) {
      foreach (Yaml::parseFile($file) ?? [] as $name => $route) {
        if (!isset($route['path'])) {
          continue;
        }
        // Without methods every one is let in: only a page that shows
        // something may do that.
        $routes[$name] = isset($route['defaults']['_form']) || array_diff((array) ($route['methods'] ?? []), ['GET', 'HEAD']) !== []
          || (!isset($route['methods']) && !str_contains($route['defaults']['_controller'] ?? '', 'ConsoleController::app'));
      }
    }
    foreach ((new SharedDraftsRoutes())->routes() as $name => $route) {
      $routes[$name] = $route->getMethods() === ['POST'] || $route->hasDefault('_form');
    }
    $missing = array_keys(array_filter($routes, static fn(bool $writes, string $name): bool => $writes && !isset($tested[$name]) && !isset(self::NOT_AN_ACTION[$name]), ARRAY_FILTER_USE_BOTH));
    $this->assertSame([], $missing, 'These change something and no test is named for them in docs/regression-map.md.');

    $files = [];
    foreach (['web/modules/custom', 'web/modules/studio', 'tests/e2e/specs', 'docker/tests'] as $dir) {
      $tree = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
        new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS),
        static fn(\SplFileInfo $f): bool => !in_array($f->getFilename(), ['node_modules', 'vendor'], TRUE),
      ));
      foreach ($tree as $file) {
        $files[$file->getFilename()] = TRUE;
      }
    }
    foreach (array_keys($named) as $name) {
      if (preg_match('/\.(php|tsx?|sh|bats)$/', $name)) {
        $this->assertArrayHasKey($name, $files, "$name is named in the map and does not exist.");
      }
      elseif (preg_match('/^aincient_\w+\.\w+$/', $name)) {
        $this->assertArrayHasKey($name, $routes, "The route $name is named in the map and does not exist.");
      }
    }
  }

}
