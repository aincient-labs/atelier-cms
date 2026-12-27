<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Drupal\aincient_core\WorkingCopy\Access\DraftPeople;
use Drupal\Core\Render\RendererInterface;
use Drupal\node\NodeInterface;
use Drupal\revision_graph\RevisionGraph\Commit;
use Drupal\revision_graph\RevisionGraph\CommitFormatter;

/**
 * The version list names everyone who took part in a page version: "Anna,
 * with Ben and the assistant" (0650).
 *
 * In place of revision_graph's own formatter, so the Revision graph tab and
 * the console's endpoint say the same. People have the names they chose in the
 * console, as everywhere else in shared drafts.
 */
final class VersionListNames extends CommitFormatter {

  public function __construct(
    RendererInterface $renderer,
    private readonly DraftPeople $people,
  ) {
    parent::__construct($renderer);
  }

  public function format(array $index, array $row, array $state, array $parents, array $provenance, ?array $workflow_state = NULL): Commit {
    $commit = parent::format($index, $row, $state, $parents, $provenance, $workflow_state);
    $version = $index['revisions'][$row['vid']];
    if (!$version instanceof NodeInterface || $version->bundle() !== PageDraftLifecycle::BUNDLE) {
      return $commit;
    }
    $savedBy = (int) $version->getRevisionUserId();
    $author = $this->people->nameOf($savedBy) ?? $commit->author;
    $others = $this->people->others(VersionAuthors::of($version), $savedBy);
    return new Commit(...array_merge(get_object_vars($commit), ['author' => $others === '' ? $author : "$author, with $others"]));
  }

}
