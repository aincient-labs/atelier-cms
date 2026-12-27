<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_chat\Kernel;

use Drupal\aincient_chat\Chat\FlowDropDispatcher;
use Drupal\aincient_chat\Chat\SessionThreadStore;
use Drupal\aincient_chat\Chat\TurnRequest;
use Drupal\aincient_chat\Controller\ChatController;
use Drupal\aincient_chat\Event\ChatEventType;
use Drupal\aincient_core\Routing\CsrfHeaderRouteSubscriber;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Console threads and their interrupts answer only to their owner (0511).
 *
 * Also pins which routes the CSRF header requirement covers, since the route
 * subscriber decides it from the route's shape rather than a per-route flag.
 */
#[RunTestsInSeparateProcesses]
final class ThreadOwnershipTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'options', 'filter', 'key',
    'flowdrop_ui_components', 'flowdrop', 'flowdrop_node_category',
    'flowdrop_node_type', 'flowdrop_node_processor', 'flowdrop_workflow',
    'flowdrop_orchestration', 'flowdrop_runtime', 'flowdrop_pipeline',
    'flowdrop_job', 'flowdrop_session', 'flowdrop_interrupt', 'flowdrop_memory',
    'aincient_core', 'aincient_chat',
  ];

  private const OWNER = 2;

  private const OTHER = 3;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installEntitySchema('flowdrop_interrupt');
    $this->installConfig(['system', 'flowdrop_node_processor', 'flowdrop_job', 'flowdrop_pipeline']);
    // uid 1 is the superuser; the two people under test are ordinary accounts.
    $this->createUser([], NULL, FALSE, ['uid' => 1]);
    $this->createUser([], NULL, FALSE, ['uid' => self::OWNER]);
    $this->createUser([], NULL, FALSE, ['uid' => self::OTHER]);
  }

  private function store(): SessionThreadStore {
    return $this->container->get('aincient_chat.thread_store');
  }

  /**
   * The owner's console session for a thread.
   */
  private function session(string $threadId, int $uid): int {
    $session = $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->create([
      'name' => 'console:' . $threadId,
      'uid' => $uid,
    ]);
    $session->save();
    return (int) $session->id();
  }

  /**
   * A pending interrupt raised in a session; returns its uuid.
   */
  private function interrupt(int $sessionId): string {
    $interrupt = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->create([
      'pipeline_id' => 'pipe-1',
      'session_id' => $sessionId,
      'node_id' => 'gate',
      'type' => 'confirmation',
      'status' => 'pending',
      'message' => 'Publish the page?',
      'uid' => self::OWNER,
    ]);
    $interrupt->save();
    return $interrupt->uuid();
  }

  /**
   * Resumes as the given user and returns the [type, payload] frames.
   *
   * @return list<array{0: \Drupal\aincient_chat\Event\ChatEventType, 1: array}>
   */
  private function resumeAs(int $uid, string $uuid, string $threadId): array {
    $this->setCurrentUser($this->container->get('entity_type.manager')->getStorage('user')->load($uid));
    $dispatcher = $this->container->get('aincient_chat.flow_dispatcher');
    $this->assertInstanceOf(FlowDropDispatcher::class, $dispatcher);
    $frames = [];
    foreach ($dispatcher->resume($uuid, 'yes', $threadId) as $event) {
      $frames[] = [$event->type, $event->data];
    }
    return $frames;
  }

  private function interruptStatus(string $uuid): string {
    $interrupt = $this->container->get('entity.repository')->loadEntityByUuid('flowdrop_interrupt', $uuid);
    return (string) $interrupt->get('status')->value;
  }

  /**
   * A thread id taken by another person is reported as such; your own is not.
   */
  public function testBelongsToSomeoneElse(): void {
    $this->session('thr_a', self::OWNER);

    $this->assertTrue($this->store()->belongsToSomeoneElse('thr_a', self::OTHER));
    $this->assertFalse($this->store()->belongsToSomeoneElse('thr_a', self::OWNER));
    $this->assertFalse($this->store()->belongsToSomeoneElse('thr_new', self::OTHER));
    $this->assertFalse($this->store()->belongsToSomeoneElse('', self::OTHER));
  }

  /**
   * Someone else's interrupt is refused, and stays pending for its owner.
   */
  public function testOtherUserCannotAnswerAnInterrupt(): void {
    $uuid = $this->interrupt($this->session('thr_a', self::OWNER));

    // Even naming the owner's real thread id does not help.
    $frames = $this->resumeAs(self::OTHER, $uuid, 'thr_a');

    $this->assertSame(ChatEventType::ERROR, $frames[0][0] ?? NULL);
    $this->assertStringContainsString('expired or was already answered', (string) ($frames[0][1]['message'] ?? ''));
    $this->assertCount(1, $frames, 'Nothing after the refusal: no "Recording your choice" status.');
    $this->assertSame('pending', $this->interruptStatus($uuid));
  }

  /**
   * The owner naming the wrong thread is refused too: the body's thread_id
   * must be the one the interrupt was raised in.
   */
  public function testThreadIdMustMatchTheInterrupt(): void {
    $uuid = $this->interrupt($this->session('thr_a', self::OWNER));
    $this->session('thr_b', self::OWNER);

    $frames = $this->resumeAs(self::OWNER, $uuid, 'thr_b');

    $this->assertSame(ChatEventType::ERROR, $frames[0][0] ?? NULL);
    $this->assertSame('pending', $this->interruptStatus($uuid));
  }

  /**
   * What a person does to a conversation from its menu, by its owner and by
   * somebody else, who changes nothing.
   */
  public function testTheMenuOfAConversation(): void {
    $this->installSchema('aincient_chat', ['aincient_chat_turns']);
    $this->installEntitySchema('flowdrop_memory_record');
    $this->session('thr_a', self::OWNER);
    $users = $this->container->get('entity_type.manager')->getStorage('user');
    $as = function (int $uid, string $what, array $body = []) use ($users): array {
      $this->setCurrentUser($users->load($uid));
      $controller = ChatController::create($this->container);
      $request = Request::create('/', 'POST', [], [], [], [], json_encode($body));
      $response = in_array($what, ['archiveThread', 'lockThread', 'noteThreadDeleted'], TRUE) ? $controller->{$what}('thr_a', $request) : $controller->{$what}('thr_a', Request::create('/', 'GET', $body));
      return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE)];
    };
    $store = $this->store();

    $this->assertSame(0, $as(self::OTHER, 'archiveThread')[1]['sessions']);
    $this->assertFalse($store->isArchived('thr_a', self::OWNER));
    $this->assertSame(1, $as(self::OWNER, 'archiveThread')[1]['sessions']);
    $this->assertTrue($store->isArchived('thr_a', self::OWNER));
    $as(self::OWNER, 'archiveThread', ['archived' => FALSE]);
    $this->assertFalse($store->isArchived('thr_a', self::OWNER));

    $this->assertSame(0, $as(self::OTHER, 'lockThread')[1]['sessions']);
    $this->assertFalse($store->isLocked('thr_a', self::OWNER));
    $as(self::OWNER, 'lockThread', ['page_node' => '12', 'page_url' => '/about']);
    $this->assertTrue($store->isLocked('thr_a', self::OWNER));
    $this->assertEquals(['url' => '/about', 'node' => '12'], $store->listThreads(self::OWNER)[0]['published']);
    $as(self::OWNER, 'lockThread', ['locked' => FALSE]);
    $this->assertFalse($store->isLocked('thr_a', self::OWNER));

    $this->assertFalse($as(self::OTHER, 'clearThread')[1]['sealed']);
    $this->assertFalse($store->isLocked('thr_a', self::OWNER));
    $this->assertTrue($as(self::OWNER, 'clearThread')[1]['sealed']);
    $this->assertTrue($store->isLocked('thr_a', self::OWNER));

    $memory = $this->container->get('flowdrop_memory.manager');
    $scope = (string) $store->sessionId('thr_a', self::OWNER);
    $memory->set('session', $scope, 'conversation', ['said'], NULL, 'entity');
    $this->assertFalse($as(self::OTHER, 'resetThread')[1]['memoryCleared']);
    $this->assertSame(['said'], $memory->get('session', $scope, 'conversation', NULL, 'entity'));
    $this->assertTrue($as(self::OWNER, 'resetThread')[1]['memoryCleared']);
    $this->assertNull($memory->get('session', $scope, 'conversation', NULL, 'entity'));

    // Deleted, and taken back: out of the list and in again.
    $as(self::OWNER, 'lockThread', ['locked' => FALSE]);
    $as(self::OWNER, 'archiveThread', ['archived' => FALSE]);
    [$first, $second, $third] = array_map(static fn(int $n): string => "0000000$n-0000-4000-8000-000000000000", [1, 2, 3]);
    $note = static fn(int $uid, string $number, bool $deleted): array => $as($uid, 'noteThreadDeleted', ['number' => $number, 'deleted' => $deleted]);
    $listed = static fn(): array => array_column($store->listThreads(self::OWNER), 'remoteId');
    $this->assertSame(400, $as(self::OWNER, 'noteThreadDeleted', ['deleted' => TRUE])[0]);
    $this->assertSame(0, $note(self::OTHER, $first, TRUE)[1]['sessions']);
    $this->assertSame(['thr_a'], $listed());
    $this->assertSame(1, $note(self::OWNER, $first, TRUE)[1]['sessions']);
    $this->assertSame([], $listed());
    $this->assertSame(410, $note(self::OTHER, $first, FALSE)[0]);
    $this->assertSame([], $listed());
    $this->assertSame(200, $note(self::OWNER, $first, FALSE)[0]);
    $this->assertSame(['thr_a'], $listed());
    // The same deletion arrives once more, late: it was taken back.
    $note(self::OWNER, $first, TRUE);
    $this->assertSame(['thr_a'], $listed());
    $this->assertSame(0, $as(self::OWNER, 'deleteThread', ['deletion' => $first])[1]['deleted']);
    // Somebody goes on in it: kept, whatever still arrives of that deletion.
    $note(self::OWNER, $second, TRUE);
    // An older one taken back, late, does not touch this one.
    $note(self::OWNER, $first, FALSE);
    $this->assertSame([], $listed());
    $door = $this->container->get('aincient_chat.turn_door');
    $this->assertSame('accepted', $door->enter(new TurnRequest($third, self::OWNER, 'thr_a', 'Hello'))['state']);
    $this->container->get('aincient_chat.turn_control')->release();
    $this->assertSame(0, $as(self::OWNER, 'deleteThread', ['deletion' => $second])[1]['deleted']);
    $this->assertSame([], $store->deletedBefore(time() + 10));

    // The console never came back to it: cron deletes it after its hour, and only it.
    $this->session('thr_gone', self::OWNER);
    $store->noteDeleted('thr_gone', self::OWNER, $first, TRUE);
    $door->finishDeleting();
    $this->assertNotNull($store->sessionId('thr_gone', self::OWNER), 'Not before the hour is over.');
    $session = $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->load($store->sessionId('thr_gone', self::OWNER));
    SessionThreadStore::write($session, ['ain_deleted' => ['number' => $first, 'at' => time() - 3700]] + $session->getMetadata());
    $door->finishDeleting();
    $this->assertNull($store->sessionId('thr_gone', self::OWNER));
    $this->assertNotNull($store->sessionId('thr_a', self::OWNER));

    $this->assertSame(0, $as(self::OTHER, 'deleteThread')[1]['deleted']);
    $this->assertNotNull($store->sessionId('thr_a', self::OWNER));
    $this->assertSame(1, $as(self::OWNER, 'deleteThread')[1]['deleted']);
    $this->assertNull($store->sessionId('thr_a', self::OWNER));
  }

  /**
   * Which routes need X-CSRF-Token: Atelier writes yes, reads and forms no.
   */
  public function testCsrfHeaderCoversAtelierWriteRoutes(): void {
    $routes = $this->container->get('router.route_provider');
    $requires = static fn(string $name): bool => $routes->getRouteByName($name)->hasRequirement(CsrfHeaderRouteSubscriber::REQUIREMENT);

    $this->assertTrue($requires('aincient_chat.chat'));
    $this->assertTrue($requires('aincient_chat.interrupt_resolve'));
    $this->assertTrue($requires('aincient_chat.account_save'));
    $this->assertFalse($requires('aincient_chat.threads'), 'A GET-only route is untouched.');
    $this->assertFalse($requires('system.csrftoken'), 'Core routes are untouched.');

    // Nothing of ours that accepts an unsafe method is left out, except forms.
    foreach ($routes->getAllRoutes() as $name => $route) {
      if (!str_starts_with($name, 'aincient') || array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->getMethods()) === []) {
        continue;
      }
      if ($route->hasDefault('_form') || $route->hasDefault('_entity_form') || $route->hasRequirement('_csrf_token')) {
        continue;
      }
      $this->assertTrue($route->hasRequirement(CsrfHeaderRouteSubscriber::REQUIREMENT), "$name requires X-CSRF-Token");
    }
  }

}
