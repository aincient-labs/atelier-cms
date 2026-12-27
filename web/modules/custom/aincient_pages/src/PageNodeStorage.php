<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\aincient_pages\WorkingCopy\PageDraftLifecycle;
use Drupal\aincient_pages\WorkingCopy\PageSaveGuard;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Entity\EntityInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorage;

/**
 * Node storage that takes a page's row before anything else (0634).
 *
 * A presave hook is too late to lock. By then core has read the original to
 * compare with, so it can be out of date, and may have written the page's
 * entity cache row, which is in the same database: two saves then hold one
 * row each and wait for the other's.
 */
final class PageNodeStorage extends NodeStorage {

  public function save(EntityInterface $entity) {
    return $this->locked($entity, fn () => parent::save($entity));
  }

  protected function doPreSave(EntityInterface $entity) {
    $id = parent::doPreSave($entity);
    // After every presave hook, revision_graph's (which runs last) included.
    if ($entity instanceof NodeInterface) {
      $this->guard()?->recordLanguage($entity);
    }
    return $id;
  }

  public function delete(array $entities) {
    $pages = array_filter($entities, static fn (EntityInterface $entity) => $entity->bundle() === PageDraftLifecycle::BUNDLE);
    $this->commit($this->guard()?->beginAll(array_map(static fn (EntityInterface $page) => (int) $page->id(), array_values($pages))), fn () => parent::delete($entities));
  }

  public function deleteRevision($revision_id) {
    $revision = $this->loadRevision($revision_id);
    return $this->locked($revision, function () use ($revision, $revision_id) {
      if ($revision instanceof NodeInterface && $revision->bundle() === PageDraftLifecycle::BUNDLE && $this->guard()?->active()) {
        $this->guard()->beforeRevisionDelete($revision);
      }
      parent::deleteRevision($revision_id);
    });
  }

  /**
   * Run a write under the page's row; as core does when the guard is off.
   */
  private function locked(?EntityInterface $entity, \Closure $write): mixed {
    $guard = $this->guard();
    $transaction = $guard !== NULL && $entity instanceof NodeInterface && !$entity->isNew() && $entity->bundle() === PageDraftLifecycle::BUNDLE
      ? $guard->begin((int) $entity->id())
      : NULL;
    return $this->commit($transaction, $write);
  }

  private function commit(?Transaction $transaction, \Closure $write): mixed {
    try {
      $result = $write();
    }
    catch (\Throwable $e) {
      $transaction?->rollBack();
      throw $e;
    }
    $transaction?->commitOrRelease();
    return $result;
  }

  /**
   * Not injected: the guard's services need the entity type manager, which
   * is what builds this storage.
   */
  private function guard(): ?PageSaveGuard {
    return \Drupal::hasService('aincient_pages.save_guard') ? \Drupal::service('aincient_pages.save_guard') : NULL;
  }

}
