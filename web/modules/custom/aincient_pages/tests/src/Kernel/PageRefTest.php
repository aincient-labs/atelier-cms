<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\PageRef;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\path_alias\Entity\PathAlias;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * One page reference, whatever its spelling (0563 m5).
 *
 * @group aincient
 * @covers \Drupal\aincient_pages\PageRef
 */
#[RunTestsInSeparateProcesses]
final class PageRefTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'file', 'image', 'media', 'node', 'path_alias', 'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  public function testEverySpellingIsTheSamePage(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system']);
    $node = Node::create(['type' => 'aincient_page', 'title' => 'About', 'status' => 0]);
    $node->save();
    $nid = (int) $node->id();
    PathAlias::create(['path' => '/node/' . $nid, 'alias' => '/about-us', 'langcode' => 'en'])->save();

    $ref = $this->container->get('aincient_pages.page_ref');
    foreach ([$nid, (string) $nid, 'entity:node:' . $nid, 'entity:node/' . $nid, 'internal:/node/' . $nid, '/node/' . $nid, 'node/' . $nid, '/about-us', 'about-us', " /about-us "] as $spelling) {
      $this->assertSame($nid, $ref->nid($spelling), var_export($spelling, TRUE));
    }

    // Nothing behind it, or not a page reference at all.
    foreach ([NULL, '', '0', 0, -3, '/node/9999', 'entity:node:9999', '/nope', 'https://example.com/about-us', '/about-us#team', '/about-us?x=1', 'media:' . $nid, 'entity:node:' . $nid . '@teaser'] as $other) {
      $this->assertNull($ref->nid($other), var_export($other, TRUE));
    }

    $this->assertSame('/about-us', $ref->address($nid));
    $this->assertSame('entity:node:' . $nid . ' (/about-us)', $ref->describe($nid));
    $this->assertSame('/node/9999', $ref->address(9999));

    // The lookup-free parse is what storage-format readers need.
    $this->assertSame(12, PageRef::parse('internal:/node/12'));
    $this->assertNull(PageRef::parse('/about-us'));
  }

}
