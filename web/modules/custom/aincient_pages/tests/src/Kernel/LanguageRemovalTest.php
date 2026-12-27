<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\Exception\LanguageInUseException;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A language is not removed from the site while unpublished work waits in it
 * (0638): the next publish of another language would drop it for good.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class LanguageRemovalTest extends DraftEngineTestBase {

  protected function setUp(): void {
    parent::setUp();
  }

  /**
   * A published page with a published German translation.
   */
  private function translated(): NodeInterface {
    $node = $this->page();
    $id = (string) $node->id();
    $this->assertNotNull($this->pages()->publish($id));
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id)['schema'], 'de'));
    return $node;
  }

  private function remove(): ?LanguageInUseException {
    try {
      ConfigurableLanguage::load('de')->delete();
      return NULL;
    }
    catch (LanguageInUseException $e) {
      $this->assertNotNull(ConfigurableLanguage::load('de'));
      return $e;
    }
  }

  public function testPublishedTextDoesNotBlock(): void {
    $this->translated();
    $this->assertNull($this->remove());
  }

  public function testADraftOfALiveTranslationBlocks(): void {
    $node = $this->translated();
    $id = (string) $node->id();
    $schema = $this->pages()->loadLatest($id, 'de')['schema'];
    $schema['title'] = 'Entwurf';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de'));
    // Published later than the draft was saved: the draft still waits.
    $this->assertNotNull($this->pages()->publish($id, $this->pages()->loadLatest($id)['schema']));
    $this->assertSame([(int) $id], $this->remove()?->nids);

    // The form says so and has no button.
    $form = $this->container->get('entity.form_builder')->getForm(ConfigurableLanguage::load('de'), 'delete');
    $this->assertStringContainsString($node->label(), (string) $this->container->get('renderer')->renderInIsolation($form['aincient_drafts']));
    $this->assertFalse($form['actions']['submit']['#access']);

    $this->assertNotNull($this->pages()->publish($id, NULL, 'de'));
    $form = $this->container->get('entity.form_builder')->getForm(ConfigurableLanguage::load('de'), 'delete');
    $this->assertArrayNotHasKey('aincient_drafts', $form);
    $this->assertNull($this->remove());
  }

  public function testATranslationNeverLiveBlocks(): void {
    // On a live page, and inside a page that is itself still a draft.
    $live = (string) $this->page()->id();
    $this->assertNotNull($this->pages()->publish($live));
    $unpublished = (string) $this->page()->id();
    foreach ([$live, $unpublished] as $id) {
      $this->assertNotNull($this->pages()->saveDraft($this->pages()->loadLatest($id)['schema'], $id, 'de'));
    }
    $this->assertSame([(int) $live, (int) $unpublished], $this->remove()?->nids);
  }

  public function testASharedDraftWithUnrecordedChangesBlocks(): void {
    $node = $this->translated();
    $anna = $this->editor('anna');
    $de = new WorkingCopyTarget('page', (string) $node->id(), 'de');
    $store = $this->container->get('aincient_core.drafts.store');
    $draft = $store->open($de, (int) $anna->id())['draft'];
    $this->assertSame([], $this->container->get('aincient_pages.language_removal')->waiting('de'), 'An open draft with no changes is no work.');
    $this->send($anna, $de, ['channel' => $this->channel($anna), 'seq' => 1, 'draft' => $draft, 'base_version' => 1, 'changes' => [['op' => 'set_meta', 'title' => 'Neu']]]);
    $this->container->get('aincient_core.drafts.processor')->process($de);
    $this->assertSame([(int) $node->id()], $this->remove()?->nids);
  }

  /**
   * What is over does not block: an archived or deleted translation, and an
   * older draft that was published since.
   */
  public function testFinishedWorkDoesNotBlock(): void {
    $node = $this->translated();
    $id = (string) $node->id();
    $moderation = $this->container->get('aincient_pages.moderation');
    $revision = $moderation->createRevision($moderation->loadHead($id, 'aincient_page', 'de'), 'archived');
    $revision->set('moderation_state', 'archived')->save();

    $deleted = $this->translated();
    $page = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($deleted->id());
    $page->removeTranslation('de');
    $page->setNewRevision();
    $page->save();
    $this->assertNull($this->remove());
  }

  /**
   * With one language left the studio still reads and writes the page's own
   * newest version, not the removed language's.
   */
  public function testTheOnlyLanguageLeftStaysEditable(): void {
    $id = (string) $this->translated()->id();
    $this->write($id, 'Draft', 'draft');
    $this->write($id, 'Neu', 'publish', 'de');
    $this->assertNull($this->remove());
    $this->forget();

    $this->assertSame('Draft', $this->pages()->loadLatest($id)['schema']['title']);
    $moderation = $this->container->get('aincient_pages.moderation');
    $this->assertSame([(int) $id => $moderation->latestVid($id)], $moderation->latestNodeVids([(int) $id]));
    $this->write($id, 'Draft 2', 'draft');
    $this->write($id, 'Live', 'publish');
    $this->assertSame('Live', $this->live($id)->label());
    $this->record($id, 'en', 'Recorded');
  }

  /**
   * The same when the language left is not the one the pages were written in.
   */
  public function testTheOriginalLanguageMayGo(): void {
    $id = (string) $this->translated()->id();
    $this->write($id, 'Entwurf', 'draft', 'de');
    // The draft holds an older English text than the live page.
    $this->write($id, 'English since', 'publish');
    $this->config('system.site')->set('default_langcode', 'de')->save();
    $this->container->get('language.default')->set(ConfigurableLanguage::load('de'));
    $this->container->get('language_manager')->reset();
    ConfigurableLanguage::load('en')->delete();
    $this->forget();

    $this->assertSame('Entwurf', $this->pages()->loadLatest($id, 'de')['schema']['title']);
    $this->assertNotNull($this->pages()->publish($id, NULL, 'de'));
    $this->assertSame('Entwurf', $this->live($id)->getTranslation('de')->label());
    $this->assertSame('English since', $this->live($id)->getUntranslated()->label());
    $this->write($id, 'Neu', 'publish', 'de');
    $this->record($id, 'de', 'Notiert');
  }

  /**
   * Translation turned off for pages: the page's own language stays editable.
   */
  public function testTranslationOffKeepsTheSourceEditable(): void {
    $id = (string) $this->translated()->id();
    $this->write($id, 'Draft', 'draft');
    $this->write($id, 'Entwurf', 'draft', 'de');
    $this->translation(FALSE);
    $this->forget();
    $this->assertSame('Draft', $this->pages()->loadLatest($id)['schema']['title']);
    $this->write($id, 'Live', 'publish');
    $this->assertSame('Live', $this->live($id)->label());
    $this->translation(TRUE);
    $this->forget();
    $this->assertSame('Entwurf', $this->pages()->loadLatest($id, 'de')['schema']['title']);
  }

  private function write(string $id, string $title, string $verb, ?string $langcode = NULL): void {
    $schema = $this->pages()->loadLatest($id, $langcode)['schema'];
    $schema['title'] = $title;
    $this->assertNotNull($verb === 'publish' ? $this->pages()->publish($id, $schema, $langcode) : $this->pages()->saveDraft($schema, $id, $langcode));
    $this->assertSame($title, $this->pages()->loadLatest($id, $langcode)['schema']['title']);
  }

  /**
   * A shared draft opens on the page and records onto it.
   */
  private function record(string $id, string $langcode, string $title): void {
    $anna = $this->editor('anna');
    $target = new WorkingCopyTarget('page', $id, $langcode);
    $draft = $this->container->get('aincient_core.drafts.store')->open($target, (int) $anna->id())['draft'];
    $channel = $this->channel($anna);
    $this->send($anna, $target, ['channel' => $channel, 'seq' => 1, 'draft' => $draft, 'base_version' => 1, 'changes' => [['op' => 'set_meta', 'title' => $title]]]);
    $this->container->get('aincient_core.drafts.processor')->process($target);
    $this->act($anna, $target, $channel, 2, $draft, 'record');
    $this->assertSame($title, $this->pages()->loadLatest($id, $langcode)['schema']['title']);
  }

  private function live(string $id): NodeInterface {
    return $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($id);
  }

  private function forget(): void {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
  }

}
