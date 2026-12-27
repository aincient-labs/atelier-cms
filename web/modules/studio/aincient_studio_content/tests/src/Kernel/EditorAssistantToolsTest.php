<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_content\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\MediaType;
use Drupal\node\Entity\Node;
use Drupal\Tests\aincient_pages\Kernel\EditorialWorkflowTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The assistant may do for a person what that person may do in the console.
 *
 * The console's endpoints ask for the studio's own permission (0096), and so do
 * the assistant's tools: asking for "administer aincient pages" instead left
 * the shipped Content editor role with an assistant that refused every edit.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class EditorAssistantToolsTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;
  use UserCreationTrait;

  private const REFUSED = 'you do not have permission';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'options', 'filter', 'node', 'key', 'file', 'image', 'media',
    'metatag', 'token', 'workflows', 'content_moderation',
    'flowdrop_ui_components', 'flowdrop', 'flowdrop_node_category', 'flowdrop_node_type',
    'flowdrop_node_processor', 'flowdrop_workflow', 'flowdrop_orchestration', 'flowdrop_runtime',
    'flowdrop_pipeline', 'flowdrop_job', 'flowdrop_session', 'flowdrop_interrupt', 'flowdrop_memory',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_chat',
    'aincient_audit', 'aincient_studio_content', 'aincient_studio_media', 'aincient_brand',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'file', 'media', 'content_moderation_state'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'media', 'aincient_pages']);
    if (\Drupal::entityTypeManager()->getStorage('workflow')->load('aincient_editorial') === NULL) {
      $this->setUpEditorialWorkflow(['aincient_page']);
    }
    if (MediaType::load('image') === NULL) {
      $type = MediaType::create(['id' => 'image', 'label' => 'Image', 'source' => 'image']);
      $type->save();
      $field = $type->getSource()->createSourceField($type);
      $field->getFieldStorageDefinition()->save();
      $field->save();
      $type->set('source_configuration', ['source_field' => $field->getName()])->save();
    }
    // Uid 1 passes every check: nobody in these tests is it.
    $this->createUser([], NULL, FALSE, ['uid' => 1]);
  }

  /**
   * What the tool answers the current user.
   */
  private function answer(string $tool, array $context = []): string {
    $instance = $this->container->get('plugin.manager.aincient.capabilities')->createInstance($tool);
    foreach ($context as $name => $value) {
      $instance->setContextValue($name, $value);
    }
    $instance->execute();
    return $instance->getReadableOutput();
  }

  /**
   * The permissions of a shipped role that exist here.
   *
   * @return list<string>
   */
  private function shipped(string $role): array {
    $config = Yaml::decode((string) file_get_contents(dirname(DRUPAL_ROOT) . "/config/sync/user.role.$role.yml"));
    return array_values(array_intersect($config['permissions'], array_keys($this->container->get('user.permissions')->getPermissions())));
  }

  /**
   * The tools of the studios both shipped editor roles open.
   */
  private const EDITOR_TOOLS = [
    'aincient_studio_content:preview_page' => ['ops' => [['op' => 'set_meta', 'title' => 'Shorter']]],
    'aincient_pages:list_pages' => [],
    'aincient_pages:find_reference' => [],
    'aincient_studio_media:generate_image' => ['prompt' => ''],
    'aincient_studio_media:generate_alt_text' => ['source' => ''],
    'aincient_studio_media:propose_media_name' => ['source' => ''],
    'aincient_audit:run_page_audit' => ['node_id' => 0],
    'aincient_audit:read_meta_tags' => ['node_id' => 0],
  ];

  /**
   * The shipped roles that write pages.
   */
  public static function roles(): array {
    return ['Content editor' => ['content_editor'], 'Content reviewer' => ['content_reviewer']];
  }

  /**
   * A shipped editor role's assistant can do its work, and no more.
   */
  #[DataProvider('roles')]
  public function testShippedRole(string $role): void {
    $this->setCurrentUser($this->createUser($this->shipped($role)));
    foreach (self::EDITOR_TOOLS as $tool => $context) {
      $this->assertStringNotContainsString(self::REFUSED, $this->answer($tool, $context), $tool);
    }
    $this->assertStringContainsString('page_preview', $this->answer('aincient_studio_content:preview_page', self::EDITOR_TOOLS['aincient_studio_content:preview_page']));
    // The brand is not theirs to change, by hand or by asking.
    $this->assertStringContainsString(self::REFUSED, $this->answer('aincient_brand:preview_brand'));
  }

  /**
   * Without a studio's permission its tools refuse.
   */
  public function testNoStudioNoTools(): void {
    $this->setCurrentUser($this->createUser(['access content', 'use aincient operator console']));
    foreach (self::EDITOR_TOOLS as $tool => $context) {
      $this->assertStringContainsString(self::REFUSED, $this->answer($tool, $context), $tool);
    }
  }

  /**
   * The old, broad permission still opens them all.
   */
  public function testPagesAdministrator(): void {
    $this->setCurrentUser($this->createUser(['administer aincient pages']));
    foreach (self::EDITOR_TOOLS as $tool => $context) {
      $this->assertStringNotContainsString(self::REFUSED, $this->answer($tool, $context), $tool);
    }
  }

  /**
   * Media alone finds images, never pages.
   */
  public function testMediaAloneFindsImagesOnly(): void {
    Node::create(['type' => 'aincient_page', 'title' => 'Harbour Light', 'status' => 1, 'moderation_state' => 'published'])->save();
    $this->setCurrentUser($this->createUser(['access content', 'use aincient studio media']));
    $this->assertStringNotContainsString('Harbour Light', $this->answer('aincient_pages:find_reference', ['types' => 'page']));
    $this->setCurrentUser($this->createUser(['access content', 'use aincient studio content']));
    $this->assertStringContainsString('Harbour Light', $this->answer('aincient_pages:find_reference', ['types' => 'page']));
  }

  /**
   * Checks reads only the pages the person may see, as its panel does.
   */
  public function testChecksToolsAskForThePage(): void {
    $page = Node::create(['type' => 'aincient_page', 'title' => 'Secret plan', 'status' => 0, 'moderation_state' => 'draft']);
    $page->save();
    $this->setCurrentUser($this->createUser(['access content', 'use aincient studio checks']));
    foreach (['run_page_audit', 'read_meta_tags'] as $tool) {
      $out = $this->answer('aincient_audit:' . $tool, ['node_id' => (string) $page->id(), 'revision' => 'draft']);
      $this->assertStringContainsString('access to this page', $out, $tool);
      $this->assertStringNotContainsString('Secret plan', $out, $tool);
    }
  }

}
