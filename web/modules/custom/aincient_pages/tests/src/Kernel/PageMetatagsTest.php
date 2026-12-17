<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Aincient\PageModel\PageSchemaCodec;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests PageMetatags: the tag set the chrome-less page shell renders.
 *
 * The regression it guards (issue #29): the shell asked metatag's ENTITY
 * default chain, which never reaches `metatag.metatag_defaults.front`, so the
 * home page canonicalised to the node's own URL — `/node/1` on a site with no
 * alias, which is what visitors got when they shared it.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PageMetatagsTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'text', 'token', 'path', 'path_alias', 'node',
    'metatag', 'file', 'image', 'media', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'metatag']);
    NodeType::create(['type' => 'aincient_page', 'name' => 'AIncient page'])->save();
  }

  private function metatags(): \Drupal\aincient_pages\PageMetatags {
    return $this->container->get('aincient_pages.metatags');
  }

  private function makePage(string $title): Node {
    $node = Node::create(['type' => 'aincient_page', 'title' => $title, 'status' => 1]);
    $node->save();
    return $node;
  }

  /** Points the effective front page at an internal path. */
  private function setFront(string $path): void {
    $this->config('system.site')->set('page.front', $path)->save();
  }

  /**
   * The front page canonicalises to the SITE ROOT, not to its node URL.
   */
  public function testFrontPageUsesFrontDefaults(): void {
    $node = $this->makePage('Home');
    $this->setFront('/node/' . $node->id());

    $tags = $this->metatags()->tags($node);
    $this->assertSame('[site:url]', $tags['canonical_url']);
    $this->assertSame('[site:url]', $tags['shortlink']);
  }

  /**
   * The front page's title names the NODE, not the current request.
   *
   * The global default title is `[current-page:title] | [site:name]`, which
   * metatag's entity chain overrides with `[node:title]` everywhere except the
   * front page. `[current-page:title]` reads the current ROUTE: empty under CLI
   * (the static export), the audit endpoint's under Checks — so the home page
   * rendered and graded as "| Site", and a draft title edit never reached it.
   */
  public function testFrontPageTitleResolvesFromTheNode(): void {
    $node = $this->makePage('Home');
    $this->setFront('/node/' . $node->id());

    $this->assertSame('[node:title] | [site:name]', $this->metatags()->tags($node)['title']);

    // An unsaved title edit (Checks grades a clone) is what resolves.
    $draft = clone $node;
    $draft->setTitle('A Calm Place to Write and Publish');
    $title = $this->container->get('token')->replace($this->metatags()->tags($draft)['title'], ['node' => $draft]);
    $this->assertStringStartsWith('A Calm Place to Write and Publish | ', $title);
  }

  /**
   * Every other page keeps its own canonical — the front default is not global.
   */
  public function testInnerPageKeepsNodeCanonical(): void {
    $front = $this->makePage('Home');
    $inner = $this->makePage('Rooms');
    $this->setFront('/node/' . $front->id());

    $tags = $this->metatags()->tags($inner);
    $this->assertSame('[node:url]', $tags['canonical_url']);
    $this->assertArrayNotHasKey('shortlink', $tags);
  }

  /**
   * A front page configured by ALIAS is still recognised as the front page.
   *
   * The identity slots always resolve to `/node/<id>`, but an operator editing
   * system.site by hand can point it at an alias.
   */
  public function testFrontPageConfiguredByAlias(): void {
    $node = $this->makePage('Home');
    $this->container->get('entity_type.manager')->getStorage('path_alias')->create([
      'path' => '/node/' . $node->id(),
      'alias' => '/welcome',
    ])->save();
    $this->setFront('/welcome');

    $this->assertTrue($this->metatags()->isFrontPage($node));
    $this->assertSame('[site:url]', $this->metatags()->tags($node)['canonical_url']);
  }

  /**
   * The page's OWN override still wins over the front-page default.
   */
  public function testPageOverrideBeatsFrontDefault(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_metatag',
      'entity_type' => 'node',
      'type' => 'metatag',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_metatag',
      'entity_type' => 'node',
      'bundle' => 'aincient_page',
    ])->save();

    $node = $this->makePage('Home');
    $node->set('field_metatag', json_encode(['canonical_url' => 'https://example.com/custom']))->save();
    $this->setFront('/node/' . $node->id());

    $this->assertSame('https://example.com/custom', $this->metatags()->tags($node)['canonical_url']);
  }

  /**
   * No front page configured (or a slot pointing elsewhere) → node defaults.
   */
  public function testNoFrontPageConfigured(): void {
    $node = $this->makePage('Home');
    $this->setFront('');

    $this->assertFalse($this->metatags()->isFrontPage($node));
    $this->assertSame('[node:url]', $this->metatags()->tags($node)['canonical_url']);
  }

  /**
   * Adds the page-schema fields (+ field_metatag) a real install ships.
   */
  private function addPageFields(): void {
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string_long'])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page'])->save();
    }
    FieldStorageConfig::create(['field_name' => 'field_metatag', 'entity_type' => 'node', 'type' => 'metatag'])->save();
    FieldConfig::create(['field_name' => 'field_metatag', 'entity_type' => 'node', 'bundle' => 'aincient_page'])->save();
  }

  /**
   * A saved landing page whose opener is a hero with this subheading.
   */
  private function makeLanding(string $subheading, array $meta = []): Node {
    $split = PageSchemaCodec::split(['type' => 'landing', 'sections' => [
      ['id' => 's1', 'component' => 'hero', 'props' => ['heading' => 'Wild prints', 'subheading' => $subheading]],
    ]], FALSE);
    $node = Node::create([
      'type' => 'aincient_page',
      'title' => 'Prints',
      'status' => 1,
      'field_page_structure' => json_encode($split['structure']),
      'field_page_content' => json_encode($split['content']),
      'field_metatag' => $meta === [] ? NULL : json_encode($meta),
    ]);
    $node->save();
    return $node;
  }

  /**
   * The description the page actually renders (tokens resolved).
   */
  private function renderedDescription(Node $node): string {
    $elements = $this->container->get('metatag.manager')->generateRawElements($this->metatags()->tags($node), $node);
    foreach ($elements as $element) {
      if (($element['#attributes']['name'] ?? NULL) === 'description') {
        return (string) $element['#attributes']['content'];
      }
    }
    return '';
  }

  /**
   * No description set: the page renders one derived from its opener.
   *
   * The node default `[node:summary]` reads a body field an aincient_page
   * never has, so before the fallback this page rendered no description.
   */
  public function testMissingDescriptionFallsBackToContent(): void {
    $this->addPageFields();
    $node = $this->makeLanding('Archival prints of quiet places &amp; wild things.');

    $this->assertSame('Archival prints of quiet places & wild things.', $this->renderedDescription($node));
    // Nothing is stored: the page still has no description of its own.
    $this->assertSame([], $this->container->get('metatag.manager')->tagsFromEntity($node));
  }

  /**
   * A description the owner (or agent) wrote always wins.
   */
  public function testOwnDescriptionWins(): void {
    $this->addPageFields();
    $node = $this->makeLanding('From the content.', ['description' => 'Written by the owner.']);

    $this->assertSame('Written by the owner.', $this->renderedDescription($node));
  }

  /**
   * A site default that resolves to text is a deliberate choice: kept.
   */
  public function testResolvingSiteDefaultWins(): void {
    $this->addPageFields();
    $defaults = $this->container->get('entity_type.manager')->getStorage('metatag_defaults')->load('node');
    $defaults->set('tags', ['description' => 'Site-wide: [node:title]'] + $defaults->get('tags'))->save();
    $node = $this->makeLanding('From the content.');

    $this->assertSame('Site-wide: Prints', $this->renderedDescription($node));
  }

  /**
   * The front page (whose defaults carry no description) gets it too.
   */
  public function testFrontPageFallsBackToContent(): void {
    $this->addPageFields();
    $node = $this->makeLanding('The home of quiet prints.');
    $this->setFront('/node/' . $node->id());

    $this->assertSame('The home of quiet prints.', $this->renderedDescription($node));
  }

}
