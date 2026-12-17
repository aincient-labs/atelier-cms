<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Unit\Eval;

use Drupal\aincient_flows\Eval\AgentEvalAssertions;
use Drupal\aincient_flows\Eval\AgentEvalCase;
use Drupal\aincient_flows\Eval\AgentEvalPath;
use Drupal\aincient_flows\Eval\AgentEvalRunner;
use Drupal\aincient_flows\Eval\Suite\PagesSuite;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The `expect:` grammar of the agent evals: dotted paths with wildcards,
 * studio edits, ops application, the token check, tools, sections, Checks,
 * media. Deterministic: no model, no database.
 */
#[Group('aincient_flows')]
final class AgentEvalAssertionsTest extends UnitTestCase {

  private function draft(): array {
    return [
      'type' => 'landing',
      'title' => 'T',
      'sections' => [
        ['id' => 'a', 'component' => 'slides', 'props' => ['slides' => [
          ['image' => 'media:7', 'heading' => 'One', 'overlay' => 'dark'],
          ['image' => 'media:8@wide', 'heading' => 'Two'],
        ]]],
        ['id' => 'b', 'component' => 'faq', 'props' => ['heading' => 'Q', 'questions' => [['id' => 'q1', 'question' => 'Why?', 'answer' => 'Because.']]]],
        ['id' => 'c', 'component' => 'cta', 'props' => ['heading' => 'Go']],
      ],
    ];
  }

  private function obs(array $extra = []): array {
    return $extra + ['reply' => 'Done.', 'error' => '', 'tools' => [['name' => 'capability_preview_page', 'args' => []], ['name' => 'page_preview', 'args' => []]], 'ops' => [['op' => 'x']], 'schema' => $this->draft(), 'baseline' => $this->draft(), 'tokens' => ['media:Eval Fox' => 'media:7']];
  }

  public function testDottedPathsGetSetExpandAndStudioEdits(): void {
    $d = $this->draft();
    $this->assertSame('One', AgentEvalPath::get($d, 'sections.0.props.slides.0.heading'));
    $this->assertNull(AgentEvalPath::get($d, 'sections.9.props'));
    $this->assertTrue(AgentEvalPath::has($d, 'sections.1.props.questions.0.id'));
    $this->assertSame(['sections.0.props.slides.0.image', 'sections.0.props.slides.1.image'], AgentEvalPath::expand($d, 'sections.0.props.slides.*.image'));
    $this->assertSame([], AgentEvalPath::expand($d, 'sections.5.props.*.image'));
    $edited = AgentEvalPath::applyEdits($d, ['sections.1.props.questions.0.answer' => 'Edited', 'sections.0.props.slides.0.overlay' => NULL, 'sections.2.props.new.deep' => 1]);
    $this->assertSame('Edited', $edited['sections'][1]['props']['questions'][0]['answer']);
    $this->assertArrayNotHasKey('overlay', $edited['sections'][0]['props']['slides'][0]);
    $this->assertSame(1, $edited['sections'][2]['props']['new']['deep']);
    $this->assertSame('Because.', $d['sections'][1]['props']['questions'][0]['answer'], 'the original is not mutated');
  }

  public function testPropsMatchesPresentAbsentCountsAndPlaceholders(): void {
    $pass = AgentEvalAssertions::failures([
      'props' => ['sections.0.props.slides.0.image' => '{media:Eval Fox}', 'sections.0.props.slides.1.image' => 'media:8', 'sections.2.props.heading' => 'Go'],
      'matches' => ['sections.*.component' => '^(slides|faq|cta)$'],
      'present' => ['sections.0.props.slides.*.heading'],
      'absent' => ['sections.0.props.slides.1.overlay', 'sections.0.props.height'],
      'counts' => ['sections.0.props.slides' => 2, 'sections' => ['min' => 3, 'max' => 3]],
    ], $this->obs());
    $this->assertSame([], $pass);

    $fail = AgentEvalAssertions::failures([
      'props' => ['sections.2.props.heading' => 'Stop'],
      'absent' => ['sections.0.props.slides.0.overlay'],
      'present' => ['sections.0.props.slides.*.cta_label'],
      'counts' => ['sections' => 4],
    ], $this->obs());
    $this->assertCount(4 + 1, $fail, implode("\n", $fail));
  }

  public function testMatchesReadsAnUnsetValueAsEmpty(): void {
    $emptyOrAnchor = ['matches' => ['sections.0.props.slides.0.cta_url' => '^(#.+)?$']];
    $this->assertSame([], AgentEvalAssertions::failures($emptyOrAnchor, $this->obs()), 'unset passes a pattern that accepts empty');
    $this->assertCount(1, AgentEvalAssertions::failures(['matches' => ['sections.0.props.slides.0.cta_url' => 'tickets']], $this->obs()), 'unset fails a pattern that needs text');
    $schema = $this->draft();
    $schema['sections'][0]['props']['slides'][0]['cta_url'] = '/tickets';
    $this->assertCount(1, AgentEvalAssertions::failures($emptyOrAnchor, $this->obs(['schema' => $schema])), 'an invented path fails');
    $schema['sections'][0]['props']['slides'][0]['cta_url'] = '#tickets';
    $this->assertSame([], AgentEvalAssertions::failures($emptyOrAnchor, $this->obs(['schema' => $schema])));
  }

