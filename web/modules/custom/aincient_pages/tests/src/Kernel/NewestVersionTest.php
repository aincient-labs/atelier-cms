<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\SharedDraftsPreparation;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\Exception\RevisionConflictException;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Every part agrees on which version of a page is the newest in a language.
 *
 * The studio, the save guard and shared drafts each act on "the newest
 * version". Where two of them mean another one, a page shows old work or
 * refuses every save. So: every page history, on every kind of site, with
 * written by this release or by one from before shared drafts (0639).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class NewestVersionTest extends DraftEngineTestBase {

  /**
   * What happened to a page: a write by its title, else a transition.
   */
  private const HISTORIES = [
    'draft' => [],
    'submitted' => ['submit_for_review'],
    'rejected' => ['submit_for_review', 'reject'],
    'live' => ['+publish'],
    'live, draft' => ['+publish', '+draft'],
    'live, submitted' => ['+publish', '+draft', 'submit_for_review'],
    'live, rejected, edited' => ['+publish', '+draft', 'submit_for_review', 'reject', '+draft'],
    'archived' => ['+publish', 'archive'],
    'restored' => ['+publish', 'archive', 'restore'],
  ];

  /**
   * The site starts on a release from before shared drafts, whose saves nobody
   * judged and which knew versions by core's flags alone.
   */
  private bool $older = TRUE;

  public function register(ContainerBuilder $container): void {
    parent::register($container);
    if ($this->older) {
      $container->getDefinition('aincient_pages.save_guard')->replaceArgument(1, NULL);
      $container->getDefinition('aincient_pages.moderation')->replaceArgument(5, NULL);
    }
  }

  /**
   * The upgrade: this release's code, then its preparation.
   */
  private function upgrade(): void {
    if ($this->older) {
      $this->older = FALSE;
      $this->container->get('kernel')->rebuildContainer();
      $this->container = \Drupal::getContainer();
    }
    $this->container->get('aincient_core.shared_drafts_preparation')->prepare();
  }

  /**
   * @return iterable<string, array{string, bool}>
   */
  public static function sites(): iterable {
    foreach (['one language', 'two languages', 'German removed', 'English removed', 'translation off'] as $site) {
      yield "$site, written after the upgrade" => [$site, TRUE];
      yield "$site, written before it" => [$site, FALSE];
    }
  }

  #[DataProvider('sites')]
  public function testEveryPartAgrees(string $site, bool $before): void {
    $this->actAsEditor();
    if ($site === 'one language') {
      ConfigurableLanguage::load('de')->delete();
    }
    if ($before) {
      $this->upgrade();
    }
    $written = $site === 'one language' ? ['en'] : ['en', 'de'];
    $left = match ($site) {
      'two languages' => ['en', 'de'],
      'English removed' => ['de'],
      default => ['en'],
    };
    $expected = [];
    foreach (self::HISTORIES as $name => $steps) {
      $id = (string) $this->page()->id();
      foreach ($written as $langcode) {
        if ($langcode === 'de') {
          $this->write($id, 'de', "$name de", 'draft');
        }
        foreach ($steps as $i => $step) {
          $step[0] === '+'
            ? $this->write($id, $langcode, "$name $langcode $i", substr($step, 1))
            : $this->assertNotNull($this->pages()->transition($id, $step, NULL, NULL, $langcode === 'en' ? NULL : $langcode), "$name: $step $langcode");
        }
      }
      foreach ($left as $langcode) {
        $expected[$id][$langcode] = [$name, $this->seen($id, $langcode)];
      }
    }
    $this->change($site);
    $this->upgrade();
    $this->forget();

    $moderation = $this->container->get('aincient_pages.moderation');
    $lineage = $this->container->get('revision_graph.lineage');
    $type = $this->container->get('aincient_core.working_copy_kinds')->get('page');
    foreach ($expected as $id => $languages) {
      $id = (string) $id;
      foreach ($languages as $langcode => [$name, $seen]) {
        $what = "$site, $name, $langcode";
        $this->assertSame($seen, $this->seen($id, $langcode), $what);
        $head = $lineage->head((int) $id, $langcode);
        $this->assertNotNull($head, $what);
        $this->assertSame($head, $moderation->latestVid($id, 'node', $langcode), $what);
        if ($langcode === 'en') {
          $this->assertSame([(int) $id => $head], $moderation->latestNodeVids([(int) $id]), $what);
        }
        $target = new WorkingCopyTarget('page', $id, $langcode);
        $this->assertEquals($target, $type->lifecycle->canonical($target), $what);
        $this->assertTrue($type->lifecycle->written($target), $what);
        $this->assertStringStartsWith("vid:$head:", $type->lifecycle->loadBase($target)->fingerprint, $what);
      }
    }
    // And the version all mean is one that can be worked on.
    foreach ($expected as $id => $languages) {
      $id = (string) $id;
      foreach ($languages as $langcode => [$name, $seen]) {
        $step = ['needs_review' => 'reject', 'archived' => 'restore'][$seen['state']] ?? NULL;
        if ($step !== NULL) {
          $this->assertNotNull($this->pages()->transition($id, $step, NULL, NULL, $langcode === 'en' ? NULL : $langcode), "$site, $name, $langcode: $step");
        }
        $this->write($id, $langcode, 'More', 'draft');
        $this->write($id, $langcode, 'Done', 'publish');
        $this->assertSame('Done', $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($id)->getTranslation($langcode)->label(), "$site, $name, $langcode");
      }
    }
  }

  /**
   * A draft that changes a shared field is the newest version like any other.
   */
  #[DataProvider('languages')]
  public function testADraftOfASharedFieldCanBeSavedAgain(int $count): void {
    $this->actAsEditor();
    foreach (['field_page_type', 'field_note'] as $name) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string', 'translatable' => FALSE])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name, 'translatable' => FALSE])->save();
    }
    if ($count === 1) {
      ConfigurableLanguage::load('de')->delete();
    }
    $this->upgrade();
    $id = (string) $this->page()->id();
    $this->write($id, 'en', 'Live', 'publish');
    if ($count === 2) {
      $this->write($id, 'de', 'Da', 'publish');
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->loadUnchanged($id)->set('field_note', 'mine')->set('moderation_state', 'draft')->save();
    $this->write($id, 'en', 'Draft', 'draft');
    if ($count === 2) {
      $this->write($id, 'de', 'Da 2', 'publish');
    }
    // As the node form saves it.
    $draft = $storage->loadRevision($this->container->get('aincient_pages.moderation')->latestVid($id));
    $this->assertSame('mine', $draft->get('field_note')->value);
    $draft = $storage->createRevision($draft, FALSE);
    $this->assertSame('mine', $draft->get('field_note')->value);
    $draft->setTitle('Form')->set('moderation_state', 'draft')->save();
    $this->write($id, 'en', 'Done', 'publish');
    $live = $storage->loadUnchanged($id);
    $this->assertSame(['Done', 'mine'], [$live->label(), $live->get('field_note')->value]);
    if ($count === 2) {
      $this->assertSame('Da 2', $live->getTranslation('de')->label());
    }
  }

  /**
   * @return iterable<string, array{int}>
   */
  public static function languages(): iterable {
    yield 'one language' => [1];
    yield 'two languages' => [2];
  }

  /**
   * The one language left can be drafted on a page never written in it.
   */
  public function testTheLastLanguageCanBeStarted(): void {
    $this->actAsEditor();
    $this->upgrade();
    $id = (string) $this->page()->id();
    $this->write($id, 'en', 'Live', 'publish');
    $this->change('English removed');
    $type = $this->container->get('aincient_core.working_copy_kinds')->get('page');
    $target = new WorkingCopyTarget('page', $id, 'de');
    $this->assertFalse($type->lifecycle->paused($target));
    $this->assertFalse($type->lifecycle->written($target));
    $answer = $type->lifecycle->create($target);
    $this->assertTrue($answer->isRecorded(), (string) $answer->refusal?->reason);
    $this->assertTrue($type->lifecycle->written($target));
    $this->write($id, 'de', 'Neu', 'publish');
  }

  /**
   * The upgrade names each state-only version once, for the language whose
   * state it changed, and leaves a version that changed nothing alone.
   */
  public function testTheUpgradeNamesUnrecordedVersions(): void {
    $this->actAsEditor();
    ConfigurableLanguage::load('de')->delete();
    $id = (string) $this->page()->id();
    $this->assertNotNull($this->pages()->transition($id, 'submit_for_review'));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $review = (int) $storage->getLatestRevisionId($id);
    $same = $storage->loadRevision($review);
    $same->setNewRevision();
    $same->save();
    $this->assertNotSame($review, $this->container->get('revision_graph.lineage')->head((int) $id, 'en'));
    $this->upgrade();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $lineage = $this->container->get('revision_graph.lineage');
    $this->assertSame($review, $lineage->head((int) $id, 'en'));
    $this->assertSame([], $lineage->branches((int) $storage->getLatestRevisionId($id)));
    $this->assertSame(0, $this->container->get('aincient_pages.unrecorded_versions')->record());
  }

  /**
   * A version made from the live page while a draft waits is no newer version
   * of the draft's language: the upgrade must not hide the draft.
   */
  public function testTheUpgradeKeepsAWaitingDraft(): void {
    $this->actAsEditor();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $ids = [];
    foreach (['translation deleted', 'live page saved again', 'made from a version deleted since'] as $case) {
      $ids[$case] = $id = (string) $this->page()->id();
      $this->write($id, 'en', 'Live', 'publish');
      $this->write($id, 'de', 'Da', 'publish');
      $this->write($id, 'en', 'My draft', 'draft');
      $live = $storage->loadUnchanged($id);
      $from = (int) $live->getRevisionId();
      if ($case !== 'live page saved again') {
        $live->removeTranslation('de');
      }
      $live->setNewRevision();
      $live->save();
      if ($case === 'made from a version deleted since') {
        $storage->deleteRevision($from);
      }
      $this->assertSame('My draft', $this->seen($id, 'en')['title']);
    }
    $this->upgrade();
    $this->forget();
    foreach ($ids as $case => $id) {
      $this->assertSame(['title' => 'My draft', 'state' => 'draft'], $this->seen($id, 'en'), $case);
    }
  }

  /**
   * A run cut off half-way is finished by the next one.
   */
  public function testRunningItAgainFinishesTheStep(): void {
    $this->actAsEditor();
    ConfigurableLanguage::load('de')->delete();
    $id = (string) $this->page()->id();
    $this->assertNotNull($this->pages()->transition($id, 'submit_for_review'));
    $this->container->get('state')->set(SharedDraftsPreparation::KEY, TRUE);
    $this->upgrade();
    $this->forget();
    $this->assertSame('needs_review', $this->seen($id, 'en')['state']);
  }

  /**
   * Two people on one draft: the second save must not undo what the first
   * changed in a shared field.
   */
  public function testAStaleSaveDoesNotUndoASharedField(): void {
    $this->actAsEditor();
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string', 'translatable' => FALSE])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'note', 'translatable' => FALSE])->save();
    $this->upgrade();
    $id = (string) $this->page()->id();
    $this->write($id, 'en', 'Live', 'publish');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->loadUnchanged($id)->set('field_note', 'mine')->set('moderation_state', 'draft')->save();
    $draft = $this->container->get('aincient_pages.moderation')->latestVid($id);
    $a = $storage->loadRevisionUnchanged($draft);
    $storage->loadRevisionUnchanged($draft)->set('field_note', 'theirs')->save();
    try {
      $a->setTitle('A')->save();
      $this->fail('The save undid the other one.');
    }
    catch (EntityStorageException $e) {
      $this->assertInstanceOf(RevisionConflictException::class, $e->getPrevious());
    }
    $this->write($id, 'en', 'Done', 'publish');
    $this->assertSame('theirs', $storage->loadUnchanged($id)->get('field_note')->value);
  }

  /**
   * The same when the older save would put the live value back: compared with
   * the live page alone, it changes no shared field (M4 gate).
   */
  #[DataProvider('olderVersions')]
  public function testAStaleSaveDoesNotPutTheLiveValueBack(string $from, ?string $types, bool $refused): void {
    $this->actAsEditor();
    foreach (['field_note', 'field_page_type'] as $name) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string', 'translatable' => FALSE])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name, 'translatable' => FALSE])->save();
    }
    $this->upgrade();
    $id = (string) $this->page()->id();
    $this->write($id, 'en', 'Live', 'publish');
    $this->write($id, 'de', 'Da', 'publish');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $newest = fn () => $storage->loadRevisionUnchanged($this->container->get('aincient_pages.moderation')->latestVid($id));
    if ($from === 'draft') {
      $this->write($id, 'en', 'Draft', 'draft');
    }
    $mine = $from === 'draft' ? $newest() : $storage->loadUnchanged($id);
    // Someone else changes only the shared field.
    $theirs = $storage->createRevision($from === 'draft' ? $newest() : $storage->loadUnchanged($id), FALSE);
    $theirs->set('field_note', 'theirs')->set('moderation_state', 'draft')->save();
    if ($from === 'later German') {
      $this->write($id, 'de', 'Da 2', 'publish');
      $mine = $storage->loadUnchanged($id);
      $this->assertGreaterThan((int) $theirs->getRevisionId(), (int) $mine->getRevisionId());
    }
    $mine->setNewRevision();
    $mine->setTitle('Mine')->set('moderation_state', 'draft');
    if ($types !== NULL) {
      $mine->set('field_note', $types);
    }
    try {
      $mine->save();
      $this->assertFalse($refused, 'The save undid the other one.');
    }
    catch (EntityStorageException $e) {
      $this->assertInstanceOf(RevisionConflictException::class, $e->getPrevious());
      $this->assertTrue($refused, 'Nothing would have been lost.');
    }
    $this->write($id, 'en', 'Done', 'publish');
    $this->assertSame('theirs', $storage->loadUnchanged($id)->get('field_note')->value);
  }

  /**
   * @return iterable<string, array{string, ?string, bool}>
   */
  public static function olderVersions(): iterable {
    yield 'both on one draft' => ['draft', NULL, TRUE];
    yield 'both on the live page' => ['live', NULL, TRUE];
    yield 'from a later version of another language' => ['later German', NULL, TRUE];
    yield 'another value typed' => ['draft', 'mine', TRUE];
    yield 'the same value typed' => ['draft', 'theirs', FALSE];
  }

  /**
   * A shared field changed with another language before the upgrade
   * is live, and newer than the last English version: saving goes on.
   */
  public function testASharedFieldChangedWithAnotherLanguageBeforeIsKept(): void {
    $this->actAsEditor();
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string', 'translatable' => FALSE])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'note', 'translatable' => FALSE])->save();
    $id = (string) $this->page()->id();
    $this->write($id, 'en', 'Live', 'publish');
    $this->write($id, 'de', 'Da', 'publish');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $german = $storage->loadUnchanged($id)->getTranslation('de');
    $german->setNewRevision();
    $german->setTitle('Da 2')->set('field_note', 'with German')->save();
    // As recorded for German alone: the case where the English head is older.
    $storage->resetCache();
    foreach (['node_field_revision', 'node_field_data'] as $table) {
      $this->container->get('database')->update($table)->fields(['revision_graph_branch' => 'de'])->condition('vid', $german->getRevisionId())->execute();
    }
    $this->upgrade();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $live = $storage->loadUnchanged($id);
    $live->setNewRevision();
    $live->setTitle('On')->save();
    $live = $storage->loadUnchanged($id);
    $this->assertSame(['On', 'with German'], [$live->label(), $live->get('field_note')->value]);
  }

  private function change(string $site): void {
    if ($site === 'translation off') {
      $this->translation(FALSE);
    }
    $gone = ['German removed' => 'de', 'English removed' => 'en'][$site] ?? NULL;
    if ($gone === 'en') {
      $this->config('system.site')->set('langcode', 'en')->set('default_langcode', 'de')->save();
      $this->container->get('language.default')->set(ConfigurableLanguage::load('de'));
      $this->container->get('language_manager')->reset();
    }
    if ($gone !== NULL) {
      // As a config import does: a person is refused while drafts wait (0638).
      $language = ConfigurableLanguage::load($gone);
      $language->setSyncing(TRUE);
      $language->delete();
    }
    $this->forget();
  }

  /**
   * @return array{title: string, state: string}
   */
  private function seen(string $id, string $langcode): array {
    $page = $this->pages()->loadLatest($id, $langcode === 'en' ? NULL : $langcode);
    return ['title' => $page['schema']['title'], 'state' => $page['moderation_state']];
  }

  private function write(string $id, string $langcode, string $title, string $verb): void {
    $lang = $langcode === 'en' ? NULL : $langcode;
    $schema = $this->pages()->loadLatest($id, $lang)['schema'];
    $schema['title'] = $title;
    $this->assertNotNull($verb === 'publish' ? $this->pages()->publish($id, $schema, $lang) : $this->pages()->saveDraft($schema, $id, $lang), "$verb $title");
    $this->assertSame($title, $this->seen($id, $langcode)['title']);
  }

  private function actAsEditor(): void {
    $transitions = $this->container->get('entity_type.manager')->getStorage('workflow')->load('aincient_editorial')->getTypePlugin()->getTransitions();
    $this->setCurrentUser($this->createUser(array_merge(self::PERMS, array_map(static fn (string $id) => "use aincient_editorial transition $id", array_keys($transitions))), 'chief'));
  }

  private function forget(): void {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
  }

}
