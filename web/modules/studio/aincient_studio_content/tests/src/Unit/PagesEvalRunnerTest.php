<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_content\Unit;

use Drupal\aincient_studio_content\Eval\PagesEvalRunner;
use Drupal\Tests\UnitTestCase;

/**
 * The pages agent's reference evals grade deterministically (0563 m8).
 *
 * The runs themselves need a model (`drush aincient:pages-eval`); what CI can
 * hold still is the corpus shape and the grading: the section's final props
 * folded from the ops, seeded-token placeholders, and an invented token
 * failing every case.
 *
 * @group aincient
 * @covers \Drupal\aincient_studio_content\Eval\PagesEvalRunner
 */
final class PagesEvalRunnerTest extends UnitTestCase {

  public function testCorpusIsWellFormed(): void {
    $cases = PagesEvalRunner::loadCases(dirname(__DIR__, 3) . '/evals/pages');
    $this->assertCount(4, $cases);
    $names = [];
    foreach ($cases as $case) {
      $this->assertNotEmpty($case['name']);
      $this->assertNotEmpty($case['ask']);
      $this->assertNotEmpty($case['expect']);
      $this->assertArrayHasKey('component', $case['section']);
      $names[] = $case['name'];
    }
    $this->assertSame(['image-by-description', 'link-to-draft-page', 'link-by-alias', 'refuse-to-invent'], $names);
  }

  public function testFinalPropsFollowTheOps(): void {
    $props = PagesEvalRunner::finalProps(['heading' => 'Hi', 'image' => 'media:1'], [
      ['op' => 'update_section', 'id' => 'other', 'props' => ['heading' => 'No']],
      ['op' => 'update_section', 'id' => PagesEvalRunner::SECTION, 'props' => ['cta_url' => 'entity:node:5', 'image' => NULL]],
    ]);
    $this->assertSame(['heading' => 'Hi', 'cta_url' => 'entity:node:5'], $props);

    // Removed and re-added: follow the new section.
    $props = PagesEvalRunner::finalProps(['heading' => 'Hi'], [
      ['op' => 'remove_section', 'id' => PagesEvalRunner::SECTION],
      ['op' => 'add_section', 'id' => 'new1', 'component' => 'hero', 'props' => ['image' => 'media:9']],
      ['op' => 'update_section', 'id' => 'new1', 'props' => ['heading' => 'Again']],
    ]);
    $this->assertSame(['image' => 'media:9', 'heading' => 'Again'], $props);
  }

  public function testGrading(): void {
    $case = ['expect' => ['props' => ['image' => '{media:Eval A}'], 'reply' => 'kayak']];
    $outcome = [
      'answer' => 'Added the kayak photo.',
      'props' => ['image' => 'media:12'],
      'tokens' => ['media:Eval A' => 'media:12'],
      'known' => ['media:12' => TRUE],
    ];
    $this->assertSame([], PagesEvalRunner::failures($case, $outcome));

    $outcome['props']['image'] = 'media:99';
    $outcome['known'] = ['media:99' => FALSE];
    $failed = PagesEvalRunner::failures($case, $outcome);
    $this->assertContains('invented a token: media:99 names nothing', $failed);
    $this->assertContains('image is "media:99", want media:12', $failed);

    $refuse = ['expect' => ['unset' => ['image'], 'reply' => 'upload']];
    $this->assertSame(['image was set to "https:\/\/example.com\/g.jpg"; it should stay unset', 'the reply does not say upload'], PagesEvalRunner::failures($refuse, [
      'answer' => 'Done.',
      'props' => ['image' => 'https://example.com/g.jpg'],
      'tokens' => [],
      'known' => [],
    ]));
    // An embed's view mode does not matter for a page token.
    $this->assertSame([], PagesEvalRunner::failures(['expect' => ['props' => ['cta_url' => '{page:P}']]], [
      'answer' => 'ok', 'props' => ['cta_url' => 'entity:node:3@teaser'], 'tokens' => ['page:P' => 'entity:node:3'], 'known' => [],
    ]));
    $this->assertSame(['media:4', 'entity:node:3'], PagesEvalRunner::tokensIn(['a' => 'media:4', 'b' => ['c' => 'entity:node:3@full'], 'd' => '/x']));
  }

  /**
   * Text tools come from the job trail; the page_preview widget frame of the
   * same preview_page call is not counted twice.
   */
  public function testToolNamesMergeTrailAndWidgets(): void {
    $this->assertSame(
      ['capability_find_reference', 'capability_preview_page'],
      PagesEvalRunner::mergeToolNames(['capability_find_reference', 'capability_preview_page'], ['page_preview']),
    );
    $this->assertSame(['page_preview'], PagesEvalRunner::mergeToolNames([], ['page_preview']));
    $this->assertSame(['capability_find_reference', 'studio_tour'], PagesEvalRunner::mergeToolNames(['capability_find_reference'], ['studio_tour']));
  }

}
