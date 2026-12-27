<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Drupal\aincient_core\WorkingCopy\Access\DraftPens;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\Exception\PageSaveRefusedException;
use Drupal\aincient_pages\Exception\RevisionConflictException;
use Drupal\aincient_pages\UsageIndex;
use Drupal\content_moderation\Entity\ContentModerationState;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\revision_graph\RevisionGraph\BranchField;
use Drupal\revision_graph\RevisionGraph\Lineage;
use Drupal\revision_graph\RevisionGraph\ProvenanceField;

/**
 * One rule for every page save (0633, 0634).
 *
 * A save starts from the newest version of its language, and changes only that
 * language. It may delete a translation on purpose, and it may change shared
 * fields only when it is for the page's original language. A save that makes no
 * new version may change no content at all (0637). The facts come from
 * revision_graph's lineage; refusing is decided here, under the {node} row.
 *
 * Lock order is always page row, then node row: node hooks take the page
 * lock only NOWAIT.
 */
final class PageSaveGuard {

  /**
   * Shared fields every save writes: bookkeeping, not content.
   */
  private const BOOKKEEPING = [UsageIndex::FIELD, 'field_revision_coauthors'];

  /**
   * How often a read that got an old cached copy is repeated.
   */
  private const READS = 5;

  public function __construct(
    private readonly Connection $database,
    private readonly ?Lineage $lineage,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly DraftStore $drafts,
    private readonly DraftPens $pens,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Whether saves are guarded at all: only revision_graph knows which version
   * a save starts from.
   */
  public function active(): bool {
    return $this->lineage !== NULL;
  }

  /**
   * Take the page's {node} row in a transaction of its own, for a write that
   * reads the page before it saves (the studio): commit or roll back the
   * returned transaction after the save. NULL when the guard is off.
   */
  public function begin(int $nid): ?Transaction {
    if (!$this->active()) {
      return NULL;
    }
    $transaction = $this->database->startTransaction();
    $this->lock($nid);
    $this->readCurrent('node', $nid);
    foreach ($this->stateIds($nid) as $id) {
      $this->readCurrent('content_moderation_state', $id);
    }
    return $transaction;
  }

  /**
   * {@see begin()}, for a write of several saves that must all happen or none:
   * a transaction also while the guard is off, then without the row.
   */
  public function transaction(int $nid): Transaction {
    return $this->begin($nid) ?? $this->database->startTransaction();
  }

  /**
   * Roll back, and forget what this request loaded of the page meanwhile: a
   * save undone has already put its version in memory.
   */
  public function undo(Transaction $transaction, int $nid): void {
    $transaction->rollBack();
    $this->entityTypeManager->getStorage('node')->resetCache([$nid]);
    if ($this->entityTypeManager->hasDefinition('content_moderation_state') && $ids = $this->stateIds($nid)) {
      $this->entityTypeManager->getStorage('content_moderation_state')->resetCache($ids);
    }
  }

  /**
   * Before a page's save writes anything: take its row, then judge the save.
   *
   * Call it after content_moderation's presave: that is what turns a plain
   * save into a new version, and decides whether it goes live.
   *
   * @throws \Drupal\aincient_pages\Exception\RevisionConflictException
   * @throws \Drupal\aincient_pages\Exception\PageSaveRefusedException
   */
  public function presave(NodeInterface $node): void {
    if ($node->bundle() !== PageDraftLifecycle::BUNDLE || $node->isNew() || !$this->active()) {
      return;
    }
    $this->lock((int) $node->id());
    $refusal = $this->judge($node);
    if ($refusal !== NULL) {
      $refusal->page = (string) $node->label();
      throw $refusal;
    }
    $this->untieWhenClosed($node);
    if ($node->isNewRevision()
      && (int) $node->getLoadedRevisionId() !== $this->lineage->head((int) $node->id(), $this->lineage->intendedBranch($node))
      && !$this->lineage->isVersion($node, self::BOOKKEEPING)) {
      $this->lineage->declareNoBranch($node);
    }
  }

  /**
   * Nobody writes in a page in review or archived, so its pen comes loose with
   * the save that sends it there: a tie would only hold up the reviewer.
   */
  private function untieWhenClosed(NodeInterface $node): void {
    if (!$node->isNewRevision() || !$node->hasField('moderation_state')) {
      return;
    }
    $langcode = $this->lineage->intendedBranch($node);
    $state = $node->hasTranslation($langcode) ? (string) $node->getTranslation($langcode)->get('moderation_state')->value : '';
    if (in_array($state, PageDraftAccess::CLOSED, TRUE)) {
      $this->pens->loosen(new WorkingCopyTarget(PageDraftLifecycle::KIND, (string) $node->id(), $langcode));
    }
  }

  /**
   * After the presave hooks: make sure a save counts as a version of the one
   * language {@see judge()} allowed it for.
   *
   * Core and revision_graph compare a save with a copy of the page. The author
   * is stored per language but changed in place, for all of them, when an
   * account is cancelled; so when one side still holds the old author, the
   * save looks like a change to every language. It would become the newest
   * version of languages it never touched, and hide their drafts.
   */
  public function recordLanguage(NodeInterface $node): void {
    if ($node->bundle() !== PageDraftLifecycle::BUNDLE || $node->isNew() || !$this->active() || !$node->hasField(BranchField::NAME)) {
      return;
    }
    if (!$node->isNewRevision()) {
      $this->recordInPlace($node);
      return;
    }
    $langcode = $this->lineage->intendedBranch($node);
    if ($node->get(BranchField::NAME)->value !== NULL) {
      return;
    }
    if (!$this->touchesOthers($node, $langcode)) {
      $from = $this->entityTypeManager->getStorage('node')->loadRevisionUnchanged($node->getLoadedRevisionId());
      if (!$from instanceof NodeInterface || $this->sameState($node, $from, $langcode)) {
        // It changed nothing at all: a version of no language.
        return;
      }
    }
    $record = (int) $node->getLoadedRevisionId() === $this->lineage->head((int) $node->id(), $langcode) || $this->lineage->isVersion($node, self::BOOKKEEPING)
      ? $langcode
      : BranchField::NONE;
    $node->set(BranchField::NAME, $record);
    foreach (array_keys($node->getTranslationLanguages()) as $other) {
      $node->getTranslation($other)->setRevisionTranslationAffected($other === $record);
    }
  }

  /**
   * An in-place save changes no content ({@see judge()}), so its version goes
   * on counting for what it counted for.
   *
   * Read from the version's own stored copy: core's original is the live
   * version when this one was live before.
   */
  private function recordInPlace(NodeInterface $node): void {
    $stored = $this->entityTypeManager->getStorage('node')->loadRevisionUnchanged($node->getLoadedRevisionId());
    if (!$stored instanceof NodeInterface) {
      return;
    }
    $node->set(BranchField::NAME, $stored->get(BranchField::NAME)->value);
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      $node->getTranslation($langcode)->setRevisionTranslationAffected($stored->hasTranslation($langcode) && $stored->getTranslation($langcode)->isRevisionTranslationAffected());
    }
  }

