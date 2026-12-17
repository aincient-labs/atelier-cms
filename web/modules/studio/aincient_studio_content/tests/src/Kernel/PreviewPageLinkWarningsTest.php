<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_content\Kernel;

use Drupal\aincient_studio_content\Plugin\AiCapability\PreviewPage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aincient_pages\Kernel\EditorialWorkflowTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * preview_page warns about the links it wrote that Checks would fail.
 *
 * With the Checks studio on, the dry-run draft runs through the SAME links
 * check (`aincient_audit.check.internal_links`) Checks runs after the save, so
 * a dangling `#anchor` comes back in the same turn — advisory: the op still
 * applies and the link is kept as written. A site path no page answers is not
 * written at all unless the user typed it (DECISIONS 0576).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PreviewPageLinkWarningsTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'options',
    'filter',
    'node',
    'key',
    'metatag',
    'token',
    'workflows',
    'content_moderation',
    'flowdrop_ui_components',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_session',
    'flowdrop_interrupt',
    'flowdrop_memory',
    'aincient_core',
    'atelier', 'aincient_pages',
    'aincient_audit',
    'aincient_chat', 'aincient_studio_content',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'aincient_pages']);
    if (\Drupal::entityTypeManager()->getStorage('workflow')->load('aincient_editorial') === NULL) {
      $this->setUpEditorialWorkflow(['aincient_page']);
    }
    $this->setCurrentUser($this->createUser(['administer aincient pages']));
    PreviewPage::resetChain();
  }

  /**
   * Runs the tool with the live draft wired in, as the workflow injects it.
   */
  private function runWired(array $ops, array $schema, ?string $userMessage = NULL): array {
    /** @var \Drupal\aincient_core\Capability\ExecutableCapabilityInterface $tool */
    $tool = $this->container->get('plugin.manager.aincient.capabilities')->createInstance('aincient_studio_content:preview_page');
    $tool->setContextValue('ops', $ops);
    $tool->setContextValue('page_state', ['live_page_state' => (string) json_encode($schema)]);
    if ($userMessage !== NULL) {
      $tool->setContextValue('user_message', $userMessage);
    }
    $tool->execute();
    $envelope = json_decode($tool->getReadableOutput(), TRUE);
    $this->assertIsArray($envelope, $tool->getReadableOutput());
    return $envelope;
  }

  /**
   * A fresh landing draft.
   */
  private static function blank(): array {
    return ['type' => 'landing', 'title' => 'Harbour Light', 'sections' => []];
  }

  /**
   * Case 01: a CTA to `#book` with no section anchored `book` is named, with
   * the anchors the page does have — and the op still lands unchanged.
   */
  public function testDanglingFragmentIsWarned(): void {
    $envelope = $this->runWired([
      ['op' => 'add_section', 'component' => 'hero', 'props' => ['heading' => 'Tours', 'anchor' => 'tours', 'cta_label' => 'Book', 'cta_url' => '#book']],
      ['op' => 'add_section', 'component' => 'cta', 'props' => ['heading' => 'Book a tour']],
    ], self::blank());

    $this->assertSame('applied', $envelope['status']);
    $this->assertSame('#book', $envelope['payload']['ops'][0]['props']['cta_url'], 'The link is kept as written.');
    $warnings = implode(' ', $envelope['payload']['warnings']);
    $this->assertStringContainsString('Link "#book" (hero [', $warnings);
    $this->assertStringContainsString('].cta_url) jumps to nothing', $warnings);
    $this->assertStringContainsString('section anchors now: #tours', $warnings);
    $this->assertStringContainsString('props:{anchor:"book"}', $warnings);
    $this->assertStringContainsString('Fix and re-send', $envelope['summary']);
    // The id the warning names is the one pinned on this call's add_section
    // op — the id the studio's apply keeps, so update_section {id} lands.
    $this->assertMatchesRegularExpression('/Link "#book" \(hero \[([^\]]+)\]\.cta_url\)/', $warnings);
    preg_match('/Link "#book" \(hero \[([^\]]+)\]\.cta_url\)/', $warnings, $m);
    $this->assertSame('add_section', $envelope['payload']['ops'][0]['op']);
    $this->assertNotEmpty($envelope['payload']['ops'][0]['id'] ?? NULL, 'New sections carry a pinned id.');
    $this->assertSame($envelope['payload']['ops'][0]['id'], $m[1]);
  }

  /**
   * The same link with the target anchored in the same call is clean.
   */
  public function testFragmentWithItsAnchorIsClean(): void {
    $envelope = $this->runWired([
      ['op' => 'add_section', 'component' => 'hero', 'props' => ['heading' => 'Tours', 'cta_label' => 'Book', 'cta_url' => '#book']],
      ['op' => 'add_section', 'component' => 'cta', 'props' => ['heading' => 'Book a tour', 'anchor' => 'book']],
    ], self::blank());

    $this->assertSame([], $envelope['payload']['warnings']);
  }

  /**
   * Case 02 (0576): a path no route or alias resolves, which the user never
   * typed, is not written — left empty, reported in links_left_empty, and the
   * note tells the agent to ask. A path that resolves is kept.
   */
  public function testInventedDeadPathIsLeftEmpty(): void {
    $envelope = $this->runWired([
      ['op' => 'add_section', 'component' => 'hero', 'props' => [
        'heading' => 'Lanterns',
        'cta_label' => 'Get tickets', 'cta_url' => '/tickets',
        'secondary_label' => 'Sign in', 'secondary_url' => '/user/login',
      ]],
    ], self::blank(), 'Make a homepage with a "Get tickets" button.');

    $this->assertSame('applied', $envelope['status']);
    $props = $envelope['payload']['ops'][0]['props'];
    $this->assertSame('', $props['cta_url'], 'The invented path never lands.');
    $this->assertSame('/user/login', $props['secondary_url'], 'A path the router answers is kept.');
    $this->assertSame([['href' => '/tickets', 'at' => 'hero.cta_url']], $envelope['links_left_empty']);
    $this->assertStringContainsString('ask where it should go', $envelope['note']);
    $this->assertSame([], $envelope['payload']['warnings']);
  }

  /**
   * A dead path left empty names the pages its words match (title or
   * address), so the agent can link the real one — offered, not linked.
   */
  public function testDeadPathSuggestsMatchingPages(): void {
    $this->setCurrentUser($this->createUser(['administer aincient pages', 'access content']));
    $tickets = \Drupal\node\Entity\Node::create(['type' => 'aincient_page', 'title' => 'Festival Tickets', 'status' => 1]);
    $tickets->save();
    \Drupal\node\Entity\Node::create(['type' => 'aincient_page', 'title' => 'About us', 'status' => 1])->save();

    $envelope = $this->runWired([
      ['op' => 'add_section', 'component' => 'hero', 'props' => ['heading' => 'Lanterns', 'cta_label' => 'Get tickets', 'cta_url' => '/buy-tickets']],
    ], self::blank(), 'Add a "Get tickets" button.');

    $this->assertSame('', $envelope['payload']['ops'][0]['props']['cta_url'], 'Still not linked by the tool.');
    $fits = $envelope['links_left_empty'][0]['pages_that_may_fit'] ?? [];
    $this->assertSame(['entity:node:' . $tickets->id()], array_column($fits, 'token'));
    $this->assertSame('Festival Tickets', $fits[0]['title']);
    $this->assertStringContainsString('pages_that_may_fit', $envelope['note']);
  }

  /**
   * The user's own typed path is theirs to keep (they may create the page
   * later); Checks reports it until the page exists. A longer path that only
   * starts with it is not "typed".
   */
  public function testUserTypedDeadPathIsKept(): void {
    $ops = [['op' => 'add_section', 'component' => 'hero', 'props' => ['heading' => 'Lanterns', 'cta_label' => 'Get tickets', 'cta_url' => '/tickets']]];

    $kept = $this->runWired($ops, self::blank(), 'Add a Get tickets button linking to /tickets, I will make that page later.');
    $this->assertSame('/tickets', $kept['payload']['ops'][0]['props']['cta_url']);
    $this->assertArrayNotHasKey('links_left_empty', $kept);
    $this->assertArrayNotHasKey('note', $kept);

    // A new request: the first call's dry run is not this one's draft.
    PreviewPage::resetChain();
    $dropped = $this->runWired($ops, self::blank(), 'Link the button to /tickets-2026.');
    $this->assertSame('', $dropped['payload']['ops'][0]['props']['cta_url']);
  }

  /**
   * A dead link the owner already has on the draft is theirs: an edit that
   * sends it back keeps it.
   */
  public function testOwnersExistingDeadLinkIsKept(): void {
    $draft = self::blank();
    $draft['sections'][] = ['id' => 'aaaa1111', 'component' => 'cta', 'props' => ['heading' => 'Old', 'cta_label' => 'Go', 'cta_url' => '/owner-link']];

    $envelope = $this->runWired([
      ['op' => 'update_section', 'id' => 'aaaa1111', 'props' => ['heading' => 'New', 'cta_label' => 'Go', 'cta_url' => '/owner-link']],
    ], $draft, 'Change the heading to New.');

    $this->assertSame('/owner-link', $envelope['payload']['ops'][0]['props']['cta_url']);
    $this->assertArrayNotHasKey('links_left_empty', $envelope);
  }

  /**
   * Without the wired message (an unwired graph) every dead path is
   * treated as invented.
   */
  public function testNoMessageMeansNothingTyped(): void {
    $envelope = $this->runWired([
      ['op' => 'add_section', 'component' => 'hero', 'props' => ['heading' => 'Hi', 'cta_label' => 'Go', 'cta_url' => '/nowhere']],
    ], self::blank());
    $this->assertSame('', $envelope['payload']['ops'][0]['props']['cta_url']);
  }

  /**
   * A broken link already on the draft is the owner's, not this call's: an
   * unrelated edit does not report it.
   */
  public function testExistingBrokenLinkIsNotThisCallsToFix(): void {
    $draft = self::blank();
    $draft['sections'][] = ['id' => 'aaaa1111', 'component' => 'cta', 'props' => ['heading' => 'Old', 'cta_label' => 'Go', 'cta_url' => '/owner-link']];

    $envelope = $this->runWired([
      ['op' => 'add_section', 'component' => 'hero', 'props' => ['heading' => 'Hi', 'cta_label' => 'Go', 'cta_url' => '#nowhere']],
    ], $draft);

    $warnings = implode(' ', $envelope['payload']['warnings']);
    $this->assertStringContainsString('#nowhere', $warnings);
    $this->assertStringNotContainsString('/owner-link', $warnings);
  }

  /**
   * Links are collected from link props and from Markdown / HTML link targets
   * in text; tokens and external URLs are not.
   */
  public function testWrittenLinksCollection(): void {
    $written = PreviewPage::writtenLinks([
      ['op' => 'add_section', 'component' => 'hero', 'props' => ['cta_url' => '/a?x=1#y', 'secondary_url' => 'entity:node:4']],
      ['op' => 'add_section', 'component' => 'markdown', 'props' => ['markdown' => 'See [b](/b), [c](#c) and [d](https://example.com/d).']],
      ['op' => 'set_content', 'body_md' => '<a href="/e">e</a>'],
      ['op' => 'add_section', 'component' => 'hero', 'props' => ['heading' => '#1 in town']],
    ]);
    $this->assertSame(['c'], array_keys($written['fragments']));
    $this->assertSame(['/a', '/b', '/e'], array_keys($written['paths']));
  }

}
