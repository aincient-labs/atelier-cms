<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\aincient_pages\PageContent;
use Drupal\Component\Serialization\Yaml;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Slides section (0567, studies/hero-carousel): the fit rule, eager and
 * lazy loading, a section written with content only, and the save clamps.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class SlidesRenderTest extends KernelTestBase {

  /**
   * Rift's own rift.settings has no schema for `attributes` (contrib gap).
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'file', 'image', 'media', 'link', 'menu_link_content',
    'workflows', 'content_moderation', 'crop', 'focal_point', 'rift',
    'aincient_core', 'atelier', 'aincient_pages',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('crop');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'field', 'media', 'image', 'crop', 'focal_point', 'rift', 'workflows', 'content_moderation', 'aincient_pages']);
    // The shipped Rift view modes, so the slides bands are the real ones.
    $shipped = Yaml::decode((string) file_get_contents($this->root . '/../config/sync/rift.settings.yml'));
    $this->config('rift.settings')->setData($shipped)->save();

    MediaType::create([
      'id' => 'image',
      'label' => 'Image',
      'source' => 'image',
      'source_configuration' => ['source_field' => 'field_media_image'],
    ])->save();
    FieldStorageConfig::create(['field_name' => 'field_media_image', 'entity_type' => 'media', 'type' => 'image'])->save();
    FieldConfig::create([
      'field_name' => 'field_media_image',
      'entity_type' => 'media',
      'bundle' => 'image',
      'label' => 'Image',
      'settings' => ['alt_field' => TRUE, 'file_extensions' => 'png', 'uri_scheme' => 'public'],
    ])->save();
  }

  /** A real PNG of the given size, as an image media token. */
  private function media(int $width, int $height): string {
    $gd = imagecreatetruecolor($width, $height);
    imagefill($gd, 0, 0, imagecolorallocate($gd, 30, 60, 90));
    $path = "public://slide-{$width}x{$height}.png";
    ob_start();
    imagepng($gd);
    file_put_contents($path, ob_get_clean());
    $file = File::create(['uri' => $path, 'status' => 1]);
    $file->save();
    $media = Media::create(['bundle' => 'image', 'name' => 'Slide', 'field_media_image' => ['target_id' => $file->id(), 'alt' => "Slide $width"]]);
    $media->save();
    return 'media:' . $media->id();
  }

  /** Render sections through the page pipeline (the Components preview seam). */
  private function renderSections(array $sections): string {
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(PageSpikeController::class);
    $i = 0;
    foreach ($sections as &$section) {
      $section['id'] ??= sprintf('sec%05d', ++$i);
    }
    return (string) $controller->renderFragment($sections, 'T')->getContent();
  }

  /** The <img> tags of the rendered slides, in order. */
  private static function imgs(string $html): array {
    preg_match_all('/<img\b[^>]*>/', $html, $m);
    return $m[0];
  }

  public function testFitFromTheShapeOfThePicture(): void {
    // C-04: wider than 2:1 shows whole; anything else crops; unknown crops.
    $this->assertSame('whole', PageSpikeController::fitFromSize([2400, 1000]));
    $this->assertSame('crop', PageSpikeController::fitFromSize([2000, 1000]), 'Exactly 2:1 is cut to the band.');
    $this->assertSame('crop', PageSpikeController::fitFromSize([1500, 1000]));
    $this->assertSame('crop', PageSpikeController::fitFromSize([500, 700]));
    $this->assertSame('crop', PageSpikeController::fitFromSize(NULL));

    $this->assertSame([2400, 1000], $this->container->get('aincient_pages.embed_resolver')->dimensions($this->media(2400, 1000)));
  }

  public function testNonImageMediaOnASlideHasNoSizeAndStillRenders(): void {
    // A slide pointing at non-image media (the site's global blocks, a
    // document) must not throw on reading width/height: it has no size, so the
    // slide crops, and the page still renders.
    MediaType::create([
      'id' => 'document',
      'label' => 'Document',
      'source' => 'file',
      'source_configuration' => ['source_field' => 'field_media_file'],
    ])->save();
    FieldStorageConfig::create(['field_name' => 'field_media_file', 'entity_type' => 'media', 'type' => 'file'])->save();
    FieldConfig::create(['field_name' => 'field_media_file', 'entity_type' => 'media', 'bundle' => 'document', 'label' => 'File'])->save();
    file_put_contents('public://doc.txt', 'not a picture');
    $file = File::create(['uri' => 'public://doc.txt', 'status' => 1]);
    $file->save();
    $media = Media::create(['bundle' => 'document', 'name' => 'Doc', 'field_media_file' => ['target_id' => $file->id()]]);
    $media->save();
    $token = 'media:' . $media->id();

    $this->assertNull($this->container->get('aincient_pages.embed_resolver')->dimensions($token));
    $html = $this->renderSections([
      ['component' => 'slides', 'props' => ['slides' => [['image' => $token, 'heading' => 'Doc slide']]]],
    ]);
    $this->assertStringContainsString('Doc slide', $html);
    // The same guard covers every image slot (this one predates Slides).
    $html = $this->renderSections([
      ['component' => 'hero', 'props' => ['variant' => 'split', 'heading' => 'Doc hero', 'image' => $token]],
    ]);
    $this->assertStringContainsString('Doc hero', $html);
  }

  public function testContentOnlySectionWorksOutFitHeightAndLoading(): void {
    $wide = $this->media(2400, 1000);
    $photo = $this->media(1500, 1000);
    $square = $this->media(800, 800);
    // Content only (D-06): no height, overlay or fit anywhere.
    $html = $this->renderSections([
      ['component' => 'slides', 'props' => ['slides' => [
        ['image' => $photo, 'heading' => 'First', 'body' => 'One', 'cta_label' => 'Go', 'cta_url' => '/go'],
        ['image' => $wide, 'heading' => 'Second'],
        ['image' => $square, 'heading' => 'Third', 'fit' => 'whole'],
      ]]],
    ]);

    // One carousel, three slides, controls and the island.
    $this->assertStringContainsString('data-slides="carousel"', $html);
    $this->assertSame(3, substr_count($html, 'data-slides-slide'));
    $this->assertStringContainsString('aria-roledescription="carousel"', $html);
    $this->assertStringContainsString('data-slides-controls', $html);
    $this->assertStringContainsString('/js/slides.js?v=', $html);
    $this->assertStringNotContainsString('data-slides-rotation', $html, 'Autoplay is opt-in (D-05).');

    // Fit: photo crops (default medium band), the wide banner and the slide set
    // to whole show whole.
    $this->assertSame(1, substr_count($html, 'ain-slide--fill'));
    $this->assertSame(2, substr_count($html, 'ain-slide--whole'));
    $this->assertStringContainsString('md:min-h-[60svh]', $html, 'Absent height = medium.');

    // C-07: the first slide eager (and the page's LCP image), the rest lazy.
    $imgs = self::imgs($html);
    $this->assertCount(3, $imgs);
    $this->assertStringContainsString('loading="eager"', $imgs[0]);
    $this->assertStringContainsString('fetchpriority="high"', $imgs[0]);
    $this->assertStringContainsString('loading="lazy"', $imgs[1]);
    $this->assertStringContainsString('loading="lazy"', $imgs[2]);

    // The crop slide uses the medium band; the whole ones the uncut mode
    // (Rift names its styles WxHh for a crop, Nw uncut).
    $this->assertMatchesRegularExpression('/2560w960h|1280w480h/', $imgs[0], 'Medium band is 8:3 on the widest screen.');
    $this->assertDoesNotMatchRegularExpression('/\d+w\d+h/', $imgs[1]);

    // C-03: white text on the fixed scrim; C-07: opening the page = the <h1>.
    $this->assertStringContainsString('bg-gradient-to-t from-black/80 via-black/70 to-black/60', $html);
    $this->assertMatchesRegularExpression('/<h1[^>]*>First<\/h1>/', $html);
    $this->assertMatchesRegularExpression('/<h2[^>]*>Second<\/h2>/', $html);
  }

  public function testOneSlideIsAHeroBandAndOverlayCanBeSwitchedOff(): void {
    $html = $this->renderSections([
      ['component' => 'cta', 'props' => ['heading' => 'Before']],
      ['component' => 'gallery', 'props' => ['images' => [['image' => $this->media(600, 400)]]]],
      ['component' => 'slides', 'props' => ['height' => 'full', 'slides' => [
        ['image' => $this->media(1500, 1000), 'heading' => 'Only', 'overlay' => FALSE],
      ]]],
    ]);
    $this->assertStringContainsString('data-slides="single"', $html);
    $this->assertStringNotContainsString('aria-roledescription="carousel"', $html);
    $this->assertStringNotContainsString('data-slides-controls', $html);
    $this->assertStringContainsString('min-h-svh', $html);
    $this->assertStringNotContainsString('from-black/80', $html, 'overlay: false drops the scrim.');
    $this->assertMatchesRegularExpression('/<h2[^>]*>Only<\/h2>/', $html, 'Not the opener: an h2.');
    // Not the page's first image section (the gallery took the LCP slot), so
    // eager without the priority hint.
    $img = self::imgs($html)[1];
    $this->assertStringContainsString('loading="eager"', $img);
    $this->assertStringNotContainsString('fetchpriority', $img);
  }

  public function testSaveClampsRowsHeightAndFit(): void {
    /** @var \Drupal\aincient_pages\PageStore $store */
    $store = $this->container->get('aincient_pages.store');
    $rows = [];
    for ($i = 1; $i <= 8; $i++) {
      $rows[] = ['image' => '/a.png', 'heading' => "S$i", 'fit' => $i === 1 ? 'whole' : ($i === 2 ? 'stretch' : ''), 'overlay' => $i === 3 ? 'no' : TRUE];
    }
    $out = $store->validate(['type' => 'landing', 'title' => 'T', 'sections' => [
      ['component' => 'slides', 'props' => ['height' => 'giant', 'autoplay' => 'yes', 'opener' => TRUE, 'slides' => $rows]],
    ]])['sections'][0]['props'];
    $this->assertCount(6, $out['slides'], 'At most six slides (C-06).');
    $this->assertArrayNotHasKey('height', $out, 'An unknown height is dropped (absent = medium).');
    $this->assertTrue($out['autoplay']);
    $this->assertArrayNotHasKey('opener', $out, 'opener is renderer-internal, never stored.');
    $this->assertArrayNotHasKey('fit', $out, 'Slides has no section-level fit: a new section is never forced whole.');
    $this->assertSame('whole', $out['slides'][0]['fit']);
    $this->assertArrayNotHasKey('fit', $out['slides'][1], 'An unknown fit is dropped.');
    $this->assertArrayNotHasKey('fit', $out['slides'][2], 'An empty fit means "work it out".');
    $this->assertFalse($out['slides'][2]['overlay']);
    $this->assertSame(PageContent::HEIGHTS, ['medium', 'tall', 'full']);
  }

  /**
   * Stored heroes render exactly as before Slides (D-04: no stored page
   * changes look). The fixture was recorded on cms main (59a98e81) with
   * HERO_FIXTURE_RECORD=1 and is compared byte for byte, with the per-run
   * test-site file path and image token normalised.
   */
  public function testStoredHeroesRenderUnchanged(): void {
    $image = $this->media(1600, 1200);
    $html = $this->renderSections([
      ['id' => 'hero0001', 'component' => 'hero', 'props' => ['variant' => 'centered', 'eyebrow' => 'E', 'heading' => 'Centered with a stored image', 'subheading' => 'S', 'cta_label' => 'Go', 'cta_url' => '/go', 'image' => $image]],
      ['id' => 'hero0002', 'component' => 'hero', 'props' => ['variant' => 'split', 'heading' => 'Split, no fit', 'cta_label' => 'Go', 'cta_url' => '/go', 'image' => $image]],
      ['id' => 'hero0003', 'component' => 'hero', 'props' => ['variant' => 'split', 'heading' => 'Split, whole', 'fit' => 'whole', 'image' => $image]],
    ]);
    preg_match('/<main\b.*<\/main>/s', $html, $m);
    $main = preg_replace(['#/[^"\s]*?/files/#', '/\?h=[0-9a-f]+&amp;itok=[\w-]+/', '/\?itok=[\w-]+/'], ['/FILES/', '?ITOK', '?ITOK'], $m[0] ?? '');
    $fixture = __DIR__ . '/../../fixtures/hero-stored.html';
    if (getenv('HERO_FIXTURE_RECORD')) {
      file_put_contents($fixture, $main);
    }
    $this->assertNotSame('', $main);
    $this->assertSame((string) file_get_contents($fixture), $main);
    $this->assertStringNotContainsString('data-slides', $main);
  }

}
