<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_export\Kernel;

use Drupal\aincient_export\ExportOptions;
use Drupal\aincient_export\ExportResult;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A site with pages archived in one language only exports without a broken
 * link (atelier-cms#60): real pages, the real renderer, the link check on.
 *
 * @group aincient_export
 */
#[RunTestsInSeparateProcesses]
final class ArchivedTranslationExportTest extends KernelTestBase {

  use ContentModerationTestTrait;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'image', 'link', 'menu_link_content', 'path_alias',
    'language', 'content_translation', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_export',
  ];

  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'file', 'menu_link_content', 'path_alias', 'content_moderation_state'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter', 'language', 'aincient_pages']);
    (Role::load(RoleInterface::ANONYMOUS_ID) ?? Role::create(['id' => RoleInterface::ANONYMOUS_ID, 'label' => 'Anonymous']))
      ->grantPermission('access content')->save();

    if (NodeType::load('aincient_page') === NULL) {
      NodeType::create(['type' => 'aincient_page', 'name' => 'Page'])->save();
    }
    $fields = [
      'field_page_structure' => ['string_long', TRUE],
      'field_page_type' => ['string', FALSE],
      'field_teaser_title' => ['string', TRUE],
      'field_teaser_description' => ['string_long', TRUE],
      'field_teaser_image' => ['string', TRUE],
    ];
    foreach ($fields as $name => [$type, $translatable]) {
      // Some of them ship with the module.
      if (FieldStorageConfig::loadByName('node', $name) !== NULL) {
        continue;
      }
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type, 'translatable' => $translatable])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name, 'translatable' => $translatable])->save();
    }

    if (ConfigurableLanguage::load('en') === NULL) {
      ConfigurableLanguage::createFromLangcode('en')->save();
    }
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->config('language.negotiation')
      ->set('url.source', 'path_prefix')
      ->set('url.prefixes', ['en' => '', 'de' => 'de'])
      ->save();
    // The URL processors for languages exist only once the site is multilingual.
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    $this->container->get('content_translation.manager')->setEnabled('node', 'aincient_page', TRUE);
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'aincient_page');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * A page published in English, and in German when $de is given.
   */
  private function page(string $title, ?string $de, string $type = 'landing', array $slots = []): NodeInterface {
    $node = Node::create([
      'type' => 'aincient_page',
      'title' => $title,
      'moderation_state' => 'published',
      'field_page_type' => $type,
      'field_page_structure' => json_encode(['type' => $type, 'title' => $title, 'slots' => $slots]),
    ]);
    $node->save();
    if ($de !== NULL) {
      $node->addTranslation('de', ['title' => $de, 'moderation_state' => 'published'] + $node->toArray())->save();
    }
    return $this->reload($node);
  }

  private function reload(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    return $storage->load($node->id());
  }

  private function archive(NodeInterface $node, string $langcode): void {
    $this->reload($node)->getTranslation($langcode)->set('moderation_state', 'archived')->save();
    $this->assertFalse($this->reload($node)->getTranslation($langcode)->isPublished());
  }

  private function front(NodeInterface $node): void {
    $this->config('system.site')->set('page.front', '/node/' . $node->id())->save();
  }

  private function export(): ExportResult {
    $result = $this->container->get('aincient_export.exporter')
      ->export(new ExportOptions(outDir: $this->siteDirectory . '/export', baseUrl: 'https://example.com', checkIgnore: ['/vfs:*']));
    $this->assertSame([], $result->failures);
    return $result;
  }

  private function html(string $path): string {
    return (string) file_get_contents($this->siteDirectory . '/export/' . $path);
  }

  public function testPagesArchivedInOneLanguage(): void {
    $this->front($this->page('Home', 'Startseite'));
    $events = $this->page('Events', 'Termine');
    $talk = $this->page('Talk', 'Vortrag');
    $post = $this->page('Post', 'Beitrag', 'blog');
    $news = $this->page('News', 'Neuigkeiten', 'landing', [
      ['id' => 'aaaa', 'component' => 'collection', 'mode' => 'index', 'source' => 'blog', 'sort' => 'newest'],
    ]);
    $this->container->get('aincient_pages.site_structure')
      ->publish([['page' => $events->id(), 'children' => [['page' => $talk->id()]]]]);
    MenuLinkContent::create(['title' => 'Agenda', 'link' => ['uri' => 'entity:node/' . $events->id()], 'menu_name' => 'main'])->save();
    $this->archive($events, 'en');
    $this->archive($post, 'en');

    $result = $this->export();

    $this->assertSame([], $result->brokenLinks);
    $this->assertSame([], $result->skipped);
    $this->assertArrayNotHasKey('/node/' . $events->id(), $result->pages);
    $this->assertArrayHasKey('/de/node/' . $events->id(), $result->pages);
    // The pages really carry the parts that used to link to the archived one.
    $this->assertStringContainsString('aria-label="Language"', $this->html('de/node/' . $events->id() . '/index.html'));
    $this->assertStringContainsString('aria-label="Breadcrumb"', $this->html('node/' . $talk->id() . '/index.html'));
    $this->assertStringContainsString('/de/node/' . $events->id(), $this->html('de/node/' . $talk->id() . '/index.html'));
    $this->assertStringNotContainsString('Agenda', $this->html('node/' . $talk->id() . '/index.html'));
    $this->assertStringContainsString('Agenda', $this->html('de/node/' . $talk->id() . '/index.html'));
    $this->assertStringNotContainsString('/node/' . $post->id(), $this->html('node/' . $news->id() . '/index.html'));
    $this->assertStringContainsString('/de/node/' . $post->id(), $this->html('de/node/' . $news->id() . '/index.html'));
  }

  /**
   * The switcher falls back to a language's front page. When that one is
   * archived, too, there is nothing to link to.
   */
  public function testFrontPageArchivedInOneLanguage(): void {
    $home = $this->page('Home', 'Startseite');
    $this->front($home);
    $english = $this->page('English only', NULL);
    $parent = $this->page('Parent', 'Eltern');
    $child = $this->page('Child', 'Kind');
    $this->container->get('aincient_pages.site_structure')
      ->publish([['page' => $parent->id(), 'children' => [['page' => $child->id()]]]]);
    MenuLinkContent::create(['title' => 'Start here', 'link' => ['uri' => 'internal:/'], 'menu_name' => 'main'])->save();
    $this->archive($home, 'de');

    $result = $this->export();

    $this->assertSame([], $result->brokenLinks);
    $this->assertSame(['/de' => 403], $result->skipped);
    $html = $this->html('node/' . $english->id() . '/index.html');
    $this->assertStringContainsString('aria-label="Language"', $html);
    $this->assertStringNotContainsString('href="/de"', $html);
    // "Home" in the breadcrumb and in the menu, too.
    $this->assertStringContainsString('Start here', $html);
    $german = $this->html('de/node/' . $child->id() . '/index.html');
    $this->assertStringContainsString('aria-label="Breadcrumb"', $german);
    $this->assertStringNotContainsString('Start here', $german);
  }

  /**
   * A language the front page has no version in shows the one core falls back
   * to, which is not always the source: here the archived English one.
   */
  public function testFrontPageWithoutATranslationFallsBackToAnArchivedOne(): void {
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('language.negotiation')->set('url.prefixes', ['en' => '', 'de' => 'de', 'fr' => 'fr'])->save();
    $home = Node::create([
      'type' => 'aincient_page',
      'langcode' => 'de',
      'title' => 'Startseite',
      'moderation_state' => 'published',
      'field_page_type' => 'landing',
      'field_page_structure' => json_encode(['type' => 'landing', 'title' => 'Startseite', 'slots' => []]),
    ]);
    $home->save();
    $home->addTranslation('en', ['title' => 'Home', 'moderation_state' => 'published'] + $home->toArray())->save();
    $this->front($home);
    $this->page('Other', 'Andere');
    $this->archive($home, 'en');

    $result = $this->export();

    $this->assertSame(403, $result->skipped['/fr'] ?? NULL);
    $this->assertNotContains('/fr', array_column($result->brokenLinks, 'ref'));
  }

}
