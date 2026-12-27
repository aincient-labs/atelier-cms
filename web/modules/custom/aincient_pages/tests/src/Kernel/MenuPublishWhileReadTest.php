<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Controller\ChromeController;
use Drupal\aincient_pages\MenuRepository;
use Drupal\aincient_pages\SiteChrome;
use Drupal\Core\Cache\DatabaseBackend;
use Drupal\Core\Cache\DatabaseCacheTagsChecksum;
use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Menu\MenuLinkTreeInterface;
use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\Core\Menu\MenuTreeStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Publishing a menu while visitors read never breaks the live pages.
 *
 * Core clears a cache tag once per request. A visitor who came between two
 * saves put the half-published menu back into the cache for good, with a link
 * that was deleted a moment later: every live page answered 500 (B1-04).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class MenuPublishWhileReadTest extends KernelTestBase {

  protected static $modules = [
    'system',
    'user',
    'link',
    'menu_link_content',
    'language',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  /** What happens each time a link is saved during a publish. */
  private ?\Closure $onSave = NULL;

  /**
   * The cache as on a site: kept in the database, cleared by tag.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('cache.menu')->setTags(['cache.bin' => [['default_backend' => 'cache.backend.database']]]);
  }

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('menu_link_content');
  }

  #[Hook('menu_link_content_insert')]
  #[Hook('menu_link_content_update')]
  public function linkSaved(): void {
    ($this->onSave ?? static fn() => NULL)();
  }

  private function repo(): MenuRepository {
    return $this->container->get('aincient_pages.menu_repository');
  }

  private function chrome(): SiteChrome {
    return $this->container->get('aincient_pages.chrome');
  }

  /**
   * Somebody else reads the menu: another request, with its own connection.
   */
  private function visit(): void {
    Database::addConnectionInfo('default', 'visitor', Database::getConnectionInfo()['default']);
    $connection = Database::getConnection('visitor');
    $cache = new DatabaseBackend($connection, new DatabaseCacheTagsChecksum($connection), 'menu', $this->container->get('serialization.phpserialize'), $this->container->get('datetime.time'));
    $storage = new MenuTreeStorage($connection, $cache, $this->container->get('cache_tags.invalidator'), 'menu_tree');
    $storage->loadTreeData('main', (new MenuTreeParameters())->onlyEnabledLinks()->setMaxDepth(SiteChrome::MAX_DEPTH));
  }

  /**
   * @return list<string>
   */
  private function labels(): array {
    return array_column($this->chrome()->nav('main'), 'label');
  }

  public function testVisitorDuringPublishDoesNotKeepTheRemovedLink(): void {
    $links = $this->repo()->sync('main', [
      ['title' => 'One', 'url' => '/one'],
      ['title' => 'Two', 'url' => '/two'],
      ['title' => 'Gone', 'url' => '/gone'],
    ]);
    // The next request: core has not cleared this menu in it yet.
    $this->container->get('cache_tags.invalidator')->resetChecksums();
    $visits = 0;
    $this->onSave = function () use (&$visits): void {
      $visits++;
      $this->visit();
    };
    $this->repo()->sync('main', array_slice($links, 0, 2));
    $this->onSave = NULL;

    $this->assertGreaterThan(0, $visits);
    $this->assertSame(['One', 'Two'], $this->labels());
  }

  public function testPublishThatFailsHalfwayChangesNothing(): void {
    $links = $this->repo()->sync('main', [
      ['title' => 'One', 'url' => '/one'],
      ['title' => 'Two', 'url' => '/two'],
    ]);
    $saves = 0;
    $this->onSave = static function () use (&$saves): void {
      if (++$saves === 2) {
        throw new \RuntimeException('The database went away.');
      }
    };
    $links[0]['title'] = 'Changed';
    try {
      $this->repo()->sync('main', $links);
      $this->fail('The failure is passed on.');
    }
    catch (\Throwable $e) {
      $this->assertStringContainsString('The database went away.', $e->getMessage());
    }
    $this->onSave = NULL;
    $this->container->get('entity_type.manager')->getStorage('menu_link_content')->resetCache();
    $this->assertSame(['One', 'Two'], array_column($this->repo()->tree('main'), 'title'));
  }

  /**
   * Both menus of one publish are one piece, and the same publish can be sent
   * again after it failed.
   */
  public function testPublishOfBothMenusIsAllOrNothing(): void {
    $versions = ['main' => MenuRepository::version([]), 'footer' => MenuRepository::version([])];
    $save = fn(array $menus): Response => ChromeController::create($this->container)
      ->save(Request::create('/', 'POST', content: (string) json_encode(['menus' => $menus, 'versions' => $versions])));
    $menus = ['main' => [['title' => 'One', 'url' => '/one']], 'footer' => [['title' => 'Legal', 'url' => '/legal']]];
    $saves = 0;
    $this->onSave = static function () use (&$saves): void {
      if (++$saves === 2) {
        throw new \RuntimeException('The database went away.');
      }
    };
    try {
      $save($menus);
      $this->fail('The failure is passed on.');
    }
    catch (\Throwable $e) {
      $this->assertStringContainsString('The database went away.', $e->getMessage());
    }
    $this->onSave = NULL;
    $this->container->get('entity_type.manager')->getStorage('menu_link_content')->resetCache();
    $this->assertSame([], $this->repo()->tree('main'));

    $this->assertSame(200, $save($menus)->getStatusCode());
    $this->assertSame(['One'], array_column($this->repo()->tree('main'), 'title'));
    $this->assertSame(['Legal'], array_column($this->repo()->tree('footer'), 'title'));
  }

  public function testUnreadableMenuLeavesThePageWithoutOne(): void {
    $broken = $this->createMock(MenuLinkTreeInterface::class);
    $broken->expects($this->exactly(2))->method('load')->willThrowException(new \RuntimeException('Broken.'));
    $this->container->set('menu.link_tree', $broken);
    $this->assertSame([], $this->chrome()->nav('main'));
    // Not kept in the page cache.
    $this->assertSame('deny', $this->container->get('page_cache_kill_switch')->check(new Response(), new Request()));
  }

  public function testCachedMenuWithAMissingLinkHealsItself(): void {
    // With two languages the title is read from the link itself.
    ConfigurableLanguage::createFromLangcode('de')->save();
    $links = $this->repo()->sync('main', [
      ['title' => 'One', 'url' => '/one'],
      ['title' => 'Gone', 'url' => '/gone'],
    ]);
    $this->container->get('cache_tags.invalidator')->resetChecksums();
    $this->assertSame(['One', 'Gone'], $this->labels());
    // Gone from the menu, but still in the cache.
    $gone = $this->container->get('entity_type.manager')->getStorage('menu_link_content')->load($links[1]['id']);
    $database = Database::getConnection();
    $database->delete('menu_tree')->condition('id', 'menu_link_content:' . $gone->uuid())->execute();
    foreach (['menu_link_content', 'menu_link_content_data'] as $table) {
      $database->delete($table)->condition('id', $gone->id())->execute();
    }
    $this->container->get('entity_type.manager')->getStorage('menu_link_content')->resetCache();
    $this->container->get('plugin.manager.menu.link')->resetDefinitions();
    $this->assertSame(['One'], $this->labels());
    $this->assertSame(['One'], $this->labels());
  }

}
