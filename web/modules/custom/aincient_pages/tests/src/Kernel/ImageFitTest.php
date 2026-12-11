<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\PageStore;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Image fit: crop | whole on image, content, gallery and the split hero
 * (atelier-cms#44, #49).
 *
 * Absent = crop, so a stored section never changes; a NEW placement is saved
 * whole (DECISIONS 0552 D7); an unknown value is dropped. Crop renders the
 * exact markup it did before fit existed.
 *
 * @group aincient
 * @covers \Drupal\aincient_pages\PageStore::validate
 * @covers \Drupal\aincient_pages\PageStore::keepSet
 */
#[RunTestsInSeparateProcesses]
final class ImageFitTest extends KernelTestBase {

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

  private function store(): PageStore {
    return $this->container->get('aincient_pages.store');
  }

  /**
   * Validate sections against a stored page (its keep set).
   */
  private function save(array $sections, array $stored = []): array {
    $keep = PageStore::keepSet(['sections' => $stored]);
    return $this->store()->validate(['type' => 'landing', 'title' => 'T', 'sections' => $sections], $keep)['sections'];
  }

  public function testNewPlacementsAreSavedWhole(): void {
    $out = $this->save([
      ['component' => 'image', 'props' => ['image' => '/a.png']],
      ['component' => 'content', 'props' => ['heading' => 'H', 'image' => '/a.png']],
      ['component' => 'gallery', 'props' => ['images' => [['image' => '/a.png']]]],
      ['component' => 'image', 'props' => ['image' => '/a.png', 'fit' => 'crop']],
      ['component' => 'image', 'props' => ['image' => '/a.png', 'fit' => 'stretch']],
      ['component' => 'hero', 'props' => ['variant' => 'split', 'heading' => 'H', 'image' => '/a.png']],
      ['component' => 'cta', 'props' => ['heading' => 'H']],
    ]);
    $this->assertSame(['whole', 'whole', 'whole', 'crop', 'whole', 'whole'], array_map(static fn($s) => $s['props']['fit'] ?? NULL, array_slice($out, 0, 6)));
    $this->assertArrayNotHasKey('fit', $out[6]['props'], 'A component without fit never gains it.');
  }

  public function testKeptSlotNeverGainsFit(): void {
    $stored = [
      ['id' => 'img00001', 'component' => 'image', 'props' => ['image' => '/a.png']],
      ['id' => 'con00001', 'component' => 'content', 'props' => ['image' => '/a.png', 'fit' => 'whole']],
      ['id' => 'gal00001', 'component' => 'gallery', 'props' => ['images' => [['image' => '/a.png']]]],
    ];
    $incoming = $stored;
    $incoming[2]['props']['fit'] = 'nonsense';
    $out = $this->save($incoming, $stored);
    $this->assertArrayNotHasKey('fit', $out[0]['props'], 'A stored section without fit keeps showing cropped.');
    $this->assertSame('whole', $out[1]['props']['fit']);
    $this->assertArrayNotHasKey('fit', $out[2]['props'], 'An unknown fit on a kept slot is dropped, not defaulted.');

    // "Crop it" / "show the whole picture" flip the setting and nothing else.
    $flip = $stored;
    $flip[0]['props']['fit'] = 'whole';
    $flip[1]['props']['fit'] = 'crop';
    $out = $this->save($flip, $stored);
    $this->assertSame(['image' => '/a.png', 'fit' => 'whole'], $out[0]['props']);
    $this->assertSame('crop', $out[1]['props']['fit']);
  }

  public function testConversionIsANewPlacement(): void {
    $stored = [['id' => 'slot0001', 'component' => 'content', 'props' => ['image' => '/a.png']]];
    $out = $this->save([['id' => 'slot0001', 'component' => 'image', 'props' => ['image' => '/a.png']]], $stored);
    $this->assertSame('whole', $out[0]['props']['fit']);
  }

  public function testNestedImageIsNewOnItsFirstSaveOnly(): void {
    $panel = static fn(array ...$blocks) => ['component' => 'accordion', 'props' => ['panels' => [['label' => 'P', 'blocks' => $blocks]]]];
    $old = ['component' => 'image', 'props' => ['image' => '/old.png']];
    $new = ['component' => 'image', 'props' => ['image' => '/new.png']];

    // A new accordion: every image inside it is new.
    $out = $this->save([$panel($old)]);
    $this->assertSame('whole', $out[0]['props']['panels'][0]['blocks'][0]['props']['fit']);

    // A stored accordion: its stored image stays as it was, an added one is new.
    $stored = [['id' => 'acc00001'] + $panel($old)];
    $out = $this->save([['id' => 'acc00001'] + $panel($old, $new)], $stored);
    $blocks = $out[0]['props']['panels'][0]['blocks'];
    $this->assertArrayNotHasKey('fit', $blocks[0]['props']);
    $this->assertSame('whole', $blocks[1]['props']['fit']);
  }

  /**
   * Render a component with an image slot.
   */
  private function renderSlotted(string $name, array $props): string {
    $catalog = $this->container->get('aincient_pages.catalog')->for('landing');
    $build = [
      '#type' => 'component',
      '#component' => $catalog->pluginId($name),
      '#props' => $props,
      '#slots' => ['image' => ['#type' => 'inline_template', '#template' => '<img src="/a.png" alt="">']],
    ];
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  public function testCropRendersAsBeforeAndWholeDropsTheFrame(): void {
    // The exact frame each component rendered before fit existed.
    $frames = [
      'image' => '<div class="ain-img flex aspect-[4/3] w-full items-center justify-center overflow-hidden rounded-[var(--card-radius)] bg-muted text-muted-foreground shadow-[var(--shadow-lg)] ring-1 ring-border">',
      'content' => '<div class="ain-img w-full rounded-[var(--card-radius)] overflow-hidden shadow-[var(--shadow-lg)] ring-1 ring-border aspect-[4/3]">',
      'hero' => '<div class="ain-img rounded-[var(--card-radius)] shadow-[var(--shadow-2xl)] ring-1 ring-border w-full overflow-hidden aspect-[4/3]">',
    ];
    foreach ($frames as $name => $frame) {
      $props = match ($name) {
        'image' => ['variant' => 'default'],
        'hero' => ['variant' => 'split', 'heading' => 'H'],
        default => ['variant' => 'image-right', 'heading' => 'H'],
      };
      $this->assertStringContainsString($frame, $this->renderSlotted($name, $props), "$name without fit");
      $this->assertStringContainsString($frame, $this->renderSlotted($name, $props + ['fit' => 'crop']), "$name crop");
      $whole = $this->renderSlotted($name, $props + ['fit' => 'whole']);
      $this->assertStringContainsString('ain-img--whole', $whole);
      $this->assertStringNotContainsString('aspect-[4/3]', $whole, "$name whole has no 4:3 frame");
    }
  }

  public function testGalleryWholeFitsEachImageInAnEvenTile(): void {
    $images = [['image' => '/one.png', 'caption' => 'One']];
    $grid = function (array $p) use ($images): string {
      $build = [
        '#type' => 'component',
        '#component' => $this->container->get('aincient_pages.catalog')->for('landing')->pluginId('gallery'),
        '#props' => $p + ['images' => $images],
      ];
      return (string) $this->container->get('renderer')->renderInIsolation($build);
    };
    $crop = $grid(['variant' => 'grid']);
    $this->assertStringContainsString('class="aspect-[4/3] h-full w-full object-cover transition duration-300 hover:scale-105"', $crop);
    $this->assertStringNotContainsString('ain-tile--whole', $crop);
    $whole = $grid(['variant' => 'grid', 'fit' => 'whole']);
    $this->assertStringContainsString('<div class="ain-tile--whole aspect-[4/3] w-full bg-muted"><img src="/one.png" alt="One"></div>', $whole);
    $this->assertStringNotContainsString('ain-tile--whole', $grid(['variant' => 'carousel', 'fit' => 'whole']), 'The carousel ignores fit.');
  }

  public function testLogosSize(): void {
    $render = function (array $p): string {
      $build = [
        '#type' => 'component',
        '#component' => $this->container->get('aincient_pages.catalog')->for('landing')->pluginId('logos'),
        '#props' => $p + ['logos' => [['name' => 'Acme', 'image' => '/acme.png']]],
      ];
      return (string) $this->container->get('renderer')->renderInIsolation($build);
    };
    $this->assertStringContainsString('class="h-8 w-auto object-contain', $render([]), 'Absent = medium, as before.');
    foreach (['small' => 'h-6', 'medium' => 'h-8', 'large' => 'h-12'] as $size => $class) {
      $this->assertStringContainsString('class="' . $class . ' w-auto object-contain', $render(['size' => $size]));
    }
    $out = $this->save([
      ['component' => 'logos', 'props' => ['size' => 'huge', 'logos' => []]],
      ['component' => 'logos', 'props' => ['size' => 'large', 'logos' => []]],
    ]);
    $this->assertArrayNotHasKey('size', $out[0]['props']);
    $this->assertSame('large', $out[1]['props']['size']);
  }

}
