<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Kernel;

use Drupal\aincient_flows\Eval\AgentEvalContext;
use Drupal\aincient_flows\Eval\AgentEvalSeeder;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * An eval run removes what it made itself, and nothing else.
 *
 * @see \Drupal\aincient_flows\Eval\AgentEvalSeeder
 */
#[RunTestsInSeparateProcesses]
final class AgentEvalCleanUpTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'filter',
    'node',
    'key',
    'file',
    'image',
    'media',
    'workflows',
    'content_moderation',
    'language',
    'content_translation',
    'flowdrop_memory',
    'flowdrop_playground',
    'aincient_core',
    'atelier', 'aincient_pages',
    'aincient_onboarding',
    'aincient_flows',
  ];

  protected function setUp(): void {
    parent::setUp();
    foreach (['node', 'file', 'media'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('file', ['file_usage']);
    MediaType::create([
      'id' => 'image',
      'label' => 'Image',
      'source' => 'image',
      'source_configuration' => ['source_field' => 'field_media_image'],
    ])->save();
    FieldStorageConfig::create(['field_name' => 'field_media_image', 'entity_type' => 'media', 'type' => 'image'])->save();
    FieldConfig::create(['field_name' => 'field_media_image', 'entity_type' => 'media', 'bundle' => 'image'])->save();
  }

  /**
   * A person's upload comes in through another PHP process: it stays.
   */
  public function testAnUploadDuringATurnStays(): void {
    $ctx = new AgentEvalContext();
    $seeder = $this->seeder();
    $seeder->seed(['media' => [['name' => 'Eval seeded']]], $ctx);
    $seeder->watchMedia($ctx);
    $made = $this->media('Made by the agent');
    $upload = $this->uploadFromAnotherProcess($made);

    $this->assertSame(['Made by the agent'], array_column($seeder->newMedia($ctx), 'name'));
    $this->assertSame([], $seeder->newMedia($ctx), 'Each picture is told once.');
    $seeder->cleanUp($ctx);

    $this->assertSame([$upload], array_map('intval', array_values($this->mediaIds())));
    $this->media('After the run');
    $this->assertCount(2, $this->mediaIds());
    $seeder->cleanUp($ctx);
    $this->assertCount(2, $this->mediaIds(), 'What comes after the run is not the run\'s.');
  }

  /**
   * A turn that breaks off never gets to say what it made.
   */
  public function testMediaOfABrokenTurnGoes(): void {
    $ctx = new AgentEvalContext();
    $seeder = $this->seeder();
    $seeder->watchMedia($ctx);
    $this->media('Made before the error');
    $seeder->cleanUp($ctx);
    $this->assertSame([], $this->mediaIds());
  }

  /**
   * Two runs of one case at the same time: each has its own picture file.
   */
  public function testARunLeavesTheOtherRunsPicture(): void {
    [$one, $two] = [new AgentEvalContext(), new AgentEvalContext()];
    foreach ([$one, $two] as $ctx) {
      $this->seeder()->seed(['media' => [['name' => 'Eval boat']]], $ctx);
    }
    $this->seeder()->cleanUp($one);
    $left = Media::load($two->seeded['media'][0]);
    $this->assertFileExists($left->get('field_media_image')->entity->getFileUri());
  }

  private function seeder(): AgentEvalSeeder {
    return $this->container->get('aincient_flows.agent_eval_seeder');
  }

  private function media(string $name): Media {
    $media = Media::create(['bundle' => 'image', 'name' => $name]);
    $media->save();
    return $media;
  }

  /**
   * The rows another process would write: no hook of this one hears of it.
   */
  private function uploadFromAnotherProcess(Media $like): int {
    $db = $this->container->get('database');
    $id = (int) $like->id() + 100;
    foreach (['media', 'media_field_data', 'media_revision', 'media_field_revision'] as $table) {
      $row = $db->select($table, 't')->fields('t')->condition('mid', $like->id())->execute()->fetchAssoc();
      $row = ['mid' => $id, 'vid' => $id] + $row;
      if (isset($row['uuid'])) {
        $row['uuid'] = $this->container->get('uuid')->generate();
      }
      if (isset($row['name'])) {
        $row['name'] = 'A person\'s holiday photo';
      }
      $db->insert($table)->fields($row)->execute();
    }
    return $id;
  }

  /**
   * @return array<int|string>
   */
  private function mediaIds(): array {
    return $this->container->get('entity_type.manager')->getStorage('media')->getQuery()->accessCheck(FALSE)->sort('mid')->execute();
  }

}
