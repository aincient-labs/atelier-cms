<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\Controller\DraftsController;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * An agent's edits, through every way into a shared draft (0655): the push over
 * HTTP, the service an MCP server will use, and the chat's own tool. The same
 * edits get the same answers. A new entrance is one more case in
 * {@see entrances()}, and nothing else.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftEntrancesTest extends DraftEngineTestBase {

  private NodeInterface $node;

  private AccountInterface $anna;

  private AccountInterface $ben;

  private int $draft;

  protected function setUp(): void {
    parent::setUp();
    $this->node = $this->page();
    $this->anna = $this->createUser([...self::PERMS, 'use aincient_editorial transition submit_for_review'], 'anna');
    $this->ben = $this->editor('ben');
    $this->draft = $this->open($this->node, $this->anna)['draft'];
  }

  public static function entrances(): array {
    return ['HTTP' => ['http'], 'service' => ['service'], 'chat tool' => ['chat']];
  }

  /**
   * Send $ops as Anna's agent.
   *
   * @return list<string>
   *   What each was told: "done", or the refusal's code.
   */
  private function agent(string $entrance, array $ops, ?AccountInterface $as = NULL): array {
    $as ??= $this->anna;
    $this->setCurrentUser($as);
    return match ($entrance) {
      'http' => $this->overHttp($as, $ops),
      'service' => $this->overService($as, $ops),
      'chat' => $this->overChat($ops),
    };
  }

  private function overHttp(AccountInterface $as, array $ops): array {
    $channel = $this->channel($as, DraftChannels::MACHINE, 'agent');
    $request = Request::create('/', 'POST', content: json_encode([
      'target' => ['kind' => 'page', 'name' => (string) $this->node->id(), 'variant' => 'en'],
      'channel' => $channel,
      'seq' => 1,
      'draft' => $this->draft,
      'base_version' => (int) $this->draftRow($this->draft)['version'],
      'format' => self::FORMAT,
      'changes' => $ops,
    ]));
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->headers->set(DraftsController::PROTOCOL_HEADER, DraftsController::PROTOCOL);
    $response = $this->container->get('class_resolver')->getInstanceFromDefinition(DraftsController::class)->push($request);
    $body = json_decode((string) $response->getContent(), TRUE);
    return isset($body['error'])
      ? array_fill(0, count($ops), $body['code'])
      : array_map(static fn(array $c): string => $c['code'] ?? $c['result'], $body['changes']);
  }

  private function overService(AccountInterface $as, array $ops): array {
    $done = $this->container->get('aincient_core.drafts.agent')->edit(new DraftSender($as), 'mcp', $this->target($this->node), $this->draft, $ops);
    return self::told($ops, array_map(static fn(array $r): array => [$r['op'], $r['refusal']->code], $done['refused']));
  }

  private function overChat(array $ops): array {
    $result = $this->tool($ops);
    $refused = $result['payload']['written']['refused'];
    $stopped = $result['payload']['written']['stopped'];
    // The model hears every refusal the person sees.
    $this->assertSame(count($stopped === NULL ? $refused : $ops), $result['refused_count'] ?? 0);
    $this->assertSame([], $result['payload']['ops'], 'Nothing is left for the browser to apply.');
    if ($stopped !== NULL) {
      return array_fill(0, count($ops), $stopped['code']);
    }
    $codes = [];
    foreach ($ops as $op) {
      $hit = array_search($op['op'], array_column($refused, 'op'), TRUE);
      $codes[] = $hit === FALSE ? 'done' : $refused[$hit]['code'];
    }
    return $codes;
  }

  /**
   * One call of the chat's tool, as the workflow makes it.
   */
  private function tool(array $ops, array $state = []): array {
    $tool = $this->container->get('plugin.manager.aincient.capabilities')->createInstance('aincient_studio_content:preview_page');
    $tool->setContextValue('ops', $ops);
    $tool->setContextValue('page_state', $state + ['live_page_state' => '{"type":"landing","title":"An old copy"}', 'working_node_id' => (int) $this->node->id(), 'working_langcode' => 'en', 'working_draft' => $this->draft]);
    $tool->execute();
    $result = json_decode($tool->getReadableOutput(), TRUE);
    $this->assertIsArray($result, $tool->getReadableOutput());
    return $result;
  }

  private static function told(array $ops, array $refused): array {
    return array_map(static function (array $op) use ($refused): string {
      foreach ($refused as [$no, $code]) {
        if ($no === $op) {
          return $code;
        }
      }
      return 'done';
    }, $ops);
  }

  private function now(): array {
    return $this->document($this->draft, (int) $this->draftRow($this->draft)['version']);
  }

  #[DataProvider('entrances')]
  public function testAnEditGoesIntoTheDraftAsTheAgents(string $entrance): void {
    $hero = self::sectionId($this->now(), 0);
    $this->assertSame(['done', 'done'], $this->agent($entrance, [
      ['op' => 'set_meta', 'title' => 'By the agent'],
      ['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Hello']],
    ]));
    $this->assertSame('By the agent', $this->now()['title']);
    $this->assertSame('Hello', $this->now()['sections'][0]['props']['heading']);
    $who = $this->container->get('aincient_core.drafts.store')->tookPart($this->draftRow($this->draft));
    $this->assertSame([[(int) $this->anna->id(), TRUE]], array_map(static fn(array $w): array => [$w['sender'], $w['machine']], $who));
    $this->assertSame('About', $this->pages()->loadLatest((string) $this->node->id())['schema']['title'], 'No version of the page is saved.');
  }

  #[DataProvider('entrances')]
  public function testWhoMayNotWriteIsToldWhy(string $entrance): void {
    $edit = [['op' => 'set_meta', 'title' => 'No']];
    $pens = $this->container->get('aincient_core.drafts.pens');
    $this->setCurrentUser($this->ben);
    $this->assertNull($pens->choose($this->target($this->node), $this->draft, (int) $this->ben->id(), 'tie', DraftChannels::PERSON));
    $this->assertSame([WorkingCopyRefusal::WATCHING], $this->agent($entrance, $edit));
    $this->assertNull($pens->choose($this->target($this->node), $this->draft, (int) $this->ben->id(), 'untie', DraftChannels::PERSON));

    $guest = $this->createUser(['access content', 'use aincient studio content'], 'guest');
    $this->assertSame([WorkingCopyRefusal::NOT_ALLOWED], $this->agent($entrance, $edit, $guest));

    $this->setCurrentUser($this->anna);
    $this->pages()->transition((string) $this->node->id(), 'submit_for_review');
    $this->assertSame(['needs_review'], $this->agent($entrance, $edit));
    $this->assertSame('About', $this->now()['title']);
  }

  /**
   * An administrator reads a page in review like everybody else (0654).
   */
  #[DataProvider('entrances')]
  public function testReviewIsReadOnlyForAdministratorsToo(string $entrance): void {
    $edit = [['op' => 'set_meta', 'title' => 'By the administrator']];
    $admin = $this->createUser([], 'admin', TRUE);
    $this->setCurrentUser($this->anna);
    $this->pages()->transition((string) $this->node->id(), 'submit_for_review');
    $this->assertSame(['needs_review'], $this->agent($entrance, $edit, $admin));
    $head = fn(): NodeInterface => $this->container->get('aincient_pages.moderation')->loadLatestRevision((string) $this->node->id(), 'aincient_page', 'en');
    $this->assertFalse($head()->access('update', $admin));
    $this->assertTrue($head()->access('view', $admin));
    $this->assertFalse($this->pages()->loadLatest((string) $this->node->id())['can_edit']);

    $this->pages()->transition((string) $this->node->id(), 'reject');
    $this->assertTrue($head()->access('update', $admin));
    $this->assertSame(['done'], $this->agent($entrance, $edit, $admin));

    // Other content is as in any Drupal site.
    $this->assertTrue($this->container->get('entity_type.manager')->getAccessControlHandler('node')->createAccess('aincient_page', $admin));
  }

  #[DataProvider('entrances')]
  public function testALockedDraftIsSaid(string $entrance): void {
    $this->createRole(['start new shared draft'], 'starter');
    $this->anna->addRole('starter')->save();
    $this->act($this->anna, $this->target($this->node), $this->channel($this->anna), 1, $this->draft, DraftKind::START_NEW);
    $this->assertSame([WorkingCopyRefusal::LOCKED], $this->agent($entrance, [['op' => 'set_meta', 'title' => 'No']]));
  }

  /**
   * The agent on the server is told which edit was refused, and the others go in.
   */
  public function testWhatIsFineGoesInWithoutTheRefused(): void {
    foreach (['service', 'chat'] as $i => $entrance) {
      $this->assertSame(['done', 'title_too_long'], $this->agent($entrance, [
        ['op' => 'update_section', 'id' => self::sectionId($this->now(), 0), 'props' => ['heading' => "Fine $i"]],
        ['op' => 'set_meta', 'title' => str_repeat('x', 300)],
      ]));
      $this->assertSame("Fine $i", $this->now()['sections'][0]['props']['heading']);
      $this->assertSame('About', $this->now()['title']);
    }
  }

  /**
   * Two calls in one turn: the second sees the first, and what Ben wrote since
   * the turn began. The old copy in the prompt decides nothing.
   */
  public function testTheChatWritesOnThePageAsItIs(): void {
    $this->setCurrentUser($this->anna);
    $added = $this->tool([['op' => 'add_section', 'component' => 'cta', 'props' => ['heading' => 'Third']]]);
    $this->assertCount(3, $added['sections_now']);
    $this->assertSame(['sections.' . $added['sections_now'][2]['id']], array_column($added['payload']['written']['changes'], 'path'), 'One new section is one change.');
    $this->push($this->ben, $this->node, $this->channel($this->ben), 1, $this->draft, 2, [['op' => 'set_meta', 'title' => 'By Ben']]);
    $this->setCurrentUser($this->anna);
    $id = $added['sections_now'][2]['id'];
    $second = $this->tool([['op' => 'update_section', 'id' => $id, 'props' => ['heading' => 'Third, again']]]);
    $this->assertSame('applied', $second['status']);
    $this->assertSame(["sections.$id.props.heading"], array_column($second['payload']['written']['changes'], 'path'));
    $this->assertSame(['By Ben', 'Third, again'], [$this->now()['title'], $this->now()['sections'][2]['props']['heading']]);
    // One line for the agent, not one per call.
    $this->assertSame('1', (string) \Drupal::database()->query("SELECT COUNT(*) FROM {aincient_channel} WHERE [kind] = 'machine'")->fetchField());
  }

  /**
   * The model writes from the page it was shown: what somebody else put in
   * since stays, and it is told of it.
   */
  public function testWhatOthersWroteSinceTheTurnBeganStays(): void {
    $his = $this->channel($this->ben);
    [$hero, $cta] = [self::sectionId($this->now(), 0), self::sectionId($this->now(), 1)];
    $ben = function (int $seq, array $changes) use ($his): void {
      $this->push($this->ben, $this->node, $his, $seq, $this->draft, (int) $this->draftRow($this->draft)['version'], $changes);
      $this->setCurrentUser($this->anna);
    };
    $text = static fn(string ...$paragraphs): array => ['op' => 'update_section', 'id' => $cta, 'props' => ['subheading' => implode("\n\n", $paragraphs)]];
    $stored = fn(): string => $this->now()['sections'][1]['props']['subheading'];
    $ben(1, [$text('One.', 'Two.')]);
    $shown = ['working_draft_version' => (int) $this->draftRow($this->draft)['version']];
    $ben(2, [$text('One.', 'Two.', 'By Ben.'), ['op' => 'set_meta', 'title' => 'By Ben']]);

    $first = $this->tool([$text('One, tighter.', 'Two.')], $shown);
    $this->assertSame('applied', $first['status']);
    $this->assertSame("One, tighter.\n\nTwo.\n\nBy Ben.", $stored());
    $told = json_encode($first['changed_by_others']);
    $this->assertStringContainsString('By Ben.', $told);
    $this->assertStringContainsString('Page title', $told);

    // From here on it knows; nothing is told twice.
    $second = $this->tool([$text('One, tighter.', 'Two, too.', 'By Ben.')], $shown);
    $this->assertSame('applied', $second['status']);
    $this->assertArrayNotHasKey('changed_by_others', $second);
    $this->assertSame("One, tighter.\n\nTwo, too.\n\nBy Ben.", $stored());

    // Both in one paragraph: refused, and told how it reads now.
    $ben(3, [$text('One, by Ben.', 'Two, too.', 'By Ben.')]);
    $third = $this->tool([$text('One, by the agent.', 'Two, too.', 'By Ben.')], $shown);
    $this->assertSame('refused', $third['status']);
    $this->assertStringContainsString('One, by Ben.', json_encode($third['changed_by_others']));
    $this->assertStringStartsWith('One, by Ben.', $stored());
    $this->assertSame('applied', $this->tool([$text('One, by both.', 'Two, too.', 'By Ben.')], $shown)['status']);
    $this->assertStringStartsWith('One, by both.', $stored());
    $this->assertSame($hero, self::sectionId($this->now(), 0));
  }

  /**
   * The rows it adds get their ids when they are stored: still its own.
   */
  public function testItsOwnNewRowsAreNobodyElses(): void {
    $this->setCurrentUser($this->anna);
    $rows = static fn(string ...$questions): array => array_map(static fn(string $q): array => ['question' => $q, 'answer' => "About $q"], $questions);
    $added = $this->tool([['op' => 'add_section', 'component' => 'faq', 'props' => ['heading' => 'FAQ', 'questions' => $rows('One?', 'Two?')]]]);
    $this->assertSame('applied', $added['status'], json_encode($added));
    $this->assertArrayNotHasKey('changed_by_others', $added);
    $id = $added['sections_now'][2]['id'];
    $shown = ['working_draft_version' => (int) $this->draftRow($this->draft)['version']];
    $this->assertCount(2, $this->now()['sections'][2]['props']['questions']);

    // Ben changes one answer; she has a question added at the end.
    $items = $this->now()['sections'][2]['props']['questions'];
    $items[0]['answer'] = 'By Ben.';
    $this->push($this->ben, $this->node, $this->channel($this->ben), 1, $this->draft, $shown['working_draft_version'], [['op' => 'update_section', 'id' => $id, 'props' => ['questions' => $items], 'rows' => 'replace']]);
    $this->setCurrentUser($this->anna);
    $more = $this->tool([['op' => 'update_section', 'id' => $id, 'props' => ['questions' => $rows('One?', 'Two?', 'Three?')]]], $shown);
    $this->assertSame('applied', $more['status'], json_encode($more));
    $this->assertSame(['By Ben.', 'About Two?', 'About Three?'], array_column($this->now()['sections'][2]['props']['questions'], 'answer'));
    $told = json_encode($more['changed_by_others']);
    $this->assertStringContainsString('By Ben.', $told);
    $this->assertStringNotContainsString('Three?', $told);

    // He takes a question out and puts another one in: it hears of both.
    $shown = ['working_draft_version' => (int) $this->draftRow($this->draft)['version']];
    $items = $this->now()['sections'][2]['props']['questions'];
    $items[1] = ['question' => 'Wifi?', 'answer' => 'Free.'];
    $this->push($this->ben, $this->node, $this->channel($this->ben), 1, $this->draft, $shown['working_draft_version'], [['op' => 'update_section', 'id' => $id, 'props' => ['questions' => $items], 'rows' => 'replace']]);
    $this->setCurrentUser($this->anna);
    $told = $this->tool([['op' => 'set_meta', 'title' => 'New title']], $shown)['changed_by_others'];
    $this->assertStringContainsString('Wifi?', json_encode(array_column($told, 'now')));
    $this->assertStringContainsString('Two?', json_encode(array_column($told, 'removed')));
  }

  /**
   * "Section 2" is the one it was shown as the second.
   */
  public function testAPositionIsTheOneThatWasShown(): void {
    [$hero, $cta] = array_column($this->now()['sections'], 'id');
    $shown = ['working_draft_version' => (int) $this->draftRow($this->draft)['version']];
    $this->push($this->ben, $this->node, $this->channel($this->ben), 1, $this->draft, 1, [['op' => 'add_section', 'component' => 'cta', 'props' => ['heading' => 'On top']], ['op' => 'reorder', 'order' => [2, 0, 1]]]);
    $this->assertSame('On top', $this->now()['sections'][0]['props']['heading']);
    $this->setCurrentUser($this->anna);
    // The first is refused and left out; the numbers of the others stay.
    $result = $this->tool([
      ['op' => 'add_section', 'component' => 'cta', 'props' => ['heading' => 'After the hero'], 'after' => 0],
      ['op' => 'set_meta', 'title' => str_repeat('x', 300)],
      ['op' => 'remove_section', 'index' => 2],
    ], $shown);
    $this->assertSame('partially_applied', $result['status']);
    $this->assertSame(['On top', 'Welcome', 'After the hero'], array_map(static fn(array $s): string => $s['props']['heading'], $this->now()['sections']));
    $this->assertNotContains($cta, array_column($this->now()['sections'], 'id'));
    $this->assertContains($hero, array_column($this->now()['sections'], 'id'));
  }

  /**
   * While its person is asked about somebody else's draft nothing is written,
   * and the agent does not say it was.
   */
  public function testAtTheQuestionAboutTheDraftNothingIsWritten(): void {
    $this->setCurrentUser($this->anna);
    $result = $this->tool([['op' => 'set_meta', 'title' => 'No']], ['working_draft' => 0, 'working_draft_undecided' => TRUE]);
    $this->assertSame('refused', $result['status']);
    $this->assertNotNull($result['payload']['written']['stopped']);
  }

  /**
   * A draft named for a page the person cannot open gives nothing away.
   */
  public function testTheToolReadsNothingItsPersonMayNot(): void {
    $this->setCurrentUser($this->createUser(['use aincient studio content'], 'nobody'));
    $out = json_encode($this->tool([['op' => 'set_meta', 'title' => 'x']]));
    $this->assertStringNotContainsString('Welcome', $out);
    $this->assertStringNotContainsString('hero', $out);
  }

}
