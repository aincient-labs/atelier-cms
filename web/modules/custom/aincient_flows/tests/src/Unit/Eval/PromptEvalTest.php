<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Unit\Eval;

use Drupal\aincient_flows\Eval\PromptEvalAssertions;
use Drupal\aincient_flows\Eval\PromptEvalCase;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The prompt-eval corpus loads and its grammar grades what it claims (0581).
 *
 * The suites only run against real models (`drush aincient:prompt-eval`), so a
 * typo in a case would surface as a confusing live failure; this catches it in
 * the gate and pins how each expect key reads an observed run.
 */
#[Group('aincient_flows')]
final class PromptEvalTest extends UnitTestCase {

  private function dir(): string {
    return dirname(__DIR__, 4) . '/evals/prompts';
  }

  public function testCorpusLoadsAndKeepsBothKindsOfVerifierCase(): void {
    $verifier = PromptEvalCase::loadSuite($this->dir(), 'verifier');
    $statuses = array_count_values(array_map(static fn(PromptEvalCase $c) => (string) ($c->expect['status'] ?? ''), $verifier));
    $this->assertGreaterThanOrEqual(3, $statuses['supported'] ?? 0, 'Grounded answers keep the verifier from removing true claims.');
    $this->assertGreaterThanOrEqual(3, $statuses['revised'] ?? 0, 'Answers with an invented claim are what the verifier exists for.');
    $this->assertGreaterThanOrEqual(5, count(PromptEvalCase::loadSuite($this->dir(), 'namer')));
  }

  public function testCaseGrammarRejectsTypos(): void {
    $this->assertNotSame([], PromptEvalAssertions::validate('verifier', ['staus' => 'supported']));
    $this->assertNotSame([], PromptEvalAssertions::validate('verifier', ['status' => 'fine']));
    $this->assertNotSame([], PromptEvalAssertions::validate('namer', ['title' => '(unclosed']));
    $this->assertNotSame([], PromptEvalAssertions::validate('namer', ['max_words' => '5']));
    $this->assertNotSame([], PromptEvalAssertions::validate('namer', ['status' => 'supported']), 'a verifier key on a namer case');
    $this->assertSame([], PromptEvalAssertions::validate('verifier', ['status' => 'supported|revised', 'text' => '/x/i', 'unsupported_min' => 1]));
  }

  public function testVerifierGrading(): void {
    $expect = ['status' => 'revised', 'unsupported_min' => 1, 'text' => '/Back up now/', 'text_not' => '/cloud/i'];
    $good = ['status' => 'revised', 'text' => 'Click Back up now.', 'unsupported' => ['nightly cloud copy']];
    $this->assertSame([], PromptEvalAssertions::failures('verifier', $expect, [], $good));

    $kept = ['status' => 'supported', 'text' => 'Click Back up now. It syncs to the cloud.', 'unsupported' => []];
    $this->assertCount(3, PromptEvalAssertions::failures('verifier', $expect, [], $kept), 'wrong status, nothing listed, invented claim still there');
  }

  public function testNamerGrading(): void {
    $expect = ['max_words' => 5, 'not_echo' => TRUE, 'title' => '/hero/i'];
    $input = ['user' => 'Make the homepage hero darker'];
    $this->assertSame([], PromptEvalAssertions::failures('namer', $expect, $input, ['title' => 'Darker homepage hero']));
    $this->assertSame(['title echoes the request verbatim'], PromptEvalAssertions::failures('namer', $expect, $input, ['title' => 'make the homepage hero darker']));
    $this->assertSame(['6 words, want <= 5'], PromptEvalAssertions::failures('namer', $expect, $input, ['title' => 'A much darker hero on homepage']));
    $this->assertSame(['no title (sanitizer rejected the output, or no fast model)'], PromptEvalAssertions::failures('namer', $expect, $input, ['title' => NULL]));
  }

}
