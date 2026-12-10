<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The site header's narrow-screen menu (atelier-cms#40).
 *
 * Below md the Primary nav is hidden; the same menu opens from a native
 * <details> disclosure instead. The desktop nav must be untouched (no breaking
 * change), every menu level must be reachable in the panel, a header without a
 * menu gets no button, and the shell loads the island only when the
 * disclosure rendered.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class SiteHeaderMobileMenuTest extends KernelTestBase {

  protected static $modules = [
    'system',
    'user',
    'link',
    'menu_link_content',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  private const NAV = [
    ['label' => 'About', 'url' => '/about', 'below' => []],
    ['label' => 'Products', 'url' => '/products', 'below' => [
      ['label' => 'Sensors', 'url' => '/products/sensors', 'below' => []],
    ]],
    // An untranslated parent (empty url) that still has children.
    ['label' => 'Labs', 'url' => '', 'below' => [
      ['label' => 'Research', 'url' => '/labs/research', 'below' => []],
    ]],
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function renderHeader(array $props): string {
    $build = [
      '#type' => 'component',
      '#component' => 'atelier:site-header',
      '#props' => $props + ['name' => 'Acme', 'logo_url' => ''],
    ];
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  private function dom(string $html): \DOMXPath {
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    return new \DOMXPath($doc);
  }

  public function testDesktopNavIsUnchangedAndMobileMenuIsAdded(): void {
    $html = $this->renderHeader(['nav' => self::NAV]);
    $x = $this->dom($html);

    // The desktop nav keeps its exact classes: hidden below md, flex above.
    $desktop = $x->query('//header/div/nav[@aria-label="Primary"]');
    $this->assertSame(1, $desktop->length);
    $this->assertStringStartsWith('hidden md:flex ', $desktop->item(0)->getAttribute('class'));

    // One disclosure, hidden from md up, with a labelled summary.
    $details = $x->query('//details[@data-site-menu]');
    $this->assertSame(1, $details->length);
    $this->assertStringContainsString('md:hidden', $details->item(0)->getAttribute('class'));
    $this->assertSame('Menu', trim($x->query('.//summary', $details->item(0))->item(0)->textContent));

    // The panel is the second Primary nav; only one is displayed at a time.
    $panel = $x->query('.//nav[@aria-label="Primary"]', $details->item(0));
    $this->assertSame(1, $panel->length);

    // Every level is in the panel as a link, children included.
    $links = [];
    foreach ($x->query('.//a', $panel->item(0)) as $a) {
      $links[$a->textContent] = $a->getAttribute('href');
    }
    $this->assertSame([
      'About' => '/about',
      'Products' => '/products',
      'Sensors' => '/products/sensors',
      'Research' => '/labs/research',
    ], $links);
    // The untranslated parent is a heading, not a dead link or control.
    $this->assertSame(1, $x->query('.//span[normalize-space()="Labs"]', $panel->item(0))->length);
  }

  public function testNoMenuMeansNoButton(): void {
    $html = $this->renderHeader(['nav' => []]);
    $this->assertStringNotContainsString('data-site-menu', $html);
    $this->assertStringNotContainsString('aria-label="Primary"', $html);
  }

  public function testHeaderStackingIsUnchangedWhileClosed(): void {
    // Sticky: exactly as before.
    $sticky = $this->dom($this->renderHeader(['nav' => self::NAV]))->query('//header')->item(0);
    $this->assertStringStartsWith('sticky top-0 z-30 border-b', $sticky->getAttribute('class'));
    // Not sticky: positioned for the panel, raised only while the menu is open.
    $static = $this->dom($this->renderHeader(['nav' => self::NAV, 'sticky' => FALSE]))->query('//header')->item(0);
    $this->assertStringStartsWith('relative has-[details[open]]:z-30 border-b', $static->getAttribute('class'));
  }

  public function testShellLoadsTheIslandOnlyWithTheMenu(): void {
    $controller = PageSpikeController::create($this->container);
    $island = '#<script src="[^"]*/js/site-menu\.js\?v=[0-9a-f]{12}" defer></script>#';

    $with = (string) $controller->renderChrome(['name' => 'Acme', 'logo_url' => '', 'nav' => self::NAV], [])->getContent();
    $this->assertMatchesRegularExpression($island, $with);

    $without = (string) $controller->renderChrome(['name' => 'Acme', 'logo_url' => '', 'nav' => []], [])->getContent();
    $this->assertDoesNotMatchRegularExpression($island, $without);
  }

}
