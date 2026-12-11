<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\SiteChrome;
use Drupal\aincient_pages\SiteIdentity;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The logo for dark backgrounds (DECISIONS 0559): each chrome surface picks
 * between the two logos by its resolved background colour, with an override.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class LogoForDarkBackgroundsTest extends KernelTestBase {

  protected static $modules = [
    'system', 'field', 'text', 'file', 'image', 'media', 'user', 'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  private string $logo;
  private string $logoDark;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['field', 'media', 'workflows', 'content_moderation', 'aincient_pages']);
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
      'settings' => ['alt_field' => TRUE, 'file_extensions' => 'png svg', 'uri_scheme' => 'public'],
    ])->save();
    $this->logo = $this->mediaToken('public://brand/logo-ink.svg');
    $this->logoDark = $this->mediaToken('public://brand/logo-white.svg');
  }

  private function mediaToken(string $uri): string {
    $file = File::create(['uri' => $uri, 'filename' => basename($uri), 'filemime' => 'image/svg+xml', 'status' => 1]);
    $file->save();
    $media = Media::create(['bundle' => 'image', 'name' => basename($uri), 'field_media_image' => ['target_id' => $file->id(), 'alt' => 'x']]);
    $media->save();
    return 'media:' . $media->id();
  }

  private function identity(): SiteIdentity {
    return $this->container->get('aincient_pages.site_identity');
  }

  private function chrome(): SiteChrome {
    return $this->container->get('aincient_pages.chrome');
  }

  private function url(string $token): string {
    return $this->identity()->logoUrlForToken($token);
  }

  public function testShippedBrandHasLightHeaderAndDarkFooter(): void {
    // The registry defaults: header on `background`, footer on `foreground`.
    $this->assertFalse($this->chrome()->surfaceIsDark('header'));
    $this->assertTrue($this->chrome()->surfaceIsDark('footer'));
    $this->assertTrue($this->chrome()->surfaceIsDark('panel'));
  }

  public function testWithoutADarkLogoEverySurfaceShowsTheLogo(): void {
    $this->identity()->setLogo($this->logo);
    foreach (['header', 'footer'] as $surface) {
      $props = $this->chrome()->logoProps($surface);
      $this->assertSame($this->url($this->logo), $props['logo_url'], $surface);
      $this->assertSame('', $props['logo_url_dark'], 'no second candidate to re-pick');
    }
  }

  public function testAutoPicksByBackground(): void {
    $this->identity()->setLogo($this->logo);
    $this->identity()->setLogoDark($this->logoDark);

    $header = $this->chrome()->logoProps('header');
    $footer = $this->chrome()->logoProps('footer');
    $this->assertSame($this->url($this->logo), $header['logo_url']);
    $this->assertSame($this->url($this->logoDark), $footer['logo_url']);
    // Both candidates ride along so the studio preview can re-pick.
    $this->assertSame($this->url($this->logo), $footer['logo_url_light']);
    $this->assertSame($this->url($this->logoDark), $footer['logo_url_dark']);
  }

  public function testABrandThatLightensTheFooterGetsTheLogoBack(): void {
    $this->identity()->setLogo($this->logo);
    $this->identity()->setLogoDark($this->logoDark);
    /** @var \Drupal\aincient_pages\BrandRepository $brand */
    $brand = $this->container->get('aincient_pages.brand');
    $this->assertCount(2, $brand->update(['site_footer_bg' => 'var(--muted)', 'neutral_surface' => '#1a1a1a']));

    $this->assertSame($this->url($this->logo), $this->chrome()->logoProps('footer')['logo_url']);
    $this->assertSame($this->url($this->logoDark), $this->chrome()->logoProps('header')['logo_url']);
  }

  public function testOverrideForcesEitherLogo(): void {
    $this->identity()->setLogo($this->logo);
    $this->identity()->setLogoDark($this->logoDark);

    $forced = $this->chrome()->logoProps('header', 'dark');
    $this->assertSame($this->url($this->logoDark), $forced['logo_url']);
    $this->assertSame('', $forced['logo_url_light'], 'a forced pick is never re-picked');
    $this->assertSame($this->url($this->logo), $this->chrome()->logoProps('footer', 'logo')['logo_url']);
  }

  public function testFooterPropsCarryThePickNotTheSetting(): void {
    $this->identity()->setLogo($this->logo);
    $this->identity()->setLogoDark($this->logoDark);
    $this->container->get('aincient_pages.chrome_repository')->update(['footer' => ['logo_variant' => 'logo']]);

    $props = $this->chrome()->footerProps();
    $this->assertSame($this->url($this->logo), $props['logo_url']);
    $this->assertArrayNotHasKey('logo_variant', $props, 'the SDC takes URLs, not the setting');
  }

  public function testUnknownVariantIsRefused(): void {
    $applied = $this->container->get('aincient_pages.chrome_repository')->update(['header' => ['logo_variant' => 'sepia']]);
    $this->assertSame([], $applied);
    $this->assertSame('auto', $this->container->get('aincient_pages.chrome_repository')->header()['logo_variant']);
  }

}