  public function testUnchangedIgnoresMintedRowIdsButCatchesRealChanges(): void {
    $baseline = $this->draft();
    unset($baseline['sections'][1]['props']['questions'][0]['id']);
    $this->assertSame([], AgentEvalAssertions::failures(['unchanged' => ['sections.1.props']], $this->obs(['baseline' => $baseline])));
    $schema = $this->draft();
    $schema['sections'][1]['props']['questions'][0]['answer'] = 'Reverted';
    $failed = AgentEvalAssertions::failures(['unchanged' => ['sections.1.props.questions.0']], $this->obs(['baseline' => $this->draft(), 'schema' => $schema]));
    $this->assertCount(1, $failed);
  }

  public function testTokensExistAndAreUsed(): void {
    $this->assertSame(['media:7', 'media:8'], AgentEvalAssertions::tokensIn($this->draft()));
    $known = ['media:7' => TRUE, 'media:8' => FALSE];
    $failed = AgentEvalAssertions::failures(['no_invented_tokens' => TRUE, 'tokens_include' => ['{media:Eval Fox}'], 'tokens_exclude' => ['media:99']], $this->obs(['known' => $known]));
    $this->assertSame(['invented a token: media:8 names nothing'], $failed);
    $this->assertCount(1, AgentEvalAssertions::failures(['tokens_exclude' => ['{media:Eval Fox}']], $this->obs()));
  }

  public function testToolsAliasesAlternativesAndArgs(): void {
    $o = $this->obs(['tools' => [
      ['name' => 'aincient_studio_tour', 'args' => ['rooms' => ['content']]],
      ['name' => 'capability_generate_image', 'args' => ['prompt' => 'x', 'source' => 'media:7']],
    ]]);
    $this->assertSame([], AgentEvalAssertions::failures(['tools' => ['studio_tour', 'generate_image|find_reference'], 'tools_not' => ['list_pages'], 'tool_args' => ['studio_tour' => ['rooms' => ['content']], 'generate_image' => ['source' => '{media:Eval Fox}', 'prompt' => '~^x$']]], $o));
    $failed = AgentEvalAssertions::failures(['tools' => ['list_pages'], 'tools_not' => ['studio_tour'], 'tool_args' => ['studio_tour' => ['rooms' => ['media']]]], $o);
    $this->assertCount(3, $failed, implode("\n", $failed));
    $this->assertSame('studio_tour', AgentEvalAssertions::norm('aincient_studio_tour'));
    $this->assertSame('preview_page', AgentEvalAssertions::norm('capability_preview_page'));
  }

  public function testToolsNotIgnoresRefusedCalls(): void {
    $refused = $this->obs(['reply' => 'Which image?', 'tools' => [['name' => 'capability_generate_image', 'args' => ['source' => 'CURRENT IMAGE'], 'result' => 'Error: source "CURRENT IMAGE" is not an image reference']]]);
    $this->assertSame([], AgentEvalAssertions::failures(['tools_not' => ['generate_image']], $refused));
    $this->assertSame([], AgentEvalAssertions::failures(['tools' => ['generate_image']], $refused), 'a refused call still counts as tried');
    $made = $this->obs(['tools' => [['name' => 'capability_generate_image', 'args' => [], 'result' => '{"__widget__":"media_result"}']]]);
    $this->assertCount(1, AgentEvalAssertions::failures(['tools_not' => ['generate_image']], $made));
  }

  public function testSectionsGrammar(): void {
    $ok = ['first' => 'slides|hero', 'last' => 'cta', 'count' => 3, 'count_min' => 2, 'count_max' => 4, 'components_include' => ['faq'], 'components_exclude' => ['hero'], 'order' => ['slides', 'faq', 'cta']];
    $this->assertSame([], AgentEvalAssertions::failures(['sections' => $ok], $this->obs()));
    $bad = ['first' => 'hero', 'count' => 5, 'components_include' => ['pricing'], 'components_exclude' => ['faq'], 'order' => ['cta', 'faq']];
    $this->assertCount(5, AgentEvalAssertions::failures(['sections' => $bad], $this->obs()));
  }

