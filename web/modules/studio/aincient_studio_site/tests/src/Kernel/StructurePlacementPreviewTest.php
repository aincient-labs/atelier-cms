<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_site\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\path_alias\Entity\PathAlias;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The navigation agent stages page placements as a draft (0556, m2-6, C-04).
 *
 * @group aincient
 * @covers \Drupal\aincient_studio_site\ChromePreviewApplier
 */
#[RunTestsInSeparateProcesses]
final class StructurePlacementPreviewTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'text', 'link', 'file', 'language',
    'token', 'path', 'path_alias', 'pathauto', 'redirect',
    'node', 'workflows', 'content_moderation', 'menu_link_content',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_chat', 'aincient_studio_site',
  ];

  public function testPlacementsAreValidatedAndStaged(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'pathauto']);
    $this->config('redirect.settings')->setData(['auto_redirect' => TRUE, 'default_status_code' => 301])->save();
    $ids = [];
    foreach (['Services', 'Web design', 'Team'] as $title) {
      $node = Node::create(['type' => 'aincient_page', 'title' => $title, 'status' => 1]);
      $node->save();
      $ids[$title] = (int) $node->id();
    }
    $applier = $this->container->get('aincient_studio_site.chrome_preview_applier');

    $envelope = $applier->apply(['structure_json' => json_encode([
      ['page' => $ids['Web design'], 'parent' => $ids['Services'], 'segment' => 'Web Design!'],
      ['page' => $ids['Team'], 'parent' => 0, 'after' => $ids['Services']],
      ['page' => 999, 'parent' => 0],
      ['page' => $ids['Team'], 'parent' => $ids['Team']],
      ['page' => $ids['Services'], 'parent' => 0, 'segment' => 'atelier'],
    ])]);

    $this->assertSame('chrome_preview', $envelope['__widget__']);
    $this->assertSame('en', $envelope['payload']['structure']['langcode']);
    $this->assertSame([
      ['page' => $ids['Web design'], 'parent' => $ids['Services'], 'segment' => 'web-design'],
      ['page' => $ids['Team'], 'parent' => 0, 'after' => $ids['Services']],
    ], $envelope['payload']['structure']['placements']);
    $this->assertCount(3, $envelope['payload']['rejected'], 'Unknown page, self-parent and a reserved top-level segment are refused.');
    $this->assertStringContainsString('Publish lists every address', $envelope['summary']);

    // Nothing was written: staging is a draft.
    $link = \Drupal::service('aincient_pages.site_structure')->linkIndex()[$ids['Web design']];
    $this->assertSame('', (string) $link->get('parent')->value);

    $this->assertArrayHasKey('error', $applier->apply(['structure_json' => '{"page":1}']));
  }

  /**
   * A page in any spelling is the same page (0563 m5).
   */
  public function testPlacementsTakeAnyPageSpelling(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'pathauto']);
    $this->config('redirect.settings')->setData(['auto_redirect' => TRUE, 'default_status_code' => 301])->save();
    $ids = [];
    foreach (['Services', 'Web design', 'Team'] as $title) {
      $node = Node::create(['type' => 'aincient_page', 'title' => $title, 'status' => 1]);
      $node->save();
      $ids[$title] = (int) $node->id();
    }
    PathAlias::create(['path' => '/node/' . $ids['Services'], 'alias' => '/our-services', 'langcode' => 'en'])->save();
    $applier = $this->container->get('aincient_studio_site.chrome_preview_applier');

    $envelope = $applier->apply(['structure_json' => json_encode([
      ['page' => 'entity:node:' . $ids['Web design'], 'parent' => '/our-services'],
      ['page' => '/node/' . $ids['Team'], 'parent' => '0', 'after' => 'entity:node/' . $ids['Services']],
      ['page' => '/no-such-page', 'parent' => 0],
    ])]);

    $this->assertSame([
      ['page' => $ids['Web design'], 'parent' => $ids['Services']],
      ['page' => $ids['Team'], 'parent' => 0, 'after' => $ids['Services']],
    ], $envelope['payload']['structure']['placements']);
    $this->assertCount(1, $envelope['payload']['rejected']);
  }

}
