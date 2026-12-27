<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_drafts_test\Hook\SaveInterference;
use Drupal\aincient_pages\Exception\PageSaveRefusedException;
use Drupal\aincient_pages\Exception\RevisionConflictException;
use Drupal\content_moderation\Form\EntityModerationForm;
use Drupal\Core\Datetime\Entity\DateFormat;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\aincient_studio_content\Controller\PageController;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The one rule for page saves (0633, 0634): start
 * from the newest version of the language, change only that language.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class LineageGuardTest extends DraftEngineTestBase {

  protected function setUp(): void {
    parent::setUp();
    FieldStorageConfig::create(['field_name' => 'field_page_type', 'entity_type' => 'node', 'type' => 'string', 'translatable' => FALSE])->save();
    FieldConfig::create(['field_name' => 'field_page_type', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Type', 'translatable' => FALSE])->save();
    FieldStorageConfig::create(['field_name' => 'field_component_usage', 'entity_type' => 'node', 'type' => 'string', 'cardinality' => -1, 'translatable' => FALSE])->save();
    FieldConfig::create(['field_name' => 'field_component_usage', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Usage', 'translatable' => FALSE])->save();
    FieldStorageConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'type' => 'string', 'translatable' => TRUE])->save();
    FieldConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Layout', 'translatable' => TRUE])->save();
  }

  private function storage() {
    return $this->container->get('entity_type.manager')->getStorage('node');
  }

  private function current(NodeInterface $node): NodeInterface {
    return $this->storage()->loadUnchanged($node->id());
  }

  /**
   * A published English page with a published German translation.
   */
  private function translated(): NodeInterface {
    $node = $this->page();
    $id = (string) $node->id();
    $this->assertNotNull($this->pages()->publish($id));
    $schema = $this->pages()->loadLatest($id)['schema'];
    $this->assertNotNull($this->pages()->publish($id, $schema, 'de'));
    $node = $this->current($node);
    $this->assertTrue($node->isPublished() && $node->getTranslation('de')->isPublished());
    return $node;
  }

  private function edit(NodeInterface $node, string $langcode, string $title, string $state = 'published'): NodeInterface {
    $head = $this->container->get('aincient_pages.moderation')->loadHead((string) $node->id(), 'aincient_page', $langcode);
    $revision = $this->container->get('aincient_pages.moderation')->createRevision($head, $state);
    $revision->setTitle($title)->set('moderation_state', $state)->save();
    return $revision;
  }

  private function assertRefused(string $class, NodeInterface $save, string $message): \Throwable {
    $before = $this->storage()->getQuery()->accessCheck(FALSE)->allRevisions()->condition('nid', $save->id())->count()->execute();
    $live = (int) $this->current($save)->getRevisionId();
    $refused = NULL;
    try {
      $save->save();
    }
    catch (EntityStorageException $e) {
      $refused = $e->getPrevious();
    }
    $this->assertInstanceOf($class, $refused, $message);
    $this->assertEquals($before, $this->storage()->getQuery()->accessCheck(FALSE)->allRevisions()->condition('nid', $save->id())->count()->execute());
    $this->assertSame($live, (int) $this->current($save)->getRevisionId());
    return $refused;
  }

  /**
   * F24: an English save that never saw the newest German.
   */
  public function testALateSaveCannotPutAnotherLanguageBack(): void {
    $node = $this->translated();
    $late = $this->current($node);
    $this->edit($node, 'de', 'Neu');
    $late->setNewRevision();
    $late->setTitle('Late');
    $this->assertRefused(RevisionConflictException::class, $late, 'The newest German was overwritten.');
    $this->assertSame('Neu', $this->current($node)->getTranslation('de')->label());
  }

  /**
   * F25: a save built from a German revision that never saw the English draft.
   */
  public function testASaveFromTheLivePageCannotSkipADraft(): void {
    $node = $this->translated();
    $draft = $this->edit($node, 'en', 'Draft', 'draft');
    $this->edit($node, 'de', 'Neu');
    $live = $this->current($node);
    $this->assertGreaterThan((int) $draft->getRevisionId(), (int) $live->getRevisionId());
    $live->setNewRevision();
    $live->setTitle('From live');
    $live->set('moderation_state', 'draft');
    $this->assertRefused(RevisionConflictException::class, $live, 'The English draft was skipped.');
  }

  /**
   * F26: an in-place save of a page loaded before someone else published.
   */
  public function testAnInPlaceSaveCannotPutAnOldPageLive(): void {
    $node = $this->translated();
    $old = $this->current($node);
    $this->edit($node, 'en', 'Published since');
    $old->setNewRevision(FALSE);
    $old->setSyncing(TRUE);
    $this->assertRefused(RevisionConflictException::class, $old, 'The old revision became the live page again.');
    $this->assertSame('Published since', $this->current($node)->label());
  }

  /**
   * F7, F28: one save for two languages.
   */
  public function testOneSaveCannotChangeTwoLanguages(): void {
    $node = $this->translated();
    $both = $this->current($node);
    $both->setNewRevision();
    $both->setTitle('Both');
    $both->getTranslation('de')->setTitle('Beide');
    $refused = $this->assertRefused(PageSaveRefusedException::class, $both, 'Two languages changed in one save.');
    $this->assertStringContainsString('also changes: de', $refused->getMessage());
  }

  /**
   * F13 (owner): shared fields change in the original language only, and the
   * bookkeeping every save writes does not count.
   */
  public function testSharedFieldsChangeInTheOriginalLanguageOnly(): void {
    $node = $this->translated();
    $de = $this->storage()->createRevision($this->current($node)->getTranslation('de'));
    $de->setTitle('Neu')->set('field_page_type', 'blog');
    $this->assertRefused(PageSaveRefusedException::class, $de, 'German changed a shared field.');

    $de = $this->storage()->createRevision($this->current($node)->getTranslation('de'));
    $de->setTitle('Neu')->set('field_component_usage', ['c:other']);
    $de->save();
    $this->assertSame('Neu', $this->current($node)->getTranslation('de')->label());

    $en = $this->storage()->createRevision($this->current($node));
    $en->set('field_page_type', 'blog')->save();
    $this->assertSame('blog', $this->current($node)->get('field_page_type')->value);
  }

  /**
   * F32: a German save must not put an old shared value back.
   */
  public function testALateSaveCannotPutASharedFieldBack(): void {
    $node = $this->translated();
    $late = $this->current($node)->getTranslation('de');
    $en = $this->storage()->createRevision($this->current($node));
    $en->set('field_page_type', 'blog')->save();
    $late->setNewRevision();
    $late->setTitle('Spät');
    $this->assertRefused(RevisionConflictException::class, $late, 'The shared field went back.');
  }

  /**
   * F30: any writer can mark German as affected. The studio must still start
   * German from its own draft, or the guard refuses it for ever.
   */
  public function testTheStudioAndTheGuardAgreeOnTheHead(): void {
    $node = $this->translated();
    $draft = $this->edit($node, 'de', 'Entwurf', 'draft');
    $en = $this->storage()->createRevision($this->current($node));
    $en->getTranslation('de')->setRevisionTranslationAffected(TRUE);
    $en->setTitle('English')->save();
    $this->assertTrue((bool) $this->current($node)->getTranslation('de')->isRevisionTranslationAffected(), 'Drupal calls the English save a German one.');
    $id = (string) $node->id();
    $state = $this->pages()->loadLatest($id, 'de');
    $this->assertSame((int) $draft->getRevisionId(), $state['base_vid']);
    $this->assertNotNull($this->pages()->saveDraft($state['schema'], $id, 'de', $state['base_vid']));
  }

  /**
   * F34: a pending translation must not go live inside another save.
   */
  public function testAPendingTranslationCannotRideAlong(): void {
    $node = $this->page();
    $this->assertNotNull($this->pages()->publish((string) $node->id()));
    $schema = $this->pages()->loadLatest((string) $node->id())['schema'];
    $draft = $this->pages()->saveDraft($schema, (string) $node->id(), 'de');
    $en = $this->storage()->loadRevisionUnchanged($draft['base_vid'])->getUntranslated();
    $en->setNewRevision();
    $en->isDefaultRevision(TRUE);
    $en->setTitle('English');
    $en->set('moderation_state', 'published');
    $this->assertRefused(RevisionConflictException::class, $en, 'The pending German went live.');
  }

  /**
   * F9: a translation can be deleted and written again.
   */
  public function testATranslationCanBeDeletedAndWrittenAgain(): void {
    $node = $this->translated();
    $id = (string) $node->id();
    $without = $this->current($node);
    $without->removeTranslation('de');
    $without->save();
    $this->assertFalse($this->current($node)->hasTranslation('de'));
    $schema = $this->pages()->loadLatest($id)['schema'];
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de'));
  }

  /**
   * F7: swap-all converting several languages is refused whole until it
   * saves one language at a time; it damages nothing.
   */
  public function testCodeSavingThroughAnotherLanguageIsRefused(): void {
    $node = $this->translated();
    $revision = $this->storage()->createRevision($this->current($node));
    $revision->getTranslation('de')->setTitle('Umgestellt')->setRevisionTranslationAffected(TRUE);
    $this->assertRefused(PageSaveRefusedException::class, $revision->getUntranslated(), 'German changed through the English object.');

    // The same write, declared: it is a German save, and allowed as one.
    $revision = $this->storage()->createRevision($this->current($node)->getTranslation('de'));
    $revision->setTitle('Umgestellt');
    $this->container->get('revision_graph.lineage')->declareBranch($revision, 'de');
    $revision->getUntranslated()->save();
    $this->assertSame('Umgestellt', $this->current($node)->getTranslation('de')->label());
    $this->assertSame('de', $this->container->get('revision_graph.lineage')->branch((int) $revision->getRevisionId()));
  }

  /**
   * F31: the page's original language is changed.
   */
  public function testChangingTheOriginalLanguagePasses(): void {
    $node = $this->page();
    $save = $this->current($node);
    $save->setNewRevision();
    $save->set('langcode', 'de');
    $save->save();
    $this->assertSame('de', $this->current($node)->language()->getId());
  }

  /**
   * F19: diverge and converge surface a conflict, not a storage error.
   */
  public function testRefusalsReachTheStudioAsConflicts(): void {
    $node = $this->translated();
    $guard = $this->container->get('aincient_pages.save_guard');
    $late = $this->current($node);
    $this->edit($node, 'de', 'Neu');
    $late->setNewRevision();
    $this->assertInstanceOf(RevisionConflictException::class, $guard->judge($late));
    $this->container->get('config.factory')->getEditable('aincient_pages.settings')->set('translation.allow_divergence', TRUE)->save();
    $this->assertTrue($this->pages()->diverge((string) $node->id(), 'de'));
    $this->assertTrue($this->pages()->converge((string) $node->id(), 'de'));
  }

  /**
   * F19: over HTTP a refusal is an answer the studio can show, never a 500.
   */
  public function testRefusalsAreAnswersNotServerErrors(): void {
    SaveInterference::$do = NULL;
    $node = $this->translated();
    $id = (string) $node->id();
    $controller = PageController::create($this->container);
    $this->container->get('config.factory')->getEditable('aincient_pages.settings')->set('translation.allow_divergence', TRUE)->save();
    // Something that makes the studio's German write touch English, or arrive
    // late, from inside the save: what a race looks like to the controller.
    $body = json_encode(['node_id' => $id, 'langcode' => 'de', 'base_vid' => $this->container->get('aincient_pages.moderation')->latestVid($id, 'node', 'de')]);
    $request = static fn () => Request::create('/', 'POST', [], [], [], [], $body);
    $calls = [
      'publish' => fn () => $controller->publish($request()),
      'diverge' => fn () => $controller->diverge($this->current($node), $request()),
    ];
    foreach ($calls as $name => $call) {
      SaveInterference::$do = static function (NodeInterface $saving): void {
        $saving->getTranslation('en')->setTitle('Also English');
      };
      $response = $call();
      $this->assertSame(422, $response->getStatusCode(), $name);
      $this->assertSame('one_language', json_decode((string) $response->getContent(), TRUE)['code']);
    }
    $old = $this->current($node);
    $this->edit($node, 'en', 'Newer');
    SaveInterference::$do = static function (NodeInterface $saving) use ($old): void {
      $saving->getTranslation('en')->setTitle($old->label());
    };
    $response = $calls['diverge']();
    $this->assertSame(409, $response->getStatusCode());
    $this->assertTrue(json_decode((string) $response->getContent(), TRUE)['conflict']);
    SaveInterference::$do = NULL;
    $this->assertSame(200, $calls['diverge']()->getStatusCode());
  }

  /**
   * F41: core's plain save() becomes a new version only once
   * content_moderation has seen it, after node hooks.
   */
  public function testAPlainSaveOfAnOldVersionIsRefused(): void {
    $node = $this->translated();
    $old = $this->edit($node, 'en', 'Old');
    $this->edit($node, 'en', 'New live');
    $this->assertRefused(RevisionConflictException::class, $this->storage()->loadRevisionUnchanged($old->getRevisionId()), 'An old page went live.');

    $draft = $this->edit($node, 'en', 'Draft 1', 'draft');
    $this->edit($node, 'en', 'Draft 2', 'draft');
    $draft = $this->storage()->loadRevisionUnchanged($draft->getRevisionId());
    $draft->setTitle('From draft 1');
    $this->assertRefused(RevisionConflictException::class, $draft, 'Draft 2 was skipped.');
  }

  /**
   * F41: one plain save for two languages.
   */
  public function testAPlainSaveCannotChangeTwoLanguages(): void {
    $both = $this->translated();
    $both->setTitle('Both');
    $both->getTranslation('de')->setTitle('Beide');
    $this->assertRefused(PageSaveRefusedException::class, $both, 'Two languages changed in one plain save.');
  }

  /**
   * F41: a refusal inside a Drupal form (a bulk action) is a message on the
   * page the form was on, not a server error.
   */
  public function testARefusedFormPostIsAMessage(): void {
    $node = $this->translated();
    $this->edit($node, 'en', 'Draft', 'draft');
    $post = static fn (string $type): Request => Request::create('/aincient-drafts-test/save?page=2', 'POST', server: ['CONTENT_TYPE' => $type]);
    $request = $post('application/x-www-form-urlencoded');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(303, $response->getStatusCode());
    $this->assertStringEndsWith('/aincient-drafts-test/save?page=2', $response->headers->get('Location'));
    $messages = array_map('strval', $this->container->get('messenger')->messagesByType('error'));
    $this->assertCount(1, $messages);
    $this->assertStringContainsString($node->label(), $messages[0]);
    $this->assertStringContainsString('has a newer draft', $messages[0]);

    $this->container->get('messenger')->deleteAll();
    $kernel = $this->container->get('http_kernel');
    $event = new ExceptionEvent($kernel, $post('application/json'), HttpKernelInterface::MAIN_REQUEST, new RevisionConflictException(1, 2));
    $this->container->get('aincient_pages.refused_page_save_subscriber')->onException($event);
    $this->assertNull($event->getResponse(), 'Only form posts are answered with a message.');
    $this->assertSame([], $this->container->get('messenger')->all());
  }

  /**
   * F41: a bulk action on a page with a draft would skip it.
   */
  public function testABulkActionCannotSkipADraft(): void {
    $node = $this->translated();
    $this->current($node)->setSticky(TRUE)->save();
    $this->assertTrue($this->current($node)->isSticky(), 'Without a draft it works.');
    $draft = $this->edit($node, 'en', 'Draft', 'draft');
    $live = $this->current($node);
    $live->setSticky(FALSE);
    $this->assertRefused(RevisionConflictException::class, $live, 'The draft was skipped.');
    $this->assertSame((int) $draft->getRevisionId(), $this->head($node, 'en'));
  }

  /**
   * F42: cancelling an account re-saves every version it wrote.
   */
  public function testReassigningAUsersPagesKeepsThemAsTheyAre(): void {
    $node = $this->translated();
    $this->edit($node, 'en', 'Old');
    $this->edit($node, 'en', 'New live');
    $this->edit($node, 'de', 'Neu');
    $this->edit($node, 'en', 'Draft', 'draft');
    $user = $this->createUser();
    $database = \Drupal::database();
    foreach (['node_field_data', 'node_field_revision'] as $table) {
      $database->update($table)->fields(['uid' => $user->id()])->condition('nid', $node->id())->execute();
    }
    $database->update('node_revision')->fields(['revision_uid' => $user->id()])->condition('nid', $node->id())->execute();
    $this->storage()->resetCache();
    $versions = fn () => $database->query('SELECT f.vid, f.langcode, f.title, f.status, f.changed, n.revision_default FROM {node_field_revision} f JOIN {node_revision} n ON n.vid = f.vid WHERE f.nid = :n ORDER BY f.vid, f.langcode', [':n' => $node->id()])->fetchAll(\PDO::FETCH_NUM);
    $before = $versions();
    \Drupal::moduleHandler()->invokeAll('user_cancel', [[], $user, 'user_cancel_reassign']);
    $this->assertSame([], batch_get(), 'Core has nothing left to re-save.');
    $this->assertSame($before, $versions());
    $this->assertSame(0, (int) $database->query('SELECT count(*) FROM {node_field_revision} WHERE uid = :u', [':u' => $user->id()])->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT count(*) FROM {node_revision} WHERE revision_uid = :u', [':u' => $user->id()])->fetchField());
    $this->assertSame(0, (int) $this->storage()->load($node->id())->getOwnerId());
  }

  /**
   * F43: a change to only a shared field is still a version of the original
   * language, and may not skip its draft.
   */
  public function testASharedFieldChangeCannotSkipADraft(): void {
    $node = $this->translated();
    $draft = $this->edit($node, 'en', 'Draft', 'draft');
    $live = $this->current($node);
    $live->set('field_page_type', 'blog');
    $this->assertRefused(RevisionConflictException::class, $live, 'The draft was skipped.');

    // Bookkeeping alone is no version of any language.
    $live = $this->current($node);
    $live->removeTranslation('de');
    $live->set('field_component_usage', ['c:x']);
    $live->save();
    $this->assertFalse($this->current($node)->hasTranslation('de'));
    $this->assertSame((int) $draft->getRevisionId(), $this->head($node, 'en'));
  }

  /**
   * F44: deleting the version that wrote the live English.
   */
  public function testTheVersionHoldingLiveTextCannotBeDeleted(): void {
    $node = $this->translated();
    $old = $this->edit($node, 'en', 'Old');
    $live = $this->edit($node, 'en', 'Live');
    $this->edit($node, 'de', 'Neu');
    try {
      $this->storage()->deleteRevision($live->getRevisionId());
      $this->fail('The version with the live English was deleted.');
    }
    catch (PageSaveRefusedException) {
    }
    $this->assertSame((int) $live->getRevisionId(), $this->head($node, 'en'));
    $this->storage()->deleteRevision($old->getRevisionId());
    $draft = $this->edit($node, 'en', 'Draft', 'draft');
    $this->storage()->deleteRevision($draft->getRevisionId());
    $this->assertSame((int) $live->getRevisionId(), $this->head($node, 'en'));
  }

  /**
   * F44: deleting an account deletes the versions it wrote on others' pages.
   */
  public function testDeletingAUserKeepsTheVersionHoldingLiveText(): void {
    $node = $this->translated();
    $old = $this->edit($node, 'en', 'Old');
    $live = $this->edit($node, 'en', 'Live');
    $this->edit($node, 'de', 'Neu');
    $user = $this->createUser();
    \Drupal::database()->update('node_field_revision')->fields(['uid' => $user->id()])->condition('vid', [$old->getRevisionId(), $live->getRevisionId()], 'IN')->execute();
    $own = $this->translated();
    foreach (['node_field_data', 'node_field_revision'] as $table) {
      \Drupal::database()->update($table)->fields(['uid' => $user->id()])->condition('nid', $own->id())->execute();
    }
    $this->storage()->resetCache();
    $user->delete();
    $this->assertNull($this->storage()->loadUnchanged($own->id()), 'The page of their own is gone.');
    $this->assertNull($this->storage()->loadRevisionUnchanged($old->getRevisionId()));
    $this->assertSame((int) $live->getRevisionId(), $this->head($node, 'en'));
  }

  /**
   * F45: a translation with a newer draft is not deleted unseen.
   */
  public function testATranslationWithADraftIsNotDeleted(): void {
    $node = $this->translated();
    $draft = $this->edit($node, 'de', 'Entwurf', 'draft');
    $live = $this->current($node);
    $live->removeTranslation('de');
    $refused = $this->assertRefused(PageSaveRefusedException::class, $live, 'The German draft was dropped.');
    $this->assertStringContainsString('draft', $refused->getMessage());
    $this->storage()->deleteRevision($draft->getRevisionId());
    $live = $this->current($node);
    $live->removeTranslation('de');
    $live->save();
    $this->assertFalse($this->current($node)->hasTranslation('de'));
  }

  /**
   * F46: changing the original language drops the old one, draft included.
   */
  public function testChangingTheOriginalLanguageCannotDropADraft(): void {
    $node = $this->page();
    $this->assertNotNull($this->pages()->publish((string) $node->id()));
    $this->edit($node, 'en', 'Draft', 'draft');
    $live = $this->current($node);
    $live->set('langcode', 'de');
    $this->assertRefused(PageSaveRefusedException::class, $live, 'The English draft was dropped.');
  }

  /**
   * F47: the form says why, for what was typed and not for what was loaded.
   */
  public function testTheFormJudgesWhatWasTyped(): void {
    $node = $this->translated();
    DateFormat::create(['id' => 'html_date', 'label' => 'Date', 'pattern' => 'Y-m-d'])->save();
    DateFormat::create(['id' => 'html_time', 'label' => 'Time', 'pattern' => 'H:i:s'])->save();
    DateFormat::create(['id' => 'short', 'label' => 'Short', 'pattern' => 'Y-m-d H:i'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $form = $this->container->get('entity_type.manager')->getFormObject('node', 'default');
    $form->setEntity($this->current($node)->getUntranslated());
    // Until something is typed, the loaded page equals the live one.
    $this->edit($node, 'en', 'Draft', 'draft');
    $state = (new FormState())->setValues([
      'title' => [['value' => 'Getippt']],
      'moderation_state' => [['state' => 'published']],
      'op' => 'Save',
    ]);
    $state->set('langcode', 'en');
    $this->container->get('form_builder')->submitForm($form, $state);
    $this->assertStringContainsString('saved by someone else', implode(' ', array_map('strval', $state->getErrors())));
    $this->assertNotSame('Getippt', $this->current($node)->label());
  }

  /**
   * F49: swap-all's site scan reads the version it will write to.
   */
  public function testTheSiteScanAgreesOnTheHead(): void {
    $node = $this->translated();
    $draft = $this->edit($node, 'en', 'Draft', 'draft');
    $de = $this->storage()->createRevision($this->current($node)->getTranslation('de'));
    $de->getUntranslated()->setRevisionTranslationAffected(TRUE);
    $de->setTitle('Neu')->save();
    $moderation = $this->container->get('aincient_pages.moderation');
    $this->assertSame((int) $draft->getRevisionId(), $moderation->latestVid((string) $node->id()));
    $this->assertSame([(int) $node->id() => (int) $draft->getRevisionId()], $moderation->latestNodeVids([(int) $node->id()]));
  }

  /**
   * The author is stored per language and changed in place (an account is
   * cancelled). A save that still holds the old author, or that core compares
   * with an old copy, is a version of its own language only: it must not
   * become the newest German and hide the German draft.
   */
  public function testAnOldAuthorDoesNotHideADraft(): void {
    $anna = $this->editor('anna');
    $node = $this->translated();
    $draft = (int) $this->edit($node, 'de', 'Entwurf', 'draft')->getRevisionId();
    $live = $this->current($node);
    $stale = clone $live;
    $stale->getTranslation('de')->setOwnerId($anna->id());

    $save = $this->current($node);
    $save->setNewRevision();
    $save->setTitle('English')->set('moderation_state', 'draft');
    $save->setOriginal($stale);
    $save->save();
    $this->assertSame($draft, $this->head($node, 'de'), 'An English save hid the German draft.');
    $this->assertSame((int) $save->getRevisionId(), $this->head($node, 'en'));

    $inPlace = $this->current($node);
    foreach (['en', 'de'] as $langcode) {
      $inPlace->getTranslation($langcode)->setOwnerId($anna->id());
    }
    $english = $this->head($node, 'en');
    $inPlace->setNewRevision(FALSE);
    $inPlace->setSyncing(TRUE);
    $inPlace->save();
    $this->assertSame($draft, $this->head($node, 'de'), 'An in-place save hid the German draft.');
    $this->assertSame($english, $this->head($node, 'en'), 'An in-place save hid the English draft.');
  }

  /**
   * An in-place save is judged against its own version, not the live one: a
   * version that was live once keeps its language.
   */
  public function testAnInPlaceSaveOfAnOlderVersionKeepsItsLanguage(): void {
    $node = $this->translated();
    $english = $this->edit($node, 'en', 'New English');
    $german = (int) $this->edit($node, 'de', 'Neu')->getRevisionId();
    $old = $this->storage()->loadRevisionUnchanged($english->getRevisionId());
    $old->setNewRevision(FALSE);
    $old->isDefaultRevision(FALSE);
    $old->setSyncing(TRUE);
    $old->save();
    $this->assertSame((int) $english->getRevisionId(), $this->head($node, 'en'));
    $this->assertSame($german, $this->head($node, 'de'));
  }

  /**
   * No save changes what a version says without making a new one (0637): the
   * version could not say which language the change is for.
   */
  public function testAnInPlaceSaveMayNotChangeContent(): void {
    $node = $this->translated();
    $this->edit($node, 'en', 'Entwurf EN', 'draft');
    $draft = $this->head($node, 'en');
    $changes = [
      'the original language' => static fn (NodeInterface $page) => $page->setTitle('In place'),
      'a translation' => static fn (NodeInterface $page) => $page->getTranslation('de')->setTitle('An Ort'),
      'a shared field' => static fn (NodeInterface $page) => $page->set('field_page_type', 'other'),
      'a translation removed' => static fn (NodeInterface $page) => $page->removeTranslation('de'),
      'a translation added' => static fn (NodeInterface $page) => $page->addTranslation('fr', ['title' => 'Sur place']),
    ];
    if (!$this->container->get('language_manager')->getLanguage('fr')) {
      ConfigurableLanguage::createFromLangcode('fr')->save();
    }
    foreach ([(int) $this->current($node)->getRevisionId(), $draft] as $vid) {
      foreach ($changes as $what => $change) {
        $page = $this->storage()->loadRevisionUnchanged($vid);
        $change($page);
        $page->setNewRevision(FALSE);
        $page->setSyncing(TRUE);
        $this->assertRefused(PageSaveRefusedException::class, $page, "Changed in place on version $vid: $what.");
      }
      // Bookkeeping is no content, and says nothing about a language.
      $page = $this->storage()->loadRevisionUnchanged($vid);
      $page->set('field_component_usage', ['hero']);
      $page->setNewRevision(FALSE);
      $page->setSyncing(TRUE);
      $page->save();
      $this->assertSame('hero', $this->storage()->loadRevisionUnchanged($vid)->get('field_component_usage')->value);
    }
    $this->assertSame($draft, $this->head($node, 'en'));
    $this->assertSame((int) $this->current($node)->getRevisionId(), $this->head($node, 'de'));
  }

  /**
   * A change of state alone is a change: refused in place, and a plain save of
   * it is the newest version of its language.
   */
  public function testAStateAloneCounts(): void {
    $workflow = $this->container->get('entity_type.manager')->getStorage('workflow')->loadByProperties(['type' => 'content_moderation']);
    $workflow = reset($workflow);
    if (!$workflow->getTypePlugin()->hasState('needs_review')) {
      $workflow->getTypePlugin()->addState('needs_review', 'Needs review');
      $workflow->save();
    }
    $node = $this->translated();
    foreach (['en', 'de'] as $langcode) {
      $draft = (int) $this->edit($node, $langcode, "Draft $langcode", 'draft')->getRevisionId();
      $page = $this->storage()->loadRevisionUnchanged($draft)->getTranslation($langcode);
      $page->set('moderation_state', 'needs_review');
      $page->setNewRevision(FALSE);
      $page->setSyncing(TRUE);
      $this->assertRefused(PageSaveRefusedException::class, $page, 'The state changed in place.');

      $page = $this->storage()->loadRevisionUnchanged($draft)->getTranslation($langcode);
      $page->set('moderation_state', 'needs_review')->save();
      $this->assertGreaterThan($draft, $this->head($node, $langcode));
      $this->assertSame((int) $page->getRevisionId(), $this->head($node, $langcode));
    }
  }

  private function head(NodeInterface $node, string $langcode): ?int {
    return $this->container->get('revision_graph.lineage')->head((int) $node->id(), $langcode);
  }

  /**
   * Drupal's own "Change to: Published" form publishes the newest version. A
   * version saved after the form was opened is one its reader never saw.
   */
  public function testDrupalsPublishFormPublishesOnlyWhatWasShown(): void {
    $node = $this->page();
    $this->setCurrentUser($this->createUser([], NULL, TRUE));
    $builder = $this->container->get('form_builder');
    $newest = fn(): NodeInterface => $this->storage()->loadRevision($this->storage()->getLatestRevisionId($node->id()));
    $open = function () use ($builder, $newest): array {
      $state = (new FormState())->addBuildInfo('args', [$newest()]);
      return $builder->buildForm(EntityModerationForm::class, $state);
    };
    $apply = function (array $form) use ($builder, $newest): array {
      $state = (new FormState())->addBuildInfo('args', [$newest()])->setValues([
        'new_state' => 'published',
        'aincient_shown' => $form['aincient_shown']['#value'] ?? '',
      ]);
      $builder->submitForm(EntityModerationForm::class, $state);
      return array_map('strval', $state->getErrors());
    };

    $shown = $open();
    $this->edit($node, 'en', 'Never shown to the reviewer', 'draft');
    $errors = $apply($shown);
    $this->assertStringContainsString('Load the page again', implode(' ', $errors));
    $this->assertFalse($this->current($node)->isPublished());

    $this->assertSame([], $apply($open()));
    $this->assertTrue($this->current($node)->isPublished());
    $this->assertSame('Never shown to the reviewer', $this->current($node)->label());
  }

}
