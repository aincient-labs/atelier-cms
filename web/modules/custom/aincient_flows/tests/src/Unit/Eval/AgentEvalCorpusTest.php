<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Unit\Eval;

use Drupal\aincient_flows\Eval\AgentEvalAssertions;
use Drupal\aincient_flows\Eval\AgentEvalCase;
use Drupal\aincient_flows\Eval\AgentEvalPath;
use Drupal\aincient_flows\Eval\Suite\AgentEvalSuites;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * The agent-eval corpus (`aincient:agent-eval`) is valid: every case parses,
 * uses only the known expect grammar and workflows, seeds only "Eval …"
 * items, and every suite has the coverage and cost shape it promises.
 *
 * The cases only run against real models, so a typo would surface as a
 * confusing live failure; this catches it in the gate.
 */
#[Group('aincient_flows')]
final class AgentEvalCorpusTest extends UnitTestCase {

  private function dir(): string {
    return dirname(__DIR__, 4) . '/evals/agents';
  }

  public function testEverySuiteIsRegisteredAndSizedAsPromised(): void {
    $suites = AgentEvalCase::suites($this->dir());
    $this->assertEqualsCanonicalizing(AgentEvalSuites::ids(), $suites, 'A directory without a strategy (or a strategy without cases) is a mistake.');
    // Chrome carries three tools' grammar (layout, identity, structure, menus)
    // that lives only in the tool text since the 2026-12-17 prompt audit, so
    // its smoke set covers each one: 5, not 3. Components, Checks and
    // Redirects grew to 5 for the prompt baseline (0581): each suite needs a
    // case per prompt rule, so it can show an improvement, not only a regression.
    $bounds = ['pages' => [8, 12], 'operator' => [8, 12], 'image' => [8, 10], 'chrome' => [3, 5], 'components' => [3, 5], 'audit' => [3, 5], 'redirects' => [3, 5]];
    foreach ($suites as $suite) {
      $cases = AgentEvalCase::loadSuite($this->dir(), $suite);
      $this->assertNotEmpty($cases, $suite);
      [$min, $max] = $bounds[$suite] ?? [1, 3];
      $this->assertGreaterThanOrEqual($min, count($cases), "$suite has too few cases");
      $this->assertLessThanOrEqual($max, count($cases), "$suite has too many cases");
      $this->assertInstanceOf(\Drupal\aincient_flows\Eval\Suite\AgentEvalSuiteInterface::class, AgentEvalSuites::for($suite));
    }
  }

  public function testCasesParseAndAreUnique(): void {
    $seen = [];
    foreach (AgentEvalCase::suites($this->dir()) as $suite) {
      foreach (AgentEvalCase::loadSuite($this->dir(), $suite) as $case) {
        $this->assertMatchesRegularExpression('/^\d\d-[a-z0-9-]+$/', $case->key(), "$suite file name");
        $this->assertArrayNotHasKey($suite . '/' . $case->name, $seen, 'duplicate case name');
        $seen[$suite . '/' . $case->name] = TRUE;
        $this->assertNotEmpty($case->turns);
        $this->assertTrue($case->expect !== [] || array_filter(array_column($case->turns, 'expect')) !== [], "{$case->name} asserts nothing");
      }
    }
    $this->assertGreaterThan(30, count($seen));
  }

