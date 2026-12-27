<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_chat\Kernel;

use Drupal\aincient_chat\Chat\FlowDropDispatcher;
use Drupal\aincient_chat\Chat\SessionThreadStore;
use Drupal\aincient_chat\Controller\ChatController;
use Drupal\aincient_pages\PageStore;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\aincient_pages\Kernel\EditorialWorkflowTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The sidebar's thread list carries each thread's page state per language.
 *
 * Phase 4 of the content workflow (milestone A6): a thread homed to a page
 * reports that page's moderation state in the THREAD's language, read fresh at
 * list time — a German thread over a published English page reads the German
 * translation's state, not the English one.
 *
 * @group aincient_chat
 * @covers \Drupal\aincient_chat\Chat\SessionThreadStore::listThreads
 */
#[RunTestsInSeparateProcesses]
final class ThreadEditorialStateTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'options', 'filter', 'key',
    'node', 'language', 'content_translation', 'workflows', 'content_moderation',
    'flowdrop_ui_components', 'flowdrop', 'flowdrop_node_category',
    'flowdrop_node_type', 'flowdrop_node_processor', 'flowdrop_workflow',
    'flowdrop_orchestration', 'flowdrop_runtime', 'flowdrop_pipeline',
    'flowdrop_job', 'flowdrop_session', 'flowdrop_interrupt', 'flowdrop_memory',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_chat',
  ];

  /**
   * The acting (and thread-owning) user id.
   */
  private int $uid = 2;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('configurable_language');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installEntitySchema('flowdrop_memory_record');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['language', 'content_translation']);

    ConfigurableLanguage::createFromLangcode('de')->save();

    NodeType::create(['type' => 'aincient_page', 'name' => 'AIncient page'])->save();
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => 'string_long',
        'translatable' => TRUE,
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => 'aincient_page',
        'label' => $name,
        'translatable' => TRUE,
      ])->save();
    }
    FieldStorageConfig::create([
      'field_name' => 'field_layout_mode',
      'entity_type' => 'node',
      'type' => 'string',
      'settings' => ['max_length' => 16, 'is_ascii' => TRUE, 'case_sensitive' => FALSE],
      'translatable' => TRUE,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_layout_mode',
      'entity_type' => 'node',
      'bundle' => 'aincient_page',
      'label' => 'Layout mode',
      'translatable' => TRUE,
    ])->save();

    \Drupal::service('content_translation.manager')->setEnabled('node', 'aincient_page', TRUE);
    $this->setUpEditorialWorkflow(['aincient_page']);
    $this->config('aincient_pages.settings')
      ->set('translation', ['default_mode' => 'symmetric', 'allow_divergence' => TRUE])
      ->save();

    $this->setUpCurrentUser(['uid' => $this->uid], [
      'access content',
      'administer aincient pages',
      'view any unpublished content',
      'view latest version',
      'edit any aincient_page content',
      'create aincient_page content',
      'use aincient_editorial transition create_new_draft',
      'use aincient_editorial transition submit_for_review',
      'use aincient_editorial transition publish',
    ]);
  }

  private function pages(): PageStore {
    return $this->container->get('aincient_pages.store');
  }

  private function threads(): SessionThreadStore {
    return $this->container->get('aincient_chat.thread_store');
  }

  private function schema(string $marker): array {
    return [
      'type' => 'landing',
      'title' => $marker,
      'sections' => [['component' => 'hero', 'props' => ['heading' => $marker]]],
    ];
  }

  /**
   * A console thread (FlowDrop session) owned by the acting user, optionally
   * homed to a page translation through the store's own write path.
   */
  private function thread(string $threadId, ?string $nid = NULL, string $langcode = ''): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->create([
      'name' => 'console:' . $threadId,
      'uid' => $this->uid,
    ])->save();
    if ($nid !== NULL) {
      $this->assertSame(1, $this->threads()->setWorkingNode($threadId, $this->uid, (int) $nid, $langcode));
    }
  }

  /**
   * The listed editorialState of one thread.
   */
  private function stateOf(string $threadId): ?array {
    foreach ($this->threads()->listThreads($this->uid) as $row) {
      if ($row['remoteId'] === $threadId) {
        $this->assertArrayHasKey('editorialState', $row);
        return $row['editorialState'];
      }
    }
    $this->fail("Thread $threadId not listed.");
  }

  public function testDraftPageThreadReadsDraft(): void {
    $id = $this->pages()->store($this->schema('New'));
    $this->thread('thr_draft', $id, 'en');

    $this->assertSame(['state' => 'draft', 'label' => 'Draft', 'live' => FALSE], $this->stateOf('thr_draft'));
  }

  public function testPublishedPageThreadReadsPublished(): void {
    $id = $this->pages()->store($this->schema('Live'));
    $this->pages()->publish($id, $this->schema('Live'));
    $this->thread('thr_live', $id, 'en');

    $this->assertSame(['state' => 'published', 'label' => 'Published', 'live' => TRUE], $this->stateOf('thr_live'));
  }

  /**
   * A forward draft over a published page reads as the draft, with the
   * published copy still live — the marker shows Draft, the detail says live.
   */
  public function testForwardDraftKeepsLiveFact(): void {
    $id = $this->pages()->store($this->schema('Live'));
    $this->pages()->publish($id, $this->schema('Live'));
    $this->pages()->saveDraft($this->schema('WIP'), $id);
    $this->thread('thr_wip', $id, 'en');

    $this->assertSame(
      ['state' => 'draft', 'label' => 'Draft · published copy live', 'live' => TRUE],
      $this->stateOf('thr_wip'),
    );
  }

  /**
   * Two threads on ONE page in two languages read their own translation.
   */
  public function testGermanThreadOverPublishedEnglishReadsPerLanguage(): void {
    $id = $this->pages()->store($this->schema('Hello'));
    $this->pages()->publish($id, $this->schema('Hello'));
    $this->pages()->saveDraft($this->schema('Hallo'), $id, 'de');
    $this->thread('thr_en', $id, 'en');
    $this->thread('thr_de', $id, 'de');

    $this->assertSame('published', $this->stateOf('thr_en')['state']);
    $this->assertSame(['state' => 'draft', 'label' => 'Draft', 'live' => FALSE], $this->stateOf('thr_de'));
  }

  /**
   * The first save ties the conversation to its page, once, and only the
   * owner's conversation to a page they may edit.
   */
  public function testTheFirstSaveHomesTheThread(): void {
    $controller = ChatController::create($this->container);
    $home = static fn(string $thread, mixed $nid): array => json_decode((string) $controller->homeThread($thread, Request::create('/', 'POST', content: (string) json_encode(['nid' => $nid, 'langcode' => NULL])))->getContent(), TRUE);
    $first = $this->pages()->store($this->schema('First'));
    $second = $this->pages()->store($this->schema('Second'));
    $this->thread('thr_new');

    $this->assertSame('No such page or block.', $home('thr_new', 999)['error']);
    $this->assertSame('No such page or block.', $home('thr_new', ['x'])['error']);
    $this->assertSame(['nid' => (int) $first, 'langcode' => NULL], $home('thr_new', (int) $first)['workingNode']);
    $this->assertSame('draft', $this->stateOf('thr_new')['state']);
    $this->assertSame((int) $first, $home('thr_new', (int) $second)['workingNode']['nid']);

    // Somebody else, who may edit the page, but whose thread it is not.
    $this->setUpCurrentUser(['uid' => 3], ['access content', 'edit any aincient_page content', 'view any unpublished content', 'use aincient_editorial transition create_new_draft']);
    $this->assertSame(['thread_id' => 'thr_new', 'workingNode' => NULL], $home('thr_new', (int) $second));
    // Somebody who may not edit it.
    $this->setUpCurrentUser(['uid' => 4], ['access content']);
    $this->assertSame('No such page or block.', $home('thr_new', (int) $first)['error']);
  }

  /**
   * A reusable block is a media item, whose number may be some page's too: a
   * thread on one names the block, however it was tied to it, never that page.
   */
  public function testAThreadOnABlockSaysSo(): void {
    $this->container->get('module_installer')->install(['media']);
    $this->container = \Drupal::getContainer();
    $this->assertNotNull(MediaType::load('block'), 'Shipped by aincient_pages.');
    $page = $this->pages()->store($this->schema('Page'));
    $block = Media::create(['mid' => (int) $page, 'bundle' => 'block', 'name' => 'Banner', 'uid' => $this->uid]);
    $block->save();
    $this->assertSame((int) $page, (int) $block->id());

    $this->thread('thr_home');
    $this->thread('thr_chat');
    $this->threads()->setWorkingNode('thr_chat', $this->uid, (int) $block->id(), '', 'block');
    $this->thread('thr_page', $page);
    $home = fn(): int => ChatController::create($this->container)->homeThread('thr_home', Request::create('/', 'POST', content: (string) json_encode(['nid' => (int) $block->id(), 'doc' => 'block'])))->getStatusCode();
    $this->assertSame(404, $home(), 'Not theirs to edit.');
    user_role_grant_permissions($this->container->get('current_user')->getRoles(TRUE)[0], ['edit any block media']);
    $this->container->get('entity_type.manager')->getAccessControlHandler('media')->resetCache();
    $this->assertSame(200, $home());

    $rows = array_column($this->threads()->listThreads($this->uid), NULL, 'remoteId');
    foreach (['thr_home', 'thr_chat'] as $id) {
      $this->assertSame(['nid' => (int) $page, 'langcode' => NULL, 'doc' => 'block', 'title' => 'Banner'], $rows[$id]['workingNode']);
      $this->assertNull($rows[$id]['editorialState'], 'Not the state of the page with that number.');
    }
    $this->assertSame('Page', $rows['thr_page']['workingNode']['title']);
    $this->assertSame('draft', $rows['thr_page']['editorialState']['state']);
  }

  /**
   * A page saved while the agent is still at work stays tied to its thread: the
   * turn, which read the thread at its start, writes nothing older over it.
   */
  public function testTheEndOfATurnKeepsWhatWasWrittenMeanwhile(): void {
    $page = (int) $this->pages()->store($this->schema('Saved'));
    $writers = [
      'thr_kind' => fn(string $id) => $this->threads()->setComposes($id, $this->uid, 'block'),
      'thr_title' => fn(string $id) => $this->threads()->setTitle($id, $this->uid, 'A name'),
      'thr_cards' => function (string $id): void {
        $sessions = $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->loadByProperties(['name' => 'console:' . $id]);
        $session = (int) reset($sessions)->id();
        $message = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message')->create(['session_id' => $session, 'role' => 'assistant', 'content' => 'Done', 'sequence_number' => 1]);
        $message->save();
        $dispatcher = (new \ReflectionClass(FlowDropDispatcher::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod($dispatcher, 'persistTurnWidgets'))->invoke($dispatcher, $session, [['widget' => 'page_preview', 'payload' => [], 'summary' => '', 'id' => 'n:0']], [(string) $message->id()]);
      },
    ];
    foreach ($writers as $id => $write) {
      $this->thread($id);
      // The turn has it in memory; the save comes in from another request.
      $this->threads()->workingNode($id, $this->uid);
      $updated = \Drupal::database()->update('flowdrop_session')->fields(['metadata' => json_encode(['ain_working_node' => ['nid' => $page, 'langcode' => NULL]])])->condition('name', "console:$id")->execute();
      $this->assertSame(1, $updated);
      // As a save there does; what this request holds in memory stays.
      \Drupal::cache('entity')->deleteAll();
      $write($id);
      $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->resetCache();
      $this->assertSame($page, $this->threads()->workingNode($id, $this->uid)['nid'] ?? NULL, $id);
    }
  }

  /**
   * The same for FlowDrop, which holds the session through the whole turn and
   * saves it at the end: a page's tie and a seal written meanwhile stay, and so
   * does what FlowDrop itself wrote.
   */
  public function testFlowDropsOwnSaveKeepsWhatTheConsoleWrote(): void {
    $page = (int) $this->pages()->store($this->schema('Saved'));
    $this->thread('thr_turn');
    $this->threads()->setTitle('thr_turn', $this->uid, 'Old name');
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session');
    $sessions = $storage->loadByProperties(['name' => 'console:thr_turn']);
    $held = reset($sessions);

    $this->assertSame(1, $this->threads()->setWorkingNode('thr_turn', $this->uid, $page));
    $this->threads()->setTitle('thr_turn', $this->uid, 'New name');
    $this->threads()->lock('thr_turn', $this->uid, TRUE);
    $held->setMetadata($held->getMetadata() + ['theirs' => 1])->setStatus('completed')->save();

    $this->assertSame($page, $this->threads()->workingNode('thr_turn', $this->uid)['nid'] ?? NULL);
    $this->assertSame('New name', $this->threads()->title('thr_turn', $this->uid));
    $this->assertTrue($this->threads()->isLocked('thr_turn', $this->uid));
    $saved = $storage->loadUnchanged($held->id());
    $this->assertSame(1, $saved->getMetadata()['theirs']);
    $this->assertSame('completed', $saved->getStatus());
  }

  /**
   * What a thread composes that nobody saved yet; the last turn counts.
   */
  public function testAThreadRemembersThatItComposesABlock(): void {
    $composes = fn(): ?string => $this->threads()->listThreads($this->uid)[0]['composes'];
    $this->thread('thr_new');
    $this->assertNull($composes());
    $this->threads()->setComposes('thr_new', $this->uid, 'block');
    $this->assertSame('block', $composes());
    $this->threads()->setComposes('thr_new', 99, 'page');
    $this->assertSame('block', $composes());
    $this->threads()->setComposes('thr_new', $this->uid, 'page');
    $this->assertSame('page', $composes());
  }

  /**
   * Unhomed threads and threads on a deleted page carry no state.
   */
  public function testUnhomedAndDeletedCarryNoState(): void {
    $this->thread('thr_general');
    $id = $this->pages()->store($this->schema('Gone'));
    $this->thread('thr_gone', $id, 'en');
    $this->container->get('entity_type.manager')->getStorage('node')->load((int) $id)->delete();

    $this->assertNull($this->stateOf('thr_general'));
    $this->assertNull($this->stateOf('thr_gone'));
  }

}