  /**
   * Whether core is about to mark another language as changed by this save.
   */
  private function touchesOthers(NodeInterface $node, string $langcode): bool {
    foreach (array_keys($node->getTranslationLanguages()) as $other) {
      if ($other !== $langcode && $node->getTranslation($other)->hasTranslationChanges()) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether a language is in the same workflow state in both: core compares
   * stored fields only, and the state is computed.
   */
  private function sameState(NodeInterface $a, NodeInterface $b, string $langcode): bool {
    $state = static fn (NodeInterface $node): ?string => $node->hasField('moderation_state') && $node->hasTranslation($langcode)
      ? $node->getTranslation($langcode)->get('moderation_state')->value
      : NULL;
    return $state($a) === $state($b);
  }

  /**
   * Whether both say the same: every language and shared field, whoever wrote
   * it and whatever bookkeeping goes with it.
   */
  private function sameContent(NodeInterface $a, NodeInterface $b): bool {
    $langcodes = array_keys($a->getTranslationLanguages());
    if (array_diff($langcodes, array_keys($b->getTranslationLanguages())) !== [] || count($langcodes) !== count($b->getTranslationLanguages())) {
      return FALSE;
    }
    $type = $a->getEntityType();
    $skip = array_merge(
      self::BOOKKEEPING,
      [BranchField::NAME, ProvenanceField::NAME, $type->getKey('revision'), $type->getKey('owner'), $type->getKey('revision_translation_affected')],
      array_values($type->getRevisionMetadataKeys()),
    );
    foreach ($langcodes as $langcode) {
      if (!$this->sameState($a, $b, $langcode)) {
        return FALSE;
      }
    }
    foreach ($a->getFieldDefinitions() as $name => $definition) {
      if ($definition->isComputed() || in_array($name, $skip, TRUE)) {
        continue;
      }
      foreach ($definition->isTranslatable() ? $langcodes : [$a->getUntranslated()->language()->getId()] as $langcode) {
        if (!$this->sameItems($a->getTranslation($langcode), $b->getTranslation($langcode), $name)) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * Before a page's delete: take its row, so the delete holds it before its
   * field deletes touch alias rows a Record may be writing.
   */
  public function predelete(NodeInterface $node): void {
    if ($node->bundle() === PageDraftLifecycle::BUNDLE && $this->active()) {
      $this->lock((int) $node->id());
    }
  }

  /**
   * Take the rows of all pages about to be deleted together, in one order,
   * so that two such deletes cannot each wait for the other. NULL when the
   * guard is off; else as {@see begin()}.
   *
   * @param list<int> $nids
   */
  public function beginAll(array $nids): ?Transaction {
    if ($nids === [] || !$this->active()) {
      return NULL;
    }
    $transaction = $this->database->startTransaction();
    sort($nids);
    array_map($this->lock(...), $nids);
    return $transaction;
  }

  /**
   * Give the page versions a user wrote to nobody, without saving them: core
   * would save each again as a new version, and put old ones live (0634).
   *
   * @param bool $liveOnly
   *   Only versions whose text is live, on other users' pages: for an account
   *   deleted with all it wrote, where core deletes the rest.
   */
  public function reassign(int $uid, bool $liveOnly = FALSE): void {
    if (!$this->active()) {
      return;
    }
    $rows = $this->database->query('SELECT DISTINCT [r].[vid], [r].[nid] FROM {node_field_revision} [r] INNER JOIN {node} [n] ON [n].[nid] = [r].[nid] WHERE [r].[uid] = :uid AND [n].[type] = :type' . ($liveOnly ? ' AND NOT EXISTS (SELECT 1 FROM {node_field_data} [d] WHERE [d].[nid] = [r].[nid] AND [d].[uid] = [r].[uid])' : ''), [':uid' => $uid, ':type' => PageDraftLifecycle::BUNDLE])->fetchAllKeyed();
    $nids = array_values(array_unique(array_map('intval', $rows)));
    $transaction = $this->beginAll($nids);
    if ($transaction === NULL) {
      return;
    }
    $vids = array_map('intval', array_keys($rows));
    if ($liveOnly) {
      $vids = array_values(array_filter($vids, fn (int $vid) => $this->liveLanguages((int) $rows[$vid], $vid) !== []));
    }
    foreach (array_chunk($vids, 500) as $chunk) {
      $this->database->update('node_revision')->fields(['revision_uid' => 0])->condition('vid', $chunk, 'IN')->execute();
      foreach (['node_field_revision', 'node_field_data'] as $table) {
        $this->database->update($table)->fields(['uid' => 0])->condition('vid', $chunk, 'IN')->execute();
      }
    }
    $transaction->commitOrRelease();
    $this->entityTypeManager->getStorage('node')->resetCache($nids);
    Cache::invalidateTags(array_map(static fn (int $nid) => 'node:' . $nid, $nids));
  }

  /**
   * Why a version may not be deleted, or NULL when it may.
   */
  public function judgeRevisionDelete(NodeInterface $revision): ?PageSaveRefusedException {
    $live = $this->liveLanguages((int) $revision->id(), (int) $revision->getRevisionId());
    return $live === [] ? NULL : PageSaveRefusedException::holdsLiveText($live);
  }

  /**
   * The languages whose live text a version wrote.
   *
   * @return list<string>
   */
  private function liveLanguages(int $nid, int $vid): array {
    return array_values(array_filter($this->lineage->branches($vid), fn (string $langcode) => $this->lineage->liveRevision($nid, $langcode) === $vid));
  }

  /**
   * Why a save must be refused, or NULL when it may go ahead.
   */
  public function judge(NodeInterface $node): RevisionConflictException|PageSaveRefusedException|NULL {
    $nid = (int) $node->id();
    $from = (int) $node->getLoadedRevisionId();
    if (!$node->isNewRevision()) {
      // An in-place save of what was the default revision would make it the
      // default again, and put an old page live.
      $default = $this->defaultVid($nid);
      if ($node->isDefaultRevision() && $default !== NULL && $default !== $from) {
        return new RevisionConflictException($from, $default);
      }
      $stored = $this->entityTypeManager->getStorage('node')->loadRevisionUnchanged($from);
      if (!$stored instanceof NodeInterface) {
        return new RevisionConflictException($from, $default);
      }
      return $this->sameContent($node, $stored) ? NULL : PageSaveRefusedException::inPlace();
    }
    $langcode = $this->lineage->intendedBranch($node);
    // Somebody tied the pen of this language's draft (0658): nobody else
    // saves or publishes. Only a person's save can be told apart: cron,
    // update hooks and drush go on.
    $tied = $this->currentUser->isAnonymous() ? NULL : $this->pens->saveRefusal(new WorkingCopyTarget(PageDraftLifecycle::KIND, (string) $nid, $langcode), (int) $this->currentUser->id());
    if ($tied !== NULL) {
      return PageSaveRefusedException::penTied($tied->reason);
    }
    if ($this->lineage->isStale($node, self::BOOKKEEPING)) {
      return new RevisionConflictException($from, $this->lineage->head($nid, $langcode));
    }
    if ($this->undoesSharedField($node, $langcode)) {
      return new RevisionConflictException($from, $this->lineage->head($nid, $langcode));
    }
    $changes = $this->lineage->siblingChanges($node, self::BOOKKEEPING);
    if ($changes->late !== [] || ($changes->lateFields !== [] && !$this->ownFields($node, $changes->lateFields))) {
      return new RevisionConflictException($from, $this->defaultVid($nid));
    }
    if ($changes->pending !== []) {
      return PageSaveRefusedException::pendingDraft($changes->pending);
    }
    // A language the site no longer has took its drafts out of reach: they
    // must not hold up the page for ever.
    $deleted = array_filter($this->deletedLanguages($node), fn(string $l): bool => LanguageRemoval::siteHas($this->entityTypeManager, $l));
    if ($deleted !== [] && $shared = array_values(array_intersect($deleted, array_keys($this->drafts->unrecordedOf(PageDraftLifecycle::KIND, (string) $nid))))) {
      return PageSaveRefusedException::sharedWork($shared);
    }
    if ($changes->changed !== []) {
      return PageSaveRefusedException::otherLanguages($langcode, $changes->changed);
    }
    if ($changes->changedFields !== [] && !$node->isDefaultTranslation()) {
      return PageSaveRefusedException::sharedFields($langcode, $changes->changedFields);
    }
    return NULL;
  }

  /**
   * Whether a save would drop what a newer version of its language changed in
   * a shared field. Staleness is judged by text, and a value put back to the
   * live one is no change at all when compared with the live page.
   */
  private function undoesSharedField(NodeInterface $node, string $langcode): bool {
    $from = (int) $node->getLoadedRevisionId();
    $head = (int) $this->lineage->head((int) $node->id(), $langcode);
    // Built from the newest version, or from a later one of another language
    // that carries it: isStale() has checked that.
    if ($from >= $head || $langcode !== $node->getUntranslated()->language()->getId() || !$this->lineage->isVersion($node, self::BOOKKEEPING)) {
      return FALSE;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $from = $storage->loadRevisionUnchanged($from);
    $head = $storage->loadRevisionUnchanged($head);
    if (!$from instanceof NodeInterface || !$head instanceof NodeInterface) {
      return TRUE;
    }
    $skip = array_merge(self::BOOKKEEPING, [BranchField::NAME, ProvenanceField::NAME], array_values($node->getEntityType()->getRevisionMetadataKeys()));
    foreach ($node->getFieldDefinitions() as $name => $definition) {
      if ($definition->isTranslatable() || $definition->isComputed() || !$definition->getFieldStorageDefinition()->isRevisionable() || in_array($name, $skip, TRUE)) {
        continue;
      }
      if (!$this->sameItems($from, $head, $name) && !$this->sameItems($node->getUntranslated(), $head, $name)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether shared fields that differ from the live version are the draft's
   * own change: a save on top of a draft carries what the draft changed.
   *
   * They are when the live version still says what it said when the draft was
   * saved, and the draft is still the newest or says the same as the newest;
   * else someone changed them since, and this save would undo it.
   *
   * @param list<string> $fields
   */
  private function ownFields(NodeInterface $node, array $fields): bool {
    $nid = (int) $node->id();
    $then = $this->database->query('SELECT MAX([vid]) FROM {node_revision} WHERE [nid] = :nid AND [revision_default] = 1 AND [vid] <= :from', [':nid' => $nid, ':from' => (int) $node->getLoadedRevisionId()])->fetchField();
    if (!$node->isDefaultTranslation() || !$then) {
      return FALSE;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $then = $storage->loadRevisionUnchanged((int) $then);
    $now = $storage->loadRevisionUnchanged($this->defaultVid($nid));
    $from = $storage->loadRevisionUnchanged($node->getLoadedRevisionId());
    $head = $storage->loadRevisionUnchanged((int) $this->lineage->head($nid, $node->language()->getId()));
    if (!$then instanceof NodeInterface || !$now instanceof NodeInterface || !$from instanceof NodeInterface || !$head instanceof NodeInterface) {
      return FALSE;
    }
    foreach ($fields as $name) {
      if (!$this->sameItems($then, $now, $name) || !$this->sameItems($from, $head, $name)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  private function sameItems(NodeInterface $a, NodeInterface $b, string $name): bool {
    $items = (clone $a->get($name))->filterEmptyItems();
    return !$items->hasAffectingChanges((clone $b->get($name))->filterEmptyItems(), $a->language()->getId());
  }

  /**
   * Before one revision of a page is deleted, under its row: refuse it when
   * the live page has its text, and make sure core does not take the revision's moderation record for the live one, or it
   * deletes the states of every revision.
   */
  public function beforeRevisionDelete(NodeInterface $revision): void {
    // Core itself refuses the live version.
    if (!$revision->isDefaultRevision() && $refusal = $this->judgeRevisionDelete($revision)) {
      throw $refusal;
    }
    $states = $this->entityTypeManager->getStorage('content_moderation_state');
    for ($try = 0; $try < self::READS; $try++) {
      $state = ContentModerationState::loadFromModeratedEntity($revision);
      if ($state === NULL || !$state->isDefaultRevision() || (int) $state->getRevisionId() === $this->currentVid('content_moderation_state', (int) $state->id())) {
        return;
      }
      $states->resetCache([$state->id()]);
    }
    throw new RevisionConflictException((int) $revision->getRevisionId(), $this->defaultVid((int) $revision->id()));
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

  private function currentVid(string $type, int $id): int {
    $definition = $this->entityTypeManager->getDefinition($type);
    return (int) $this->database->select($definition->getBaseTable(), 'b')
      ->fields('b', [$definition->getKey('revision')])
      ->condition('b.' . $definition->getKey('id'), $id)
      ->execute()
      ->fetchField();
  }

  /**
   * @return list<int>
   *   The page's moderation records: one, normally.
   */
  private function stateIds(int $nid): array {
    return array_map('intval', $this->database->query("SELECT DISTINCT [id] FROM {content_moderation_state_field_data} WHERE [content_entity_type_id] = 'node' AND [content_entity_id] = :nid", [':nid' => $nid])->fetchCol());
  }

  /**
   * The languages the live version has and this save does not.
   *
   * @return list<string>
   */
  private function deletedLanguages(NodeInterface $node): array {
    $has = $this->database->query('SELECT [langcode] FROM {node_field_data} WHERE [nid] = :nid', [':nid' => (int) $node->id()])->fetchCol();
    return array_values(array_diff($has, array_keys($node->getTranslationLanguages())));
  }

  private function defaultVid(int $nid): ?int {
    $vid = $this->database->query('SELECT [vid] FROM {node} WHERE [nid] = :nid', [':nid' => $nid])->fetchField();
    return $vid === FALSE ? NULL : (int) $vid;
  }

  private function lock(int $nid): void {
    $this->database->query('SELECT [nid] FROM {node} WHERE [nid] = :nid FOR UPDATE', [':nid' => $nid]);
  }

}
