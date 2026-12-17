<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A button with a label and no link renders as a plain, unlinked element, not
 * an `<a href="#">` that jumps to the top (DECISIONS 0576, owner call
 * 2026-12-16): visible, does nothing, and Checks warns about it.
 *
 * @group aincient_pages
 */
#[RunTestsInSeparateProcesses]
final class UnlinkedButtonRenderTest extends KernelTestBase {

  protected static $modules = [
    'system',
    'user',
    'link',
    'menu_link_content',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function renderComponent(string $name, array $props): string {
    $build = [
      '#type' => 'component',
      '#component' => $this->container->get('aincient_pages.catalog')->for('landing')->pluginId($name),
      '#props' => $props,
    ];
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * @return iterable<string, array{string, array, string}>
   */
  public static function buttons(): iterable {
    yield 'hero split' => ['hero', ['variant' => 'split', 'heading' => 'H', 'cta_label' => 'Get tickets', 'secondary_label' => 'Learn more'], 'Get tickets'];
    yield 'hero centered' => ['hero', ['variant' => 'centered', 'heading' => 'H', 'cta_label' => 'Get tickets', 'secondary_label' => 'Learn more'], 'Get tickets'];
    yield 'cta' => ['cta', ['heading' => 'H', 'cta_label' => 'Get tickets'], 'Get tickets'];
    yield 'banner' => ['banner', ['heading' => 'H', 'cta_label' => 'Get tickets'], 'Get tickets'];
    yield 'content' => ['content', ['variant' => 'text-only', 'heading' => 'H', 'cta_label' => 'Get tickets'], 'Get tickets'];
    yield 'slides' => ['slides', ['slides' => [['heading' => 'H', 'cta_label' => 'Get tickets', 'secondary_label' => 'Learn more']]], 'Get tickets'];
    yield 'pricing' => ['pricing', ['heading' => 'H', 'tiers' => [['name' => 'Day', 'price' => '10', 'cta_label' => 'Get tickets']]], 'Get tickets'];
    yield 'features' => ['features', ['heading' => 'H', 'features' => [['title' => 'T', 'cta_label' => 'Get tickets']]], 'Get tickets'];
  }

  /**
   * @dataProvider buttons
   */
  public function testUnlinkedButtonIsShownWithoutALink(string $component, array $props, string $label): void {
    $html = $this->renderComponent($component, $props);
    $this->assertStringContainsString($label, $html, 'The button is still shown.');
    $this->assertStringNotContainsString('href="#"', $html, 'No link that jumps to the top.');
    $this->assertMatchesRegularExpression('~<span[^>]*>\s*' . preg_quote($label, '~') . '~', $html);
  }

  public function testLinkedButtonStaysALink(): void {
    $html = $this->renderComponent('hero', ['variant' => 'centered', 'heading' => 'H', 'cta_label' => 'Get tickets', 'cta_url' => '/eval-tickets']);
    $this->assertMatchesRegularExpression('~<a href="/eval-tickets"[^>]*>\s*Get tickets~', $html);
  }

}
