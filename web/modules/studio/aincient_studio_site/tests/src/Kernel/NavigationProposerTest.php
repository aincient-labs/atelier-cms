<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_site\Kernel;

use Drupal\aincient_chat\Chat\ChatContext;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Navigation agent proposes menu links and special pages (0563 m6).
 *
 * @group aincient
 * @covers \Drupal\aincient_studio_site\Navigation\NavigationProposer
 * @covers \Drupal\aincient_studio_site\Plugin\AiCapability\ProposeNavigation
 */
#[RunTestsInSeparateProcesses]
final class NavigationProposerTest extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'link', 'file', 'image', 'key',
    'language', 'path', 'path_alias', 'redirect', 'node',
    'workflows', 'content_moderation', 'menu_link_content', 'token',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_export',
    'aincient_chat', 'aincient_studio_site',
  ];

  private int $about;
  private int $launch;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('menu_link_content');
    $this->installConfig(['system']);
    if (!NodeType::load('aincient_page')) {
      NodeType::create(['type' => 'aincient_page', 'name' => 'Page'])->save();
    }
    $about = Node::create(['type' => 'aincient_page', 'title' => 'About', 'status' => 1]);
    $about->save();
    $this->about = (int) $about->id();
    $launch = Node::create(['type' => 'aincient_page', 'title' => 'Launch', 'status' => 0]);
    $launch->save();
    $this->launch = (int) $launch->id();
    PathAlias::create(['path' => '/node/' . $this->about, 'alias' => '/about', 'langcode' => 'en'])->save();
  }

  private function propose(array $changes): array {
    return $this->container->get('aincient_studio_site.navigation_proposer')->propose(json_encode($changes));
  }

  public function testAProposalIsCheckedAndWritesNothing(): void {
    $links = fn() => array_keys($this->container->get('entity_type.manager')->getStorage('menu_link_content')->loadMultiple());
    $before = $links();
    $envelope = $this->propose([
      ['action' => 'add_link', 'menu' => 'main', 'title' => 'About us', 'page' => '/about', 'after' => 'Home'],
      ['action' => 'add_link', 'menu' => 'footer', 'title' => '  Launch  ', 'page' => 'entity:node:' . $this->launch, 'under' => 'Company'],
      ['action' => 'add_link', 'menu' => 'main', 'title' => 'Docs', 'url' => 'https://example.com/docs'],
      ['action' => 'add_link', 'menu' => 'main', 'title' => 'About again', 'url' => '/about'],
      ['action' => 'add_link', 'menu' => 'main', 'title' => 'Shop', 'url' => 'shop page'],
      ['action' => 'add_link', 'menu' => 'side', 'title' => 'X', 'url' => '/x'],
      ['action' => 'add_link', 'menu' => 'main', 'title' => 'Gone', 'page' => 'entity:node:9999'],
      ['action' => 'rename_link', 'menu' => 'main', 'link' => 'Blog', 'title' => 'News'],
      ['action' => 'rename_link', 'menu' => 'main', 'link' => 'Blog', 'title' => ''],
      ['action' => 'remove_link', 'menu' => 'footer', 'link' => 'Imprint'],
      ['action' => 'remove_link', 'menu' => 'footer'],
      ['action' => 'set_special', 'role' => 'front', 'page' => (string) $this->launch],
      ['action' => 'set_special', 'role' => 'page_404', 'page' => ''],
      ['action' => 'set_special', 'role' => 'page_500', 'page' => '/about'],
      ['action' => 'publish'],
    ]);

    $this->assertSame('navigation_draft', $envelope['__widget__']);
    $rows = $envelope['payload']['changes'];
    $this->assertCount(15, $rows);

    $this->assertEquals(['url' => 'entity:node:' . $this->about, 'page_title' => 'About', 'page_address' => '/about', 'after' => 'Home'], array_intersect_key($rows[0], array_flip(['url', 'page_title', 'page_address', 'after'])));
    $this->assertSame('Launch', $rows[1]['title'], 'Link text is trimmed.');
    $this->assertSame('Company', $rows[1]['under']);
    $this->assertStringContainsString('is a draft', $rows[1]['notice']);
    $this->assertSame('https://example.com/docs', $rows[2]['url']);
    $this->assertSame('entity:node:' . $this->about, $rows[3]['url'], 'A path that is a page links the page.');
    $this->assertArrayHasKey('error', $rows[4]);
    $this->assertStringContainsString('Unknown menu', $rows[5]['error']);
    $this->assertStringContainsString('No such page', $rows[6]['error']);
    $this->assertSame(['action' => 'rename_link', 'menu' => 'main', 'link' => 'Blog', 'title' => 'News'], $rows[7]);
    $this->assertArrayHasKey('error', $rows[8]);
    $this->assertSame(['action' => 'remove_link', 'menu' => 'footer', 'link' => 'Imprint'], $rows[9]);
    $this->assertArrayHasKey('error', $rows[10]);
    $this->assertSame($this->launch, $rows[11]['page']);
    $this->assertStringContainsString('access denied', $rows[11]['notice'], 'A draft front page says what visitors get (0562).');
    $this->assertSame(['action' => 'set_special', 'role' => 'page_404', 'page' => NULL], $rows[12]);
    $this->assertStringContainsString('Unknown special page', $rows[13]['error']);
    $this->assertStringContainsString('Unknown action', $rows[14]['error']);

    $this->assertSame('8 changes ready to apply, 7 that can’t be applied.', $envelope['payload']['summary']);
    $this->assertStringContainsString('Note: ', $envelope['summary']);

    $this->assertSame($before, $links(), 'Proposing writes nothing.');
  }

  /**
   * What Navigation asks for by hand is what its assistant asks for (0685).
   */
  public function testTheToolsAnswerToTheStudiosPermission(): void {
    $this->createUser();
    $refused = function (string $id): bool {
      $tool = $this->container->get('plugin.manager.aincient.capabilities')->createInstance("aincient_studio_site:$id");
      if ($id === 'propose_navigation') {
        $tool->setContextValue('changes_json', '[]');
      }
      $tool->execute();
      return str_contains($tool->getReadableOutput(), 'you do not have permission');
    };
    foreach (['use aincient studio globals' => FALSE, 'use aincient studio redirects' => TRUE] as $permission => $expected) {
      $this->setCurrentUser($this->createUser([$permission]));
      foreach (['preview_chrome', 'propose_navigation'] as $id) {
        $this->assertSame($expected, $refused($id), "$id with '$permission'");
      }
    }
  }

  public function testTheToolAnswersOnlyToTheRoomsPermission(): void {
    $tool = fn() => $this->container->get('plugin.manager.aincient.capabilities')->createInstance('aincient_studio_site:propose_navigation');
    // uid 1 has every permission: spend it first.
    $this->createUser();
    $this->setCurrentUser($this->createUser());
    $t = $tool();
    $t->setContextValue('changes_json', json_encode([['action' => 'remove_link', 'link' => 'A']]));
    $t->execute();
    $this->assertStringStartsWith('Error:', $t->getReadableOutput());

    $this->setCurrentUser($this->createUser(['administer aincient pages']));
    $t = $tool();
    $t->setContextValue('changes_json', 'not json');
    $t->execute();
    $this->assertStringStartsWith('Error:', $t->getReadableOutput());
    $t->setContextValue('changes_json', json_encode([['action' => 'remove_link', 'link' => 'A']]));
    $t->execute();
    $this->assertSame('navigation_draft', json_decode($t->getReadableOutput(), TRUE)['__widget__']);
  }

  /**
   * LIVE CHROME STATE names each link's target and the special pages.
   */
  public function testTheAgentSeesLinkTargetsAndSpecialPages(): void {
    $context = (new \ReflectionClass(ChatContext::class))->newInstanceWithoutConstructor();
    $render = new \ReflectionMethod($context, 'chromeContext');
    $state = (string) $render->invoke($context, [
      'identity' => ['site' => ['front' => 'entity:node:' . $this->about, 'page_404' => '', 'page_403' => '']],
      'menus' => [
        'main' => [
          ['title' => 'About', 'url' => 'entity:node:' . $this->about, 'enabled' => TRUE, 'children' => [
            ['title' => 'Launch', 'url' => '/node/' . $this->launch, 'enabled' => FALSE],
          ]],
          ['title' => 'Docs', 'url' => 'https://example.com/docs', 'enabled' => TRUE],
        ],
        'footer' => [],
      ],
    ]);
    $this->assertStringContainsString('- menu.main (header):', $state);
    $this->assertStringContainsString('  - "About" → entity:node:' . $this->about . ' (/about)', $state);
    $this->assertStringContainsString('    - "Launch" → entity:node:' . $this->launch . ' (/node/' . $this->launch . ') (hidden)', $state);
    $this->assertStringContainsString('  - "Docs" → https://example.com/docs', $state);
    $this->assertStringContainsString('- menu.footer (footer): empty', $state);
    $this->assertStringContainsString('- special.front (front page) = entity:node:' . $this->about . ' (/about)', $state);
    $this->assertStringContainsString('- special.page_404 (not-found page) = (not set)', $state);
  }

}
