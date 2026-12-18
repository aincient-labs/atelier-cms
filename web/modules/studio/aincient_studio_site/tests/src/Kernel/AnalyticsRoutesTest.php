<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_site\Kernel;

use Drupal\aincient_studio_site\Controller\AnalyticsController;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Settings studio's Analytics section routes (DECISIONS 0550).
 *
 * Owner-only: the Settings studio's permission alone is not enough; the
 * restricted `administer site analytics` is needed too, and the write needs
 * the session CSRF header token. The controller saves only what validates,
 * answers per-field errors with a 422, and says when a snapshot is served.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class AnalyticsRoutesTest extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'key', 'file', 'image',
    'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_export', 'aincient_chat',
    'aincient_studio_site',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('system', ['sequences']);
    $this->installConfig(['aincient_pages']);
    $this->setSetting('file_private_path', sys_get_temp_dir() . '/atelier-analytics-' . bin2hex(random_bytes(6)));
  }

  public function testRoutesAreOwnerOnly(): void {
    $this->container->get('router.builder')->rebuild();
    $provider = $this->container->get('router.route_provider');
    $get = $provider->getRouteByName('aincient_studio_site.analytics');
    $save = $provider->getRouteByName('aincient_studio_site.analytics_save');
    $this->assertSame('/atelier/analytics', $get->getPath());
    $this->assertSame(['GET'], $get->getMethods());
    $this->assertSame('/atelier/analytics/save', $save->getPath());
    $this->assertSame(['POST'], $save->getMethods());
    $this->assertSame('TRUE', $save->getRequirement('_csrf_request_header_token'));
    foreach ([$get, $save] as $route) {
      $this->assertSame('use aincient studio settings,administer site analytics', $route->getRequirement('_permission'));
      $this->assertSame('settings', $route->getRequirement('_aincient_studio_enabled'));
    }

    // uid 1 first, so the users below are not the super user.
    $this->createUser();
    $access = $this->container->get('access_manager');
    $owner = $this->createUser(['use aincient studio settings', 'administer site analytics']);
    $settingsOnly = $this->createUser(['use aincient studio settings']);
    $nobody = $this->createUser(['use aincient operator console']);
    foreach (['aincient_studio_site.analytics', 'aincient_studio_site.analytics_save'] as $name) {
      $this->assertTrue($access->checkNamedRoute($name, [], $owner), $name);
      $this->assertFalse($access->checkNamedRoute($name, [], $settingsOnly), $name);
      $this->assertFalse($access->checkNamedRoute($name, [], $nobody), $name);
    }
  }

  public function testSaveValidatesThenSaves(): void {
    $controller = AnalyticsController::create($this->container);

    $bad = $controller->save($this->post(['provider' => 'umami', 'umami' => ['script_url' => 'http://x.example.com/s.js', 'website_id' => 'nope']]));
    $this->assertSame(422, $bad->getStatusCode());
    $body = json_decode((string) $bad->getContent(), TRUE);
    $this->assertArrayHasKey('umami.script_url', $body['errors']);
    $this->assertArrayHasKey('umami.website_id', $body['errors']);
    $this->assertSame('none', $body['settings']['provider'], 'Nothing was saved.');

    $ok = $controller->save($this->post(['provider' => 'plausible', 'plausible' => ['domain' => 'example.com']]));
    $this->assertSame(200, $ok->getStatusCode());
    $body = json_decode((string) $ok->getContent(), TRUE);
    $this->assertTrue($body['ok']);
    $this->assertSame('plausible', $body['settings']['provider']);
    $this->assertFalse($body['frozen']);
    $this->assertSame('plausible', $this->container->get('aincient_pages.analytics')->provider());
    $this->assertStringContainsString('private', $ok->headers->get('Cache-Control'));

    $empty = $controller->save(Request::create('/atelier/analytics/save', 'POST', [], [], [], [], 'not json'));
    $this->assertSame(400, $empty->getStatusCode());
  }

  private function post(array $settings): Request {
    return Request::create('/atelier/analytics/save', 'POST', [], [], [], [], json_encode(['settings' => $settings]));
  }

}
