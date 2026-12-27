<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Hook;

use Drupal\aincient_core\WorkingCopy\Access\DraftProgress;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftProcessor;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\Entity\PageAccessControlHandler;
use Drupal\aincient_pages\Exception\PageSaveRefusedException;
use Drupal\aincient_pages\PageNodeStorage;
use Drupal\aincient_pages\WorkingCopy\PageDraftLifecycle;
use Drupal\aincient_pages\WorkingCopy\PageSaveGuard;
use Drupal\aincient_pages\WorkingCopy\UnrecordedVersions;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\node\NodeAccessControlHandler;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorage;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A page or translation deleted ends its shared draft through the pool
 * (plans/shared-drafts.md m3-4, S7): a "page deleted" batch, judged first,
 * ends the draft and rejects what is left. Runs in the deletion's own
 * transaction.
 *
 * Every save and delete of a page also takes its
 * {node} row first, and a save built from an older revision than its
 * language's current one is refused ({@see PageSaveGuard}, 0632).
 */
final class SharedDraftsPageHooks {

  use StringTranslationTrait;

  public function __construct(
    #[Autowire(service: 'aincient_core.drafts.processor')]
    private readonly DraftProcessor $processor,
    #[Autowire(service: 'aincient_pages.save_guard')]
    private readonly PageSaveGuard $guard,
    #[Autowire(service: 'aincient_pages.unrecorded_versions')]
    private readonly UnrecordedVersions $unrecorded,
    #[Autowire(service: 'aincient_core.drafts.store')]
    private readonly DraftStore $drafts,
    #[Autowire(service: 'aincient_core.drafts.progress')]
    private readonly DraftProgress $progress,
    #[Autowire(service: 'tempstore.private')]
    private readonly PrivateTempStoreFactory $tempStore,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Shared drafts read the newest version of a language: name the language of
   * the versions that have none.
   */
  #[Hook('aincient_shared_drafts_prepare')]
  public function prepare(): void {
    $this->unrecorded->record();
  }

  /**
   * Pages lock their row at the start of a save, not at presave; in review they
   * are read-only for administrators too.
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types): void {
    if (isset($entity_types['node']) && $entity_types['node']->getStorageClass() === NodeStorage::class) {
      $entity_types['node']->setStorageClass(PageNodeStorage::class);
    }
    if (isset($entity_types['node']) && $entity_types['node']->getAccessControlClass() === NodeAccessControlHandler::class) {
      $entity_types['node']->setAccessClass(PageAccessControlHandler::class);
    }
  }

  /**
   * Take the page's {node} row before any write of the save, and refuse a
   * stale save (0632): one built from an older revision than its language's
   * current one.
   *
   * After content_moderation, which makes a plain save a new version, and
   * before revision_graph records what the save is.
   */
  #[Hook('entity_presave', order: new OrderAfter(['content_moderation']))]
  public function entityPresave(EntityInterface $entity): void {
    if ($entity instanceof NodeInterface) {
      $this->guard->presave($entity);
    }
  }

  /**
   * Before core, which would save every version the user wrote again.
   */
  #[Hook('user_cancel', order: Order::First)]
  public function userCancel($edit, UserInterface $account, $method): void {
    if ($method === 'user_cancel_reassign') {
      $this->guard->reassign((int) $account->id());
    }
  }

  /**
   * Before core deletes the versions the user wrote on other users' pages.
   */
  #[Hook('user_predelete', order: Order::First)]
  public function userPredelete(UserInterface $account): void {
    $this->guard->reassign((int) $account->id(), liveOnly: TRUE);
  }

  /**
   * A delete holds the node row before its field deletes touch alias rows,
   * so it cannot hold those while waiting for a Record that holds the node
   * row and writes an alias.
   */
  #[Hook('node_predelete')]
  public function nodePredelete(NodeInterface $node): void {
    $this->guard->predelete($node);
  }

  /**
   * Reverting is refused (0634): it is built from
   * an old revision by definition. The presave check is the guarantee; this
   * says so before anything is attempted.
   */
  #[Hook('form_node_revision_revert_confirm_alter')]
  #[Hook('form_node_revision_revert_translation_confirm_alter')]
  public function revertFormAlter(array &$form, FormStateInterface $form_state): void {
    $form['#validate'][] = [static::class, 'validateNoRevert'];
  }

  public static function validateNoRevert(array &$form, FormStateInterface $form_state): void {
    foreach ($form_state->getBuildInfo()['args'] ?? [] as $revision) {
      if ($revision instanceof NodeInterface && $revision->bundle() === PageDraftLifecycle::BUNDLE && \Drupal::service('aincient_pages.save_guard')->active()) {
        $form_state->setErrorByName('', t('Pages cannot be reverted. Open the page in the console, choose “Earlier versions…” in its menu and put this version into the draft.'));
        return;
      }
    }
  }

  /**
   * A version whose text is live is not deleted; said on the form.
   */
  #[Hook('form_node_revision_delete_confirm_alter')]
  public function revisionDeleteFormAlter(array &$form, FormStateInterface $form_state): void {
    $form['#validate'][] = [static::class, 'validateRevisionDelete'];
  }

  public static function validateRevisionDelete(array &$form, FormStateInterface $form_state): void {
    $guard = \Drupal::service('aincient_pages.save_guard');
    foreach ($form_state->getBuildInfo()['args'] ?? [] as $revision) {
      if ($revision instanceof NodeInterface && $revision->bundle() === PageDraftLifecycle::BUNDLE && $guard->active() && $refusal = $guard->judgeRevisionDelete($revision)) {
        $form_state->setErrorByName('', $refusal->getMessage());
        return;
      }
    }
  }

  /**
   * The node form shows an error, not a crash, when another save (a Record)
   * committed since the form loaded the page (0632). The presave check is
   * the guarantee; this only words it for the form.
   */
  #[Hook('form_node_form_alter')]
  public function nodeFormAlter(array &$form, FormStateInterface $form_state): void {
    $form['#validate'][] = [static::class, 'validateNotStale'];
  }

  public static function validateNotStale(array &$form, FormStateInterface $form_state): void {
    $object = $form_state->getFormObject();
    // Core has put what was typed into it by now (EntityForm::afterBuild()).
    $node = method_exists($object, 'getEntity') ? $object->getEntity() : NULL;
    $guard = \Drupal::service('aincient_pages.save_guard');
    if ($node instanceof NodeInterface && $node->bundle() === PageDraftLifecycle::BUNDLE && $guard->active() && !$node->isNew()) {
      $probe = clone $node;
      $probe->setNewRevision(TRUE);
      $refusal = $guard->judge($probe);
      if ($refusal instanceof PageSaveRefusedException) {
        $form_state->setErrorByName('', $refusal->getMessage());
      }
      elseif ($refusal !== NULL) {
        $form_state->setErrorByName('', t('This page was saved by someone else (for example a shared draft was recorded) since you opened it. Reload the page and make your change again.'));
      }
    }
  }

  /**
   * Drupal's own form to publish a page puts the newest version live. It says
   * which version it was opened with, so that one saved since is not published
   * without anybody having seen it.
   */
  #[Hook('form_content_moderation_entity_moderation_form_alter')]
  public function moderationFormAlter(array &$form, FormStateInterface $form_state): void {
    $node = $form_state->get('entity');
    if (!isset($form['new_state']) || !$node instanceof NodeInterface || $node->bundle() !== PageDraftLifecycle::BUNDLE) {
      return;
    }
    $form['aincient_shown'] = ['#type' => 'hidden', '#default_value' => (string) $node->getLoadedRevisionId()];
    $form['#validate'][] = [static::class, 'validateShown'];
  }

  public static function validateShown(array &$form, FormStateInterface $form_state): void {
    $node = $form_state->get('entity');
    if ($node instanceof NodeInterface && (string) $form_state->getValue('aincient_shown') !== (string) $node->getLoadedRevisionId()) {
      $form_state->setErrorByName('', t('This page was saved again since you opened it, so nothing was changed. Load the page again and look at the newest version first.'));
    }
  }

  /**
   * Deleting a page also deletes what people typed in its shared drafts: say
   * so, with their names, before it happens.
   */
  #[Hook('form_node_aincient_page_delete_form_alter')]
  #[Hook('form_node_delete_multiple_confirm_form_alter')]
  public function deleteFormAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if (!$this->guard->active()) {
      return;
    }
    if ($form_id === 'node_delete_multiple_confirm_form') {
      $nids = array_keys($this->tempStore->get('entity_delete_multiple_confirm')->get($this->currentUser->id() . ':node') ?? []);
    }
    else {
      $node = $form_state->getFormObject()->getEntity();
      // A translation with such work is not deleted at all.
      $nids = $node->isDefaultTranslation() ? [$node->id()] : [];
    }
    $lines = [];
    foreach ($this->entityTypeManager->getStorage('node')->loadMultiple($nids) as $node) {
      if ($node->bundle() !== PageDraftLifecycle::BUNDLE) {
        continue;
      }
      foreach (array_keys($this->drafts->unrecordedOf(PageDraftLifecycle::KIND, (string) $node->id())) as $langcode) {
        $target = new WorkingCopyTarget(PageDraftLifecycle::KIND, (string) $node->id(), $langcode);
        $people = $this->progress->of($target, $this->currentUser, DraftChannels::PERSON)['active']['people'] ?? [];
        $lines[] = $this->t('@page (@langcode): @people', [
          '@page' => $node->label(),
          '@langcode' => $langcode,
          '@people' => implode(', ', array_unique(array_column($people, 'name'))),
        ]);
      }
    }
    if ($lines !== []) {
      $form['aincient_shared_work'] = [
        '#type' => 'container',
        '#weight' => -10,
        'text' => ['#markup' => '<p><strong>' . $this->t('Work in shared drafts that is not saved as a version yet will be deleted too:') . '</strong></p>'],
        'list' => ['#theme' => 'item_list', '#items' => $lines],
      ];
    }
  }

  #[Hook('node_delete')]
  public function nodeDelete(NodeInterface $node): void {
    if ($node->bundle() === PageDraftLifecycle::BUNDLE) {
      $this->processor->deleted(PageDraftLifecycle::KIND, (string) $node->id());
    }
  }

  #[Hook('node_translation_delete')]
  public function translationDelete(NodeInterface $translation): void {
    if ($translation->bundle() === PageDraftLifecycle::BUNDLE) {
      $this->processor->deleted(PageDraftLifecycle::KIND, (string) $translation->id(), $translation->language()->getId());
    }
  }

}
