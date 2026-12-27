<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\BrandRepository;
use Drupal\aincient_pages\ConsentSettings;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the GDPR consent model: categories + when the banner is needed.
 *
 * The key property is that the banner is HONEST — it appears only when a
 * non-essential third party is actually loaded. Under Google font delivery the
 * "fonts" category is active and the banner shows; under self-host (nothing
 * leaves the origin) it does not.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class ConsentSettingsTest extends KernelTestBase {

  protected static $modules = ['system', 'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages'];

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function consent(): ConsentSettings {
    return $this->container->get('aincient_pages.consent');
  }

  private function brand(): BrandRepository {
    return $this->container->get('aincient_pages.brand');
  }

  public function testBannerSilentOnFreshInstall(): void {
    // Fonts always come from the site itself (0663), so nothing leaves the
    // origin, no non-essential category is active and no banner shows. The
    // honest default is silence, not consent theatre.
    $this->assertFalse($this->consent()->isActive());
  }

  public function testConsentCookieIsPerSite(): void {
    $this->config('system.site')->set('uuid', 'site-a')->save();
    $a = $this->consent()->cookieName();
    $this->config('system.site')->set('uuid', 'site-b')->save();
    $this->assertNotSame($a, $this->consent()->cookieName());
    $this->assertStringNotContainsString('site-b', $this->consent()->cookieName(), 'The uuid itself is not exposed.');
  }

  public function testNecessaryIsAlwaysRequiredAndPlaceholdersInactive(): void {
    $necessary = $this->categoryById('necessary');
    $this->assertTrue($necessary['required']);
    $this->assertTrue($necessary['active']);

    // Analytics/embeds are shown for transparency but inactive until built.
    $this->assertFalse($this->categoryById('analytics')['active']);
    $this->assertFalse($this->categoryById('embeds')['active']);
  }

  public function testConfigJsonCarriesCookieAndCategories(): void {
    $this->config('system.site')->set('uuid', 'site-under-test')->save();
    $config = json_decode($this->consent()->configJson(), TRUE);
    $this->assertSame($this->container->get('aincient_pages.consent')->cookieName(), $config['cookie']);
    $this->assertStringStartsWith(ConsentSettings::COOKIE . '_', $config['cookie'], 'Scoped per site (0513).');
    $ids = array_column($config['categories'], 'id');
    $this->assertSame(['necessary', 'analytics', 'embeds'], $ids);
  }

  /**
   * Fetch one category descriptor by id.
   */
  private function categoryById(string $id): array {
    foreach ($this->consent()->categories() as $category) {
      if ($category['id'] === $id) {
        return $category;
      }
    }
    $this->fail("No consent category '$id'");
  }

}
