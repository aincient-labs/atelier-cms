<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftGrants;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\Engine\DraftPolicy;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\UserSession;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The drafts engine: front door, pool, processing, answers
 * (plans/shared-drafts.md M1; scenarios from
 * studies/shared-page-drafts/simulation).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftEngineTest extends DraftEngineTestBase {

  private const HERO = ['op' => 'update_section', 'index' => 0];

  private static function hero(string $heading): array {
    return self::HERO + ['props' => ['heading' => $heading]];
  }

  public function testOpenStartsOneDraftFromThePage(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $first = $this->open($node, $anna);
    $this->assertSame(1, $first['version']);
    $this->assertSame('Welcome', $first['document']['sections'][0]['props']['heading']);
    $again = $this->open($node, $this->editor('ben'));
    $this->assertSame($first['draft'], $again['draft'], 'One active draft per page.');
  }

  public function testAnAppliedBatchNeedsNoRefetch(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $answer = $this->push($anna, $node, $this->channel($anna), 1, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertSame('done', $answer['state']);
    $this->assertSame([['result' => 'done']], $answer['changes']);
    $this->assertSame(2, $answer['version']);
    $this->assertFalse($answer['refetch']);
    $this->assertSame('Hello', $this->document($draft['draft'], 2)['sections'][0]['props']['heading']);
  }

  /**
   * S1: two people push at once; whoever processes, each is told about its
   * own batch, read from its own row.
   */
  public function testS1EachSenderReadsItsOwnRow(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $draft = $this->open($node, $anna);
    $a = $this->intake($anna, $node, $this->channel($anna), 41, $draft['draft'], 1, [self::hero('Hello')]);
    $b = $this->intake($ben, $node, $this->channel($ben), 7, $draft['draft'], 1, [['op' => 'update_section', 'index' => 1, 'props' => ['heading' => 'Our story']]]);
    $this->assertTrue($a->isStored() && $b->isStored());

    // Anna's request gets the lock and processes both.
    $this->setCurrentUser($anna);
    $this->assertTrue($this->process($node));
    // Ben's request finds nothing left to do, and still has its answer.
    $this->setCurrentUser($ben);
    $this->assertTrue($this->process($node));
    $answerA = $this->answer($a->op);
    $answerB = $this->answer($b->op);
    $this->assertSame([['result' => 'done']], $answerA['changes']);
    $this->assertSame([['result' => 'done']], $answerB['changes']);
    $this->assertSame('applied', $this->row($a->op)['outcome']);
    $this->assertSame('merged', $this->row($b->op)['outcome']);
    $this->assertSame([2, 3], [(int) $this->row($a->op)['result_version'], (int) $this->row($b->op)['result_version']]);
    $this->assertTrue($answerA['refetch'], 'Ben changed the draft after Anna: fetch again.');
    $this->assertTrue($answerB['refetch'], 'Merged: fetch again.');
    $this->assertSame(3, $answerB['version']);
  }

  /**
   * S2 + S3: one batch in flight per channel; the number only rises (gaps
   * are fine); a refused number is not used up.
   */
  public function testS2OneBatchInFlightAndTheNumberRises(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $first = $this->intake($anna, $node, $channel, 41, $draft['draft'], 1, [self::hero('One')]);
    $this->assertTrue($first->isStored());

    $second = $this->intake($anna, $node, $channel, 42, $draft['draft'], 1, [self::hero('Two')]);
    $this->assertSame(409, $second->status);
    $this->assertStringContainsString('still waiting', $second->refusal?->reason);

    $this->process($node);
    $lower = $this->intake($anna, $node, $channel, 40, $draft['draft'], 2, [self::hero('Back')]);
    $this->assertSame(409, $lower->status);
    $this->assertStringContainsString('seq must rise', $lower->refusal?->reason);

    $gap = $this->intake($anna, $node, $channel, 50, $draft['draft'], 2, [self::hero('Fifty')]);
    $this->assertTrue($gap->isStored(), 'Gaps are fine.');
    $this->assertSame(2, (int) \Drupal::database()->select('aincient_op')->countQuery()->execute()->fetchField(), 'Refusals stored nothing.');
  }

  /**
   * S4: the answer was lost and the client sends the same batch again: it
   * gets the first try's row and outcome, nothing is applied twice.
   */
  public function testS4AResendIsAnsweredAsTheFirstTime(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $first = $this->intake($anna, $node, $channel, 41, $draft['draft'], 1, [self::hero('Hello')]);
    // The response is lost before processing; the resend comes in.
    $resend = $this->intake($anna, $node, $channel, 41, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertTrue($resend->isStored());
    $this->assertTrue($resend->resend);
    $this->assertSame($first->op, $resend->op);
    $this->process($node);
    $later = $this->intake($anna, $node, $channel, 41, $draft['draft'], 1, [self::hero('Hello')]);
    $this->assertSame($first->op, $later->op);
    $this->assertSame(2, $this->answer($later->op)['version'], 'Applied once.');
  }

  /**
   * S5: a copied browser tab reuses the channel: the same number with other
   * changes is refused, never taken for a resend.
   */
  public function testS5SameNumberOtherChangesIsRefused(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $this->assertTrue($this->intake($anna, $node, $channel, 41, $draft['draft'], 1, [self::hero('Welcome back')])->isStored());
    $tab2 = $this->intake($anna, $node, $channel, 41, $draft['draft'], 1, [['op' => 'update_section', 'index' => 1, 'props' => ['heading' => 'Buy now']]]);
    $this->assertSame(409, $tab2->status);
    $this->assertStringContainsString('in use elsewhere', $tab2->refusal?->reason);
  }

  /**
   * S6: Ben's batch is processed by Anna's request after Ben lost access:
   * it is judged as Ben, never as Anna.
   */
  public function testS6ABatchIsJudgedAsItsOwner(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $draft = $this->open($node, $anna);
    $b = $this->intake($ben, $node, $this->channel($ben), 7, $draft['draft'], 1, [self::hero('Ben was here')]);
    $a = $this->intake($anna, $node, $this->channel($anna), 41, $draft['draft'], 1, [['op' => 'update_section', 'index' => 1, 'props' => ['heading' => 'Anna']]]);

    // The admin takes Ben's editing role away.
    $ben = User::load($ben->id());
    foreach ($ben->getRoles(TRUE) as $role) {
      $ben->removeRole($role);
    }
    $ben->save();

    $this->setCurrentUser($anna);
    $this->process($node);
    $this->assertSame('rejected', $this->row($b->op)['outcome']);
    $this->assertSame('not_allowed', $this->answer($b->op)['changes'][0]['code']);
    $this->assertSame('applied', $this->row($a->op)['outcome'], 'Anna, judged as herself, still saves.');
    $this->assertSame('Welcome', $this->document($draft['draft'], 2)['sections'][0]['props']['heading']);
  }

  /**
   * S9: a batch that crashes is rejected on its own and the run goes on.
   */
  public function testS9ACrashingBatchIsRejectedAlone(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $draft = $this->open($node, $anna);
    // A bug in the middle of saving it.
    \Drupal::database()->query("ALTER TABLE {aincient_draft_version} ADD CONSTRAINT boom CHECK ([document] NOT LIKE '%BOOM%')");
    $boom = $this->intake($ben, $node, $this->channel($ben), 7, $draft['draft'], 1, [self::hero('BOOM')]);
    $fine = $this->intake($anna, $node, $this->channel($anna), 41, $draft['draft'], 1, [['op' => 'update_section', 'index' => 1, 'props' => ['heading' => 'Fine']]]);
    $before = \Drupal::currentUser()->id();
    $this->process($node);
    $this->assertSame($before, \Drupal::currentUser()->id(), 'The account switcher is back after a throw.');
    $this->assertSame('rejected', $this->row($boom->op)['outcome']);
    $this->assertSame('Internal error (logged).', $this->answer($boom->op)['changes'][0]['reason']);
    $this->assertSame('applied', $this->row($fine->op)['outcome']);
    $this->assertSame(2, (int) $this->row($fine->op)['result_version'], 'Nothing of the crashed batch was saved.');
  }

  /**
   * S12 + the busy lock: while another request holds the page lock, a
   * NOWAIT process returns at once and leaves the batch queued; once the
   * lock is free, it is processed.
   */
  public function testS12ABusyPageIsLeftToItsHolder(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $op = $this->intake($anna, $node, $this->channel($anna), 41, $draft['draft'], 1, [self::hero('Hello')]);
    $this->holdLock($node);
    $started = microtime(TRUE);
    $this->assertFalse($this->process($node, TRUE), 'Busy: returns at once.');
    $this->assertLessThan(1.0, microtime(TRUE) - $started);
    $this->assertSame('queued', $this->answer($op->op)['state']);
    $this->release();
    $this->assertTrue($this->process($node, TRUE));
    $this->assertSame('done', $this->answer($op->op)['state']);
  }

  /**
   * Applied on the latest version, but the server made up what the client
   * could not know (a section id): adjusted, fetch again. With its own id,
   * exactly as sent: applied, no refetch.
   */
  public function testAnAdjustedBatchAsksForARefetch(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $minted = $this->push($anna, $node, $channel, 1, $draft['draft'], 1, [['op' => 'add_section', 'component' => 'cta', 'props' => ['heading' => 'New']]]);
    $this->assertSame('adjusted', $this->row($minted['op'])['outcome']);
    $this->assertTrue($minted['refetch']);
    $own = $this->push($anna, $node, $channel, 2, $draft['draft'], 2, [['op' => 'add_section', 'id' => 'mine01', 'component' => 'cta', 'props' => ['heading' => 'Mine']]]);
    $this->assertSame('applied', $this->row($own['op'])['outcome']);
    $this->assertFalse($own['refetch']);
  }

  /**
   * Exact means the whole result, not only what the ops set (R1.2 #1): a
   * base the server normalises elsewhere, an `after` that does not exist,
   * an update by index after a reorder in the same batch.
   */
  public function testAdjustedCoversTheWholeDocument(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $hero = self::sectionId($draft['document'], 0);
    $intro = self::sectionId($draft['document'], 1);

    $nowhere = $this->push($anna, $node, $channel, 1, $draft['draft'], 1, [['op' => 'add_section', 'id' => 'add01', 'after' => 'nosuch', 'component' => 'cta', 'props' => ['heading' => 'A']]]);
    $this->assertSame('adjusted', $this->row($nowhere['op'])['outcome'], 'An unknown after is moved by the server.');

    $after = $this->push($anna, $node, $channel, 2, $draft['draft'], 2, [
      ['op' => 'add_section', 'id' => 'add02', 'after' => $hero, 'component' => 'cta', 'props' => ['heading' => 'B']],
      ['op' => 'update_section', 'id' => 'add02', 'props' => ['heading' => 'B, then edited']],
    ]);
    $this->assertSame('applied', $this->row($after['op'])['outcome'], 'Added then edited in one batch: the last value counts.');

    $reordered = $this->push($anna, $node, $channel, 3, $draft['draft'], 3, [
      ['op' => 'reorder', 'order' => [$intro, $hero, 'add02', 'add01']],
      ['op' => 'update_section', 'index' => 0, 'props' => ['heading' => 'Intro first']],
    ]);
    $this->assertSame('applied', $this->row($reordered['op'])['outcome'], 'Index resolved where the op runs.');
    $this->assertSame('Intro first', $this->document($draft['draft'], 4)['sections'][0]['props']['heading']);

    // A new hero without variant or fit: the server fills both in (R1.3 #1).
    $filled = $this->push($anna, $node, $channel, 5, $draft['draft'], 4, [['op' => 'add_section', 'id' => 'hero02', 'component' => 'hero', 'props' => ['heading' => 'Second hero']]]);
    $this->assertSame('adjusted', $this->row($filled['op'])['outcome']);
    $this->assertSame(5, $filled['version']);
    $null = $this->push($anna, $node, $channel, 6, $draft['draft'], 5, [['op' => 'add_section', 'id' => 'add03', 'component' => 'cta', 'props' => ['heading' => 'C', 'subheading' => NULL]]]);
    $this->assertSame('adjusted', $this->row($null['op'])['outcome'], 'A NULL prop on an add is dropped by the server.');

    // A stored version the server would normalise elsewhere (an encoded
    // title): the batch only touches a heading, but the result differs in
    // the title too.
    $v6 = $this->document($draft['draft'], 6);
    $v6['title'] = 'Tom &amp; Jerry';
    \Drupal::database()->update('aincient_draft_version')->fields(['document' => json_encode($v6)])->condition('draft', $draft['draft'])->condition('version', 6)->execute();
    $normalised = $this->push($anna, $node, $channel, 7, $draft['draft'], 6, [['op' => 'update_section', 'id' => $hero, 'props' => ['heading' => 'Hi']]]);
    $this->assertSame('adjusted', $this->row($normalised['op'])['outcome']);
    $this->assertTrue($normalised['refetch']);
  }

  /**
   * Merges that add a key validate() writes elsewhere in its object (a prop
   * before the anchor, meta on a page with none) are not refused as not
   * fitting (R1.5 #1).
   */
  public function testMergedNewKeysFitRegardlessOfKeyOrder(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $draft = $this->open($node, $anna);
    $hero = self::sectionId($draft['document'], 0);
    $intro = self::sectionId($draft['document'], 1);
    $tab = $this->channel($anna);
    $form = $this->channel($ben);
    $this->push($anna, $node, $tab, 1, $draft['draft'], 1, [['op' => 'update_section', 'id' => $hero, 'props' => ['anchor' => 'top']]]);
    $this->push($anna, $node, $tab, 2, $draft['draft'], 2, [['op' => 'update_section', 'id' => $intro, 'props' => ['heading' => 'Anna']]]);
    $sub = $this->push($ben, $node, $form, 1, $draft['draft'], 2, [['op' => 'update_section', 'id' => $hero, 'props' => ['subheading' => 'New line']]]);
    $this->assertSame('merged', $this->row($sub['op'])['outcome'], (string) $this->row($sub['op'])['reason']);
    $meta = $this->push($ben, $node, $form, 2, $draft['draft'], 2, [['op' => 'set_meta', 'description' => 'About us']]);
    $this->assertSame('merged', $this->row($meta['op'])['outcome'], (string) $this->row($meta['op'])['reason']);
    $final = $this->document($draft['draft'], $meta['version']);
    $this->assertSame('New line', $final['sections'][0]['props']['subheading']);
    $this->assertSame('top', $final['sections'][0]['props']['anchor']);
  }

  /**
   * A section id of digits only is a PHP int when used as an array key
   * (R1.4 #1): adding, editing and removing such a section still works.
   */
  public function testAllDigitSectionIds(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $seq = 0;
    $version = 1;
    foreach (['12345678', '01234567'] as $id) {
      $added = $this->push($anna, $node, $channel, ++$seq, $draft['draft'], $version, [['op' => 'add_section', 'id' => $id, 'component' => 'cta', 'props' => ['heading' => 'Digits']]]);
      $this->assertSame('applied', $this->row($added['op'])['outcome'], $id . ': ' . ($this->row($added['op'])['reason'] ?? ''));
      $version = $added['version'];
      $edited = $this->push($anna, $node, $channel, ++$seq, $draft['draft'], $version, [['op' => 'update_section', 'id' => $id, 'props' => ['heading' => 'Edited', 'subheading' => 'Too']]]);
      $this->assertSame('applied', $this->row($edited['op'])['outcome']);
      $version = $edited['version'];
      $removed = $this->push($anna, $node, $channel, ++$seq, $draft['draft'], $version, [['op' => 'remove_section', 'id' => $id]]);
      $this->assertSame('applied', $this->row($removed['op'])['outcome']);
      $version = $removed['version'];
    }
  }

  /**
   * Two requests of one channel at once: while one is in the front door
   * (holding the channel's row), the other is refused, never stored behind
   * it, so a channel never has two batches in flight (R1.1 #1).
   */
  public function testASecondBatchInFlightIsRefused(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $this->holdChannel($channel);
    $refused = $this->intake($anna, $node, $channel, 42, $draft['draft'], 1, [self::hero('Two')]);
    $this->assertSame(503, $refused->status, 'Resend the same batch, never the next.');
    $this->assertStringContainsString('same seq', $refused->refusal?->reason);
    $this->release();
    $this->assertTrue($this->intake($anna, $node, $channel, 42, $draft['draft'], 1, [self::hero('Two')])->isStored(), 'A refused number is not used up.');
  }

  /**
   * Input no database column can hold is refused, never a 500 (R1.1 #3,
   * R1.2 #4).
   */
  public function testOutOfRangeIdsAreRefused(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $this->assertSame(404, $this->intake($anna, $node, $channel, 1, 2147483648, 1, [self::hero('x')])->status);
    $this->assertSame(404, $this->intake($anna, $node, $channel, 1, PHP_INT_MAX, 1, [self::hero('x')])->status);
    $this->assertSame(403, $this->intake($anna, $node, "\0", 1, $draft['draft'], 1, [self::hero('x')])->status);
    $this->assertSame(403, $this->intake($anna, $node, "\xC3\x28" . substr($channel, 2), 1, $draft['draft'], 1, [self::hero('x')])->status);
    $this->assertSame(403, $this->intake($anna, $node, strtoupper($channel), 1, $draft['draft'], 1, [self::hero('x')])->status);
    $this->assertNull($this->container->get('aincient_core.drafts.answers')->answer(3000000000));
    $this->assertNull($this->container->get('aincient_core.drafts.store')->draft(PHP_INT_MAX));
  }

  public function testARefusedChangeIsNamedAndTheRestAreNotSaved(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $answer = $this->push($anna, $node, $this->channel($anna), 1, $draft['draft'], 1, [
      self::hero('Fine'),
      ['op' => 'update_section', 'index' => 9, 'props' => ['heading' => 'Nowhere']],
    ]);
    $this->assertSame('rejected', $answer['changes'][0]['result']);
    $this->assertSame('with_others', $answer['changes'][0]['code']);
    $this->assertSame('rejected', $answer['changes'][1]['result']);
    $this->assertSame('rule', $answer['changes'][1]['code']);
    $this->assertSame(1, $answer['version']);
  }

  /**
   * Every front door refusal answers at once and stores nothing.
   */
  public function testTheFrontDoorRefusesAndStoresNothing(): void {
    $node = $this->page();
    [$anna, $ben] = [$this->editor('anna'), $this->editor('ben')];
    $reader = $this->createUser(['access content'], 'reader');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $ok = [self::hero('Hi')];

    $anonymous = $this->intake(new AnonymousUserSession(), $node, $channel, 1, $draft['draft'], 1, $ok);
    $this->assertSame(403, $anonymous->status);
    $this->assertSame(403, $this->intake($ben, $node, $channel, 1, $draft['draft'], 1, $ok)->status, 'Not your channel.');
    $this->assertSame(403, $this->intake($anna, $node, 'no-such-channel', 1, $draft['draft'], 1, $ok)->status);
    $this->assertSame(403, $this->intake($reader, $node, $this->channel($reader), 1, $draft['draft'], 1, $ok)->status, 'May not edit the page.');
    $this->assertSame(400, $this->intake($anna, $node, $channel, 0, $draft['draft'], 1, $ok)->status);
    $this->assertSame(404, $this->intake($anna, $node, $channel, 1, $draft['draft'] + 99, 1, $ok)->status);
    $this->assertSame(400, $this->intake($anna, $node, $channel, 1, $draft['draft'], 1, [])->status);
    $this->assertSame(400, $this->intake($anna, $node, $channel, 1, $draft['draft'], 1, [['props' => []]])->status);
    $this->assertSame(400, $this->intake($anna, $node, $channel, 1, $draft['draft'], 2, $ok)->status, 'A version the draft does not have yet.');

    $gone = $this->container->get('aincient_core.drafts.intake')->accept(new DraftSender($anna), new \Drupal\aincient_core\WorkingCopy\WorkingCopyTarget('page', '999', 'en'), [
      'channel' => $channel, 'seq' => 1, 'draft' => $draft['draft'], 'base_version' => 1, 'changes' => $ok,
    ]);
    $this->assertSame(404, $gone->status);

    $this->config(DraftPolicy::CONFIG)->set('limits.changes', 2)->set('limits.change_bytes', 100)->save();
    $this->assertSame(400, $this->intake($anna, $node, $channel, 1, $draft['draft'], 1, [self::hero('a'), self::hero('b'), self::hero('c')])->status);
    $this->assertSame(400, $this->intake($anna, $node, $channel, 1, $draft['draft'], 1, [self::hero(str_repeat('x', 200))])->status);

    $this->assertSame(0, (int) \Drupal::database()->select('aincient_op')->countQuery()->execute()->fetchField());
  }

  public function testTooOftenIs429(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $this->config(DraftPolicy::CONFIG)->set('limits.per_minute', 2)->save();
    $this->assertTrue($this->intake($anna, $node, $channel, 1, $draft['draft'], 1, [self::hero('a')])->isStored());
    $this->process($node);
    $this->assertTrue($this->intake($anna, $node, $channel, 2, $draft['draft'], 2, [self::hero('b')])->isStored());
    $this->process($node);
    $third = $this->intake($anna, $node, $channel, 3, $draft['draft'], 3, [self::hero('c')]);
    $this->assertSame(429, $third->status);
    $this->assertSame(2, (int) \Drupal::database()->select('aincient_op')->countQuery()->execute()->fetchField());
  }

  public function testALockedDraftIsRefusedWithWhoAndWhy(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    \Drupal::database()->update('aincient_draft')
      ->fields(['state' => 'locked', 'locked_by' => (int) $anna->id(), 'locked_at' => 1766300000, 'lock_reason' => 'Starting over'])
      ->condition('id', $draft['draft'])
      ->execute();
    $refused = $this->intake($anna, $node, $this->channel($anna), 1, $draft['draft'], 1, [self::hero('Hi')]);
    $this->assertSame(409, $refused->status);
    $this->assertStringStartsWith('Locked by anna, ', $refused->refusal?->reason);
    $this->assertStringEndsWith(': Starting over', $refused->refusal?->reason);
    $this->assertSame(['locked', ['by' => 'anna', 'at' => 1766300000, 'why' => 'Starting over']], [$refused->refusal->code, $refused->refusal->facts]);
  }

  /**
   * The front door judges the login as it came in: a token's account that is
   * allowed less than the user it is for stays limited (never loaded again).
   */
  public function testALimitedLoginStaysLimitedAtTheFrontDoor(): void {
    $node = $this->page();
    $anna = $this->editor('anna');
    $draft = $this->open($node, $anna);
    $channel = $this->channel($anna);
    $limited = new UserSession(['uid' => (int) $anna->id(), 'roles' => ['authenticated']]);
    $changes = [['op' => 'set_title', 'title' => 'Ours']];
    $refused = $this->intake($limited, $node, $channel, 1, $draft['draft'], 1, $changes);
    $this->assertSame([403, 'not_allowed'], [$refused->status, $refused->refusal?->code]);
    $this->assertTrue($this->intake($anna, $node, $channel, 1, $draft['draft'], 1, $changes)->isStored());

    // A login that may edit, of a user who may also Start new and whose
    // machine may Record.
    $lead = $this->createUser([...self::PERMS, DraftGrants::START_NEW, DraftGrants::MACHINE_RECORD], 'lead');
    $editsOnly = new UserSession(['uid' => (int) $lead->id(), 'roles' => $anna->getRoles()]);
    foreach ([[DraftKind::START_NEW, DraftChannels::PERSON], [DraftKind::RECORD, DraftChannels::MACHINE], [DraftKind::UPDATE, DraftChannels::MACHINE]] as [$kind, $as]) {
      $batch = ['kind' => $kind, 'channel' => $this->channel($lead, $as), 'seq' => 1, 'draft' => $draft['draft']];
      $this->assertSame(403, $this->send($editsOnly, $this->target($node), $batch)->status, $kind);
      $this->assertTrue($this->send($lead, $this->target($node), $batch)->isStored(), $kind);
    }
  }

}
