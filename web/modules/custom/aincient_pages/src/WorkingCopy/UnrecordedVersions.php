<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\revision_graph\RevisionGraph\BranchField;
use Drupal\revision_graph\RevisionGraph\ProvenanceField;

/**
 * Names the language of page versions that changed only a workflow state.
 *
 * Before shared drafts, on a site with one language, "Submit for review"
 * writes a version core marks as a change of no language: it compares stored
 * fields, and the state is none. The studio read the newest version of all
 * then. It reads the newest version of a language now, and
 * would skip these: a page in review would be a draft again (0639).
 */
final class UnrecordedVersions {

  private const CHUNK = 500;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Record every such version for the language whose state it changed. One
   * that changed none, or several, stays a version of no language.
   *
   * @return int
   *   How many versions were recorded; 0 when run again.
   */
  public function record(): int {
    $schema = $this->database->schema();
    if (!$schema->tableExists('content_moderation_state_field_revision')) {
      return 0;
    }
    if (!$schema->fieldExists('node_field_revision', BranchField::NAME)) {
      // Never "nothing to do": pages in review would show as drafts again.
      throw new \LogicException('Shared drafts need the revision language field of the Revision Graph module. Run the database updates first.');
    }
    $versions = $this->database->query('SELECT [r].[vid], [r].[nid] FROM {node_revision} [r] INNER JOIN {node} [n] ON [n].[nid] = [r].[nid] WHERE [n].[type] = :type AND NOT EXISTS (SELECT 1 FROM {node_field_revision} [f] WHERE [f].[vid] = [r].[vid] AND ([f].[revision_translation_affected] = 1 OR [f].[' . BranchField::NAME . '] IS NOT NULL)) ORDER BY [r].[vid]', [':type' => PageDraftLifecycle::BUNDLE])->fetchAllKeyed();
    $recorded = [];
    foreach ($versions as $vid => $nid) {
      $langcode = $this->changedState((int) $nid, (int) $vid);
      if ($langcode !== NULL) {
        $recorded[$langcode][(int) $vid] = (int) $nid;
      }
    }
    $transaction = $this->database->startTransaction();
    foreach ($recorded as $langcode => $vids) {
      foreach (array_chunk(array_keys($vids), self::CHUNK) as $chunk) {
        foreach (['node_field_revision', 'node_field_data'] as $table) {
          $this->database->update($table)->fields([BranchField::NAME => $langcode])->condition('vid', $chunk, 'IN')->execute();
          $this->database->update($table)->fields(['revision_translation_affected' => 1])->condition('vid', $chunk, 'IN')->condition('langcode', $langcode)->execute();
        }
      }
    }
    $transaction->commitOrRelease();
    // Core keeps loaded versions in a cache of their own, by page.
    $nids = array_values(array_unique(array_merge(...array_map(array_values(...), array_values($recorded)))));
    if ($nids !== []) {
      $this->entityTypeManager->getStorage('node')->resetCache($nids);
    }
    return array_sum(array_map(count(...), $recorded));
  }

  /**
   * The one language whose state differs from the version it was made from.
   *
   * Not from the version before it by number: that may be a waiting draft,
   * and a save of the live page would then look like its next version and
   * hide it. Without that version (deleted, or saved before parents were
   * recorded) the one before counts, and only on a page that never had
   * another language, where the studio read the newest of all.
   */
  private function changedState(int $nid, int $vid): ?string {
    $before = $this->database->query('SELECT MAX([p].[vid]) FROM {node_field_revision} [f] INNER JOIN {node_revision} [p] ON [p].[vid] = [f].[' . ProvenanceField::NAME . '] WHERE [f].[vid] = :vid', [':vid' => $vid])->fetchField();
    if (!$before && (int) $this->database->query('SELECT COUNT(DISTINCT [langcode]) FROM {node_field_revision} WHERE [nid] = :nid', [':nid' => $nid])->fetchField() === 1) {
      $before = $this->database->query('SELECT MAX([vid]) FROM {node_revision} WHERE [nid] = :nid AND [vid] < :vid', [':nid' => $nid, ':vid' => $vid])->fetchField();
    }
    if (!$before) {
      return NULL;
    }
    $changed = array_diff_assoc($this->states($vid), $this->states((int) $before));
    return count($changed) === 1 ? (string) array_key_first($changed) : NULL;
  }

  /**
   * @return array<string, string>
   *   The workflow states of a version, by language.
   */
  private function states(int $vid): array {
    return $this->database->query("SELECT [langcode], [moderation_state] FROM {content_moderation_state_field_revision} WHERE [content_entity_type_id] = 'node' AND [content_entity_revision_id] = :vid ORDER BY [revision_id]", [':vid' => $vid])->fetchAllKeyed();
  }

}
