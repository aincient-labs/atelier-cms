<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Reads a page or block as it is now, while its row is locked.
 */
final class LockedRead {

  /**
   * How often a read that got an old cached copy is repeated.
   */
  public const READS = 5;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Load the entity and its moderation records, so that the rest of the
   * request gets the current ones from memory.
   */
  public function read(string $type, int $id): void {
    $this->readCurrent($type, $id);
    foreach ($this->stateIds($type, $id) as $state) {
      $this->readCurrent('content_moderation_state', $state);
    }
  }

  /**
   * Forget what this request holds of them: a save undone has already put its
   * version in memory.
   */
  public function forget(string $type, int $id): void {
    $this->entityTypeManager->getStorage($type)->resetCache([$id]);
    if ($this->entityTypeManager->hasDefinition('content_moderation_state') && $ids = $this->stateIds($type, $id)) {
      $this->entityTypeManager->getStorage('content_moderation_state')->resetCache($ids);
    }
  }

  /**
   * Load an entity as the tables have it now, and leave that copy in this
   * request's memory for core to use.
   *
   * A reader can put an old copy in the shared cache just after a save
   * cleared it, even while this lock is held. Saves built on that copy are
   * refused, and a refused save clears nothing: the page would stay stuck.
   */
  private function readCurrent(string $type, int $id): void {
    $storage = $this->entityTypeManager->getStorage($type);
    for ($try = 0; $try < self::READS; $try++) {
      $storage->resetCache([$id]);
      $entity = $storage->load($id);
      if ($entity === NULL || (int) $entity->getRevisionId() === $this->currentVid($type, $id)) {
        return;
      }
    }
  }

  /**
   * The revision the tables have as the current one.
   */
  public function currentVid(string $type, int $id): int {
    $definition = $this->entityTypeManager->getDefinition($type);
    return (int) $this->database->select($definition->getBaseTable(), 'b')
      ->fields('b', [$definition->getKey('revision')])
      ->condition('b.' . $definition->getKey('id'), $id)
      ->execute()
      ->fetchField();
  }

  /**
   * @return list<int>
   *   The moderation records: one, normally.
   */
  private function stateIds(string $type, int $id): array {
    if (!$this->entityTypeManager->hasDefinition('content_moderation_state')) {
      return [];
    }
    return array_map('intval', $this->database->query('SELECT DISTINCT [id] FROM {content_moderation_state_field_data} WHERE [content_entity_type_id] = :type AND [content_entity_id] = :id', [':type' => $type, ':id' => $id])->fetchCol());
  }

}
