<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_site\Kernel;

use Drupal\aincient_pages\Redirects;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Redirects room (DECISIONS 0560, room:D-03, room:D-06).
 *
 * Redirects left Navigation & Pages for a room of its own: a third studio id
 * in the Site module's manifest, next to Navigation & Pages, with its own
 * permission. The redirect routes (core, aincient_pages) move to that
 * permission and to its on/off switch; GET /atelier/redirects is the room, so
 * the list lives at /atelier/redirects/list. The update hook grants the room
 * to every role that could use Navigation & Pages, and leaves the redirects
 * themselves alone.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class RedirectsRoomTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'link', 'file', 'image', 'key',
    'language', 'path', 'path_alias', 'redirect', 'node',
    'workflows', 'content_moderation', 'menu_link_content', 'token',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_export',
    'aincient_chat', 'aincient_studio_site',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('aincient_pages', [Redirects::TABLE]);
    $this->installConfig(['system']);
  }

  public function testRedirectsIsARoomNextToNavigationAndPages(): void {
    $manager = $this->container->get('plugin.manager.aincient.studios');
    $room = $manager->get('redirects');
    $this->assertNotNull($room);
    $this->assertSame('aincient_studio_site', $room->getPluginDefinition()['provider']);
    $this->assertSame('Redirects', $room->label());
    $this->assertSame(21, $room->weight(), 'Right after Navigation & Pages (20).');
    $this->assertSame('ui/redirects.tsx', $room->uiEntry());
    $this->assertSame('use aincient studio redirects', $room->permission());
    $this->assertSame(20, $manager->get('globals')->weight());
  }

  public function testTheRedirectRoutesAreTheRoomsAndTheRoomOwnsItsPath(): void {
    /** @var \Drupal\Core\Routing\RouteProviderInterface $provider */
    $provider = $this->container->get('router.route_provider');
    $this->assertInstanceOf(RouteProviderInterface::class, $provider);
    foreach ([
      'aincient_pages.redirects',
      'aincient_pages.redirects_add',
      'aincient_pages.redirects_import',
      'aincient_pages.redirects_missing',
      'aincient_pages.redirects_missing_resolve',
      'aincient_pages.redirects_update',
      'aincient_pages.redirects_delete',
    ] as $name) {
      $route = $provider->getRouteByName($name);
      $this->assertSame('use aincient studio redirects', $route->getRequirement('_permission'), $name);
      $this->assertSame('redirects', $route->getRequirement('_aincient_studio_enabled'), $name);
    }
    $this->assertSame('/atelier/redirects/list', $provider->getRouteByName('aincient_pages.redirects')->getPath());

    // A browser opening the room reaches the console, not the JSON list.
    $match = $this->container->get('router.no_access_checks')->matchRequest(Request::create('/atelier/redirects'));
    $this->assertSame('aincient_chat.console_studio', $match['_route']);
    $this->assertSame('redirects', $match['studio']);
  }

  public function testTheUpdateGrantsTheRoomToNavigationRolesAndLeavesRedirectsAlone(): void {
    $store = $this->container->get('aincient_pages.redirects');
    $store->save(['from' => '/alt', 'to' => '/neu']);
    $store->logMissing('/verloren', 'en');
    $before = [$store->list(), $store->missing()];

    $navigator = Role::create(['id' => 'navigator', 'label' => 'Navigator']);
    $navigator->grantPermission('use aincient studio globals')->save();
    $writer = Role::create(['id' => 'writer', 'label' => 'Writer']);
    $writer->grantPermission('use aincient studio content')->save();

    \Drupal::moduleHandler()->loadInclude('aincient_studio_site', 'install');
    $message = aincient_studio_site_update_10001();
    $this->assertStringContainsString('Navigator', $message);

    $this->assertTrue(Role::load('navigator')->hasPermission('use aincient studio redirects'));
    $this->assertFalse(Role::load('writer')->hasPermission('use aincient studio redirects'), 'Only roles that could use Navigation & Pages.');
    $this->assertSame($before, [$store->list(), $store->missing()], 'The redirects and the missing log are unchanged.');

    // Running it again changes nothing.
    $this->assertStringContainsString('No role', aincient_studio_site_update_10001());
  }

}
