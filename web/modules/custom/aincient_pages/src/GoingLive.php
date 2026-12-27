<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\aincient_core\WorkingCopy\Access\DraftPeople;
use Drupal\aincient_core\WorkingCopy\Engine\DraftProcessor;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\WorkingCopy\PageDraftLifecycle;
use Drupal\aincient_pages\WorkingCopy\PageDraftNames;
use Drupal\aincient_pages\WorkingCopy\VersionAuthors;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * What a visitor would see change if a page or block went live now, and who
 * changed it (0653): asked before every Publish, Approve and Submit for review.
 *
 * The list is a comparison of the live page with what goes live, so nothing is
 * missing from it for a wrong guess about who took part. Names are added where
 * they are known: from the edits of the shared draft, which are kept for a
 * while, and from the versions saved since the page went live.
 */
final class GoingLive {

  /**
   * How many versions since the live one are asked who took part.
   */
  private const VERSIONS = 50;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly NodeModeration $moderation,
    private readonly PageStore $pages,
    private readonly PageDraftLifecycle $lifecycle,
    private readonly PageDraftNames $names,
    private readonly PageSchemaSummariser $summariser,
    private readonly DraftStore $drafts,
    private readonly DraftProcessor $processor,
    private readonly DraftPeople $people,
  ) {}

  /**
   * @param string $bundle
   *   'aincient_page' or 'block'.
   * @param array|null $schema
   *   What the editor holds and is about to save, where that is not in a shared
   *   draft (a block).
   * @param bool $saved
   *   Only the saved version goes on, not what the shared draft has beyond it.
   *
   * @return array{first: bool, changes: list<array{label: string, text: string, gone: string, by: list<string>}>, others: list<string>, shown: array}|WorkingCopyRefusal|null
   *   `first`: nothing of it is live yet, and `changes` is what is on it.
   *   `others`: who else took part, with nothing in the list that is known to
   *   be theirs. `shown`: what the list is about, for the save that follows:
   *   {draft, version, page} or {vid}. NULL when there is no such document.
   */
  public function of(string $id, string $bundle, ?string $langcode, AccountInterface $account, ?array $schema = NULL, bool $saved = FALSE): array|WorkingCopyRefusal|null {
    $entityType = $bundle === 'block' ? 'media' : 'node';
    $head = $this->moderation->loadLatestRevision($id, $bundle, $langcode, $entityType);
    if ($head === NULL) {
      return NULL;
    }
    $live = $this->live($entityType, $id, $head->language()->getId());
    $published = $this->published($live);
    $shown = ['vid' => (int) $head->getRevisionId()];
    $next = $schema === NULL ? $this->pages->resolve($head) : $this->pages->validate($schema, $this->pages->keepSetOf($head));

    $target = NULL;
    if ($bundle !== 'block') {
      $target = $this->lifecycle->canonical(new WorkingCopyTarget('page', $id, $langcode ?? ''));
      $draft = $target === NULL || $saved || !$head->access('update', $account) ? NULL : $this->drafts->activeDraft($target);
      if ($draft !== NULL) {
        $plan = $this->processor->plan($target, $draft);
        if ($plan instanceof WorkingCopyRefusal) {
          return $plan;
        }
        $next = $plan['document'];
        $shown = ['draft' => (int) $draft['id'], 'version' => (int) $draft['version'], 'page' => $plan['page']->fingerprint];
      }
    }

    // Both as a save writes them today: "yes" that is now a switch is no change.
    $was = $live === NULL ? [] : $this->pages->validate($this->pages->resolve($live), $this->pages->keepSetOf($live));
    $next = $this->pages->validate($next, $this->pages->keepSetOf($head));
    $changes = $this->summariser->comparison($this->names->present($this->names->stored($was)), $this->names->present($this->names->stored($next)));
    $since = $published instanceof RevisionLogInterface ? (int) $published->getRevisionCreationTime() : 0;
    [$changes, $named, $edited] = $this->attributed($changes, $target === NULL ? [] : $this->drafts->editsSince($target, $since), (int) $account->id());
    return [
      'first' => $live === NULL,
      'changes' => $changes,
      'others' => array_values(array_diff(array_unique([...$edited, ...$this->tookPart($head, $published, (int) $account->id())]), $named, ['You'])),
      'shown' => $shown,
    ];
  }

  /**
   * What is on a page or block that was never saved: `changes` of {@see of()}.
   *
   * @return array{first: bool, changes: list<array{label: string, text: string, gone: string, by: list<string>}>, others: list<string>, shown: object}
   */
  public function ofNew(array $schema): array {
    [$changes] = $this->attributed($this->summariser->comparison([], $this->names->present($this->names->stored($this->pages->validate($schema)))), [], 0);
    return ['first' => TRUE, 'changes' => $changes, 'others' => [], 'shown' => (object) []];
  }

  /**
   * What visitors see of it now, or NULL.
   */
  private function live(string $entityType, string $id, string $langcode): ?ContentEntityInterface {
    $default = $this->entityTypeManager->getStorage($entityType)->load((int) $id);
    if (!$default instanceof ContentEntityInterface || !$default->hasTranslation($langcode)) {
      return NULL;
    }
    $live = $default->getTranslation($langcode);
    return $live->isPublished() ? $live : NULL;
  }

  /**
   * The version this language went live with. The live one may be newer: all
   * languages share it, so another one published later has made it.
   */
  private function published(?ContentEntityInterface $live): ?ContentEntityInterface {
    if ($live === NULL) {
      return NULL;
    }
    $type = $live->getEntityType();
    $storage = $this->entityTypeManager->getStorage($live->getEntityTypeId());
    $langcode = $live->language()->getId();
    $vids = array_keys($storage->getQuery()->allRevisions()->accessCheck(FALSE)
      ->condition((string) $type->getKey('id'), $live->id())
      ->condition((string) $type->getKey('revision'), $live->getRevisionId(), '<=')
      ->condition((string) $type->getKey('published'), 1, '=', $langcode)
      ->condition((string) $type->getKey('revision_translation_affected'), 1, '=', $langcode)
      ->sort((string) $type->getKey('revision'), 'DESC')
      ->range(0, 1)
      ->execute());
    $version = $vids === [] ? NULL : $storage->loadRevision($vids[0]);
    return $version instanceof ContentEntityInterface ? $version : $live;
  }

  /**
   * The changes with who wrote them, those named there, and everybody who has
   * an edit in the draft.
   *
   * @return array{0: list<array{label: string, text: string, gone: string, by: list<string>}>, 1: list<string>, 2: list<string>}
   */
  private function attributed(array $changes, iterable $edits, int $me): array {
    $by = $all = [];
    foreach ($edits as $edit) {
      $name = $this->people->nameFor($edit['who'], $me);
      foreach (PageDraftLifecycle::paths($edit['changes']) as $path) {
        $by[$path][$name] = TRUE;
      }
      $all[$name] = TRUE;
    }
    $named = [];
    $out = [];
    foreach ($changes as $change) {
      $names = [];
      foreach ($change['paths'] as $path) {
        foreach ($by as $edited => $who) {
          $edited = (string) $edited;
          if ($edited === $path || str_starts_with($edited, $path . '.') || str_starts_with($path, $edited . '.')) {
            // Moving sections about says nothing of who wrote in them.
            if ($edited !== 'sections' || $path === 'sections') {
              $names += $who;
            }
          }
        }
      }
      if ($change['paths'] === ['sections']) {
        $names = $by['sections'] ?? [];
      }
      $named += $names;
      $out[] = ['label' => $change['label'], 'text' => $change['text'], 'gone' => $change['gone'], 'by' => array_map('strval', array_keys($names))];
    }
    return [$out, array_map('strval', array_keys($named)), array_map('strval', array_keys($all))];
  }

  /**
   * Who saved or took part in the versions that are not live yet.
   *
   * @return list<string>
   */
  private function tookPart(ContentEntityInterface $head, ?ContentEntityInterface $published, int $me): array {
    $type = $head->getEntityType();
    $storage = $this->entityTypeManager->getStorage($head->getEntityTypeId());
    $query = $storage->getQuery()->allRevisions()->accessCheck(FALSE)
      ->condition((string) $type->getKey('id'), $head->id())
      ->condition((string) $type->getKey('revision'), $published?->getRevisionId() ?? 0, '>')
      ->sort((string) $type->getKey('revision'), 'DESC')
      ->range(0, self::VERSIONS);
    $names = [];
    foreach (array_reverse(array_keys($query->execute())) as $vid) {
      $version = $storage->loadRevision($vid);
      $langcode = $head->language()->getId();
      if (!$version instanceof ContentEntityInterface || !$version instanceof RevisionLogInterface || !$version->hasTranslation($langcode) || !$version->getTranslation($langcode)->isRevisionTranslationAffected()) {
        continue;
      }
      $part = VersionAuthors::of($version);
      // Saved in this account's name; when nobody is named beside it, its work.
      foreach ($part ?: [['sender' => (int) $version->getRevisionUserId(), 'machine' => FALSE, 'type' => '']] as $one) {
        $names[$this->people->nameFor($one, $me)] = TRUE;
      }
    }
    return array_map('strval', array_keys($names));
  }

}