  public function testChecksMediaReplyAndTheDefaults(): void {
    $this->assertCount(1, AgentEvalAssertions::failures(['checks' => 'no_fail'], $this->obs()), 'Checks that never ran is a failure');
    $checks = ['summary' => ['fail' => 1], 'fail' => ['seo: Meta description is missing'], 'not_pass' => []];
    $this->assertCount(1, AgentEvalAssertions::failures(['checks' => 'no_fail'], $this->obs(['checks' => $checks])));
    $this->assertSame([], AgentEvalAssertions::failures(['checks' => 'no_fail'], $this->obs(['checks' => ['fail' => [], 'not_pass' => ['warn seo: short']]])));

    $media = [['id' => 1, 'alt' => 'A calm sea at sunrise'], ['id' => 2, 'alt' => '']];
    $this->assertCount(1, AgentEvalAssertions::failures(['media_created' => 1], $this->obs(['media_created' => $media])));
    $this->assertSame([], AgentEvalAssertions::failures(['media_created' => ['min' => 1, 'max' => 2]], $this->obs(['media_created' => $media])));
    $this->assertCount(1, AgentEvalAssertions::failures(['media_alt_min' => 5], $this->obs(['media_created' => $media])));

    $this->assertSame([], AgentEvalAssertions::failures(['reply' => 'done', 'reply_not' => 'sorry'], $this->obs()));
    $this->assertCount(2, AgentEvalAssertions::failures(['reply' => 'nope', 'reply_not' => 'done'], $this->obs()));
    $this->assertCount(1, AgentEvalAssertions::failures([], $this->obs(['error' => 'boom'])));
    $this->assertCount(1, AgentEvalAssertions::failures([], $this->obs(['reply' => '', 'tools' => [], 'ops' => []])));
    $this->assertCount(1, AgentEvalAssertions::failures(['no_rejected_ops' => TRUE], $this->obs(['rejected' => [['op' => 'x', 'reason' => 'y']]])));
  }

  /**
   * Ops application: the suite hands the ops to the store (the studio's own
   * authority) and the case is graded on the schema the store returns. This
   * replays the cms#29 shape: turn 1 ops, a studio edit, turn 2 ops.
   */
  public function testOpsAreAppliedByTheStoreAndGradedOnItsSchema(): void {
    $store = new class () {

      public array $calls = [];

      public function applyOps(array $schema, array $ops): array {
        $this->calls[] = $ops;
        foreach ($ops as $op) {
          $id = $op['id'] ?? '';
          foreach ($schema['sections'] as $i => $section) {
            if ($section['id'] === $id) {
              $schema['sections'][$i]['props'] = $op['props'] + $section['props'];
            }
          }
        }
        return ['schema' => $schema, 'rejected' => []];
      }

    };
    $container = new \Drupal\Core\DependencyInjection\ContainerBuilder();
    $container->set('aincient_pages.store', $store);
    \Drupal::setContainer($container);

    $case = AgentEvalCase::fromArray('pages', '08-x.yml', [
      'name' => 'two-turn',
      'workflow' => 'aincient_pages_agent',
      'fixture' => ['draft' => ['type' => 'landing', 'title' => 'T', 'sections' => [['id' => 's', 'component' => 'testimonials', 'props' => ['quotes' => [['author' => 'A'], ['author' => 'Tomas Rice']]]]]]],
      'turns' => [
        ['ask' => 'one', 'expect' => ['props' => ['sections.0.props.quotes.0.author' => 'Ann']]],
        ['ask' => 'two', 'studio_edit' => ['sections.0.props.quotes.1.author' => 'Tomas Ricen']],
      ],
      'expect' => ['props' => ['sections.0.props.quotes.1.author' => 'Tomas Ricent', 'sections.0.props.quotes.0.author' => 'Ann'], 'unchanged' => ['sections.0.props.quotes.0']],
    ]);
    $suite = new PagesSuite('pages');
    $ctx = new \Drupal\aincient_flows\Eval\AgentEvalContext();
    $draft = $suite->initialDraft($case, $ctx);

    $t1 = $suite->advance($draft, [['op' => 'update_section', 'id' => 's', 'props' => ['quotes' => [['author' => 'Ann'], ['author' => 'Tomas Rice']]]]]);
    $o1 = ['reply' => 'ok', 'error' => '', 'tools' => [], 'ops' => [1], 'schema' => $t1['schema'], 'baseline' => $draft];
    $edited = AgentEvalPath::applyEdits($t1['schema'], $case->turns[1]['studio_edit']);
    $this->assertSame('Tomas Ricen', $edited['sections'][0]['props']['quotes'][1]['author']);
    $t2 = $suite->advance($edited, [['op' => 'update_section', 'id' => 's', 'props' => ['quotes' => [['author' => 'Ann'], ['author' => 'Tomas Ricent']]]]]);
    $o2 = ['reply' => 'ok', 'error' => '', 'tools' => [], 'ops' => [1], 'schema' => $t2['schema'], 'baseline' => $edited];

    $this->assertCount(2, $store->calls);
    $this->assertSame([], AgentEvalRunner::grade($case, [$o1, $o2]));
    // A model that reverts the user's edit fails the case on the right path.
    $bad = $o2;
    $bad['schema']['sections'][0]['props']['quotes'][1]['author'] = 'Tomas Rice';
    $this->assertNotSame([], AgentEvalRunner::grade($case, [$o1, $bad]));
    // No ops: the draft passes through untouched and the store is not asked.
    $this->assertSame($draft, $suite->advance($draft, [])['schema']);
    $this->assertCount(2, $store->calls);
  }

}
