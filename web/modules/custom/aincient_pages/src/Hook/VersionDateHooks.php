<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Hook;

use Drupal\aincient_pages\BlockStore;
use Drupal\aincient_pages\WorkingCopy\PageDraftLifecycle;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\OrderAfter;

/**
 * A new version of a page or block has the date it was saved.
 *
 * Core sets it in its forms only. Saved by code, a version keeps the date of
 * the one it was made from, and the whole history shows the first one's.
 */
final class VersionDateHooks {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
  ) {}

  /**
   * After content_moderation, which makes a plain save a new version.
   */
  #[Hook('entity_presave', order: new OrderAfter(['content_moderation']))]
  public function entityPresave(EntityInterface $entity): void {
    if (!$entity instanceof ContentEntityInterface || !$entity instanceof RevisionLogInterface || $entity->isNew() || !$entity->isNewRevision()
      || !in_array([$entity->getEntityTypeId(), $entity->bundle()], [['node', PageDraftLifecycle::BUNDLE], ['media', BlockStore::BUNDLE]], TRUE)) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    $from = $storage instanceof RevisionableStorageInterface && $entity->getLoadedRevisionId() ? $storage->loadRevision($entity->getLoadedRevisionId()) : NULL;
    // A date somebody set (a form, an import) stays.
    if ($from instanceof RevisionLogInterface && (int) $from->getRevisionCreationTime() === (int) $entity->getRevisionCreationTime()) {
      $entity->setRevisionCreationTime($this->time->getRequestTime());
    }
  }

}
