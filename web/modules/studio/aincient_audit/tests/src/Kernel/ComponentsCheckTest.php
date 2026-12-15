<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_audit\Kernel;

use Drupal\aincient_audit\Check\ComponentsCheck;
use Drupal\aincient_pages\PageStore;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\aincient_pages\Kernel\EditorialWorkflowTestTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks lists sections whose component is gone or is the older one of a
 * same-name pair (pack extension surface, release B).
 *
 * With atelier_test_pair_pack, `testimonials` is a pair and the landing kind
 * offers the pack's.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class ComponentsCheckTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'node', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'atelier_test_pair_pack',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    NodeType::create(['type' => 'aincient_page', 'name' => 'Page', 'new_revision' => TRUE])->save();
    foreach (['field_page_structure' => 'string_long', 'field_page_content' => 'string_long', 'field_page_type' => 'string'] as $name => $type) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type, 'translatable' => $type === 'string_long'])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name])->save();
    }
    $this->setUpEditorialWorkflow(['aincient_page']);
  }

  private function store(): PageStore {
    return $this->container->get('aincient_pages.store');
  }

  /**
   * Store a page, then rewrite its stored ids in the table (as an older
   * release or a removed pack left them).
   *
   * @param array<string, string> $rewrite
   *   Stored id => replacement.
   */
  private function page(array $sections, array $rewrite = []): string {
    $id = $this->store()->store(['type' => 'landing', 'title' => 'Proof', 'sections' => $sections]);
    $db = $this->container->get('database');
    foreach (['node__field_page_structure', 'node_revision__field_page_structure'] as $table) {
      $json = (string) $db->select($table, 'f')->fields('f', ['field_page_structure_value'])->condition('entity_id', $id)->execute()->fetchField();
      $db->update($table)->fields(['field_page_structure_value' => strtr($json, $rewrite)])->condition('entity_id', $id)->execute();
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    return $id;
  }

  /**
   * @return list<array<string, mixed>>
   */
  private function findings(string $id): array {
    return (new ComponentsCheck($this->store(), $this->container->get('aincient_pages.catalog')))->evaluate(Node::load($id));
  }

  public function testAHealthyPagePasses(): void {
    $id = $this->page([['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'Hi']]]);
    $this->assertSame(['components.ok'], array_column($this->findings($id), 'id'));
  }

  public function testGoneSectionsAreCountedByName(): void {
    $id = $this->page([
      ['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'Hi']],
      ['id' => 'faq001', 'component' => 'faq', 'props' => ['heading' => 'Q']],
      ['id' => 'faq002', 'component' => 'faq', 'props' => ['heading' => 'Q2']],
    ], ['atelier:faq' => 'unresolved:ghost_faq']);
    $findings = $this->findings($id);
    $this->assertSame(['components.gone'], array_column($findings, 'id'));
    $this->assertSame('warn', $findings[0]['severity']);
    $this->assertSame('2 sections use components this site no longer has', $findings[0]['title']);
    $this->assertStringStartsWith('ghost_faq (2). They do not show on the page', $findings[0]['detail']);
  }

  /**
   * A removed pack's component is gone even when a built-in shares its short
   * name: the page renders neither, so it is not offered as a switch.
   */
  public function testAComponentFromAnUninstalledPackIsGone(): void {
    $id = $this->page([
      ['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'Hi']],
    ], ['atelier:hero' => 'acme_pack:hero']);
    $findings = $this->findings($id);
    $this->assertSame(['components.gone'], array_column($findings, 'id'));
    $this->assertSame('1 section uses a component this site no longer has', $findings[0]['title']);
  }

  public function testTheOlderOfAPairIsListedToSwitch(): void {
    $id = $this->page([
      ['id' => 'hero01', 'component' => 'hero', 'props' => ['heading' => 'Hi']],
      ['id' => 'quote01', 'component' => 'testimonials', 'props' => ['heading' => 'Kind words']],
    ], ['atelier_test_pair_pack:testimonials' => 'atelier:testimonials']);
    $findings = $this->findings($id);
    $this->assertSame(['components.switch.testimonials'], array_column($findings, 'id'));
    $this->assertSame('1 section uses the older testimonials', $findings[0]['title']);
    $this->assertStringContainsString('holds atelier:testimonials, but its kind now offers atelier_test_pair_pack:testimonials', $findings[0]['detail']);
    $this->assertStringContainsString('ask the assistant to switch them, or swap every page at once in the Components studio.', $findings[0]['detail']);
  }

  /**
   * D-04, C-08: a Centered hero holding an image (stored before the studio
   * stopped offering one) is flagged, advisory, with a jump to the section.
   * A Split hero's image and a Centered hero without one are fine.
   */
  public function testACenteredHeroWithAHiddenImageIsFlagged(): void {
    $id = $this->page([
      ['id' => 'hero01', 'component' => 'hero', 'props' => ['variant' => 'centered', 'heading' => 'Hi', 'image' => 'media:7']],
      ['id' => 'hero02', 'component' => 'hero', 'props' => ['heading' => 'No variant', 'image' => 'media:8']],
      ['id' => 'hero03', 'component' => 'hero', 'props' => ['variant' => 'split', 'heading' => 'Split', 'image' => 'media:9']],
      ['id' => 'hero04', 'component' => 'hero', 'props' => ['variant' => 'centered', 'heading' => 'Bare']],
    ]);
    $findings = $this->findings($id);
    $this->assertSame(['components.hidden_image.hero01', 'components.hidden_image.hero02'], array_column($findings, 'id'));
    $this->assertSame('warn', $findings[0]['severity']);
    $this->assertSame("This hero's image isn't shown", $findings[0]['title']);
    $this->assertSame("This hero's image isn't shown. Use a Slides section to show it.", $findings[0]['detail']);
    $this->assertSame([['section' => 'hero01', 'prop' => 'image', 'href' => '']], $findings[0]['remediation']['target']['locations']);
    $this->assertFalse($findings[0]['remediation']['aiFixable']);
  }

}
