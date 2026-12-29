<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_pages\BlockStore;
use Drupal\aincient_pages\NodeModeration;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\revision_graph\RevisionGraph\Lineage;

/**
 * Which pages and blocks have unpublished work in a language (0638).
 *
 * Once a language is gone from the site, the next publish of a page in another
 * one writes the page without it, and its drafts are lost: Drupal does not see
 * the text it drops. So a language is not removed while such work waits.
 */
final class LanguageRemoval {

  public function __construct(
    private readonly Connection $database,
    private readonly PageSaveGuard $guard,
    private readonly DraftStore $drafts,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ?Lineage $lineage,
    private readonly NodeModeration $moderation,
  ) {}

  /**
   * The pages with a shared draft holding unrecorded changes, or a newest
   * version that is a draft, in this language. None while the guard is off.
   *
   * @return list<int>
   */
  public function waiting(string $langcode): array {
    if ($this->lineage === NULL || !$this->guard->active()) {
      return [];
    }
    $nids = array_map('intval', $this->drafts->unrecordedIn(PageDraftLifecycle::KIND, $langcode));
    // Pages with any version of this language that was never live, and those
    // whose live version holds it in a state that is not live.
    $candidates = $this->database->query('SELECT DISTINCT [f].[nid] FROM {node_field_revision} [f] INNER JOIN {node_revision} [r] ON [r].[vid] = [f].[vid] INNER JOIN {node} [n] ON [n].[nid] = [f].[nid] WHERE [f].[langcode] = :langcode AND [n].[type] = :type AND [r].[revision_default] = 0', [':langcode' => $langcode, ':type' => PageDraftLifecycle::BUNDLE])->fetchCol();
    foreach ($candidates as $nid) {
      $head = $this->lineage->head((int) $nid, $langcode);
      if ($head !== NULL && !$this->database->query('SELECT [revision_default] FROM {node_revision} WHERE [vid] = :vid', [':vid' => $head])->fetchField()) {
        $nids[] = (int) $nid;
      }
    }
    $inside = $this->database->query("SELECT [d].[nid], [s].[workflow], [s].[moderation_state] FROM {node_field_data} [d] INNER JOIN {content_moderation_state_field_data} [s] ON [s].[content_entity_type_id] = 'node' AND [s].[content_entity_id] = [d].[nid] AND [s].[langcode] = [d].[langcode] WHERE [d].[langcode] = :langcode AND [d].[type] = :type AND [d].[status] = 0", [':langcode' => $langcode, ':type' => PageDraftLifecycle::BUNDLE]);
    foreach ($inside as $row) {
      if ($this->isDraftState((string) $row->workflow, (string) $row->moderation_state)) {
        $nids[] = (int) $row->nid;
      }
    }
    $nids = array_values(array_unique($nids));
    sort($nids);
    return $nids;
  }

  /**
   * The reusable blocks whose newest version in this language is a draft.
   *
   * @return list<int>
   *   Media ids.
   */
  public function waitingBlocks(string $langcode): array {
    $schema = $this->database->schema();
    if (!$schema->tableExists('media_field_revision') || !$schema->tableExists('content_moderation_state_field_revision')) {
      return [];
    }
    $waiting = [];
    $ids = $this->database->query('SELECT DISTINCT [f].[mid] FROM {media_field_revision} [f] INNER JOIN {media} [m] ON [m].[mid] = [f].[mid] WHERE [f].[langcode] = :langcode AND [m].[bundle] = :bundle ORDER BY [f].[mid]', [':langcode' => $langcode, ':bundle' => BlockStore::BUNDLE])->fetchCol();
    foreach ($ids as $id) {
      $head = $this->moderation->latestVid((string) $id, 'media', $langcode);
      $row = $this->database->query("SELECT [workflow], [moderation_state] FROM {content_moderation_state_field_revision} WHERE [content_entity_type_id] = 'media' AND [content_entity_id] = :id AND [content_entity_revision_id] = :vid AND [langcode] = :langcode", [':id' => $id, ':vid' => $head, ':langcode' => $langcode])->fetchObject();
      if ($row && $this->isDraftState((string) $row->workflow, (string) $row->moderation_state) && !$this->deletedSince((int) $id, (int) $head, $langcode)) {
        $waiting[] = (int) $id;
      }
    }
    return $waiting;
  }

  /**
   * Whether a block's live translation was deleted after this version of it: a
   * later live version without the language, right after one that had it.
   */
  private function deletedSince(int $id, int $vid, string $langcode): bool {
    return (bool) $this->database->query('SELECT 1 FROM {media_revision} [d] WHERE [d].[mid] = :id AND [d].[vid] > :vid AND [d].[revision_default] = 1
      AND NOT EXISTS (SELECT 1 FROM {media_field_revision} [f] WHERE [f].[vid] = [d].[vid] AND [f].[langcode] = :langcode)
      AND EXISTS (SELECT 1 FROM {media_field_revision} [f] WHERE [f].[langcode] = :langcode AND [f].[vid] = (SELECT MAX([p].[vid]) FROM {media_revision} [p] WHERE [p].[mid] = [d].[mid] AND [p].[revision_default] = 1 AND [p].[vid] < [d].[vid]))', [':id' => $id, ':vid' => $vid, ':langcode' => $langcode])->fetchField();
  }

  /**
   * Whether a state is work in progress: not archived, which replaces what
   * was live.
   */
  private function isDraftState(string $workflow, string $state): bool {
    $type = $this->entityTypeManager->getStorage('workflow')->load($workflow)?->getTypePlugin();
    return $type === NULL || !$type->hasState($state) || !$type->getState($state)->isDefaultRevisionState();
  }

  /**
   * Whether the site still has a language. After it was removed past the form
   * (a config import), its drafts are out of everybody's reach and must not
   * hold up their pages.
   */
  public static function siteHas(EntityTypeManagerInterface $entityTypeManager, string $langcode): bool {
    return $entityTypeManager->hasDefinition('configurable_language') && $entityTypeManager->getStorage('configurable_language')->load($langcode) !== NULL;
  }

}
