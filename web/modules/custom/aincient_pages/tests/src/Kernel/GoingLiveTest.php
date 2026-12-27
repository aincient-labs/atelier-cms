<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftGrants;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a person sees before a page goes live or to review: the live page
 * against what goes live, who changed it, and that only this is saved (0653);
 * and what somebody still typing is told once the page is in review (0654).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class GoingLiveTest extends DraftEngineTestBase {

  private static function set(int $section, string $prop, string $value): array {
    return ['op' => 'update_section', 'index' => $section, 'props' => [$prop => $value]];
  }

  private function list(NodeInterface $node, AccountInterface $account): array {
    $this->setCurrentUser($account);
    $found = $this->container->get('aincient_pages.going_live')->of((string) $node->id(), 'aincient_page', NULL, $account);
    $this->assertIsArray($found);
    return $found;
  }

  /**
   * @return array<string, list<string>>
   *   The names by the label of the change.
   */
  private static function names(array $list): array {
    return array_column($list['changes'], 'by', 'label');
  }

  public function testTheListComparesWithTheLivePageAndNamesWhoChangedIt(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $first = $this->list($node, $anna);
    $this->assertTrue($first['first'], 'Nothing of it is live yet.');
    $this->assertCount(3, $first['changes'], 'The title and both sections.');

    $this->setCurrentUser($anna);
    $this->assertNotNull($this->pages()->publish((string) $node->id()));
    $this->assertSame([], $this->list($node, $anna)['changes'], 'It is live as it is.');

    $draft = $this->open($node, $anna)['draft'];
    $this->push($ben, $node, $this->channel($ben), 1, $draft, 1, [self::set(0, 'heading', 'Ben was here')]);
    $this->push($anna, $node, $this->channel($anna, DraftChannels::MACHINE, 'chat'), 1, $draft, 2, [self::set(1, 'subheading', 'By the assistant')]);
    $this->push($anna, $node, $this->channel($anna), 1, $draft, 3, [
      ['op' => 'add_section', 'component' => 'cta', 'props' => ['heading' => 'Third']],
    ]);

    $list = $this->list($node, $anna);
    $this->assertFalse($list['first']);
    $this->assertSame([], $list['others']);
    $this->assertSame($draft, $list['shown']['draft']);
    $this->assertSame(4, $list['shown']['version']);
    $texts = array_column($list['changes'], 'text');
    sort($texts);
    $this->assertSame(['Ben was here', 'By the assistant', 'Third'], $texts);
    $by = [];
    foreach ($list['changes'] as $change) {
      $by[$change['text']] = $change['by'];
    }
    $this->assertSame(['ben'], $by['Ben was here']);
    $this->assertSame(['Your assistant'], $by['By the assistant']);
    // The same list, as Ben reads it.
    $this->assertContains(['You'], self::names($this->list($node, $ben)));
    $this->assertContains(['anna’s assistant'], self::names($this->list($node, $ben)));

    // A change taken back is not in it; that Ben took part is not lost.
    $this->push($ben, $node, $this->channel($ben), 1, $draft, 4, [self::set(0, 'heading', 'Welcome')]);
    $list = $this->list($node, $anna);
    $this->assertNotContains('Ben was here', array_column($list['changes'], 'text'));
    $this->assertSame(['ben'], $list['others']);
  }

  /**
   * Another language going live says nothing of what this one waits with.
   */
  public function testAnotherLanguageGoingLiveHidesNobody(): void {
    $node = $this->page();
    $id = (string) $node->id();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $this->setCurrentUser($anna);
    $this->pages()->publish($id);
    $database = $this->container->get('database');
    $database->update('node_revision')->fields(['revision_timestamp' => 1000])->execute();
    $draft = $this->open($node, $anna)['draft'];
    $his = $this->channel($ben);
    $this->push($ben, $node, $his, 1, $draft, 1, [self::set(0, 'heading', 'Ben')]);
    $this->act($ben, $this->target($node), $his, 2, $draft, DraftKind::RECORD);
    $database->update('aincient_op')->fields(['received' => 2000])->execute();

    $this->setCurrentUser($this->editor('carla'));
    $german = ['title' => 'Über uns'] + $this->pages()->loadLatest($id, 'de')['schema'];
    $this->assertNotNull($this->pages()->publish($id, $german, 'de'));
    $list = $this->list($node, $anna);
    $this->assertSame([['ben']], array_values(self::names($list)));
    // Also once his edits are cleaned up: from the version he saved.
    $database->delete('aincient_op')->execute();
    $list = $this->list($node, $anna);
    $this->assertSame(['Ben'], array_column($list['changes'], 'text'));
    $this->assertSame(['ben'], $list['others'], 'And not Carla, who published another language.');
  }

  /**
   * What was in a draft that was set aside is not going live.
   */
  public function testAnEndedDraftCountsAsFarAsItWasSaved(): void {
    $node = $this->page();
    $target = $this->target($node);
    [$anna, $ben] = [$this->createUser([...self::PERMS, DraftGrants::START_NEW], 'anna'), $this->editor('ben')];
    $this->setCurrentUser($anna);
    $this->pages()->publish((string) $node->id());
    [$hers, $his] = [$this->channel($anna), $this->channel($ben)];
    $draft = $this->open($node, $anna)['draft'];
    $this->push($ben, $node, $his, 1, $draft, 1, [self::set(1, 'heading', 'Saved')]);
    $this->act($ben, $target, $his, 2, $draft, DraftKind::RECORD);
    $this->push($ben, $node, $his, 3, $draft, 2, [self::set(0, 'heading', 'Never saved')]);
    $this->act($anna, $target, $hers, 1, $draft, DraftKind::START_NEW);
    $next = $this->open($node, $anna);
    $this->push($anna, $node, $hers, 2, $next['draft'], $next['version'], [self::set(0, 'heading', 'Anna')]);
    $list = $this->list($node, $anna);
    $this->assertSame(['Anna' => ['You'], 'Saved' => ['ben']], array_column($list['changes'], 'by', 'text'));
  }

  /**
   * What visitors will not find any more is said, not only that a field
   * changed.
   */
  public function testWhatGoesAwayIsListed(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $schema = $this->pages()->loadLatest((string) $node->id())['schema'];
    $schema['sections'][0]['props']['subheading'] = 'Price 10';
    $schema['sections'][] = ['component' => 'markdown', 'props' => ['markdown' => "One.\n\nTwo.\n\nThree.\n\nFour."]];
    $this->pages()->publish((string) $node->id(), $schema);
    $opened = $this->open($node, $anna);
    $this->push($anna, $node, $this->channel($anna), 1, $opened['draft'], 1, [
      self::set(0, 'subheading', ''),
      self::set(0, 'heading', 'Replaced'),
      self::set(2, 'markdown', "One.\n\nNew."),
    ]);
    $changes = $this->list($node, $anna)['changes'];
    $gone = array_column($changes, 'gone', 'text');
    $this->assertSame('', $gone['Replaced'], 'A new text for an old one is a change.');
    $this->assertSame("Three.\n\nFour.", $gone['New.']);
    $this->assertSame('Price 10', $gone['']);
  }

  /**
   * A saved version keeps its edits' names, and names those who only took part.
   */
  public function testAfterASaveTheListIsStillAgainstTheLivePage(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $this->setCurrentUser($anna);
    $this->pages()->publish((string) $node->id());
    $draft = $this->open($node, $anna)['draft'];
    $this->push($ben, $node, $this->channel($ben), 1, $draft, 1, [self::set(0, 'heading', 'Ben')]);
    $this->act($anna, $this->target($node), $this->channel($anna), 1, $draft, DraftKind::RECORD);
    $list = $this->list($node, $anna);
    $this->assertSame(['Ben'], array_column($list['changes'], 'text'));
    $this->assertSame([['ben']], array_values(self::names($list)));
  }

  /**
   * Of a long text only the paragraphs that are new are listed.
   */
  public function testALongTextIsListedByParagraph(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $schema = $this->pages()->loadLatest((string) $node->id())['schema'];
    $schema['sections'][] = ['component' => 'markdown', 'props' => ['markdown' => "One.\n\nTwo.\n\nThree."]];
    $this->pages()->publish((string) $node->id(), $schema);
    $opened = $this->open($node, $anna);
    $this->push($anna, $node, $this->channel($anna), 1, $opened['draft'], 1, [self::set(2, 'markdown', "One.\n\nTwo, again.\n\nThree.")]);
    $this->assertSame(['Two, again.'], array_column($this->list($node, $anna)['changes'], 'text'));
  }

  /**
   * Only what was shown is saved: an edit or an outside save made since is
   * refused, with its own code.
   */
  public function testOnlyWhatWasShownIsSaved(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $target = $this->target($node);
    $draft = $this->open($node, $anna)['draft'];
    [$hers, $his] = [$this->channel($anna), $this->channel($ben)];
    $this->push($anna, $node, $hers, 1, $draft, 1, [self::set(0, 'heading', 'Anna')]);
    $shown = $this->list($node, $anna)['shown'];
    $this->push($ben, $node, $his, 1, $draft, 2, [self::set(1, 'heading', 'Ben')]);

    $answer = $this->act($anna, $target, $hers, 2, $draft, DraftKind::RECORD, ['shown' => $shown])['changes'][0];
    $this->assertSame(['rejected', WorkingCopyRefusal::NOT_AS_SHOWN], [$answer['result'], $answer['code']]);

    $shown = $this->list($node, $anna)['shown'];
    $schema = $this->pages()->loadLatest((string) $node->id())['schema'];
    $schema['sections'][1]['props']['subheading'] = 'Saved outside';
    $this->pages()->saveDraft($schema, (string) $node->id());
    $answer = $this->act($anna, $target, $hers, 3, $draft, DraftKind::RECORD, ['shown' => $shown])['changes'][0];
    $this->assertSame(WorkingCopyRefusal::NOT_AS_SHOWN, $answer['code']);

    $list = $this->list($node, $anna);
    $this->assertStringContainsString('Saved outside', implode("\n", array_column($list['changes'], 'text')), 'What Record would write, the outside save with it.');
    $this->assertSame('done', $this->act($anna, $target, $hers, 4, $draft, DraftKind::RECORD, ['shown' => $list['shown']])['changes'][0]['result']);

    $bad = $this->send($anna, $target, ['kind' => DraftKind::RECORD, 'channel' => $hers, 'seq' => 5, 'draft' => $draft, 'shown' => ['version' => 'x']]);
    $this->assertSame(WorkingCopyRefusal::MALFORMED, $bad->refusal?->code);
  }

  /**
   * In review nobody edits: who sent it there, not "you may not".
   */
  public function testWhoeverIsTypingIsToldWhoSentItToReview(): void {
    $node = $this->page();
    $anna = $this->createUser([...self::PERMS, 'use aincient_editorial transition submit_for_review'], 'anna');
    $ben = $this->editor('ben');
    $draft = $this->open($node, $anna)['draft'];
    $his = $this->channel($ben);
    $this->setCurrentUser($anna);
    $this->assertNotNull($this->pages()->transition((string) $node->id(), 'submit_for_review'));

    $refusal = $this->intake($ben, $node, $his, 1, $draft, 1, [self::set(0, 'heading', 'Ben')])->refusal;
    $this->assertSame('needs_review', $refusal?->code);
    $this->assertSame('anna', $refusal->facts['by']);
    $this->assertStringContainsString('Anna sent this page to review', $refusal->reason);
    $refusal = $this->intake($anna, $node, $this->channel($anna), 1, $draft, 1, [self::set(0, 'heading', 'Anna')])->refusal;
    $this->assertTrue($refusal?->facts['you']);

    // Somebody who may not edit pages at all is told nothing about it.
    $guest = $this->createUser(['access content'], 'guest');
    $this->assertSame(WorkingCopyRefusal::NOT_ALLOWED, $this->intake($guest, $node, $this->channel($guest), 1, $draft, 1, [self::set(0, 'heading', 'x')])->refusal?->code);
  }

  public function testTheEndpoint(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $ask = function (AccountInterface $account, array $body): array {
      $this->setCurrentUser($account);
      $controller = $this->container->get('class_resolver')->getInstanceFromDefinition('\Drupal\aincient_studio_content\Controller\GoingLiveController');
      $response = $controller->changes(Request::create('/', 'POST', content: json_encode($body)), 'aincient_page');
      return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE)];
    };
    [$status, $body] = $ask($anna, ['node_id' => $node->id()]);
    $this->assertSame(200, $status);
    $this->assertTrue($body['first']);
    $this->assertArrayHasKey('vid', $body['shown'], 'No shared draft: the saved version.');
    $this->assertSame(400, $ask($anna, [])[0]);
    // Never saved: what is on it, without a page to look at.
    [$status, $body] = $ask($anna, ['schema' => ['type' => 'landing', 'title' => 'New page', 'sections' => [['component' => 'cta', 'props' => ['heading' => 'Call us']]]]]);
    $this->assertSame(200, $status);
    $this->assertTrue($body['first']);
    $this->assertEqualsCanonicalizing(['New page', 'Call us'], array_column($body['changes'], 'text'));
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition('\Drupal\aincient_studio_content\Controller\GoingLiveController');
    $said = $controller->changes(Request::create('/', 'POST', content: json_encode(['schema' => ['type' => 'landing', 'title' => 'New page']])), 'aincient_page')->getContent();
    $this->assertStringContainsString('"shown":{}', $said, 'An object, also with nothing in it.');
    $this->assertSame(404, $ask($anna, ['node_id' => 99999])[0]);
    $this->assertSame(404, $ask($this->createUser([], 'nobody'), ['node_id' => $node->id()])[0], 'An unpublished page is not named.');
  }

  /**
   * What nobody touched is not in the list, also when a save today would write
   * it another way.
   */
  public function testAnOldPagesOwnValuesAreNoChange(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $id = (string) $node->id();
    $this->setCurrentUser($anna);
    $this->assertNotNull($this->pages()->publish($id, ['type' => 'landing', 'title' => 'Old', 'sections' => [
      ['id' => 'hero0001', 'component' => 'hero', 'props' => ['heading' => 'Hi', 'variant' => 'centered']],
      ['id' => 'tier0001', 'component' => 'pricing', 'props' => ['tiers' => [['name' => 'One', 'features' => 'KEEP', 'featured' => TRUE]]]],
    ]]));
    // As it was stored before rows had ids and types.
    $database = $this->container->get('database');
    foreach (['node__field_page_content', 'node_revision__field_page_content'] as $table) {
      foreach ($database->select($table, 'f')->fields('f', ['revision_id', 'field_page_content_value'])->condition('entity_id', $id)->execute()->fetchAllKeyed() as $vid => $json) {
        $json = preg_replace('/"id":"[a-z0-9]+",/', '', str_replace(['["KEEP"]', '"featured":true'], ['"KEEP\nTHIS"', '"featured":"yes"'], (string) $json));
        $database->update($table)->fields(['field_page_content_value' => $json])->condition('entity_id', $id)->condition('revision_id', $vid)->execute();
      }
    }
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $opened = $this->open($node, $anna);
    $this->assertSame('yes', $opened['document']['sections'][1]['props']['tiers'][0]['featured']);
    $this->push($anna, $node, $this->channel($anna), 1, $opened['draft'], $opened['version'], [self::set(0, 'heading', 'Hello')]);
    $this->assertSame(['Hello'], array_column($this->list($node, $anna)['changes'], 'text'));
    $this->assertSame($opened['document']['sections'][1], $this->document($opened['draft'], $opened['version'] + 1)['sections'][1], 'And the form marks nothing there.');
  }

}
