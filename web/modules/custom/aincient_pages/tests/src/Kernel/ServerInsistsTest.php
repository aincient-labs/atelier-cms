<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftPens;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_pages\PageStore;
use Drupal\aincient_studio_content\Controller\BlockController;
use Drupal\aincient_studio_content\Controller\GoingLiveController;
use Drupal\aincient_studio_content\Controller\PageController;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\Entity\MediaType;
use Drupal\node\NodeInterface;
use Drupal\workflows\Entity\Workflow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the console is careful about, the server insists on: the right to edit,
 * the version somebody saw, and Publish as the only way to go live.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class ServerInsistsTest extends DraftEngineTestBase {

  private const REVIEW = [
    ...self::PERMS,
    'use aincient_editorial transition submit_for_review',
    'use aincient_editorial transition approve',
    'use aincient_editorial transition reject',
  ];

  protected function setUp(): void {
    parent::setUp();
    FieldStorageConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'type' => 'string', 'translatable' => TRUE])->save();
    FieldConfig::create(['field_name' => 'field_layout_mode', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'Layout', 'translatable' => TRUE])->save();
    $this->config('aincient_pages.settings')->set('translation.allow_divergence', TRUE)->save();
  }

  private function head(string $id, string $langcode = 'en'): int {
    return $this->container->get('aincient_pages.moderation')->latestVid($id, 'node', $langcode);
  }

  /**
   * What visitors get: the component names of the live page.
   */
  private function live(string $id, string $langcode): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$id]);
    $node = $storage->load($id);
    assert($node instanceof NodeInterface);
    return array_column($this->pages()->resolve($node->getTranslation($langcode))['sections'], 'component');
  }

  private function call(string $method, array $body, ?string $node = NULL): JsonResponse {
    $controller = PageController::create($this->container);
    $request = Request::create('/', 'POST', [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
    return $node === NULL
      ? $controller->{$method}($request)
      : $controller->{$method}($this->container->get('entity_type.manager')->getStorage('node')->load($node), $request);
  }

  private static function code(JsonResponse $response): array {
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE)['code'] ?? NULL];
  }

  /**
   * A live page whose live German has its own layout, one section longer.
   */
  private function ownLayout(): string {
    $id = (string) $this->page()->id();
    $this->assertNotNull($this->pages()->publish($id));
    $schema = $this->pages()->loadLatest($id, 'de')['schema'];
    $schema['title'] = 'Über uns';
    $this->assertNotNull($this->pages()->publish($id, $schema, 'de'));
    $this->assertTrue($this->pages()->diverge($id, 'de'));
    $schema = $this->pages()->loadLatest($id, 'de')['schema'];
    $schema['sections'][] = ['component' => 'cta', 'props' => ['heading' => 'Nur deutsch']];
    $this->assertNotNull($this->pages()->publish($id, $schema, 'de'));
    $this->assertSame(['hero', 'cta', 'cta'], $this->live($id, 'de'));
    return $id;
  }

  /**
   * A layout change is an edit: a draft, live only after Publish.
   */
  public function testALayoutChangeGoesLiveOnlyWithPublish(): void {
    $id = $this->ownLayout();
    $answer = $this->call('converge', ['langcode' => 'de', 'base_vid' => $this->head($id, 'de')], $id);
    $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getContent());
    $this->assertSame(['hero', 'cta', 'cta'], $this->live($id, 'de'), 'Visitors see the page as it was.');
    $this->assertSame(PageStore::MODE_SYMMETRIC, $this->pages()->layoutMode($id, 'de'));
    $now = $this->pages()->loadLatest($id, 'de');
    $this->assertSame('draft', $now['moderation_state']);
    $this->assertCount(2, $now['schema']['sections']);

    $this->assertNotNull($this->pages()->publish($id, NULL, 'de', $now['base_vid']));
    $this->assertSame(['hero', 'cta'], $this->live($id, 'de'));
  }

  /**
   * The list before Publish names the section that goes.
   */
  public function testTheListBeforePublishNamesWhatALayoutChangeRemoves(): void {
    $id = $this->ownLayout();
    $this->call('converge', ['langcode' => 'de', 'base_vid' => $this->head($id, 'de')], $id);
    $list = $this->container->get('aincient_pages.going_live')->of($id, 'aincient_page', 'de', $this->container->get('current_user')->getAccount());
    $this->assertStringContainsString('Nur deutsch', json_encode($list, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
  }

  #[DataProvider('layouts')]
  public function testALayoutChangeNeedsTheRightToEdit(string $change): void {
    $id = $this->ownLayout();
    $before = $this->head($id, 'de');
    $this->setCurrentUser($this->createUser(['use aincient studio content', 'access content', 'diverge aincient page layout'], 'guest'));
    $this->assertSame(403, $this->call($change, ['langcode' => 'de', 'base_vid' => $before], $id)->getStatusCode());
    $this->assertSame($before, $this->head($id, 'de'));
  }

  #[DataProvider('layouts')]
  public function testALayoutChangeIsRefusedInReview(string $change): void {
    $id = $this->ownLayout();
    $schema = $this->pages()->loadLatest($id, 'de')['schema'];
    $schema['title'] = 'Neu';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de'));
    $this->setCurrentUser($this->createUser(self::REVIEW, 'rita'));
    $this->assertNotNull($this->pages()->transition($id, 'submit_for_review', NULL, NULL, 'de'));
    $before = $this->head($id, 'de');
    $this->assertSame(403, $this->call($change, ['langcode' => 'de', 'base_vid' => $before], $id)->getStatusCode());
    $this->assertSame($before, $this->head($id, 'de'));
  }

  public function testALayoutChangeSaysWhichVersionWasSeen(): void {
    $id = $this->ownLayout();
    $old = $this->head($id, 'de');
    $this->assertSame([422, 'reload'], self::code($this->call('converge', ['langcode' => 'de'], $id)));
    $schema = $this->pages()->loadLatest($id, 'de')['schema'];
    $schema['title'] = 'Neu';
    $this->assertNotNull($this->pages()->saveDraft($schema, $id, 'de'));
    $this->assertSame(409, $this->call('converge', ['langcode' => 'de', 'base_vid' => $old], $id)->getStatusCode());
    $this->assertSame(PageStore::MODE_ASYMMETRIC, $this->pages()->layoutMode($id, 'de'));
  }

  public static function layouts(): array {
    return ['own layout' => ['diverge'], 'source layout' => ['converge']];
  }

  /**
   * No step of the workflow without the version somebody looked at.
   */
  public function testEveryStepSaysWhichVersionWasSeen(): void {
    $id = (string) $this->page()->id();
    $this->setCurrentUser($this->createUser(self::REVIEW, 'rita'));
    foreach (['submitReview' => 'submit_for_review', 'reject' => 'reject'] as $method => $step) {
      $this->assertSame([422, 'reload'], self::code($this->call($method, ['node_id' => $id])), $method);
      $this->assertSame([422, 'reload'], self::code($this->call('runTransition', ['node_id' => $id, 'transition' => $step])), $step);
      $this->assertSame(200, $this->call($method, ['node_id' => $id, 'base_vid' => $this->head($id)])->getStatusCode(), $method);
    }
    $this->assertSame(200, $this->call('submitReview', ['node_id' => $id, 'base_vid' => $this->head($id)])->getStatusCode());
    $this->assertSame([422, 'reload'], self::code($this->call('approve', ['node_id' => $id])));
    $this->assertSame('needs_review', $this->pages()->loadLatest($id)['moderation_state']);
    $this->assertSame(200, $this->call('approve', ['node_id' => $id, 'base_vid' => $this->head($id)])->getStatusCode());
  }

  /**
   * Approve is for a page in review; a draft nobody sent there stays one.
   */
  public function testADraftIsNotApproved(): void {
    $id = (string) $this->page()->id();
    $this->setCurrentUser($this->createUser(array_diff(self::REVIEW, ['use aincient_editorial transition publish']), 'rita'));
    $this->assertSame(403, $this->call('approve', ['node_id' => $id, 'base_vid' => $this->head($id)])->getStatusCode());
    $this->setCurrentUser($this->createUser(self::REVIEW, 'nora'));
    $this->assertSame(403, $this->call('approve', ['node_id' => $id, 'base_vid' => $this->head($id)])->getStatusCode(), 'Also for somebody who may publish: that is another step.');
    $this->assertSame('draft', $this->pages()->loadLatest($id)['moderation_state']);
  }

  /**
   * Whoever sends a page to review lets go of the pen.
   */
  public function testSendingToReviewUntiesThePen(): void {
    $node = $this->page();
    $id = (string) $node->id();
    [$ben, $rita] = [$this->createUser(self::REVIEW, 'ben'), $this->createUser(self::REVIEW, 'rita')];
    $draft = $this->open($node, $ben)['draft'];
    $this->tie($node, $draft, $ben);
    $this->setCurrentUser($rita);
    $this->assertSame([422, 'watching'], self::code($this->call('submitReview', ['node_id' => $id, 'base_vid' => $this->head($id)])), 'Not over somebody who holds the pen, and with a reason of its own.');

    $this->setCurrentUser($ben);
    $this->assertSame(200, $this->call('submitReview', ['node_id' => $id, 'base_vid' => $this->head($id)])->getStatusCode());
    $this->assertSame(0, (int) $this->draftRow($draft)['tied_until']);
    $this->setCurrentUser($rita);
    $this->assertSame(200, $this->call('approve', ['node_id' => $id, 'base_vid' => $this->head($id)])->getStatusCode());
  }

  private function tie(NodeInterface $node, int $draft, AccountInterface $who): void {
    $pens = $this->container->get('aincient_core.drafts.pens');
    assert($pens instanceof DraftPens);
    $this->assertNull($pens->choose($this->target($node), $draft, (int) $who->id(), 'tie', DraftChannels::PERSON));
  }

  public function testANewPageNeedsTheRightToCreate(): void {
    $schema = ['type' => 'landing', 'title' => 'New', 'sections' => [['component' => 'hero', 'props' => ['heading' => 'New']]]];
    $this->setCurrentUser($this->createUser(['use aincient studio content', 'access content'], 'guest'));
    $this->assertSame(403, $this->call('save', ['schema' => $schema])->getStatusCode());
    $this->setCurrentUser($this->editor('anna'));
    $this->assertSame(200, $this->call('save', ['schema' => $schema])->getStatusCode());
  }

  /**
   * A reusable block says which version was seen, too.
   */
  public function testABlockSaysWhichVersionWasSeen(): void {
    $this->blockType();
    $blocks = BlockController::create($this->container);
    $post = static fn(string $method, array $body): JsonResponse => $blocks->{$method}(Request::create('/', 'POST', [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR)));
    $schema = ['title' => 'Offer', 'sections' => [['component' => 'cta', 'props' => ['heading' => 'Offer']]]];
    $this->setCurrentUser($this->createUser([...self::PERMS, 'view media', 'create block media', 'edit any block media'], 'nora'));
    $saved = $post('save', ['schema' => $schema]);
    $this->assertSame(200, $saved->getStatusCode(), (string) $saved->getContent());
    $block = json_decode((string) $saved->getContent(), TRUE);
    foreach (['save', 'publish', 'approve'] as $method) {
      $this->assertSame([422, 'reload'], self::code($post($method, ['node_id' => $block['node_id'], 'schema' => $schema])), $method);
    }
    $this->assertSame(200, $post('save', ['node_id' => $block['node_id'], 'schema' => $schema, 'base_vid' => $block['base_vid']])->getStatusCode());
  }

  private function blockType(): void {
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'media', 'type' => 'string_long'])->save();
    }
    MediaType::create(['id' => 'block', 'label' => 'Block', 'source' => 'aincient_block_fragment', 'source_configuration' => ['source_field' => 'field_page_content']])->save();
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      FieldConfig::loadByName('media', 'block', $name) ?? FieldConfig::create(['field_name' => $name, 'entity_type' => 'media', 'bundle' => 'block', 'label' => $name])->save();
    }
    $workflow = Workflow::load('aincient_editorial');
    $workflow->getTypePlugin()->addEntityTypeAndBundle('media', 'block');
    $workflow->save();
  }

  /**
   * Every step of a page or a block does what it says: the state it is in
   * afterwards, and whether visitors get it. Without the right it stays.
   */
  #[DataProvider('kinds')]
  public function testEveryStepLeadsWhereItSays(string $kind): void {
    $steps = array_map(static fn(string $t): string => "use aincient_editorial transition $t", ['submit_for_review', 'approve', 'reject', 'archive', 'restore']);
    $rights = self::PERMS;
    if ($kind === 'block') {
      $this->blockType();
      $rights = [...$rights, 'view media', 'create block media', 'edit any block media'];
    }
    $class = $kind === 'block' ? BlockController::class : PageController::class;
    $type = $kind === 'block' ? 'media' : 'node';
    $post = fn(string $method, array $body): JsonResponse => $class::create($this->container)->{$method}(Request::create('/', 'POST', [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR)));
    $editor = $this->createUser([...$rights, ...$steps], 'reviewer');
    $writer = $this->createUser($rights, 'nora');
    $this->setCurrentUser($editor);
    $schema = ['title' => 'Offer', 'sections' => [['component' => 'cta', 'props' => ['heading' => 'Offer']]]] + ($kind === 'page' ? ['type' => 'landing'] : []);
    $saved = json_decode((string) $post('save', ['schema' => $schema])->getContent(), TRUE);
    $id = (string) $saved['node_id'];
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $now = function () use ($storage, $id, $type): array {
      $storage->resetCache();
      $head = $storage->loadRevision($this->container->get('aincient_pages.moderation')->latestVid($id, $type, 'en'));
      return [$head->get('moderation_state')->value, $storage->load($id)->isPublished()];
    };
    $this->assertSame(['draft', FALSE], $now());
    foreach ([
      ['submitReview', [], ['needs_review', FALSE]],
      ['reject', [], ['draft', FALSE]],
      ['runTransition', ['transition' => 'submit_for_review'], ['needs_review', FALSE]],
      ['approve', [], ['published', TRUE]],
      ['archive', [], ['archived', FALSE]],
      ['restore', [], ['draft', FALSE]],
    ] as [$method, $more, $after]) {
      $body = ['node_id' => $id, 'base_vid' => $this->container->get('aincient_pages.moderation')->latestVid($id, $type, 'en')] + $more;
      $before = $now();
      $this->setCurrentUser($writer);
      $this->assertSame(403, $post($method, $body)->getStatusCode(), "$method without the right");
      $this->assertSame($before, $now(), "$method without the right");
      $this->setCurrentUser($editor);
      $answer = $post($method, $body);
      $this->assertSame(200, $answer->getStatusCode(), "$method: " . $answer->getContent());
      $this->assertSame($after, $now(), $method);
    }
    // What goes live is listed for both.
    $list = GoingLiveController::create($this->container)->changes(Request::create('/', 'POST', [], [], [], [], json_encode(['node_id' => $id])), $kind === 'block' ? 'block' : 'aincient_page');
    $this->assertSame(200, $list->getStatusCode(), (string) $list->getContent());
    $live = $post('publish', ['node_id' => $id, 'base_vid' => $this->container->get('aincient_pages.moderation')->latestVid($id, $type, 'en')] + ($kind === 'block' ? ['schema' => $schema] : []));
    $this->assertSame(200, $live->getStatusCode(), (string) $live->getContent());
    $this->assertSame(['published', TRUE], $now());
  }

  public static function kinds(): array {
    return ['a page' => ['page'], 'a block' => ['block']];
  }

}
