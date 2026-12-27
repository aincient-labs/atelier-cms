<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_site\Kernel;

use Drupal\aincient_export\Exporter;
use Drupal\aincient_export\ExportOptions;
use Drupal\aincient_export\ExportResult;
use Drupal\aincient_export\SnapshotStore;
use Drupal\aincient_pages\Controller\RedirectsController;
use Drupal\aincient_pages\Redirects;
use Drupal\aincient_studio_site\Controller\ExamplesController;
use Drupal\aincient_studio_site\Controller\SnapshotActionsController;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the buttons of Redirects and Settings ask for is really done.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class SiteActionsTest extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'link', 'file', 'path', 'path_alias', 'redirect', 'node',
    'workflows', 'content_moderation', 'menu_link_content', 'token',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_export',
    'aincient_chat', 'aincient_studio_site',
  ];

  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'path_alias', 'redirect', 'menu_link_content'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('aincient_pages', [Redirects::TABLE]);
    $this->installSchema('aincient_core', ['aincient_demo_content']);
    $this->installConfig(['system']);
    NodeType::create(['type' => 'aincient_page', 'name' => 'Page'])->save();
    $this->setCurrentUser($this->createUser(['access content'], 'anna'));
  }

  /**
   * @return array{0: int, 1: array}
   */
  private static function said(JsonResponse $response): array {
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE)];
  }

  private static function post(array $body): Request {
    return Request::create('https://site.test/', 'POST', [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
  }

  public function testRedirects(): void {
    $room = RedirectsController::create($this->container);
    $store = $this->container->get('aincient_pages.redirects');
    $from = static fn(): array => array_column($store->list()['items'], 'from');

    [$status, $made] = self::said($room->add(self::post(['from' => '/old', 'to' => '/new'])));
    $this->assertSame(201, $status, json_encode($made));
    $id = (int) $store->list()['items'][0]['id'];
    $this->assertSame(200, $room->update($id, self::post(['from' => '/older', 'to' => '/new']))->getStatusCode());
    $this->assertSame(['/older'], $from());
    $this->assertSame(422, $room->update($id, self::post(['from' => '', 'to' => '/new']))->getStatusCode());
    $this->assertSame(['/older'], $from());

    [$status, $said] = self::said($room->import(self::post(['csv' => "/a,/new\n/b,/new\n"])));
    $this->assertSame(200, $status, json_encode($said));
    $this->assertEqualsCanonicalizing(['/older', '/a', '/b'], $from());

    $this->assertSame(200, $room->delete($id)->getStatusCode());
    $this->assertEqualsCanonicalizing(['/a', '/b'], $from());
    $this->assertSame(404, $room->delete($id)->getStatusCode());

    $page = Node::create(['type' => 'aincient_page', 'title' => 'About', 'status' => 1]);
    $page->save();
    $store->logMissing('/lost', 'en');
    $store->logMissing('/noise', 'en');
    $this->assertSame(200, $room->resolveMissing(self::post(['path' => '/noise', 'dismiss' => TRUE]))->getStatusCode());
    $this->assertSame(200, $room->resolveMissing(self::post(['path' => '/lost', 'page' => (int) $page->id()]))->getStatusCode());
    $this->assertSame([], $store->missing());
    $this->assertEqualsCanonicalizing(['/a', '/b', '/lost'], $from());
  }

  /**
   * One with problems is taken and not served, unless somebody says so.
   */
  public function testSnapshots(): void {
    $broken = FALSE;
    $exporter = $this->createMock(Exporter::class);
    $exporter->method('export')->willReturnCallback(function (ExportOptions $options) use (&$broken): ExportResult {
      mkdir($options->outDir, 0775, TRUE);
      file_put_contents($options->outDir . '/index.html', 'home');
      file_put_contents($options->outDir . '/' . Exporter::MARKER, json_encode(['generator' => 'aincient_export', 'pages' => 1, 'assets' => 0] + $options->markerExtra));
      $result = new ExportResult($options->outDir);
      if ($broken) {
        $result->failures['/about'] = 'It broke.';
      }
      return $result;
    });
    $store = new SnapshotStore($exporter, $this->container->get('datetime.time'), $dir = sys_get_temp_dir() . '/frozen-' . bin2hex(random_bytes(4)));
    $this->container->set('aincient_export.snapshot_store', $store);
    $room = SnapshotActionsController::create($this->container);

    [$status, $said] = self::said($room->freeze(self::post(['label' => 'Autumn'])));
    $this->assertSame([200, TRUE, TRUE], [$status, $said['ok'], $said['served']], json_encode($said));
    $good = $said['snapshot']['id'];
    $this->assertSame($good, $store->current());

    // A real folder: the served one is a link.
    $this->assertTrue(is_link("$dir/current"));
    $broken = TRUE;
    [, $said] = self::said($room->freeze(self::post(['label' => 'Winter'])));
    $this->assertSame([FALSE, FALSE, ['/about failed: It broke.']], [$said['ok'], $said['served'], $said['problems']]);
    $this->assertSame($good, $store->current(), 'Visitors keep the good one.');
    $bad = $said['snapshot']['id'];
    [, $said] = self::said($room->freeze(self::post(['label' => 'Anyway', 'force' => TRUE])));
    $this->assertTrue($said['served']);

    $this->assertSame(200, $room->keep(self::post(['id' => $bad, 'keep' => TRUE]))->getStatusCode());
    $this->assertTrue($store->get($bad)->keep);
    $this->assertSame(200, $room->use(self::post(['id' => $good]))->getStatusCode());
    $this->assertSame(400, $room->use(self::post(['id' => 'nothing']))->getStatusCode());
    $this->assertSame(400, $room->delete(self::post(['id' => $good]))->getStatusCode(), 'Visitors get it now.');
    $this->assertSame($good, $store->current());
    $this->assertSame(200, $room->delete(self::post(['id' => $bad]))->getStatusCode());
    $this->assertNull($store->get($bad));
    $this->assertSame(200, $room->use(self::post(['id' => SnapshotStore::LIVE]))->getStatusCode());
    $this->assertSame(SnapshotStore::LIVE, $store->current());
    $this->container->get('file_system')->deleteRecursive($dir);
  }

  public function testClearTheExamples(): void {
    $make = function (string $title, ?string $studio): int {
      $node = Node::create(['type' => 'aincient_page', 'title' => $title]);
      $node->save();
      if ($studio !== NULL) {
        $this->container->get('aincient_core.demo_content')->track($node, $studio);
      }
      return (int) $node->id();
    };
    $ids = [$make('Example', 'globals'), $make('Another', 'redirects'), $make('Mine', NULL)];
    $left = static function () use ($ids): array {
      \Drupal::entityTypeManager()->getStorage('node')->resetCache();
      return array_map(static fn(int $id): bool => Node::load($id) !== NULL, $ids);
    };
    $room = ExamplesController::create($this->container);
    $this->assertSame(404, $room->clear(self::post(['studio' => 'nobody']))->getStatusCode());
    [$status, $said] = self::said($room->clear(self::post(['studio' => 'globals'])));
    $this->assertSame([200, 1], [$status, $said['deleted']]);
    $this->assertSame([FALSE, TRUE, TRUE], $left());
    $this->assertSame(1, self::said($room->clear(self::post([])))[1]['deleted']);
    $this->assertSame([FALSE, FALSE, TRUE], $left(), 'What people made stays.');
  }

}
