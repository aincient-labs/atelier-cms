<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\PageStore;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the page-schema guardrails — the part that makes agent output safe.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PageStoreTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;

  protected static $modules = ['system', 'user', 'field', 'text', 'node', 'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages'];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    // Node grant writes on an update-save (saveDraft's forward revision) hit the
    // node_access table — insert-only tests never do, so install it here.
    $this->installSchema('node', ['node_access']);

    // The aincient_page content type + the split page-schema fields ship as
    // distribution config (config/sync), not module config — so build them here.
    NodeType::create(['type' => 'aincient_page', 'name' => 'AIncient page'])->save();
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => 'string_long',
        'translatable' => TRUE,
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => 'aincient_page',
        'label' => $name,
        'translatable' => TRUE,
      ])->save();
    }
    // Revision co-authors: revisionable, multi-value, non-translatable — the
    // provenance field PageStore stamps with the Studio + Agent per save.
    FieldStorageConfig::create([
      'field_name' => 'field_revision_coauthors',
      'entity_type' => 'node',
      'type' => 'string_long',
      'cardinality' => -1,
      'translatable' => FALSE,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_revision_coauthors',
      'entity_type' => 'node',
      'bundle' => 'aincient_page',
      'label' => 'Revision co-authors',
      'translatable' => FALSE,
    ])->save();

    // Teaser fieldset: the page's presence as a referenced card. title/image are
    // plain strings; description is string_long. All translatable.
    foreach (['field_teaser_title' => 'string', 'field_teaser_description' => 'string_long', 'field_teaser_image' => 'string'] as $name => $type) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => $type,
        'translatable' => TRUE,
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => 'aincient_page',
        'label' => $name,
        'translatable' => TRUE,
      ])->save();
    }

    // The derived page-type index (DECISIONS 0329) — non-translatable, because
    // it mirrors the language-independent structure.
    FieldStorageConfig::create([
      'field_name' => 'field_page_type',
      'entity_type' => 'node',
      'type' => 'string',
      'translatable' => FALSE,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_page_type',
      'entity_type' => 'node',
      'bundle' => 'aincient_page',
      'label' => 'Page type (derived)',
      'translatable' => FALSE,
    ])->save();

    $this->setUpEditorialWorkflow(['aincient_page']);
  }

  private function store(): PageStore {
    return $this->container->get('aincient_pages.store');
  }

  /**
   * Storage holds full ids; PageStore hands out short names (DECISIONS 0536,
   * failure modes R2). Accordion children (content layer) are qualified too;
   * a prop value equal to a component name is not a component (R3).
   */
  public function testStorageHoldsFullIdsAndReadsShortNames(): void {
    $schema = [
      'type' => 'landing',
      'title' => 'Ids',
      'sections' => [
        ['component' => 'hero', 'props' => ['variant' => 'centered', 'heading' => 'hero']],
        ['component' => 'accordion', 'props' => [
          'panels' => [['label' => 'One', 'blocks' => [['component' => 'markdown', 'props' => ['markdown' => 'x']]]]],
        ]],
      ],
    ];
    $id = $this->store()->store($schema);
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id);

    $structure = json_decode((string) $node->get('field_page_structure')->value, TRUE);
    $this->assertSame(['atelier:hero', 'atelier:accordion'], array_column($structure['slots'], 'component'));
    $content = json_decode((string) $node->get('field_page_content')->value, TRUE);
    $slot = $structure['slots'][1]['id'];
    $this->assertSame('atelier:markdown', $content['slots'][$slot]['panels'][0]['blocks'][0]['component']);
    $this->assertSame('hero', $content['slots'][$structure['slots'][0]['id']]['heading'], 'A prop value is never rewritten.');

    $resolved = $this->store()->resolve($node);
    $this->assertSame(['hero', 'accordion'], array_column($resolved['sections'], 'component'));
    $this->assertSame('markdown', $resolved['sections'][1]['props']['panels'][0]['blocks'][0]['component']);
  }

  /**
   * Rows the 0.30.0 rewrite has not reached (bare names) and rows it could
   * not map (`unresolved:`) read as short names — no behaviour change.
   */
  public function testBareAndUnresolvedStoredNamesStillRead(): void {
    $id = $this->store()->store(['type' => 'landing', 'title' => 'Old', 'sections' => [
      ['component' => 'hero', 'props' => ['variant' => 'centered', 'heading' => 'A']],
      ['component' => 'cta', 'props' => ['heading' => 'B']],
    ]]);
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id);
    $structure = json_decode((string) $node->get('field_page_structure')->value, TRUE);
    $structure['slots'][0]['component'] = 'hero';
    $structure['slots'][1]['component'] = 'unresolved:cta';
    $node->set('field_page_structure', json_encode($structure));

    $this->assertSame(['hero', 'cta'], array_column($this->store()->resolve($node)['sections'], 'component'));
  }

  public function testCollectionClampsQueryKnobsToTheGrammar(): void {
    $clean = $this->store()->validate([
      'type' => 'landing',
      'title' => 'Home',
      'sections' => [
        ['component' => 'collection', 'props' => [
          'mode' => 'sideways', 'source' => 'wiki', 'sort' => 'random',
          'limit' => '999', 'per_page' => '-4', 'heading' => 'Latest',
          'ghost' => 'dropped',
        ]],
      ],
    ]);
    $props = $clean['sections'][0]['props'];
    // Bad enums clamp to their default; counts coerce to the bounded range.
    $this->assertSame('strip', $props['mode']);
    $this->assertSame('blog', $props['source']);
    $this->assertSame('newest', $props['sort']);
    $this->assertSame(48, $props['limit']);
    $this->assertSame(1, $props['per_page']);
    // A prop the collection doesn't declare is dropped; a real one is kept.
    $this->assertArrayNotHasKey('ghost', $props);
    $this->assertSame('Latest', $props['heading']);
  }

  public function testLandingDropsUnknownComponentsAndCoercesEnums(): void {
    $clean = $this->store()->validate([
      'type' => 'landing',
      'title' => 'Hi',
      'sections' => [
        ['component' => 'hero', 'props' => ['variant' => 'diagonal', 'tone' => 'glow', 'heading' => 'A']],
        ['component' => 'malware', 'props' => ['heading' => 'evil']],
        ['component' => 'cta', 'props' => ['tone' => 'brand', 'heading' => 'Go']],
      ],
    ]);

    // Unknown component dropped; pages carry no preset/colour scheme.
    $this->assertArrayNotHasKey('preset', $clean);
    $this->assertCount(2, $clean['sections']);
    $this->assertSame('hero', $clean['sections'][0]['component']);
    $this->assertSame('cta', $clean['sections'][1]['component']);
    // Bad hero variant → default 'centered'; bad tone → unset.
    $this->assertSame('centered', $clean['sections'][0]['props']['variant']);
    $this->assertArrayNotHasKey('tone', $clean['sections'][0]['props']);
    // Valid enum kept.
    $this->assertSame('brand', $clean['sections'][1]['props']['tone']);
  }

  /**
   * Malformed sections are dropped, never a TypeError (contract suite: a 500 on
   * POST /page/preview with `sections: ["x", …]`).
   */
  public function testNonObjectSectionsAreDropped(): void {
    $clean = $this->store()->validate([
      'type' => 'landing',
      'title' => 'Hi',
      'sections' => ['x', 7, NULL, ['component' => ['hero']], ['component' => 'cta', 'props' => ['heading' => 'Go']]],
    ], ['x' => ['component' => 'cta', 'props' => []]]);
    $this->assertCount(1, $clean['sections']);
    $this->assertSame('cta', $clean['sections'][0]['component']);

    $clean = $this->store()->validate(['type' => 'landing', 'sections' => 'nope']);
    $this->assertSame([], $clean['sections']);
  }

  public function testAnchorAcceptedOnEverySectionAsUniqueSlug(): void {
    $clean = $this->store()->validate([
      'type' => 'landing',
      'title' => 'Hi',
      'sections' => [
        ['component' => 'hero', 'props' => ['variant' => 'centered', 'heading' => 'A', 'anchor' => '#Pricing & Plans']],
        ['component' => 'cta', 'props' => ['heading' => 'Go', 'anchor' => 'pricing-plans']],
        ['component' => 'cta', 'props' => ['heading' => 'Again', 'anchor' => '   ']],
        ['component' => 'cta', 'props' => ['heading' => 'Num', 'anchor' => '2024']],
        [
          'component' => 'accordion',
          'props' => [
            'anchor' => 'faq',
            'panels' => [['label' => 'One', 'blocks' => [['component' => 'markdown', 'props' => ['markdown' => 'x', 'anchor' => 'inner']]]]],
          ],
        ],
      ],
    ]);

    $props = array_column($clean['sections'], 'props');
    // Not a declared prop of any component, yet kept — normalised to a slug
    // (leading '#' tolerated, case folded, punctuation collapsed to hyphens).
    $this->assertSame('pricing-plans', $props[0]['anchor']);
    // A repeat is suffixed, never dropped, so the page's ids stay unique.
    $this->assertSame('pricing-plans-2', $props[1]['anchor']);
    // Blank → absent; a bare number → absent (not a usable slug).
    $this->assertArrayNotHasKey('anchor', $props[2]);
    $this->assertArrayNotHasKey('anchor', $props[3]);
    // A container keeps its own anchor; a nested child block has no wrapper to
    // carry one, so its anchor is dropped rather than stored and never rendered.
    $this->assertSame('faq', $props[4]['anchor']);
    $this->assertArrayNotHasKey('anchor', $props[4]['panels'][0]['blocks'][0]['props']);
  }

  public function testHeroVariantDefaultsWhenMissing(): void {
    // hero/variant is a required SDC enum with no default — a missing value
    // would render a 500, so the guardrail must clamp it to a valid variant.
    $clean = $this->store()->validate([
      'type' => 'landing',
      'sections' => [
        ['component' => 'hero', 'props' => ['heading' => 'No variant given']],
        ['component' => 'hero', 'props' => ['variant' => 'split', 'heading' => 'Valid kept']],
      ],
    ]);
    $this->assertSame('centered', $clean['sections'][0]['props']['variant']);
    $this->assertSame('split', $clean['sections'][1]['props']['variant']);
  }

  public function testFeatureGridColumnsCoercedToInteger(): void {
    // SDC types columns as integer; a form select / model emits a string.
    $clean = $this->store()->validate([
      'type' => 'landing',
      'sections' => [
        ['component' => 'features', 'props' => ['columns' => '2']],
        ['component' => 'features', 'props' => ['columns' => '3']],
        ['component' => 'features', 'props' => ['columns' => '9']],
      ],
    ]);
    $this->assertSame(2, $clean['sections'][0]['props']['columns']);
    $this->assertSame(3, $clean['sections'][1]['props']['columns']);
    $this->assertSame(3, $clean['sections'][2]['props']['columns']);
  }

  public function testUnknownTypeFallsBackToLanding(): void {
    $clean = $this->store()->validate(['type' => 'spaceship', 'sections' => []]);
    $this->assertSame('landing', $clean['type']);
  }

  public function testBlogKeepsContentFieldsOnly(): void {
    $clean = $this->store()->validate([
      'type' => 'blog',
      'title' => 'T',
      'lead' => 'L',
      'author' => 'A',
      'body_md' => '## Hi',
      'sections' => [['component' => 'hero']],
    ]);
    $this->assertSame('blog', $clean['type']);
    $this->assertSame('## Hi', $clean['body_md']);
    // Blogs are a locked recipe — no sections array.
    $this->assertArrayNotHasKey('sections', $clean);
  }

  /**
   * The blog body is Markdown SOURCE, stored VERBATIM on validate — no HTML
   * filtering here (sanitisation happens at render via MarkdownRenderer, covered
   * by MarkdownRendererTest). Pre-filtering would corrupt the Markdown, so even
   * embedded raw HTML must survive untouched in storage.
   */
  public function testBlogBodyMdStoredVerbatim(): void {
    $md = "## Heading\n\n- a\n- b\n\n<script>alert(1)</script>\n\n`code` & <em>raw</em>";
    $clean = $this->store()->validate([
      'type' => 'blog',
      'title' => 'T',
      'body_md' => $md,
    ]);
    $this->assertSame($md, $clean['body_md']);
  }

  /**
   * Over-encoded HTML entities in plain-text props (and the title) are decoded
   * to raw text on validate, so Twig's output escaping can't double-encode them
   * into a literal "&amp;". Covers a top-level prop AND a nested row field.
   */
  public function testEntitiesDecodedInPlainTextProps(): void {
    $clean = $this->store()->validate([
      'type' => 'landing',
      'title' => 'Ethics &amp; Policy',
      'sections' => [
        [
          'component' => 'content',
          'props' => ['heading' => 'R&amp;D', 'body' => 'A &amp; B &lt; C'],
        ],
        [
          'component' => 'team',
          'props' => ['members' => [['name' => 'X', 'role' => 'AI Ethics &amp; Policy']]],
        ],
      ],
    ]);
    $this->assertSame('Ethics & Policy', $clean['title']);
    $this->assertSame('R&D', $clean['sections'][0]['props']['heading']);
    $this->assertSame('A & B < C', $clean['sections'][0]['props']['body']);
    $this->assertSame('AI Ethics & Policy', $clean['sections'][1]['props']['members'][0]['role']);
  }

  /**
   * The plain-text blog fields (author, lead, …) are entity-decoded like every
   * other plain-text prop, while body_md is stored verbatim — a Markdown-authored
   * ampersand stays literal (the CommonMark renderer escapes it to an entity).
   */
  public function testBlogPlainFieldsDecodedBodyVerbatim(): void {
    $clean = $this->store()->validate([
      'type' => 'blog',
      'title' => 'T',
      'author' => 'Jane &amp; Co',
      'body_md' => 'Tom & Jerry',
    ]);
    // Plain-text blog field decoded…
    $this->assertSame('Jane & Co', $clean['author']);
    // …but the Markdown body is stored exactly as authored (no decode/filter).
    $this->assertSame('Tom & Jerry', $clean['body_md']);
  }

  /**
   * A malformed client schema is applied as if empty, never a 500: a string
   * `sections` crashed /atelier/page/apply in the contract suite.
   */
  public function testApplyOpsToleratesAMalformedSchema(): void {
    foreach (['AAA', 5, ['x', 7, ['component' => 9]]] as $sections) {
      $result = $this->store()->applyOps(
        ['title' => ['not', 'text'], 'meta' => 'zz', 'sections' => $sections],
        [['op' => 'set_meta', 'key' => 'description', 'value' => 'Fine']],
      );
      $this->assertSame([], $result['schema']['sections'] ?? []);
    }
  }

  /**
   * The set_content op stages blog body fields (incl. the Markdown body), merging
   * onto the current post so a partial edit doesn't wipe untouched fields.
   */
  public function testSetContentOpStagesBlogFields(): void {
    $first = $this->store()->applyOps(
      ['type' => 'blog', 'title' => 'Post'],
      [['op' => 'set_content', 'author' => 'Ada', 'body_md' => '# Draft']],
    );
    $this->assertSame('Ada', $first['schema']['author']);
    $this->assertSame('# Draft', $first['schema']['body_md']);

    // A second op touching only the body keeps the author.
    $second = $this->store()->applyOps(
      $first['schema'],
      [['op' => 'set_content', 'body_md' => '# Final']],
    );
    $this->assertSame('Ada', $second['schema']['author']);
    $this->assertSame('# Final', $second['schema']['body_md']);

    // A blank value clears the field.
    $third = $this->store()->applyOps(
      $second['schema'],
      [['op' => 'set_content', 'author' => '']],
    );
    $this->assertArrayNotHasKey('author', $third['schema']);
  }

  public function testAccordionPanelsValidateBoundedChildBlocks(): void {
    $clean = $this->store()->validate([
      'type' => 'landing',
      'sections' => [
        [
          'component' => 'accordion',
          'props' => [
            'heading' => 'Details',
            'exclusive' => 'yes',
            'panels' => [
              [
                'label' => 'Shipping',
                'open' => 1,
                'blocks' => [
                  // Allowed leaf child — kept, props clamped to its declared set.
                  ['component' => 'markdown', 'props' => ['markdown' => '# Hi', 'tone' => 'bogus', 'rogue' => 'x']],
                  // A container child — dropped (panels are ONE level deep).
                  ['component' => 'grid', 'props' => ['cards' => []]],
                  // Another accordion — dropped (never nest an accordion).
                  ['component' => 'accordion', 'props' => ['panels' => []]],
                  // Unknown component — dropped.
                  ['component' => 'malware', 'props' => []],
                ],
              ],
            ],
          ],
        ],
      ],
    ]);

    $this->assertCount(1, $clean['sections']);
    $panel = $clean['sections'][0]['props']['panels'][0];
    $this->assertSame('Shipping', $panel['label']);
    $this->assertTrue($panel['open']);
    // exclusive coerced to a real boolean.
    $this->assertTrue($clean['sections'][0]['props']['exclusive']);
    // Only the allowed leaf survived — container + accordion + unknown dropped.
    $this->assertCount(1, $panel['blocks']);
    $this->assertSame('markdown', $panel['blocks'][0]['component']);
    // Child props clamped: bad tone dropped, undeclared prop dropped, markdown kept.
    $childProps = $panel['blocks'][0]['props'];
    $this->assertSame('# Hi', $childProps['markdown']);
    $this->assertArrayNotHasKey('tone', $childProps);
    $this->assertArrayNotHasKey('rogue', $childProps);
  }

  public function testAccordionExclusiveCoercedToBoolEvenWithoutPanels(): void {
    // Regression: the studio renders `exclusive` as a control whose raw value can
    // be a string; if it isn't coerced, the SDC's `type: boolean` prop 500s the
    // render. Coercion must NOT depend on `panels` being present.
    $clean = $this->store()->validate([
      'type' => 'landing',
      'sections' => [
        ['component' => 'accordion', 'props' => ['heading' => 'X', 'exclusive' => 'some typed text']],
        ['component' => 'accordion', 'props' => ['exclusive' => 'true']],
        ['component' => 'accordion', 'props' => ['exclusive' => '']],
        ['component' => 'accordion', 'props' => ['exclusive' => true]],
      ],
    ]);
    foreach ($clean['sections'] as $section) {
      $this->assertIsBool($section['props']['exclusive']);
    }
    // Free text / empty → false; "true"/real bool → true.
    $this->assertFalse($clean['sections'][0]['props']['exclusive']);
    $this->assertTrue($clean['sections'][1]['props']['exclusive']);
    $this->assertFalse($clean['sections'][2]['props']['exclusive']);
    $this->assertTrue($clean['sections'][3]['props']['exclusive']);
  }

  public function testStoreLoadRoundTripAndUrl(): void {
    $id = $this->store()->store([
      'type' => 'landing',
      'title' => 'Round',
      'sections' => [
        ['component' => 'hero', 'props' => ['variant' => 'split', 'heading' => 'Hi']],
      ],
    ]);
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9]+$/', $id);

    // load() resolves the split fields back into the merged schema.
    $loaded = $this->store()->load($id);
    $this->assertSame('Round', $loaded['title']);
    $this->assertSame('hero', $loaded['sections'][0]['component']);
    $this->assertSame('split', $loaded['sections'][0]['props']['variant']);
    $this->assertSame('Hi', $loaded['sections'][0]['props']['heading']);

    // The page is stored SPLIT: layout in structure, copy in content.
    $node = \Drupal::entityTypeManager()->getStorage('node')->load($id);
    $structure = json_decode((string) $node->get('field_page_structure')->value, TRUE);
    $content = json_decode((string) $node->get('field_page_content')->value, TRUE);
    $slotId = $structure['slots'][0]['id'];
    $this->assertSame('split', $structure['slots'][0]['variant']);
    $this->assertArrayNotHasKey('heading', $structure['slots'][0]);
    $this->assertSame('Hi', $content['slots'][$slotId]['heading']);

    // url() resolves the node canonical (pathauto-aliased in prod; /node/N here).
    $this->assertStringContainsString("/node/$id", $this->store()->url($id));
    $this->assertNull($this->store()->load('does-not-exist'));
  }

  public function testTeaserRoundTripToDedicatedFields(): void {
    $id = $this->store()->store([
      'type' => 'landing',
      'title' => 'Presence',
      'sections' => [['component' => 'hero', 'props' => ['heading' => 'H']]],
      'teaser' => [
        'title' => 'A sharp teaser headline',
        'description' => 'A short card summary that shows where this page is referenced.',
        'image' => 'media:42',
      ],
    ]);

    // The teaser round-trips through load() → resolve().
    $loaded = $this->store()->load($id);
    $this->assertSame('A sharp teaser headline', $loaded['teaser']['title']);
    $this->assertSame('A short card summary that shows where this page is referenced.', $loaded['teaser']['description']);
    $this->assertSame('media:42', $loaded['teaser']['image']);

    // Each key persisted to its OWN dedicated field (not a JSON blob).
    $node = \Drupal::entityTypeManager()->getStorage('node')->load($id);
    $this->assertSame('A sharp teaser headline', $node->get('field_teaser_title')->value);
    $this->assertSame('media:42', $node->get('field_teaser_image')->value);
    // The teaser is not conflated with the SEO/meta block.
    $this->assertArrayNotHasKey('meta', $loaded);
  }

  public function testTeaserClampDropsBlanksAndMalformedImage(): void {
    // Blank values are dropped; a non-media-token image is rejected so a bad
    // value can never reach the renderer.
    $clean = $this->store()->validate([
      'type' => 'landing',
      'title' => 'Clamp',
      'teaser' => [
        'title' => '  Trimmed  ',
        'description' => '',
        'image' => 'https://evil.example/x.png',
      ],
    ]);
    $this->assertSame('Trimmed', $clean['teaser']['title']);
    $this->assertArrayNotHasKey('description', $clean['teaser']);
    $this->assertArrayNotHasKey('image', $clean['teaser']);

    // A page with no usable teaser value carries no teaser block at all.
    $empty = $this->store()->validate([
      'type' => 'landing',
      'title' => 'None',
      'teaser' => ['title' => '   ', 'image' => 'not-a-token'],
    ]);
    $this->assertArrayNotHasKey('teaser', $empty);

    // A well-formed media token survives.
    $ok = $this->store()->validate([
      'type' => 'landing',
      'title' => 'Img',
      'teaser' => ['image' => 'media:7'],
    ]);
    $this->assertSame('media:7', $ok['teaser']['image']);
  }

  public function testTeaserClearsFieldsWhenRemoved(): void {
    $id = $this->store()->store([
      'type' => 'landing',
      'title' => 'Clearable',
      'teaser' => ['title' => 'Set once', 'image' => 'media:1'],
    ]);
    // Re-store without a teaser → the dedicated fields clear (no lingering value).
    $node = \Drupal::entityTypeManager()->getStorage('node')->load($id);
    $this->store()->writeSchema($node, ['type' => 'landing', 'title' => 'Clearable']);
    $node->save();

    $reloaded = $this->store()->load($id);
    $this->assertArrayNotHasKey('teaser', $reloaded);
    $fresh = \Drupal::entityTypeManager()->getStorage('node')->load($id);
    $this->assertTrue($fresh->get('field_teaser_title')->isEmpty());
    $this->assertTrue($fresh->get('field_teaser_image')->isEmpty());
  }

  public function testDirectoryPaginatesFiltersAndBadges(): void {
    for ($i = 0; $i < 15; $i++) {
      $this->store()->store([
        'type' => 'landing',
        'title' => sprintf('Page %02d', $i),
        'sections' => [['component' => 'hero', 'props' => ['heading' => 'H']]],
      ]);
    }
    $this->store()->store([
      'type' => 'landing',
      'title' => 'Findable widget',
      'sections' => [['component' => 'hero', 'props' => ['heading' => 'H']]],
    ]);

    // First window: 12 of 16, with the editorial badge resolved per item.
    $first = $this->store()->directory(0, 12);
    $this->assertSame(16, $first['total']);
    $this->assertCount(12, $first['items']);
    $this->assertSame(0, $first['offset']);
    $this->assertSame(12, $first['limit']);
    $row = $first['items'][0];
    $this->assertArrayHasKey('id', $row);
    $this->assertArrayHasKey('title', $row);
    $this->assertArrayHasKey('url', $row);
    // A moderated bundle → a non-empty state + label (new pages land in draft).
    $this->assertSame('draft', $row['state']);
    $this->assertSame('Draft', $row['state_label']);
    $this->assertFalse($row['has_pending_draft']);

    // Second window: the remaining 4 — total is window-independent.
    $second = $this->store()->directory(12, 12);
    $this->assertSame(16, $second['total']);
    $this->assertCount(4, $second['items']);

    // Case-insensitive title filter narrows total + items together.
    $found = $this->store()->directory(0, 12, 'findable');
    $this->assertSame(1, $found['total']);
    $this->assertCount(1, $found['items']);
    $this->assertSame('Findable widget', $found['items'][0]['title']);

    // Defensive clamps: limit floored to 1, offset floored to 0.
    $clamped = $this->store()->directory(-5, 0);
    $this->assertSame(0, $clamped['offset']);
    $this->assertSame(1, $clamped['limit']);
    $this->assertCount(1, $clamped['items']);
  }

  public function testSaveDraftStampsRevisionCoauthors(): void {
    $id = $this->store()->store(['type' => 'landing', 'title' => 'Provenance']);

    // A save carrying Studio + Agent context records them as revision co-authors
    // (the human is on revision_user, unchanged); only the known keys survive.
    $this->store()->saveDraft(['type' => 'landing', 'title' => 'Provenance'], $id, NULL, NULL, [
      ['actor' => 'studio', 'id' => 'checks'],
      ['actor' => 'agent', 'id' => 'page-repair', 'thread' => 'thr_x', 'junk' => 'dropped'],
      ['no' => 'actor'],
    ]);

    $node = $this->container->get('aincient_pages.moderation')->loadLatestRevision($id, 'aincient_page');
    $records = [];
    foreach ($node->getUntranslated()->get('field_revision_coauthors') as $item) {
      $records[] = json_decode($item->value, TRUE);
    }
    $this->assertSame([
      ['actor' => 'studio', 'id' => 'checks'],
      ['actor' => 'agent', 'id' => 'page-repair', 'thread' => 'thr_x'],
    ], $records, 'Malformed entries and unknown keys are dropped; thread metadata is kept.');

    // A plain edit with no studio/agent context carries no co-authors — the set
    // describes THIS revision, so it clears rather than accumulating.
    $this->store()->saveDraft(['type' => 'landing', 'title' => 'Provenance'], $id, NULL, NULL, NULL);
    $node = $this->container->get('aincient_pages.moderation')->loadLatestRevision($id, 'aincient_page');
    $this->assertCount(0, $node->getUntranslated()->get('field_revision_coauthors'));
  }

  /**
   * The page type is mirrored onto the derived index field on every write.
   *
   * DECISIONS 0329: the type is canonically a key inside the structure JSON,
   * which no entity query can reach — this projection is what makes `collection`
   * listings queryable at all.
   */
  public function testPageTypeMirrorsOntoDerivedField(): void {
    $blog = $this->store()->store(['type' => 'blog', 'title' => 'Post', 'body_md' => 'hi']);
    $landing = $this->store()->store(['type' => 'landing', 'title' => 'Home', 'sections' => []]);

    $this->assertSame('blog', $this->load($blog)->get('field_page_type')->value);
    $this->assertSame('landing', $this->load($landing)->get('field_page_type')->value);
  }

  /**
   * The type is fixed at birth: a later write CANNOT flip it (DECISIONS 0378).
   *
   * Landing and blog are separate content regimes, so a flip can only ever
   * discard the other regime's work — validate() drops sections on a blog and
   * blog fields on a landing. writeSchema is the single write path, so pinning
   * there is what makes the lock authoritative no matter who asks.
   */
  public function testPageTypeIsFixedAtCreation(): void {
    $id = $this->store()->store(['type' => 'blog', 'title' => 'Post', 'body_md' => 'hi']);
    $this->assertSame('blog', $this->load($id)->get('field_page_type')->value);

    $this->store()->update($id, ['type' => 'landing', 'title' => 'Post', 'sections' => []]);

    $this->assertSame('blog', $this->load($id)->get('field_page_type')->value, 'The stored type survives a write that asked for the other type.');
    $this->assertSame('blog', $this->store()->load($id)['type'] ?? NULL, 'The schema the page loads back with is still a blog.');
  }

  /**
   * The pin keeps a blog post in its own regime across an ordinary edit: the
   * body still round-trips, and a `sections` array that rode in on the write is
   * dropped rather than converting the page.
   *
   * The pin fences the TYPE, not the body — a write that omits the blog fields
   * still clears them, exactly as a write that omits a section clears it. That
   * is only reachable by a caller that hand-builds an off-regime schema: both
   * UI paths send the page's true draft, and the flip that used to produce one
   * is now refused up front in applyOps().
   */
  public function testAnEditKeepsABlogPostInItsRegime(): void {
    $id = $this->store()->store(['type' => 'blog', 'title' => 'Post', 'body_md' => 'the article']);

    $this->store()->update($id, [
      'type' => 'landing',
      'title' => 'Post, edited',
      'body_md' => 'the article',
      'sections' => [['component' => 'hero', 'props' => ['variant' => 'centered']]],
    ]);

    $loaded = $this->store()->load($id);
    $this->assertSame('blog', $loaded['type']);
    $this->assertSame('the article', $loaded['body_md'] ?? NULL);
    $this->assertSame('Post, edited', $loaded['title']);
    $this->assertArrayNotHasKey('sections', $loaded, 'A blog post never grows a section stack.');
  }

  /**
   * The derived field is what an entity query filters on — the whole point.
   */
  public function testListingsCanQueryByDerivedType(): void {
    $blog = $this->store()->store(['type' => 'blog', 'title' => 'Post', 'body_md' => 'hi']);
    $this->store()->store(['type' => 'landing', 'title' => 'Home', 'sections' => []]);

    $found = $this->container->get('entity_type.manager')->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'aincient_page')
      ->condition('field_page_type', 'blog')
      ->execute();

    $this->assertSame([$blog], array_values($found), 'Only the blog post matches the listing query.');
  }

  /**
   * A blog post's authored date mirrors onto `created`, the listing sort axis.
   */
  public function testPostDateMirrorsOntoCreated(): void {
    $id = $this->store()->store([
      'type' => 'blog',
      'title' => 'Post',
      'date' => '2024-03-09',
      'body_md' => 'hi',
    ]);

    $this->assertSame('2024-03-09', date('Y-m-d', (int) $this->load($id)->getCreatedTime()));
  }

  /**
   * An unparseable or absent date leaves `created` alone.
   *
   * Deliberately conservative: a typo must never silently reorder the blog, and
   * a post with no date typed in yet keeps its real creation time.
   */
  public function testUnusableDateLeavesCreatedAlone(): void {
    $id = $this->store()->store([
      'type' => 'blog',
      'title' => 'Post',
      'date' => '2024-03-09',
      'body_md' => 'hi',
    ]);
    $stamped = (int) $this->load($id)->getCreatedTime();

    $this->store()->update($id, [
      'type' => 'blog',
      'title' => 'Post',
      'date' => 'sometime last spring',
      'body_md' => 'hi',
    ]);
    $this->assertSame($stamped, (int) $this->load($id)->getCreatedTime(), 'An unparseable date is ignored, not reset to now.');

    $this->store()->update($id, ['type' => 'blog', 'title' => 'Post', 'body_md' => 'hi']);
    $this->assertSame($stamped, (int) $this->load($id)->getCreatedTime(), 'An absent date is ignored too.');
  }

  /**
   * A landing page never touches `created` — only a post carries an author date.
   */
  public function testLandingPageDoesNotTouchCreated(): void {
    $id = $this->store()->store(['type' => 'landing', 'title' => 'Home', 'sections' => []]);
    $stamped = (int) $this->load($id)->getCreatedTime();

    $this->store()->update($id, ['type' => 'landing', 'title' => 'Home', 'date' => '1999-01-01', 'sections' => []]);
    $this->assertSame($stamped, (int) $this->load($id)->getCreatedTime());
  }

  /**
   * Load a page node fresh from storage (past the static cache).
   */
  private function load(string $id): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([(int) $id]);
    return $storage->load($id);
  }

}
