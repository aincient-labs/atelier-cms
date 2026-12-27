<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\IntakeAnswer;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\PageStore;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Database\TransactionOutOfOrderException;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Shared set-up for the drafts engine tests: a page, editors, and helpers
 * that push a batch the way the push endpoint will (front door, then
 * process, then the answer from the batch's own row).
 */
abstract class DraftEngineTestBase extends KernelTestBase {

  use EditorialWorkflowTestTrait;
  use UserCreationTrait;

  /**
   * What a client that opened the page now sends its changes in.
   */
  protected const FORMAT = 'page/1';

  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'language', 'content_translation',
    'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages',
    'key', 'file', 'image', 'media', 'aincient_chat', 'aincient_studio_content',
    'aincient_drafts_test', 'revision_graph',
  ];

  protected const PERMS = [
    'view all revisions', 'use aincient studio content', 'use aincient operator console', 'access content',
    'create aincient_page content', 'edit any aincient_page content', 'view any unpublished content',
    'translate any entity',
    'use aincient_editorial transition create_new_draft',
    'use aincient_editorial transition publish',
  ];

  /**
   * Lock-holding transactions of the second connection, by test.
   */
  private ?Transaction $held = NULL;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('configurable_language');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('aincient_core', ['aincient_draft_document', 'aincient_draft', 'aincient_draft_version', 'aincient_channel', 'aincient_op', 'aincient_draft_actor']);
    $this->installSchema('aincient_chat', ['aincient_chat_turns']);
    $this->installConfig(['language', 'content_translation']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    NodeType::create(['type' => 'aincient_page', 'name' => 'AIncient page', 'new_revision' => TRUE])->save();
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string_long', 'translatable' => TRUE])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name, 'translatable' => TRUE])->save();
    }
    $this->container->get('content_translation.manager')->setEnabled('node', 'aincient_page', TRUE);
    $this->setUpEditorialWorkflow(['aincient_page']);
    $this->createUser();
    $this->setCurrentUser($this->createUser(self::PERMS, 'writer'));
    // A test that waits on a lock it should have been refused fails in
    // seconds instead of hanging the run.
    \Drupal::database()->query("SET lock_timeout = '5s'");
  }

  protected function tearDown(): void {
    $this->release();
    parent::tearDown();
  }

  protected function pages(): PageStore {
    return $this->container->get('aincient_pages.store');
  }

  /**
   * The About page: a hero and an intro band.
   */
  protected function page(): NodeInterface {
    $node = Node::create(['type' => 'aincient_page', 'title' => 'About', 'uid' => 1, 'moderation_state' => 'draft']);
    $this->pages()->writeSchema($node, $this->pages()->validate([
      'type' => 'landing',
      'title' => 'About',
      'sections' => [
        ['component' => 'hero', 'props' => ['heading' => 'Welcome', 'cta_label' => 'Go', 'variant' => 'centered']],
        ['component' => 'cta', 'props' => ['heading' => 'Intro', 'subheading' => 'Who we are']],
      ],
    ]));
    $node->save();
    return $node;
  }

  protected function target(NodeInterface $node): WorkingCopyTarget {
    return new WorkingCopyTarget('page', (string) $node->id(), 'en');
  }

  protected function editor(string $name): AccountInterface {
    return $this->createUser(self::PERMS, $name);
  }

  protected function channel(AccountInterface $account, string $kind = DraftChannels::PERSON, string $type = 'editor'): string {
    $channel = $this->container->get('aincient_core.drafts.channels')->open((int) $account->id(), $kind, $type);
    $this->assertNotNull($channel, 'Under the channel limit.');
    return $channel;
  }

  /**
   * @return array{draft: int, version: int, document: array}
   */
  protected function open(NodeInterface $node, AccountInterface $account): array {
    return $this->container->get('aincient_core.drafts.store')->open($this->target($node), (int) $account->id());
  }

  /**
   * The front door alone: check and store, or refuse.
   */
  protected function intake(AccountInterface $account, NodeInterface $node, string $channel, int $seq, int $draft, int $base, array $changes): IntakeAnswer {
    return $this->container->get('aincient_core.drafts.intake')->accept(new DraftSender($account), $this->target($node), [
      'channel' => $channel,
      'seq' => $seq,
      'draft' => $draft,
      'base_version' => $base,
      'format' => self::FORMAT,
      'changes' => $changes,
    ]);
  }

  /**
   * What the push endpoint will do: front door, process, answer.
   */
  protected function push(AccountInterface $account, NodeInterface $node, string $channel, int $seq, int $draft, int $base, array $changes): array {
    $intake = $this->intake($account, $node, $channel, $seq, $draft, $base, $changes);
    $this->assertTrue($intake->isStored(), 'Stored: ' . $intake->refusal?->reason);
    $this->setCurrentUser($account);
    $this->process($node);
    return $this->answer($intake->op);
  }

  /**
   * The front door for any batch on any target (a kind, a translation).
   */
  protected function send(AccountInterface $account, WorkingCopyTarget $target, array $batch): IntakeAnswer {
    return $this->container->get('aincient_core.drafts.intake')->accept(new DraftSender($account), $target, $batch + ['format' => self::FORMAT]);
  }

  /**
   * A batch of $kind (start_new, record, update): stored, processed,
   * answered.
   */
  protected function act(AccountInterface $account, WorkingCopyTarget $target, string $channel, int $seq, int $draft, string $kind, array $extra = []): array {
    $intake = $this->send($account, $target, ['kind' => $kind, 'channel' => $channel, 'seq' => $seq, 'draft' => $draft] + $extra);
    $this->assertTrue($intake->isStored(), 'Stored: ' . $intake->refusal?->reason);
    $this->container->get('aincient_core.drafts.processor')->process($target);
    return $this->answer($intake->op);
  }

  /**
   * The draft row.
   */
  protected function draftRow(int $draft): array {
    $row = $this->container->get('aincient_core.drafts.store')->draft($draft);
    $this->assertNotNull($row);
    return $row;
  }

  /**
   * Turn translation of pages on or off, as an administrator would.
   */
  protected function translation(bool $on): void {
    $this->container->get('content_translation.manager')->setEnabled('node', 'aincient_page', $on);
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
  }

  protected function process(NodeInterface $node, bool $nowait = FALSE): bool {
    return $this->container->get('aincient_core.drafts.processor')->process($this->target($node), $nowait);
  }

  protected function answer(int $op): array {
    $answer = $this->container->get('aincient_core.drafts.answers')->answer($op);
    $this->assertNotNull($answer);
    return $answer;
  }

  protected function document(int $draft, int $version): array {
    $document = $this->container->get('aincient_core.drafts.store')->document($draft, $version);
    $this->assertNotNull($document, "Version $version is kept.");
    return $document;
  }

  /**
   * The pool row of a batch.
   */
  protected function row(int $op): array {
    return \Drupal::database()->select('aincient_op', 'o')->fields('o')->condition('id', $op)->execute()->fetchAssoc();
  }

  /**
   * The id of the section at $index in a document.
   */
  protected static function sectionId(array $document, int $index): string {
    return (string) $document['sections'][$index]['id'];
  }

  /**
   * Hold the page lock from a second database connection, as another
   * request in the middle of processing would.
   */
  protected function holdLock(NodeInterface $node): void {
    if (Database::getConnectionInfo('drafts_second') === []) {
      Database::addConnectionInfo('drafts_second', 'default', Database::getConnectionInfo('default')['default']);
    }
    $second = Database::getConnection('default', 'drafts_second');
    $this->held = $second->startTransaction();
    $found = $second->query("SELECT [id] FROM {aincient_draft_document} WHERE [kind] = 'page' AND [name] = :name AND [variant] = 'en' FOR UPDATE", [':name' => (string) $node->id()])->fetchField();
    $this->assertNotFalse($found, 'The second connection holds the page lock.');
  }

  /**
   * Hold a channel's row lock from a second connection, as a request of
   * the same channel in the middle of its front door would.
   */
  protected function holdChannel(string $channel): void {
    if (Database::getConnectionInfo('drafts_second') === []) {
      Database::addConnectionInfo('drafts_second', 'default', Database::getConnectionInfo('default')['default']);
    }
    $second = Database::getConnection('default', 'drafts_second');
    $this->held = $second->startTransaction();
    $this->assertNotFalse($second->query('SELECT [id] FROM {aincient_channel} WHERE [id] = :id FOR UPDATE', [':id' => $channel])->fetchField());
  }

  /**
   * End the second connection's transaction. In tearDown the connection may
   * already be closed (KernelTestBase's #[After] removes every connection
   * first), which ended the transaction with it.
   */
  protected function release(): void {
    if ($this->held !== NULL) {
      $held = $this->held;
      $this->held = NULL;
      try {
        $held->rollBack();
      }
      catch (TransactionOutOfOrderException) {
      }
    }
  }

}
