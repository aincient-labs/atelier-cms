<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\AnalyticsSettings;
use Drupal\aincient_pages\ConsentSettings;
use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Bring-your-own analytics (DECISIONS 0550).
 *
 * The contract:
 *  - a fresh install has no provider and renders no tag;
 *  - every field is validated, markup and non-https never get through;
 *  - a connected provider renders ONE consent-gated tag on a live page, and
 *    turns the consent banner's Analytics category on;
 *  - a waiver (cookieless providers only) renders a plain script and brings
 *    up no banner;
 *  - studio surfaces (previews) never render the tag.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class AnalyticsSettingsTest extends KernelTestBase {

  protected static $modules = ['system', 'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages'];

  private const UUID = '4f8e2c1a-1b2c-4d3e-8f90-123456789abc';

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function analytics(): AnalyticsSettings {
    return $this->container->get('aincient_pages.analytics');
  }

  private function consent(): ConsentSettings {
    return $this->container->get('aincient_pages.consent');
  }

  /**
   * Validate and save; fails the test on a validation error.
   */
  private function connect(array $input): void {
    $result = AnalyticsSettings::validate($input);
    $this->assertSame([], $result['errors']);
    $this->analytics()->save($result['settings']);
  }

  public function testFreshInstallHasNoProviderAndNoTag(): void {
    $this->assertSame('none', $this->analytics()->provider());
    $this->assertNull($this->analytics()->scriptAttributes());
    $this->assertSame('', $this->analytics()->tagHtml());
    $this->assertFalse($this->consent()->isActive());
  }

  public function testUmamiRendersOneGatedTagAndTurnsTheBannerOn(): void {
    $this->connect(['provider' => 'umami', 'umami' => ['script_url' => 'https://cloud.umami.is/script.js', 'website_id' => self::UUID]]);
    $this->assertSame(
      '<script type="text/plain" data-consent="analytics" data-src="https://cloud.umami.is/script.js" data-website-id="' . self::UUID . '"></script>',
      $this->analytics()->tagHtml(),
    );
    $this->assertTrue($this->consent()->isActive());
    $analytics = $this->category('analytics');
    $this->assertTrue($analytics['active']);
    $this->assertStringContainsString('Umami', $analytics['desc']);
  }

  public function testPlausibleDefaultsItsScript(): void {
    $this->connect(['provider' => 'plausible', 'plausible' => ['domain' => 'example.com', 'script_url' => '']]);
    $attributes = $this->analytics()->scriptAttributes();
    $this->assertSame(AnalyticsSettings::PLAUSIBLE_DEFAULT_SCRIPT, $attributes['data-src']);
    $this->assertSame('example.com', $attributes['data-domain']);
  }

  public function testMatomoUsesOurLoaderAndCannotBeWaived(): void {
    $this->connect(['provider' => 'matomo', 'waive_consent' => TRUE, 'matomo' => ['url' => 'https://matomo.example.com/', 'site_id' => '3']]);
    $attributes = $this->analytics()->scriptAttributes();
    $this->assertStringEndsWith('/aincient_pages/' . AnalyticsSettings::MATOMO_LOADER, $attributes['data-src']);
    $this->assertFileExists($this->container->get('extension.list.module')->getPath('aincient_pages') . '/' . AnalyticsSettings::MATOMO_LOADER);
    $this->assertSame('https://matomo.example.com/', $attributes['data-matomo-url']);
    $this->assertSame('3', $attributes['data-site-id']);
    $this->assertSame('text/plain', $attributes['type'], 'Matomo always waits for consent.');
    $this->assertFalse($this->analytics()->get()['waive_consent']);
  }

  public function testGoogleUsesOurLoaderAndCannotBeWaived(): void {
    // Lower case is accepted and stored as Google writes it.
    $this->connect(['provider' => 'google', 'waive_consent' => TRUE, 'google' => ['measurement_id' => 'g-ab12cd34ef']]);
    $attributes = $this->analytics()->scriptAttributes();
    $this->assertStringEndsWith('/aincient_pages/' . AnalyticsSettings::GOOGLE_LOADER, $attributes['data-src']);
    $this->assertFileExists($this->container->get('extension.list.module')->getPath('aincient_pages') . '/' . AnalyticsSettings::GOOGLE_LOADER);
    $this->assertSame('G-AB12CD34EF', $attributes['data-measurement-id']);
    $this->assertSame('text/plain', $attributes['type'], 'Google Analytics always waits for consent.');
    $this->assertFalse($this->analytics()->get()['waive_consent']);
    $this->assertTrue($this->consent()->isActive());
    $this->assertStringContainsString('Google Analytics', $this->category('analytics')['desc']);
  }

  /**
   * No gated tag carries a src: nothing a browser could fetch before consent.
   */
  public function testGatedTagsNeverCarryASrc(): void {
    $inputs = [
      ['provider' => 'umami', 'umami' => ['script_url' => 'https://cloud.umami.is/script.js', 'website_id' => self::UUID]],
      ['provider' => 'plausible', 'plausible' => ['domain' => 'example.com']],
      ['provider' => 'matomo', 'matomo' => ['url' => 'https://matomo.example.com/', 'site_id' => '3']],
      ['provider' => 'google', 'google' => ['measurement_id' => 'G-AB12CD34EF']],
      ['provider' => 'posthog', 'posthog' => ['api_key' => 'phc_abcdefghijklmnopqrstuvwxyz']],
      ['provider' => 'custom', 'custom' => ['script_url' => 'https://s.example.com/s.js']],
    ];
    foreach ($inputs as $input) {
      $this->connect($input);
      $attributes = $this->analytics()->scriptAttributes();
      $this->assertArrayNotHasKey('src', $attributes, $input['provider']);
      $this->assertNotEmpty($attributes['data-src'], $input['provider']);
      $this->assertDoesNotMatchRegularExpression('/\ssrc=/', $this->analytics()->tagHtml(), $input['provider']);
    }
  }

  public function testPosthogUsesOurLoaderDefaultsToEuAndCannotBeWaived(): void {
    $this->connect(['provider' => 'posthog', 'waive_consent' => TRUE, 'posthog' => ['api_key' => 'phc_' . str_repeat('a1B2', 8), 'host' => '']]);
    $attributes = $this->analytics()->scriptAttributes();
    $this->assertStringEndsWith('/aincient_pages/' . AnalyticsSettings::POSTHOG_LOADER, $attributes['data-src']);
    $this->assertFileExists($this->container->get('extension.list.module')->getPath('aincient_pages') . '/' . AnalyticsSettings::POSTHOG_LOADER);
    $this->assertSame(AnalyticsSettings::POSTHOG_DEFAULT_HOST, $attributes['data-api-host']);
    $this->assertSame('phc_' . str_repeat('a1B2', 8), $attributes['data-api-key']);
    $this->assertSame('text/plain', $attributes['type'], 'PostHog always waits for consent.');
    $this->assertFalse($this->analytics()->get()['waive_consent']);

    // A self-hosted address keeps its own host, without a trailing slash.
    $this->connect(['provider' => 'posthog', 'posthog' => ['api_key' => 'phc_' . str_repeat('a1B2', 8), 'host' => 'https://ph.example.com/']]);
    $this->assertSame('https://ph.example.com', $this->analytics()->scriptAttributes()['data-api-host']);
  }

  public function testWaivedProviderLoadsPlainAndBringsNoBanner(): void {
    $this->connect(['provider' => 'plausible', 'waive_consent' => TRUE, 'plausible' => ['domain' => 'example.com']]);
    $tag = $this->analytics()->tagHtml();
    $this->assertStringNotContainsString('text/plain', $tag);
    $this->assertStringNotContainsString('data-consent', $tag);
    $this->assertStringContainsString('defer="defer"', $tag);
    $this->assertFalse($this->consent()->isActive());
    $this->assertFalse($this->category('analytics')['active']);
  }

  public function testCustomCarriesItsNamedAttributesEscaped(): void {
    $this->connect(['provider' => 'custom', 'custom' => [
      'script_url' => 'https://stats.example.com/s.js?site=a&b=c',
      'attributes' => [['name' => 'data-site', 'value' => 'Tom & "Jerry"'], ['name' => '', 'value' => '']],
    ]]);
    $this->assertCount(1, $this->analytics()->get()['custom']['attributes'], 'Empty rows are dropped.');
    $this->assertSame(
      '<script type="text/plain" data-consent="analytics" data-src="https://stats.example.com/s.js?site=a&amp;b=c" data-site="Tom &amp; &quot;Jerry&quot;"></script>',
      $this->analytics()->tagHtml(),
    );
  }

  public function testSwitchingProviderClearsTheOthersFields(): void {
    $this->connect(['provider' => 'umami', 'umami' => ['script_url' => 'https://cloud.umami.is/script.js', 'website_id' => self::UUID]]);
    $this->connect([
      'provider' => 'plausible',
      'plausible' => ['domain' => 'example.com'],
      'umami' => ['script_url' => 'https://cloud.umami.is/script.js', 'website_id' => self::UUID],
    ]);
    $this->assertSame('', $this->analytics()->get()['umami']['website_id']);
  }

  /**
   * @return array<string, array{array<string, mixed>, string}>
   */
  public static function invalidInput(): array {
    $umami = fn(string $url, string $id = self::UUID) => ['provider' => 'umami', 'umami' => ['script_url' => $url, 'website_id' => $id]];
    $custom = fn(string $name, string $value = 'x') => ['provider' => 'custom', 'custom' => ['script_url' => 'https://s.example.com/s.js', 'attributes' => [['name' => $name, 'value' => $value]]]];
    return [
      'unknown provider' => [['provider' => 'adobe'], 'provider'],
      'http script' => [$umami('http://cloud.umami.is/script.js'), 'umami.script_url'],
      'javascript url' => [$umami('javascript:alert(1)'), 'umami.script_url'],
      'protocol-relative' => [$umami('//cloud.umami.is/script.js'), 'umami.script_url'],
      'quote in url' => [$umami('https://cloud.umami.is/x"onload="alert(1)'), 'umami.script_url'],
      'credentials in url' => [$umami('https://user:pw@cloud.umami.is/s.js'), 'umami.script_url'],
      'bad website id' => [$umami('https://cloud.umami.is/script.js', 'abc'), 'umami.website_id'],
      'plausible url as domain' => [['provider' => 'plausible', 'plausible' => ['domain' => 'https://example.com']], 'plausible.domain'],
      'matomo site id' => [['provider' => 'matomo', 'matomo' => ['url' => 'https://m.example.com', 'site_id' => '1; drop']], 'matomo.site_id'],
      'google universal id' => [['provider' => 'google', 'google' => ['measurement_id' => 'UA-12345-1']], 'google.measurement_id'],
      'google script in id' => [['provider' => 'google', 'google' => ['measurement_id' => 'G-1"><script>']], 'google.measurement_id'],
      'posthog bad key' => [['provider' => 'posthog', 'posthog' => ['api_key' => 'sk_live_123']], 'posthog.api_key'],
      'posthog http host' => [['provider' => 'posthog', 'posthog' => ['api_key' => 'phc_abcdefghijklmnopqrstuvwxyz', 'host' => 'http://ph.example.com']], 'posthog.host'],
      'custom onload attribute' => [$custom('onload'), 'custom.attributes.0.name'],
      'custom src attribute' => [$custom('src'), 'custom.attributes.0.name'],
      'custom reserved data-consent' => [$custom('data-consent', 'fonts'), 'custom.attributes.0.name'],
      'custom reserved data-src' => [$custom('data-src', 'https://evil.example.com/x.js'), 'custom.attributes.0.name'],
      'custom markup in value' => [$custom('data-x', '"><script>alert(1)</script>'), 'custom.attributes.0.value'],
      'custom newline in value' => [$custom('data-x', "a\nb"), 'custom.attributes.0.value'],
    ];
  }

  #[DataProvider('invalidInput')]
  public function testValidationRefuses(array $input, string $field): void {
    $this->assertArrayHasKey($field, AnalyticsSettings::validate($input)['errors']);
  }

  public function testTooManyCustomAttributes(): void {
    $attributes = [];
    for ($i = 0; $i <= AnalyticsSettings::CUSTOM_MAX_ATTRIBUTES; $i++) {
      $attributes[] = ['name' => "data-a$i", 'value' => 'v'];
    }
    $errors = AnalyticsSettings::validate(['provider' => 'custom', 'custom' => ['script_url' => 'https://s.example.com/s.js', 'attributes' => $attributes]])['errors'];
    $this->assertArrayHasKey('custom.attributes', $errors);
  }

  public function testHandEditedInvalidConfigRendersNothing(): void {
    $this->config(AnalyticsSettings::CONFIG)->setData([
      'provider' => 'umami',
      'umami' => ['script_url' => 'http://evil.example.com/x.js', 'website_id' => self::UUID],
    ])->save();
    $this->assertNull($this->analytics()->scriptAttributes());
  }

  public function testLivePageCarriesTheTagAndStudioPreviewsDoNot(): void {
    $this->connect(['provider' => 'umami', 'umami' => ['script_url' => 'https://cloud.umami.is/script.js', 'website_id' => self::UUID]]);
    $controller = PageSpikeController::create($this->container);

    // A live page: the shell with the consent affordances on.
    $shell = new \ReflectionMethod($controller, 'shell');
    $live = $shell->invoke($controller, '<main></main>', '/x.css', 'Home', '', '', TRUE);
    $this->assertSame(1, substr_count($live, 'data-consent="analytics"'));
    $this->assertStringContainsString('id="aincient-consent-config"', $live);

    // A studio preview (the Components studio's fragment render) never does.
    $preview = (string) $controller->renderFragment([], 'Preview')->getContent();
    $this->assertStringNotContainsString('cloud.umami.is', $preview);
    $this->assertStringNotContainsString('aincient-consent-config', $preview);
  }

  public function testConfigIsShippedAndConfigIgnored(): void {
    $root = dirname(__DIR__, 7);
    $this->assertFileExists("$root/config/sync/" . AnalyticsSettings::CONFIG . '.yml');
    $ignore = \Drupal\Component\Serialization\Yaml::decode((string) file_get_contents("$root/config/sync/config_ignore.settings.yml"));
    $this->assertContains(AnalyticsSettings::CONFIG, $ignore['ignored_config_entities']);
  }

  private function category(string $id): array {
    foreach ($this->consent()->categories() as $category) {
      if ($category['id'] === $id) {
        return $category;
      }
    }
    $this->fail("No category $id");
  }

}
