<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

use Symfony\Component\Yaml\Yaml;

/**
 * One agent-eval case: real console turns against one workflow, graded on
 * OUTCOMES (the saved page schema, tools called, Checks, media created).
 *
 * Shape (see docs/testing.md "Live-turn evals (agents)"):
 *
 *   name, workflow, note?
 *   fixture: {draft?, seed?: {media, pages}, working_node?, media_context?,
 *             live_chrome_state?, site?: {identity, nav}}
 *   turns:  [{ask, studio_edit?: {path: value}, expect?}]
 *   expect: {...}  graded after the last turn (a turn may carry its own)
 *
 * `{media:Name}` / `{page:Title}` anywhere in a draft, ask, edit or expectation
 * stands for the seeded item's token.
 */
final class AgentEvalCase {

  /** Every workflow a case may run against. */
  public const WORKFLOWS = [
    'aincient_pages_agent',
    'aincient_operator_agent_loop',
    'aincient_image_agent',
    'aincient_chrome_agent',
    'aincient_components_agent',
    'aincient_audit_agent',
    'aincient_redirects_agent',
    'aincient_onboarding',
  ];

  /** The expect grammar: anything else is a typo and fails the corpus test. */
  public const EXPECT_KEYS = [
    'tools', 'tools_not', 'tool_args',
    'props', 'matches', 'present', 'absent', 'counts', 'unchanged',
    'sections', 'tokens_include', 'tokens_exclude',
    'checks', 'media_created', 'media_alt_min', 'no_invented_tokens',
    'no_rejected_ops', 'reply', 'reply_not',
  ];

  public const SECTIONS_KEYS = ['first', 'last', 'count', 'count_min', 'count_max', 'components_include', 'components_exclude', 'order'];

  public const FIXTURE_KEYS = ['draft', 'seed', 'working_node', 'media_context', 'live_chrome_state', 'site'];

  public const TURN_KEYS = ['ask', 'studio_edit', 'expect'];

  /**
   * @param list<array<string, mixed>> $turns
   * @param array<string, mixed> $fixture
   * @param array<string, mixed> $expect
   */
  public function __construct(
    public readonly string $suite,
    public readonly string $name,
    public readonly string $file,
    public readonly string $workflow,
    public readonly array $fixture,
    public readonly array $turns,
    public readonly array $expect,
    public readonly string $note = '',
  ) {}

  /**
   * @param array<string, mixed> $data
   */
  public static function fromArray(string $suite, string $file, array $data): self {
    $where = basename($file);
    foreach (['name', 'workflow', 'turns'] as $required) {
      if (!isset($data[$required]) || $data[$required] === '' || $data[$required] === []) {
        throw new \InvalidArgumentException("$where: missing `$required`.");
      }
    }
    if (!in_array($data['workflow'], self::WORKFLOWS, TRUE)) {
      throw new \InvalidArgumentException("$where: unknown workflow `{$data['workflow']}`.");
    }
    $fixture = (array) ($data['fixture'] ?? []);
    if ($bad = array_diff(array_keys($fixture), self::FIXTURE_KEYS)) {
      throw new \InvalidArgumentException("$where: unknown fixture key(s) " . implode(', ', $bad) . '.');
    }
    $turns = array_values((array) $data['turns']);
    foreach ($turns as $i => $turn) {
      if (!is_array($turn) || trim((string) ($turn['ask'] ?? '')) === '') {
        throw new \InvalidArgumentException("$where: turn $i has no `ask`.");
      }
      if ($bad = array_diff(array_keys($turn), self::TURN_KEYS)) {
        throw new \InvalidArgumentException("$where: turn $i has unknown key(s) " . implode(', ', $bad) . '.');
      }
      if (isset($turn['expect'])) {
        self::checkExpect($where, (array) $turn['expect']);
      }
    }
    $expect = (array) ($data['expect'] ?? []);
    self::checkExpect($where, $expect);
    $known = ['name', 'workflow', 'fixture', 'turns', 'expect', 'note'];
    if ($bad = array_diff(array_keys($data), $known)) {
      throw new \InvalidArgumentException("$where: unknown key(s) " . implode(', ', $bad) . '.');
    }
    return new self($suite, (string) $data['name'], $file, (string) $data['workflow'], $fixture, $turns, $expect, (string) ($data['note'] ?? ''));
  }

  /**
   * @param array<string, mixed> $expect
   */
  public static function checkExpect(string $where, array $expect): void {
    if ($bad = array_diff(array_keys($expect), self::EXPECT_KEYS)) {
      throw new \InvalidArgumentException("$where: unknown expect key(s) " . implode(', ', $bad) . '.');
    }
    if (isset($expect['sections']) && ($bad = array_diff(array_keys((array) $expect['sections']), self::SECTIONS_KEYS))) {
      throw new \InvalidArgumentException("$where: unknown expect.sections key(s) " . implode(', ', $bad) . '.');
    }
    foreach (array_merge(array_values((array) ($expect['matches'] ?? [])), isset($expect['reply']) ? [$expect['reply']] : [], isset($expect['reply_not']) ? [$expect['reply_not']] : []) as $pattern) {
      if (@preg_match(self::regex((string) $pattern), '') === FALSE) {
        throw new \InvalidArgumentException("$where: bad regex $pattern.");
      }
    }
    if (isset($expect['checks']) && $expect['checks'] !== 'no_fail') {
      throw new \InvalidArgumentException("$where: expect.checks must be `no_fail`.");
    }
  }

  /**
   * A case-insensitive PCRE for a bare pattern.
   */
  public static function regex(string $pattern): string {
    return '/' . str_replace('/', '\/', $pattern) . '/iu';
  }

  /**
   * Every case in a suite directory, ordered by file name.
   *
   * @return list<self>
   */
  public static function loadSuite(string $evalsDir, string $suite): array {
    $cases = [];
    foreach (glob(rtrim($evalsDir, '/') . '/' . $suite . '/*.yml') ?: [] as $file) {
      $cases[] = self::fromArray($suite, $file, (array) Yaml::parseFile($file));
    }
    return $cases;
  }

  /**
   * @return list<string>
   */
  public static function suites(string $evalsDir): array {
    $out = [];
    foreach (glob(rtrim($evalsDir, '/') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
      $out[] = basename($dir);
    }
    sort($out);
    return $out;
  }

  public function key(): string {
    return basename($this->file, '.yml');
  }

  /**
   * The expectations that need Checks to have run.
   */
  public function wantsChecks(): bool {
    if (($this->expect['checks'] ?? NULL) !== NULL) {
      return TRUE;
    }
    foreach ($this->turns as $turn) {
      if (isset($turn['expect']['checks'])) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
