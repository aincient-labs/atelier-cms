<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

use Symfony\Component\Yaml\Yaml;

/**
 * One case of `drush aincient:prompt-eval <suite>` (0581).
 *
 * For prompts that live in PHP, not in a workflow, so `agent-eval` cannot
 * reach them: one model call per case, input in, graded output out.
 * Cases are YAML under `aincient_flows/evals/prompts/<suite>/NN-name.yml`:
 *
 * - `verifier` ({@see \Drupal\aincient_chat\Chat\DocsAnswerVerifier}):
 *   `evidence` (the docs text a turn retrieved) + `answer` (the draft reply),
 *   and `tools` (what the turn's other tools returned) where it has any.
 * - `namer` ({@see \Drupal\aincient_chat\Chat\ThreadNamer}): `user` (the first
 *   message) + `assistant` (the first reply).
 *
 * `expect` grammar → {@see PromptEvalAssertions}.
 */
final class PromptEvalCase {

  /** Suite => the input keys every case of it carries. */
  public const SUITES = [
    'verifier' => ['evidence', 'answer'],
    'namer' => ['user', 'assistant'],
  ];

  /** Suite => input keys a case may leave out. */
  private const OPTIONAL = ['verifier' => ['tools']];

  /**
   * @param array<string, string> $input
   * @param array<string, mixed> $expect
   */
  public function __construct(
    public readonly string $suite,
    public readonly string $name,
    public readonly string $file,
    public readonly array $input,
    public readonly array $expect,
  ) {}

  /**
   * Parse one case file; throws on anything the grammar does not know.
   */
  public static function fromFile(string $suite, string $file): self {
    if (!isset(self::SUITES[$suite])) {
      throw new \InvalidArgumentException("Unknown prompt-eval suite '$suite'.");
    }
    $raw = Yaml::parseFile($file);
    $where = basename($file);
    if (!is_array($raw)) {
      throw new \InvalidArgumentException("$where: not a YAML map.");
    }
    $name = trim((string) ($raw['name'] ?? ''));
    if ($name === '') {
      throw new \InvalidArgumentException("$where: name is required.");
    }
    $optional = self::OPTIONAL[$suite] ?? [];
    $known = array_merge(['name', 'expect'], self::SUITES[$suite], $optional);
    if ($extra = array_diff(array_keys($raw), $known)) {
      throw new \InvalidArgumentException("$where: unknown key(s) " . implode(', ', $extra) . '.');
    }
    $input = [];
    foreach (self::SUITES[$suite] as $key) {
      $value = trim((string) ($raw[$key] ?? ''));
      if ($value === '') {
        throw new \InvalidArgumentException("$where: $key is required.");
      }
      $input[$key] = $value;
    }
    foreach ($optional as $key) {
      $input[$key] = trim((string) ($raw[$key] ?? ''));
    }
    $expect = $raw['expect'] ?? NULL;
    if (!is_array($expect) || $expect === []) {
      throw new \InvalidArgumentException("$where: expect is required.");
    }
    $problems = PromptEvalAssertions::validate($suite, $expect);
    if ($problems !== []) {
      throw new \InvalidArgumentException("$where: " . implode('; ', $problems));
    }
    return new self($suite, $name, $file, $input, $expect);
  }

  /**
   * Every case of a suite, in file order.
   *
   * @return list<self>
   */
  public static function loadSuite(string $dir, string $suite): array {
    $files = glob(rtrim($dir, '/') . "/$suite/*.yml") ?: [];
    sort($files);
    return array_map(static fn(string $f) => self::fromFile($suite, $f), $files);
  }

}
