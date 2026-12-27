<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\revision_graph\RevisionGraph\Lineage;

/**
 * Which pages have unpublished work in a language (0638).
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
