<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\Controller\DraftsController;
use Drupal\aincient_core\Routing\CsrfHeaderRouteSubscriber;
use Drupal\aincient_core\WorkingCopy\Access\DraftGrants;
use Drupal\aincient_core\WorkingCopy\Engine\DraftDeferred;
use Drupal\aincient_core\WorkingCopy\Engine\DraftPolicy;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_drafts_test\TestTokenAuth;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * The shared drafts endpoints (plans/shared-drafts.md M2): who runs
 * processing. Requests go through the real HTTP kernel: routing, access,
 * the controller, JSON.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftEndpointsTest extends DraftEngineTestBase {

  private const ROUTES = ['aincient_core.drafts.channel', 'aincient_core.drafts.open', 'aincient_core.drafts.push', 'aincient_core.drafts.status', 'aincient_core.drafts.pen', 'aincient_core.drafts.look', 'aincient_core.drafts.progress', 'aincient_core.drafts.locked', 'aincient_core.drafts.versions', 'aincient_core.drafts.translate'];

  protected function setUp(): void {
    parent::setUp();
    $this->container->get('router.builder')->rebuild();
  }

  private static function hero(string $heading): array {
    return ['op' => 'update_section', 'index' => 0, 'props' => ['heading' => $heading]];
  }

  /**
   * One request through the HTTP kernel: with $account, a browser session
   * of that account (its cookie, and on writes its X-CSRF-Token unless
   * $csrf is FALSE), as the console sends it; otherwise $headers' login.
   *
   * @return array{0: \Symfony\Component\HttpFoundation\Response, 1: array}
   */
  private function call(string $method, string $path, ?array $body = NULL, ?AccountInterface $account = NULL, array $headers = [], bool $csrf = TRUE): array {
    $request = Request::create($path, $method, [], [], [], [], $body === NULL ? NULL : json_encode($body, JSON_THROW_ON_ERROR));
    $session = $this->container->get('session');
    $request->setSession($session);
    $session->set('uid', $account === NULL ? 0 : (int) $account->id());
    if ($account !== NULL) {
      $this->setCurrentUser($account);
      $request->cookies->set($this->container->get('session_configuration')->getOptions($request)['name'], $session->getId() ?: 'test-session');
      if ($csrf && $method !== 'GET') {
        $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY));
      }
    }
    $request->headers->set('Content-Type', 'application/json');
    $request->headers->set(DraftsController::PROTOCOL_HEADER, DraftsController::PROTOCOL);
    foreach ($headers as $name => $value) {
      $request->headers->set($name, $value);
    }
    $response = $this->container->get('http_kernel')->handle($request);
    $decoded = json_decode((string) $response->getContent(), TRUE);
    return [$response, is_array($decoded) ? $decoded : []];
  }

  private function openChannel(AccountInterface $account, array $body = []): string {
    [$response, $json] = $this->call('POST', '/atelier/drafts/channel', $body ?: ['type' => 'editor'], $account);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    return $json['channel'];
  }

  private function openDraft(NodeInterface $node, AccountInterface $account): array {
    [$response, $json] = $this->call('POST', '/atelier/drafts/open', ['target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en']], $account);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return $json;
  }

  private function pushBatch(NodeInterface $node, AccountInterface $account, string $channel, int $seq, int $draft, int $base, array $changes): array {
    return $this->call('POST', '/atelier/drafts/push', [
      'target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en'],
      'channel' => $channel,
      'seq' => $seq,
      'draft' => $draft,
      'base_version' => $base, 'format' => self::FORMAT,
      'changes' => $changes,
    ], $account);
  }

  private static function assertNoStore(Response $response): void {
    self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
  }

  /**
   * The policy form (m3-2) is a site setting, 
   */
  public function testTheSettingsRoute(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('aincient_core.shared_drafts_settings');
    $this->assertSame('/admin/config/aincient/drafts', $route->getPath());
    $this->assertSame('administer site configuration', $route->getRequirement('_permission'));
    $link = $this->container->get('plugin.manager.menu.link')->getDefinition('aincient_core.shared_drafts_settings');
    $this->assertSame(['system.admin_config_ui', 'aincient_core.shared_drafts_settings'], [$link['parent'], $link['route_name']], 'And it is in the menu, with the other Atelier settings.');
  }

  /**
   * R3.1: open on a language that is off answer as the front door
   * does (409 "this language is off", 0628), not 404 "No such page".
   */
  public function testOpenOnAPausedLanguage(): void {
    $node = $this->page();
    $lead = $this->createUser([...self::PERMS, DraftGrants::START_NEW], 'lead');
    $de = ['target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'de']];
    [$response, $json] = $this->call('POST', '/atelier/drafts/open', $de, $lead);
    $this->assertSame(409, $response->getStatusCode(), 'No German yet.');
    $this->assertSame('unwritten', $json['code']);
    $token = [TestTokenAuth::HEADER => (string) $lead->id()];
    [$response] = $this->call('POST', '/atelier/drafts/translate', $de, NULL, $token);
    $this->assertSame(403, $response->getStatusCode(), 'A machine needs the Record grant.');
    [$response] = $this->call('POST', '/atelier/drafts/translate', $de, $this->createUser(['access content'], 'stranger'));
    $this->assertSame(403, $response->getStatusCode());
    [$response, $json] = $this->call('POST', '/atelier/drafts/translate', $de, $lead);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(['target' => $de['target'], 'created' => TRUE], $json);
    [$response, $json] = $this->call('POST', '/atelier/drafts/translate', $de, $lead);
    $this->assertSame([200, FALSE], [$response->getStatusCode(), $json['created']]);
    [$response, $json] = $this->call('POST', '/atelier/drafts/open', $de, $lead);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->translation(FALSE);
    [$response, $json2] = $this->call('POST', '/atelier/drafts/translate', $de, $lead);
    $this->assertSame([409, $this->container->get('aincient_pages.draft_lifecycle')->explain('paused')], [$response->getStatusCode(), $json2['error']]);
    [$response, $json2] = $this->call('POST', '/atelier/drafts/open', $de, $lead);
    $this->assertSame(409, $response->getStatusCode());
    $this->assertSame($this->container->get('aincient_pages.draft_lifecycle')->explain('paused'), $json2['error']);
  }

  /**
   * Start new over HTTP: a batch of kind start_new through push.
   */
  public function testStartNewOverHttp(): void {
    $node = $this->page();
    $lead = $this->createUser([...self::PERMS, DraftGrants::START_NEW], 'lead');
    $draft = $this->openDraft($node, $lead);
    $channel = $this->openChannel($lead);
    [$response, $json] = $this->call('POST', '/atelier/drafts/push', [
      'target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en'],
      'kind' => 'start_new',
      'channel' => $channel,
      'seq' => 1,
      'draft' => $draft['draft'],
      'reason' => 'Fresh start',
    ], $lead);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('start_new', $json['kind']);
    $this->assertSame([['result' => 'done']], $json['changes']);
    $this->assertTrue($json['refetch']);
    $this->assertTrue($json['locked'], 'Opening the page now starts another draft.');
    [$response, $json] = $this->pushBatch($node, $lead, $channel, 2, $draft['draft'], 1, [self::hero('Late')]);
    $this->assertSame([409, 'locked'], [$response->getStatusCode(), $json['code']]);
  }

  /**
   * A draft in a format this code cannot read (0649): said why, and who may
   * Start new can, without opening it. A locked one is not shown either.
   */
  public function testAnUnreadableDraftOverHttp(): void {
    $node = $this->page();
    [$anna, $lead] = [$this->editor('anna'), $this->createUser([...self::PERMS, DraftGrants::START_NEW], 'lead')];
    $draft = $this->openDraft($node, $anna);
    $this->assertSame(self::FORMAT, $draft['format']);
    $this->pushBatch($node, $anna, $this->openChannel($anna), 1, $draft['draft'], 1, [self::hero('Hi')]);
    $this->container->get('database')->update('aincient_draft')->fields(['format' => 'page/99'])->execute();
    $target = ['target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en']];
    [$response, $json] = $this->call('POST', '/atelier/drafts/open', $target, $anna);
    $this->assertSame([409, 'unreadable', ['format' => 'page/99', 'newer' => TRUE]], [$response->getStatusCode(), $json['code'], $json['facts']]);
    $this->assertStringContainsString('newer version', $json['error']);
    [$response, $json] = $this->call('POST', '/atelier/drafts/open', $target, $lead);
    $this->assertSame([409, 'unreadable', $draft['draft']], [$response->getStatusCode(), $json['code'], $json['facts']['draft']]);

    [$response] = $this->call('POST', '/atelier/drafts/push', $target + ['kind' => 'start_new', 'channel' => $this->openChannel($lead), 'seq' => 1, 'draft' => $draft['draft']], $lead);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNotSame($draft['draft'], $this->openDraft($node, $lead)['draft']);
    [$response, $json] = $this->call('POST', '/atelier/drafts/locked', $target + ['draft' => $draft['draft']], $lead);
    $this->assertSame(409, $response->getStatusCode());
    $this->assertStringContainsString('newer version', $json['error']);
  }

  /**
   * Earlier versions over HTTP (0675): the list, what one would change in the
   * draft, and putting it in.
   */
  public function testEarlierVersionsOverHttp(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->openDraft($node, $anna);
    $channel = $this->openChannel($anna);
    $target = ['target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en']];
    $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Wrong')]);
    $this->call('POST', '/atelier/drafts/push', $target + ['kind' => 'record', 'channel' => $channel, 'seq' => 2, 'draft' => $draft['draft']], $anna);

    [$response, $json] = $this->call('POST', '/atelier/drafts/versions', $target, $anna);
    $this->assertSame([200, [(int) $node->getRevisionId()]], [$response->getStatusCode(), array_column($json['versions'], 'version')]);
    self::assertNoStore($response);
    $this->assertSame('Draft', $json['versions'][0]['state']);
    [$response, $json] = $this->call('POST', '/atelier/drafts/versions', $target + ['version' => (int) $node->getRevisionId(), 'draft' => $draft['draft']], $anna);
    $this->assertSame([200, ['Welcome'], []], [$response->getStatusCode(), array_column($json['changes'], 'text'), $json['dropped']]);
    [$response, $json] = $this->call('POST', '/atelier/drafts/push', $target + ['kind' => 'version', 'channel' => $channel, 'seq' => 3, 'draft' => $draft['draft'], 'from' => $json['version'], 'seen' => $json['seen']], $anna);
    $this->assertSame([200, [['result' => 'done']], TRUE], [$response->getStatusCode(), $json['changes'], $json['refetch']]);
    [$response, $json] = $this->call('POST', '/atelier/drafts/versions', $target + ['version' => 999999, 'draft' => $draft['draft']], $anna);
    $this->assertSame([404, 'missing'], [$response->getStatusCode(), $json['code']]);
    [$response] = $this->call('POST', '/atelier/drafts/versions', $target, $this->createUser(['access content'], 'nobody'));
    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * The pen over HTTP (0658): looking says who is there; tying is for people,
   * and a tied pen answers others with a code their editor understands.
   */
  public function testThePenOverHttp(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('Anna'), $this->editor('Ben')];
    $draft = $this->openDraft($node, $anna);
    $this->assertNull($draft['who']['tied']);
    $target = ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en'];
    $pen = fn(array $body, ?AccountInterface $who, array $headers = []): array => $this->call('POST', '/atelier/drafts/pen', $body + ['target' => $target, 'draft' => $draft['draft']], $who, $headers);
    [$response, $json] = $this->call('POST', '/atelier/drafts/look', ['target' => $target, 'draft' => $draft['draft']], $ben);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['Anna', 'Ben', 'Ben'], array_column($json['who']['actors'], 'name'), 'Anna opened it; Ben, and the assistant only Ben sees.');

    [$response, $json] = $pen(['do' => 'tie'], $anna);
    $this->assertSame([200, TRUE, NULL], [$response->getStatusCode(), $json['who']['tied']['you'], $json['who']['refusal']], (string) $response->getContent());
    self::assertNoStore($response);
    [$response, $json] = $pen(['do' => 'tie', 'who' => 'assistant'], $ben);
    $this->assertSame([409, 'Only Anna can write right now.', 'Anna'], [$response->getStatusCode(), $json['error'], $json['who']['tied']['name']]);
    [$response, $json] = $this->pushBatch($node, $ben, $this->openChannel($ben), 1, $draft['draft'], 1, [self::hero('Around')]);
    $this->assertSame([409, 'watching'], [$response->getStatusCode(), $json['code']]);
    [, $json] = $this->pushBatch($node, $anna, $this->openChannel($anna), 1, $draft['draft'], 1, [self::hero('Around')]);
    $this->assertSame([TRUE, NULL], [$json['who']['tied']['writing'], $json['who']['refusal']], 'The answer to an edit says who is there.');
    [$response, $json] = $pen(['do' => 'ask'], $ben);
    $this->assertSame('Only Anna can write right now.', $json['who']['refusal']['reason']);
    [, $json] = $pen(['do' => 'untie'], $anna);
    $this->assertNull($json['who']['tied']);

    [$response] = $pen(['do' => 'tie'], NULL, [TestTokenAuth::HEADER => (string) $anna->id()]);
    $this->assertSame(403, $response->getStatusCode(), 'An agent never ties a pen itself.');
    [$response] = $pen(['do' => 'tie'], $this->createUser(['access content'], 'stranger'));
    $this->assertSame(403, $response->getStatusCode());
    foreach ([['do' => 'steal'], ['do' => 'tie', 'who' => 'Ben'], ['do' => 'tie', 'draft' => 'x']] as $bad) {
      $this->assertSame(400, $pen($bad, $anna)[0]->getStatusCode());
    }
    $this->assertSame(404, $pen(['do' => 'tie', 'draft' => 999999], $anna)[0]->getStatusCode());
  }

  /**
   * m2-4: signed in, every write needs the CSRF header from a session,
   * never cached.
   */
  public function testRouteAccessAndCaching(): void {
    $provider = $this->container->get('router.route_provider');
    foreach (self::ROUTES as $name) {
      $route = $provider->getRouteByName($name);
      $this->assertSame('TRUE', $route->getRequirement('_user_is_logged_in'));
      $this->assertTrue($route->getOption('no_cache'));
      $this->assertNull($route->getOption('_auth'), 'Any login method the site enables (0627).');
      if ($route->getMethods() === ['POST']) {
        $this->assertSame('TRUE', $route->getRequirement(CsrfHeaderRouteSubscriber::REQUIREMENT), $name);
      }
    }
    $this->setCurrentUser(new AnonymousUserSession());
    [$response] = $this->call('GET', '/atelier/drafts/status?channel=x');
    $this->assertSame(403, $response->getStatusCode(), 'Anonymous: refused.');
    [$response] = $this->call('POST', '/atelier/drafts/channel', []);
    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * Status is never served from the page cache: its route is `no_cache`,
   * so the page cache's response policy denies it, and its response is not
   * cacheable (the dynamic page cache never stores it).
   */
  public function testStatusIsNeverCached(): void {
    $anna = $this->editor('anna');
    $node = $this->page();
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    [$response, $before] = $this->call('GET', '/atelier/drafts/status?channel=' . $channel);
    $this->assertSame([], $before['answers']);
    $this->assertNoStore($response);
    $this->assertNull($response->headers->get('X-Drupal-Cache'));
    $this->assertNull($response->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertNotInstanceOf('Drupal\Core\Cache\CacheableResponseInterface', $response);

    $request = Request::create('/atelier/drafts/status');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'aincient_core.drafts.status');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $this->container->get('router.route_provider')->getRouteByName('aincient_core.drafts.status'));
    $this->container->get('request_stack')->push($request);
    $this->assertSame(ResponsePolicyInterface::DENY, $this->container->get('page_cache_response_policy')->check($response, $request));
    $this->container->get('request_stack')->pop();

    $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    [, $after] = $this->call('GET', '/atelier/drafts/status?channel=' . $channel);
    $this->assertCount(1, $after['answers'], 'The second call sees the new row.');
  }

  /**
   * 0630: a browser session is a person unless it asks to be a machine; any
   * other login method is always a machine.
   */
  public function testTheLoginMethodDecidesTheKind(): void {
    $anna = $this->editor('anna');
    [$response, $json] = $this->call('POST', '/atelier/drafts/channel', [], $anna);
    $this->assertSame(201, $response->getStatusCode());
    $this->assertSame('person', $json['kind']);
    $this->assertNoStore($response);
    [, $json] = $this->call('POST', '/atelier/drafts/channel', ['kind' => 'machine', 'type' => 'chat'], $anna);
    $this->assertSame('machine', $json['kind'], 'Asking to be a machine only narrows.');

    $ben = $this->editor('ben');
    $this->setCurrentUser(new AnonymousUserSession());
    [$response, $json] = $this->call('POST', '/atelier/drafts/channel', ['kind' => 'person'], NULL, [TestTokenAuth::HEADER => (string) $ben->id()]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('machine', $json['kind'], 'A token login is a machine, whatever it says.');
    $row = $this->container->get('aincient_core.drafts.channels')->get($json['channel']);
    $this->assertSame((int) $ben->id(), (int) $row['uid']);

    [$response] = $this->call('POST', '/atelier/drafts/channel', ['kind' => 'robot'], $anna);
    $this->assertSame(400, $response->getStatusCode());

    // No credential at all (an account PHP set): a machine, never a person.
    $this->setCurrentUser($anna);
    $request = Request::create('/atelier/drafts/channel', 'POST', [], [], [], [], '{}');
    $request->headers->set(DraftsController::PROTOCOL_HEADER, DraftsController::PROTOCOL);
    $request->setSession($this->container->get('session'));
    $this->container->get('session')->set('uid', 0);
    $json = json_decode((string) $this->container->get('http_kernel')->handle($request)->getContent(), TRUE);
    $this->assertSame('machine', $json['kind']);
  }

  /**
   * A browser session's write without its X-CSRF-Token is refused (0511).
   */
  public function testASessionWriteNeedsTheCsrfHeader(): void {
    $anna = $this->editor('anna');
    [$response] = $this->call('POST', '/atelier/drafts/channel', [], $anna, [], FALSE);
    $this->assertSame(403, $response->getStatusCode());
    [$response] = $this->call('POST', '/atelier/drafts/channel', [], $anna);
    $this->assertSame(201, $response->getStatusCode());
  }

  /**
   * 0629: an account opens at most so many channels an hour.
   */
  public function testOpeningChannelsIsLimited(): void {
    $this->config(DraftPolicy::CONFIG)->set('limits.channels_per_hour', 2)->save();
    $anna = $this->editor('anna');
    $this->openChannel($anna);
    $this->openChannel($anna);
    [$response, $json] = $this->call('POST', '/atelier/drafts/channel', [], $anna);
    $this->assertSame(429, $response->getStatusCode());
    $this->assertSame('3600', $response->headers->get('Retry-After'));
    $this->assertStringContainsString('at most 2 an hour', $json['error']);
    $this->openChannel($this->editor('ben'));
  }

  public function testOpenNeedsEditAccess(): void {
    $node = $this->page();
    $reader = $this->createUser(['access content', 'use aincient studio content']);
    [$response] = $this->call('POST', '/atelier/drafts/open', ['target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en']], $reader);
    $this->assertSame(403, $response->getStatusCode());
    [$response] = $this->call('POST', '/atelier/drafts/open', ['target' => ['kind' => 'page', 'name' => '99999', 'variant' => 'en']], $this->editor('anna'));
    $this->assertSame(404, $response->getStatusCode());
    [$response] = $this->call('POST', '/atelier/drafts/open', ['target' => 'page'], $this->editor('ben'));
    $this->assertSame(400, $response->getStatusCode());
    $draft = $this->openDraft($node, $this->editor('cleo'));
    $this->assertSame(1, $draft['version']);
    $this->assertSame(['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en'], $draft['target']);
    $this->assertSame('Welcome', $draft['document']['sections'][0]['props']['heading']);
  }

  /**
   * m2-1: a free page answers with the batch's outcome in the same request.
   */
  public function testPushAnswersInline(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    [$response, $json] = $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNoStore($response);
    $this->assertSame('done', $json['state']);
    $this->assertSame([['result' => 'done']], $json['changes']);
    $this->assertSame(2, $json['version']);
    $this->assertFalse($json['refetch']);

    [$response, $again] = $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertSame(200, $response->getStatusCode(), 'A resend gets the first answer.');
    $this->assertSame($json['op'], $again['op']);
    [$response, $json] = $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Other tab')]);
    $this->assertSame([409, 'channel'], [$response->getStatusCode(), $json['code']]);

    [$response, $json] = $this->pushBatch($node, $anna, $channel, 2, $draft['draft'], 2, [['op' => 'update_section', 'index' => 9, 'props' => ['heading' => 'x']]]);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('rejected', $json['changes'][0]['result']);
    $this->assertTrue($json['refetch']);
  }

  /**
   * Refusals carry the front door's status and reason; nothing is stored.
   */
  public function testPushRefusals(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    [$response, $json] = $this->pushBatch($node, $ben, $channel, 1, $draft['draft'], 1, [self::hero('Hi')]);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertStringContainsString('not yours', $json['error']);
    $this->assertNoStore($response);
    $this->assertSame('channel', $json['code']);
    [$response] = $this->call('POST', '/atelier/drafts/push', ['channel' => $channel], $anna);
    $this->assertSame(400, $response->getStatusCode());
    [$response] = $this->call('POST', '/atelier/drafts/push', NULL, $anna);
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame(0, (int) \Drupal::database()->select('aincient_op')->countQuery()->execute()->fetchField());
  }

  /**
   * h-4a2: a request that names no protocol, or another one, is refused on
   * every path before anything else is read, always in the same shape.
   */
  public function testAnotherProtocolIsRefusedEverywhere(): void {
    $anna = $this->editor('anna');
    foreach (self::ROUTES as $name) {
      $route = $this->container->get('router.route_provider')->getRouteByName($name);
      foreach (['0', '2', ''] as $speaks) {
        [$response, $json] = $this->call($route->getMethods()[0], $route->getPath(), NULL, $anna, [DraftsController::PROTOCOL_HEADER => $speaks]);
        $this->assertSame([409, 'protocol', ['speaks' => DraftsController::PROTOCOL]], [$response->getStatusCode(), $json['code'], $json['facts']], "$name, speaking \"$speaks\"");
        $this->assertIsString($json['error']);
        self::assertNoStore($response);
      }
    }
  }

  /**
   * The console names the protocol and the codes in its own code, which a tab
   * from before an update goes on running: both change together.
   */
  public function testTheConsoleSpeaksIt(): void {
    $src = $this->container->get('extension.list.module')->getPath('aincient_chat') . '/chat-ui/src/';
    $this->assertStringContainsString('DRAFTS_PROTOCOL = "' . DraftsController::PROTOCOL . '"', file_get_contents($src . 'draft-channel.ts'));
    $this->assertStringContainsString('"' . DraftsController::PROTOCOL_HEADER . '": DRAFTS_PROTOCOL', file_get_contents($src . 'draft-channel.ts'));
    preg_match('/const WORDS[^{]*\{\n(.*?)\n\};/s', file_get_contents($src . 'draft-words.ts'), $table);
    preg_match_all('/^  (\w+):/m', $table[1], $worded);
    $codes = array_values((new \ReflectionClass(WorkingCopyRefusal::class))->getConstants());
    $this->assertEqualsCanonicalizing($codes, $worded[1], 'Every code is worded there, or left to the server with null.');
  }

  /**
   * 0629: while another request of the channel is in the front door, 503
   * "send this same batch again" with Retry-After: 1.
   */
  public function testABusyChannelIs503WithRetryAfter(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    $this->holdChannel($channel);
    [$response, $json] = $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame('1', $response->headers->get('Retry-After'));
    $this->assertStringContainsString('same seq', $json['error']);
    $this->release();
    [$response] = $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertSame(200, $response->getStatusCode());
  }

  /**
   * m2-1 + m2-2: under a held page lock a push answers 202 queued at once;
   * status answers the current rows at once; after the response (kernel
   * terminate) the batch is processed, and status then says done.
   */
  public function testABusyPageAnswers202AndFinishesAfterTheResponse(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    $this->holdLock($node);

    $started = microtime(TRUE);
    [$response, $json] = $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertLessThan(1.0, microtime(TRUE) - $started, 'The push never waits on the lock.');
    $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('queued', $json['state']);
    $this->assertSame(1, $json['seq']);

    $started = microtime(TRUE);
    [$response, $status] = $this->call('GET', '/atelier/drafts/status?channel=' . $channel);
    $elapsed = microtime(TRUE) - $started;
    $this->assertSame(200, $response->getStatusCode());
    $this->assertLessThan(0.05, $elapsed, sprintf('Status under a held lock answered in %.1f ms.', $elapsed * 1000));
    $this->assertSame('queued', $status['answers'][0]['state']);

    $this->release();
    $this->assertContains('aincient_core.drafts.deferred', $this->container->getParameter('kernel.destructable_services'), 'Runs on kernel terminate.');
    $this->assertFalse($this->container->get('aincient_core.drafts.deferred')->add($this->target($node)), 'A SAPI that cannot end the response first (CLI, mod_php) defers nothing.');
    $this->assertSame('queued', $this->row($json['op'])['state']);
    // The client's next status check finishes it.
    [, $status] = $this->call('GET', '/atelier/drafts/status?channel=' . $channel);
    $this->assertSame('done', $status['answers'][0]['state']);
    $this->assertSame([['result' => 'done']], $status['answers'][0]['changes']);
    $this->assertSame(2, $status['answers'][0]['version']);
  }

  /**
   * Where PHP ends the response first (PHP-FPM), the page is processed on
   * terminate; the wait is bounded, a page still busy is left to status/cron.
   */
  public function testAfterTheResponseWhereTheSapiAllowsIt(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    // As on PHP-FPM: the push itself leaves the page for after the response.
    $deferred = new DraftDeferred($this->container->get('aincient_core.drafts.processor'), $this->container->get('logger.channel.aincient_core'), TRUE);
    $this->container->set('aincient_core.drafts.deferred', $deferred);
    $this->container->set('aincient_core.drafts.writer', NULL);
    $this->holdLock($node);
    [$response, $json] = $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertSame(202, $response->getStatusCode());
    $this->assertSame('queued', $json['state']);
    $this->release();
    $deferred->destruct();
    $this->assertSame('done', $this->row($json['op'])['state'], 'The push deferred its page; terminate processed it.');

    // Bounded: a page still busy at terminate is left for status or cron.
    $this->holdLock($node);
    [, $json] = $this->pushBatch($node, $anna, $channel, 2, $draft['draft'], 2, [self::hero('Again')]);
    $started = microtime(TRUE);
    $deferred->destruct();
    $this->assertLessThan(4.0, microtime(TRUE) - $started, 'Never a blocking wait on the lock.');
    $this->assertSame('queued', $this->row($json['op'])['state']);
    $this->release();
  }

  /**
   * 0630 on every batch: a token login may not send on a person channel.
   */
  public function testATokenLoginMayNotUseAPersonChannel(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $person = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    $this->setCurrentUser(new AnonymousUserSession());
    $token = [TestTokenAuth::HEADER => (string) $anna->id()];
    $batch = ['target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en'], 'channel' => $person, 'seq' => 1, 'draft' => $draft['draft'], 'base_version' => 1, 'format' => self::FORMAT, 'changes' => [self::hero('Hi')]];
    [$response, $json] = $this->call('POST', '/atelier/drafts/push', $batch, NULL, $token);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertStringContainsString('machine channel', $json['error']);
    [, $opened] = $this->call('POST', '/atelier/drafts/channel', [], NULL, $token);
    [$response, $json] = $this->call('POST', '/atelier/drafts/push', ['channel' => $opened['channel']] + $batch, NULL, $token);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('done', $json['state']);
  }

  /**
   * The cookie provider is what makes a person (0630); a token wins over a
   * cookie when its provider comes first, as in core's AuthenticationManager.
   */
  public function testTheCookieLoginIsThePerson(): void {
    $login = $this->container->get('aincient_core.drafts.login');
    $request = Request::create('/atelier/drafts/channel', 'POST');
    $this->assertNull($login->isPerson($request), 'No credential: decided elsewhere (a machine).');
    $name = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($name, 'abc');
    $this->assertTrue($login->isPerson($request), 'A session cookie is a person.');
    $request->headers->set(TestTokenAuth::HEADER, '2');
    $this->assertFalse($login->isPerson($request), 'A token is a machine.');
  }

  /**
   * m2-4: an account that may edit no drafts cannot even open a channel.
   */
  public function testEndpointsNeedDraftAccess(): void {
    $subscriber = $this->createUser(['access content']);
    [$response] = $this->call('POST', '/atelier/drafts/channel', [], $subscriber);
    $this->assertSame(403, $response->getStatusCode());
    [$response] = $this->call('GET', '/atelier/drafts/status?channel=x', NULL, $subscriber);
    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * m2-2: status processes what is still queued (a terminate that never
   * ran), answers only after `after`, and only to the channel's owner.
   */
  public function testStatusProcessesAndAnswersTheOwnerOnly(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('One')]);
    // Stored by a request that died before processing.
    $op = $this->intake($anna, $node, $channel, 2, $draft['draft'], 2, [self::hero('Two')]);
    $this->assertSame('queued', $this->row($op->op)['state']);

    [$response, $json] = $this->call('GET', '/atelier/drafts/status?channel=' . $channel, NULL, $ben);
    $this->assertSame(403, $response->getStatusCode(), 'Reasons name people: owners only.');
    $this->assertSame('queued', $this->row($op->op)['state'], 'A refused status processes nothing.');

    [$response, $json] = $this->call('GET', '/atelier/drafts/status?channel=' . $channel . '&after=1', NULL, $anna);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertCount(1, $json['answers']);
    $this->assertSame(2, $json['answers'][0]['seq']);
    $this->assertSame('done', $json['answers'][0]['state']);
    $this->assertSame(3, $json['answers'][0]['version']);

    [, $json] = $this->call('GET', '/atelier/drafts/status?channel=' . $channel, NULL, $anna);
    $this->assertSame([1, 2], array_column($json['answers'], 'seq'));
    [$response] = $this->call('GET', '/atelier/drafts/status?channel=' . $channel . '&after=-1', NULL, $anna);
    $this->assertSame(400, $response->getStatusCode());
  }

  /**
   * S10 (m2-3): a batch stored, the request killed before processing; cron
   * finishes it.
   */
  public function testS10CronFinishesAKilledRequest(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    $op = $this->intake($anna, $node, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);

    $this->setCurrentUser(new AnonymousUserSession());
    $this->container->get('module_handler')->invoke('aincient_core', 'cron');
    $row = $this->row($op->op);
    $this->assertSame('done', $row['state']);
    $this->assertSame('applied', $row['outcome'], 'Judged as the batch owner, not as cron.');
    $this->assertSame('Hello', $this->document($draft['draft'], 2)['sections'][0]['props']['heading']);
  }

  /**
   * Whoever opens the page or looks at it sees a change that was stored and
   * not processed, its sender gone (0661); a busy page keeps nobody waiting.
   */
  public function testOpeningAndLookingPickUpWhatWaits(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna)['draft'];
    $this->intake($anna, $node, $channel, 1, $draft, 1, [self::hero('Last words')]);
    $opened = $this->openDraft($node, $ben);
    $this->assertSame([$draft, 2], [$opened['draft'], $opened['version']]);
    $this->assertSame('Last words', $opened['document']['sections'][0]['props']['heading']);

    $look = fn(): array => $this->call('POST', '/atelier/drafts/look', ['target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en'], 'draft' => $draft], $ben);
    $op = $this->intake($anna, $node, $channel, 2, $draft, 2, [self::hero('And more')]);
    $this->holdLock($node);
    $started = microtime(TRUE);
    $this->assertSame(2, $look()[1]['version']);
    $this->assertLessThan(2.0, microtime(TRUE) - $started);
    $this->release();
    $this->assertSame(3, $look()[1]['version']);
    $this->assertSame('applied', $this->row($op->op)['outcome'], 'Judged as Anna.');
  }

  /**
   * Cron skips a busy page and leaves it for the holder.
   */
  public function testCronSkipsABusyPage(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    $op = $this->intake($anna, $node, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    $this->holdLock($node);
    $started = microtime(TRUE);
    $this->container->get('module_handler')->invoke('aincient_core', 'cron');
    $this->assertLessThan(2.0, microtime(TRUE) - $started);
    $this->assertSame('queued', $this->row($op->op)['state']);
    $this->release();
    $this->container->get('module_handler')->invoke('aincient_core', 'cron');
    $this->assertSame('done', $this->row($op->op)['state']);
  }

  /**
   * The editor's Publish (m4-1): the draft is recorded as a version, then
   * that version goes live. The route takes it only pinned to a version and
   * without content of its own.
   */
  public function testPublishesARecordedVersion(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    [$response, $answer] = $this->call('POST', '/atelier/drafts/push', [
      'target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => ''],
      'channel' => $channel,
      'seq' => 2,
      'draft' => $draft['draft'],
      'kind' => 'record',
    ], $anna);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('done', $answer['changes'][0]['result']);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $recorded = (int) $storage->getLatestRevisionId($node->id());
    $this->assertStringStartsWith("vid:$recorded:", $this->openDraft($node, $anna)['page'], 'Open names the saved version.');
    $this->assertNotSame($draft['page'], $this->openDraft($node, $anna)['page']);
    $publish = fn(array $body): array => $this->call('POST', '/atelier/page/publish', ['node_id' => (string) $node->id()] + $body, $anna);

    [$response] = $publish([]);
    $this->assertSame(422, $response->getStatusCode(), 'Not without saying which version.');
    [$response] = $publish(['base_vid' => $recorded, 'schema' => $draft['document']]);
    $this->assertSame(422, $response->getStatusCode(), 'Not with content of its own.');
    [$response, $json] = $publish(['base_vid' => (int) $node->getRevisionId()]);
    $this->assertSame(409, $response->getStatusCode(), 'Not a version that is no longer the newest.');
    $this->assertArrayNotHasKey('lock_conflict', $json);
    [$response] = $publish(['base_vid' => $recorded]);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $storage->resetCache();
    $this->assertTrue($storage->load($node->id())->isPublished());
    $this->assertStringContainsString('Hello', (string) $storage->load($node->id())->get('field_page_content')->value);

    // The draft goes on: the next Record builds on the published version.
    $this->pushBatch($node, $anna, $channel, 3, $draft['draft'], 2, [self::hero('Hello again')]);
    [, $answer] = $this->call('POST', '/atelier/drafts/push', [
      'target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en'],
      'channel' => $channel,
      'seq' => 4,
      'draft' => $draft['draft'],
      'kind' => 'record',
    ], $anna);
    $this->assertSame('done', $answer['changes'][0]['result'], json_encode($answer));

    // A tab from before the update saves the whole page.
    foreach ([['schema' => ['type' => 'landing', 'title' => 'Old tab'], 'base_vid' => (int) $storage->getLatestRevisionId($node->id())], []] as $old) {
      [$response, $json] = $publish($old);
      $this->assertSame([422, 'reload'], [$response->getStatusCode(), $json['code'] ?? NULL]);
    }
    [$response, $json] = $this->call('POST', '/atelier/page/save', ['node_id' => (string) $node->id(), 'schema' => ['type' => 'landing', 'title' => 'Old tab']], $anna);
    $this->assertSame([422, 'reload'], [$response->getStatusCode(), $json['code'] ?? NULL]);
  }

  /**
   * A tab that names the version it read is told who wrote since, so it can
   * say who replaced its person's words.
   */
  public function testOpenNamesWhoWroteSince(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $ben = $this->editor('ben');
    $draft = $this->openDraft($node, $anna);
    $this->assertArrayNotHasKey('by', $draft, 'Nothing was asked.');
    $this->pushBatch($node, $anna, $this->openChannel($anna), 1, $draft['draft'], 1, [self::hero('Anna')]);
    $this->pushBatch($node, $ben, $this->openChannel($ben), 1, $draft['draft'], 2, [self::hero('Ben')]);
    $this->pushBatch($node, $ben, $this->openChannel($ben, ['kind' => 'machine', 'type' => 'chat']), 1, $draft['draft'], 3, [self::hero('Agent')]);
    $since = function (mixed $since, AccountInterface $account) use ($node): ?array {
      [$response, $json] = $this->call('POST', '/atelier/drafts/open', ['target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => 'en'], 'since' => $since], $account);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      return $json['by'] ?? NULL;
    };
    $id = $draft['draft'];
    $this->assertEqualsCanonicalizing([
      ['name' => 'ben', 'you' => FALSE, 'agent' => FALSE],
      ['name' => 'ben’s assistant', 'you' => FALSE, 'agent' => TRUE],
    ], $since(['draft' => $id, 'version' => 2], $anna));
    $this->assertSame([['name' => 'Your assistant', 'you' => TRUE, 'agent' => TRUE]], $since(['draft' => $id, 'version' => 3], $ben));
    $this->assertSame([], $since(['draft' => $id, 'version' => 4], $anna));
    // Of another draft, or no version at all: nothing to say, and no error.
    foreach ([['draft' => $id + 1, 'version' => 1], 'x', ['draft' => $id], ['draft' => $id, 'version' => '1']] as $odd) {
      $this->assertNull($since($odd, $anna));
    }
  }

  /**
   * Before joining (m4-3, 0626): who works on the draft, and whether there
   * is anything to decide. Asking opens no draft.
   */
  public function testProgressTellsWhoIsInTheDraft(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $ben = $this->editor('ben');
    $lead = $this->createUser([...self::PERMS, 'start new shared draft'], 'lead');
    $target = ['target' => ['kind' => 'page', 'name' => (string) $node->id(), 'variant' => '']];
    $ask = function (AccountInterface $account) use ($target): array {
      [$response, $json] = $this->call('POST', '/atelier/drafts/progress', $target, $account);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      self::assertNoStore($response);
      return $json;
    };
    $this->assertSame(['active' => NULL, 'locked' => 0, 'ask' => FALSE, 'may_start_new' => FALSE, 'owners' => []], $ask($ben));
    $this->assertSame(0, (int) \Drupal::database()->query('SELECT COUNT(*) FROM {aincient_draft}')->fetchField(), 'Asking opens nothing.');

    $channel = $this->openChannel($anna);
    $draft = $this->openDraft($node, $anna);
    $this->assertFalse($ask($ben)['ask'], 'An opened draft nobody typed in is nothing to ask about.');
    $this->pushBatch($node, $anna, $channel, 1, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertFalse($ask($anna)['ask'], 'Yours alone.');
    $seen = $ask($ben);
    $this->assertTrue($seen['ask']);
    $this->assertSame(['lead'], $seen['owners']);
    $this->assertTrue($seen['active']['unrecorded']);
    $person = $seen['active']['people'][0];
    $this->assertSame(['anna', FALSE, FALSE, TRUE], [$person['name'], $person['agent'], $person['you'], $person['live']]);
    $this->assertTrue($ask($lead)['may_start_new']);

    // Idle, but unrecorded: still to decide. Recorded and idle: not.
    $database = \Drupal::database();
    $database->update('aincient_op')->fields(['received' => 1000])->execute();
    $this->assertFalse($ask($ben)['active']['people'][0]['live']);
    $this->assertTrue($ask($ben)['ask']);
    $act = fn(AccountInterface $account, string $channel, int $seq, string $kind): array => $this->call('POST', '/atelier/drafts/push', $target + ['channel' => $channel, 'seq' => $seq, 'draft' => $draft['draft'], 'kind' => $kind], $account);
    $act($anna, $channel, 2, 'record');
    $this->assertFalse($ask($ben)['ask']);

    // The assistant of somebody else, then a lock over unrecorded work.
    $agent = $this->openChannel($anna, ['kind' => 'machine', 'type' => 'chat']);
    $this->pushBatch($node, $anna, $agent, 1, $draft['draft'], 2, [self::hero('Agent')]);
    $this->assertSame([TRUE], array_column($ask($ben)['active']['people'], 'agent'));
    $look = fn(int $id): array => $this->call('POST', '/atelier/drafts/look', $target + ['draft' => $id], $ben);
    [, $json] = $look($draft['draft']);
    $this->assertSame([3, NULL], [$json['version'], $json['locked']]);
    $act($lead, $this->openChannel($lead), 1, 'start_new');
    [, $json] = $look($draft['draft']);
    $this->assertStringStartsWith('Locked by lead', $json['locked']['reason']);
    $this->assertNull($ask($ben)['active'], 'Looking started no new draft.');
    $new = $this->openDraft($node, $anna);
    $this->pushBatch($node, $anna, $channel, 3, $new['draft'], 1, [self::hero('Again')]);
    $this->assertSame(1, $ask($ben)['locked']);

    // What the locked draft holds, to read and copy (m4-3b): the agent's
    // text, never the recorded one, and only for the page's editors.
    $read = fn(array $body, AccountInterface $account): array => $this->call('POST', '/atelier/drafts/locked', $target + $body, $account);
    [, $json] = $read([], $ben);
    $this->assertSame([$draft['draft']], array_column($json['drafts'], 'draft'));
    $this->assertStringStartsWith('Locked by lead', $json['drafts'][0]['reason']);
    [$response, $json] = $read(['draft' => $draft['draft']], $ben);
    self::assertNoStore($response);
    $this->assertContains('Agent', array_column($json['changes'], 'text'));
    $this->assertNotContains('Hello', array_column($json['changes'], 'text'));
    $this->assertStringContainsString('Agent', json_encode($json['document']));
    foreach ([$new['draft'], 999999] as $id) {
      [$response] = $read(['draft' => $id], $ben);
      $this->assertSame(404, $response->getStatusCode(), 'Only locked drafts of this page.');
    }

    // Neither tells anything about a page the account may not edit.
    [$response] = $look(999999);
    $this->assertSame(404, $response->getStatusCode());
    $other = $this->page();
    [$response] = $this->call('POST', '/atelier/drafts/look', ['target' => ['kind' => 'page', 'name' => (string) $other->id(), 'variant' => ''], 'draft' => $new['draft']], $ben);
    $this->assertSame(404, $response->getStatusCode(), 'Another page\'s draft.');
    $reader = $this->createUser(['access content', 'use aincient studio content'], 'reader');
    foreach (['progress', 'look', 'locked'] as $path) {
      [$response] = $this->call('POST', "/atelier/drafts/$path", $target + ['draft' => $new['draft']], $reader);
      $this->assertSame(403, $response->getStatusCode());
    }
  }

}
