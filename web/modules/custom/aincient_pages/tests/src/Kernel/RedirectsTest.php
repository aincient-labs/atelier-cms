<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Redirects;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The owner's redirects and the missing-addresses log (DECISIONS 0556, m3-1/2).
 *
 * @group aincient
 * @covers \Drupal\aincient_pages\Redirects
 */
#[RunTestsInSeparateProcesses]
final class RedirectsTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'text', 'link', 'file',
    'language', 'path', 'path_alias', 'redirect', 'node',
    'workflows', 'content_moderation', 'menu_link_content', 'token',
    'aincient_core', 'atelier', 'aincient_pages',
  ];

  private Redirects $redirects;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('menu_link_content');
    $this->installEntitySchema('configurable_language');
    $this->installSchema('aincient_pages', [Redirects::TABLE]);
    $this->installConfig(['system', 'language']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    if (!NodeType::load('aincient_page')) {
      NodeType::create(['type' => 'aincient_page', 'name' => 'Page'])->save();
    }
    $this->redirects = $this->container->get('aincient_pages.redirects');
  }

  public function testAddEditDeleteAndAPageTargetFollowsThePage(): void {
    $page = Node::create(['type' => 'aincient_page', 'title' => 'Web design', 'status' => 1]);
    $page->save();
    PathAlias::create(['path' => '/node/' . $page->id(), 'alias' => '/services/web-design', 'langcode' => 'en'])->save();

    $item = $this->redirects->save(['from' => '/webdesign-old', 'to' => '/services/web-design']);
    $this->assertSame('/webdesign-old', $item['from']);
    $this->assertSame((int) $page->id(), $item['page'], 'A page address is stored as the page.');
    $this->assertSame(301, $item['status']);

    // German old address: prefix becomes the language.
    $de = $this->redirects->save(['from' => '/de/alt', 'to' => 'https://example.org/x', 'status' => 302]);
    $this->assertSame('/de/alt', $de['from']);
    $this->assertSame('de', $de['langcode']);
    $this->assertSame('https://example.org/x', $de['to']);

    $this->assertSame(2, $this->redirects->list()['total']);
    $this->assertSame(1, $this->redirects->list('alt')['total']);

    $edited = $this->redirects->save(['from' => '/webdesign-older', 'page' => (int) $page->id(), 'status' => 301], $item['id']);
    $this->assertSame('/webdesign-older', $edited['from']);

    foreach ([
      [['from' => 'no-slash', 'to' => '/x'], 'starts with /'],
      [['from' => '/', 'to' => '/x'], 'front page'],
      [['from' => '/a', 'to' => '/a'], 'itself'],
      [['from' => '/de/alt', 'to' => '/x'], 'already redirects'],
      [['from' => '/b', 'to' => 'javascript:alert(1)'], 'starts with /'],
      [['from' => '/c', 'to' => '/x', 'status' => 200], '301'],
    ] as [$data, $message]) {
      try {
        $this->redirects->save($data);
        $this->fail('Accepted ' . json_encode($data));
      }
      catch (\InvalidArgumentException $e) {
        $this->assertStringContainsString($message, $e->getMessage());
      }
    }

    $this->assertTrue($this->redirects->delete($de['id']));
    $this->assertSame(1, $this->redirects->list()['total']);
  }

  public function testCsvImportReportsBadLinesAndKeepsTheRest(): void {
    $result = $this->redirects->import("old,new,status\n/a,/b\n/c;/d\nnot-a-path,/e\n\n# a note\n/a,/f,302\n/g,/h,999\n");
    $this->assertSame(2, $result['created'], 'Comma or semicolon, per line (spreadsheets export either).');
    $this->assertSame(1, $result['updated'], 'A second line for /a updates it.');
    $this->assertSame([4, 8], array_column($result['skipped'], 'line'));
    $a = array_values(array_filter($this->redirects->list()['items'], static fn($i) => $i['from'] === '/a'))[0];
    $this->assertSame(302, $a['status']);
    $this->assertSame('/f', $a['to']);
  }

  public function testMissingAddressesAreLoggedMappedAndForgotten(): void {
    $page = Node::create(['type' => 'aincient_page', 'title' => 'Contact', 'status' => 1]);
    $page->save();
    $this->redirects->logMissing('/kontakt-alt', 'de');
    $this->redirects->logMissing('/kontakt-alt', 'de');
    $this->redirects->logMissing('/old-news', 'en');
    // Never logged: console, Drupal's own paths, probes.
    foreach (['/atelier/x', '/user/1', '/wp-login.php', '/.env', '/sites/default/files/a.jpg'] as $probe) {
      $this->redirects->logMissing($probe, 'en');
    }
    $missing = $this->redirects->missing();
    $this->assertCount(2, $missing);
    $this->assertSame(['path' => '/kontakt-alt', 'langcode' => 'de', 'count' => 2], array_intersect_key($missing[0], ['path' => 1, 'langcode' => 1, 'count' => 1]));

    $mapped = $this->redirects->mapMissing('/kontakt-alt', (int) $page->id());
    $this->assertSame((int) $page->id(), $mapped['page']);
    $this->assertSame(['/old-news'], array_column($this->redirects->missing(), 'path'), 'A mapped address leaves the log.');

    $this->redirects->resolveMissing('/old-news');
    $this->assertSame([], $this->redirects->missing());

    // 90 days.
    $this->redirects->logMissing('/stale', 'en');
    \Drupal::database()->update(Redirects::TABLE)->fields(['last_seen' => time() - 91 * 86400])->execute();
    $this->redirects->logMissing('/fresh', 'en');
    $this->redirects->purge();
    $this->assertSame(['/fresh'], array_column($this->redirects->missing(), 'path'));
  }

}
