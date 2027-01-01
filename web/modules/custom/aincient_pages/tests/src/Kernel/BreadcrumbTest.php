<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\aincient_pages\SiteStructure;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Breadcrumbs follow the site structure (DECISIONS 0556, D-04, D-05; plan m2-e3).
 *
 * The markup is a labelled nav with an ordered list and the current page
 * marked; a trail shows only on nested pages with the header's switch on; and
 * its cache metadata names the structure, the switch and every page in it.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class BreadcrumbTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'text', 'link', 'file',
    'node', 'path', 'path_alias', 'menu_link_content',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'workflows', 'content_moderation', 'aincient_pages']);

  }

  private function page(string $title): NodeInterface {
    $node = $this->container->get('entity_type.manager')->getStorage('node')->create([
      'type' => 'aincient_page',
      'title' => $title,
      'status' => 1,
    ]);
    $node->save();
    return $node;
  }

  private function dom(string $html): \DOMXPath {
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    return new \DOMXPath($doc);
  }

  public function testMarkupIsALabelledOrderedListWithTheCurrentPageMarked(): void {
    $build = [
      '#type' => 'component',
      '#component' => 'atelier:breadcrumb',
      '#props' => [
        'items' => [['label' => 'Home', 'url' => '/'], ['label' => 'Services', 'url' => '/services']],
        'current' => 'Web design',
      ],
    ];
    $x = $this->dom((string) $this->container->get('renderer')->renderInIsolation($build));
    $nav = $x->query('//nav[@aria-label="Breadcrumb"]');
    $this->assertSame(1, $nav->length);
    $items = $x->query('./ol/li', $nav->item(0));
    $this->assertSame(3, $items->length);
    $links = [];
    foreach ($x->query('.//a', $nav->item(0)) as $a) {
      $links[trim($a->textContent)] = $a->getAttribute('href');
    }
    $this->assertSame(['Home' => '/', 'Services' => '/services'], $links);
    $current = $x->query('./span[@aria-current="page"]', $items->item(2));
    $this->assertSame('Web design', trim($current->item(0)->textContent));
    // Separators are decoration only.
    foreach ($x->query('.//svg', $nav->item(0)) as $svg) {
      $this->assertSame('true', $svg->getAttribute('aria-hidden'));
    }
  }

  public function testTrailShowsOnNestedPagesOnlyAndCarriesItsCacheTags(): void {
    $services = $this->page('Services');
    $web = $this->page('Web design');
    /** @var \Drupal\aincient_pages\SiteStructure $structure */
    $structure = $this->container->get('aincient_pages.site_structure');
    $structure->publish([['page' => $services->id(), 'children' => [['page' => $web->id()]]]]);

    $chrome = $this->container->get('aincient_pages.chrome');
    $this->assertNull($chrome->breadcrumb($services), 'A top-level page has no trail.');

    $crumb = $chrome->breadcrumb($web);
    $this->assertNotNull($crumb);
    $this->assertSame('Web design', $crumb['props']['current']);
    $this->assertSame(['Home', 'Services'], array_column($crumb['props']['items'], 'label'));
    $tags = $crumb['cache']->getCacheTags();
    foreach (['config:system.menu.' . SiteStructure::MENU, 'config:aincient_pages.chrome', 'node:' . $services->id(), 'node:' . $web->id()] as $tag) {
      $this->assertContains($tag, $tags);
    }

    // The header switch turns the trail off (D-05).
    $this->config('aincient_pages.chrome')->set('header.breadcrumbs', FALSE)->save();
    $this->assertNull($chrome->breadcrumb($web));
  }

  public function testArchivedParentIsNamedButNotLinked(): void {
    $services = $this->page('Services');
    $web = $this->page('Web design');
    $this->container->get('aincient_pages.site_structure')
      ->publish([['page' => $services->id(), 'children' => [['page' => $web->id()]]]]);
    $services->setUnpublished()->save();

    $crumb = $this->container->get('aincient_pages.chrome')->breadcrumb($web);
    $this->assertSame(['label' => 'Services', 'url' => ''], $crumb['props']['items'][1]);

    $build = ['#type' => 'component', '#component' => 'atelier:breadcrumb', '#props' => $crumb['props']];
    $x = $this->dom((string) $this->container->get('renderer')->renderInIsolation($build));
    $this->assertSame(1, $x->query('//nav//a')->length);
    $this->assertSame('Services', trim($x->query('//nav/ol/li')->item(1)->textContent));
  }

  public function testChromePreviewShowsASampleTrailWhenTheDraftSwitchIsOn(): void {
    $controller = PageSpikeController::create($this->container);
    $on = (string) $controller->renderChrome(['name' => 'Acme', 'logo_url' => '', 'nav' => [], 'breadcrumbs' => TRUE], [])->getContent();
    $this->assertStringContainsString('aria-label="Breadcrumb"', $on);
    $off = (string) $controller->renderChrome(['name' => 'Acme', 'logo_url' => '', 'nav' => [], 'breadcrumbs' => FALSE], [])->getContent();
    $this->assertStringNotContainsString('aria-label="Breadcrumb"', $off);
  }

}