  public function testSeedsAreEvalOnlyAndPlaceholdersResolve(): void {
    foreach (AgentEvalCase::suites($this->dir()) as $suite) {
      foreach (AgentEvalCase::loadSuite($this->dir(), $suite) as $case) {
        $names = [];
        foreach ((array) ($case->fixture['seed']['media'] ?? []) as $m) {
          $this->assertStringStartsWith('Eval', $m['name'], "{$case->name}: seeded media");
          $names[] = 'media:' . $m['name'];
        }
        foreach ((array) ($case->fixture['seed']['pages'] ?? []) as $p) {
          $this->assertStringStartsWith('Eval', $p['title'], "{$case->name}: seeded page");
          $names[] = 'page:' . $p['title'];
        }
        if (!empty($case->fixture['working_node'])) {
          $names[] = 'page:working';
        }
        $text = json_encode([$case->fixture, $case->turns, $case->expect]);
        preg_match_all('/\{((?:media|page):[^}"]+)\}/', (string) $text, $m);
        foreach ($m[1] as $placeholder) {
          $this->assertContains($placeholder, $names, "{$case->name}: {$placeholder} names no seed");
        }
        foreach ($case->turns as $turn) {
          foreach (array_keys((array) ($turn['studio_edit'] ?? [])) as $path) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)*$/', (string) $path, "{$case->name}: studio_edit path");
          }
        }
      }
    }
  }

  public function testGeneratingCasesStayWithinTheImageBudget(): void {
    $generating = 0;
    foreach (AgentEvalCase::loadSuite($this->dir(), 'image') as $case) {
      if (in_array('generate_image', (array) ($case->expect['tools'] ?? []), TRUE)) {
        $generating++;
      }
    }
    $this->assertLessThanOrEqual(4, $generating, 'Each generating case is ~$0.04 per run.');
    foreach (['pages', 'operator', 'chrome', 'components', 'audit', 'redirects', 'onboarding'] as $suite) {
      foreach (AgentEvalCase::loadSuite($this->dir(), $suite) as $case) {
        $this->assertNotContains('generate_image', (array) ($case->expect['tools'] ?? []), $suite);
      }
    }
  }

  public function testEveryRoutedToolNameIsOneThePathsAndToolsKnow(): void {
    // The tool vocabulary the cases may name: the capability slugs the
    // workflows wire, plus the widget names the stream emits.
    $known = ['preview_page', 'page_preview', 'list_pages', 'find_reference', 'studio_tour', 'search_docs', 'read_docs_page', 'read_a_docs_page', 'search_the_docs', 'propose_a_name', 'propose_component_changes',
      'generate_image', 'generate_alt_text', 'propose_media_name', 'preview_chrome', 'propose_navigation',
      'propose_component_constraint', 'run_page_audit', 'read_meta_tags', 'propose_redirects', 'read_redirects',
      'read_missing_addresses', 'onboarding', 'onboarding_panel'];
    foreach (AgentEvalCase::suites($this->dir()) as $suite) {
      foreach (AgentEvalCase::loadSuite($this->dir(), $suite) as $case) {
        $expects = array_merge([$case->expect], array_filter(array_column($case->turns, 'expect')));
        foreach ($expects as $expect) {
          $names = array_merge((array) ($expect['tools'] ?? []), (array) ($expect['tools_not'] ?? []), array_keys((array) ($expect['tool_args'] ?? [])));
          foreach ($names as $name) {
            foreach (explode('|', (string) $name) as $alt) {
              $this->assertContains(AgentEvalAssertions::norm($alt), $known, "{$case->name}: unknown tool $alt");
            }
          }
        }
      }
    }
  }

  public function testTheCms29CaseIsTwoTurnsWithAStudioEditBetween(): void {
    $case = AgentEvalCase::loadSuite($this->dir(), 'pages');
    $cms29 = array_values(array_filter($case, static fn(AgentEvalCase $c) => str_contains($c->name, 'cms29')))[0] ?? NULL;
    $this->assertNotNull($cms29);
    $this->assertCount(2, $cms29->turns);
    $this->assertArrayHasKey('studio_edit', $cms29->turns[1]);
    // The edit lands on the fixture's own array.
    $draft = AgentEvalPath::applyEdits((array) $cms29->fixture['draft'], (array) $cms29->turns[1]['studio_edit']);
    $this->assertSame('Tomas Ricen', $draft['sections'][0]['props']['quotes'][2]['author']);
  }

  public function testTheGrammarRejectsATypo(): void {
    $base = ['name' => 'x', 'workflow' => 'aincient_pages_agent', 'turns' => [['ask' => 'hi']]];
    foreach ([
      ['expect' => ['propz' => []]],
      ['expect' => ['sections' => ['firts' => 'hero']]],
      ['expect' => ['matches' => ['a' => '(unclosed']]],
      ['expect' => ['checks' => 'nofail']],
      ['workflow' => 'aincient_nope'],
      ['fixture' => ['sead' => []]],
      ['turns' => [['ask' => 'hi', 'studio_edits' => []]]],
    ] as $bad) {
      try {
        AgentEvalCase::fromArray('pages', 'x.yml', $bad + $base);
        $this->fail('accepted ' . json_encode($bad));
      }
      catch (\InvalidArgumentException) {
        $this->addToAssertionCount(1);
      }
    }
    $this->assertSame('x', AgentEvalCase::fromArray('pages', 'x.yml', Yaml::parse('{name: x, workflow: aincient_pages_agent, turns: [{ask: hi}], expect: {tools: [a]}}'))->name);
  }

}
