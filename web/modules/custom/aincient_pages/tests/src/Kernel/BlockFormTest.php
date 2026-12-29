<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\Core\Form\EnforcedResponseException;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drupal's own forms save past the one-at-a-time rule for blocks (0676), so
 * they lead to the block in Atelier. Other media keep theirs.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class BlockFormTest extends DraftEngineTestBase {

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'media']);
  }

  private function item(string $type): MediaInterface {
    if (!MediaType::load($type)) {
      $media_type = MediaType::create(['id' => $type, 'label' => $type, 'source' => $type === 'block' ? 'aincient_block_fragment' : 'image']);
      $media_type->save();
      $field = $media_type->getSource()->createSourceField($media_type);
      if ($field->getFieldStorageDefinition()->isNew()) {
        $field->getFieldStorageDefinition()->save();
      }
      $field->save();
      $media_type->set('source_configuration', ['source_field' => $field->getName()])->save();
    }
    $media = Media::create(['bundle' => $type, 'name' => 'One']);
    $media->save();
    return $media;
  }

  private function leadsTo(MediaInterface $media, string $operation): ?string {
    try {
      $this->container->get('entity.form_builder')->getForm($media, $operation);
      return NULL;
    }
    catch (EnforcedResponseException $e) {
      return $e->getResponse()->headers->get('Location');
    }
  }

  public function testABlockOpensInAtelier(): void {
    $block = $this->item('block');
    $id = $block->id();
    $query = $this->container->get('request_stack')->getCurrentRequest()->query;
    $query->set('destination', '/admin/content/media');
    foreach (['default', 'edit'] as $operation) {
      $this->assertStringEndsWith("/atelier/content/block/$id", (string) $this->leadsTo($block, $operation));
      $this->assertNull($this->leadsTo($this->item('image'), $operation));
    }
    $this->assertFalse($query->has('destination'), 'A list the person came from would win over the block.');
    // Core comes here from the form that deletes one: that one stays.
    $this->assertNull($this->leadsTo($block, 'delete'));
  }

}
