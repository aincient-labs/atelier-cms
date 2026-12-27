<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftGrants;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftCleanup;
use Drupal\aincient_core\WorkingCopy\Engine\DraftHealth;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\Engine\DraftNotWrittenException;
use Drupal\aincient_core\WorkingCopy\Engine\DraftPolicy;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\Engine\IntakeAnswer;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormatException;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_drafts_test\NoteDraft;
use Drupal\Core\Database\Database;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The drafts engine on a made-up kind of document (0648): a note. No node, no
 * second language and no pages module are here, so whatever passes needs none.
 * What is special about pages is tested in aincient_pages.
 *
 * @group aincient_core
 */
#[RunTestsInSeparateProcesses]
final class DraftNoteTest extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = ['system', 'user', 'aincient_core', 'aincient_drafts_test'];

  private const DAY = 86400;

  private WorkingCopyTarget $note;

  private AccountInterface $anna;

  private AccountInterface $ben;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('aincient_drafts_test', ['aincient_drafts_test_note']);
    $this->installSchema('aincient_core', ['aincient_draft_document', 'aincient_draft', 'aincient_draft_version', 'aincient_channel', 'aincient_op', 'aincient_draft_actor']);
    $this->container->get('database')->query("SET lock_timeout = '5s'");
    $this->createUser();
    $this->anna = $this->createUser(['edit test notes', DraftGrants::START_NEW], 'anna');
    $this->ben = $this->createUser(['edit test notes'], 'ben');
    $this->notes()->write('shopping', ['title' => 'Shopping', 'text' => 'Milk']);
    $this->note = new WorkingCopyTarget('note', 'shopping');
  }

  public function testNoPageIsNeeded(): void {
    foreach (['node', 'language', 'aincient_pages'] as $module) {
      $this->assertFalse($this->container->get('module_handler')->moduleExists($module));
    }
    $opened = $this->store()->open($this->note, (int) $this->anna->id());
    $this->assertSame(['title' => 'Shopping', 'text' => 'Milk'], $opened['document']);
    $this->assertSame($opened['draft'], $this->store()->open($this->note, (int) $this->ben->id())['draft'], 'One draft for everybody.');
  }

  /**
   * Two people in one draft: different fields fit together, the same one does
   * not, and a value the kind cuts is told.
   */
  public function testTwoPeopleWriteOneNote(): void {
    $draft = $this->open();
    [$anna, $ben] = [$this->channel($this->anna), $this->channel($this->ben)];

    $first = $this->push($this->anna, $anna, 1, $draft, 1, ['title' => 'Groceries']);
    $this->assertSame(['done', FALSE, 2], [$first['changes'][0]['result'], $first['refetch'], $first['version']]);
    $second = $this->push($this->ben, $ben, 1, $draft, 1, ['text' => 'Milk, bread']);
    $this->assertSame(['done', TRUE, 3], [$second['changes'][0]['result'], $second['refetch'], $second['version']], 'Merged: fetch again.');
    $this->assertSame(['title' => 'Groceries', 'text' => 'Milk, bread'], $this->store()->document($draft, 3));

    $clash = $this->push($this->ben, $ben, 2, $draft, 1, ['title' => 'Errands']);
    $this->assertSame('rejected', $clash['changes'][0]['result']);
    $this->assertSame(['conflict', ['path' => 'title', 'by' => 'anna', 'version' => 2]], [$clash['changes'][0]['code'], $clash['changes'][0]['facts']]);
    $wrong = $this->push($this->ben, $ben, 3, $draft, 3, ['colour' => 'red']);
    $this->assertSame(['result' => 'rejected', 'code' => 'note_fields', 'reason' => 'A note has a title and a text.', 'facts' => ['fields' => ['title', 'text']]], $wrong['changes'][0], "The kind's own code and words.");
    $cut = $this->push($this->ben, $ben, 4, $draft, 3, ['title' => 'A title that is much too long']);
    $this->assertSame(['done', TRUE], [$cut['changes'][0]['result'], $cut['refetch']]);
    $this->assertSame('A title that is much', $this->store()->document($draft, 4)['title']);
  }

  /**
   * A long text merges by paragraph (0651): different ones go together, the
   * same one is refused; a change saved past the draft gets the same rule.
   */
  public function testTwoPeopleWriteOneLongText(): void {
    $text = static fn(string ...$paragraphs): string => implode("\n\n", $paragraphs);
    $draft = $this->open();
    [$anna, $ben] = [$this->channel($this->anna), $this->channel($this->ben)];
    $this->push($this->anna, $anna, 1, $draft, 1, ['text' => $text('Milk', 'Bread', 'Tea')]);
    $this->assertSame('done', $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD)['changes'][0]['result']);

    $this->push($this->anna, $anna, 3, $draft, 2, ['text' => $text('Oat milk', 'Bread', 'Tea')]);
    $both = $this->push($this->ben, $ben, 1, $draft, 2, ['text' => $text('Milk', 'Bread', 'Green tea', 'Salt')]);
    $this->assertSame(['done', TRUE], [$both['changes'][0]['result'], $both['refetch']]);
    $this->assertSame($text('Oat milk', 'Bread', 'Green tea', 'Salt'), $this->store()->document($draft, 4)['text']);

    $clash = $this->push($this->ben, $ben, 2, $draft, 2, ['text' => $text('Soy milk', 'Bread', 'Tea')]);
    $this->assertSame(['rejected', 'conflict', 'text'], [$clash['changes'][0]['result'], $clash['changes'][0]['code'], $clash['changes'][0]['facts']['path']]);

    // Saved by another tool: only the paragraph both changed is dropped.
    $this->notes()->write('shopping', ['title' => 'Shopping', 'text' => $text('Goat milk', 'Bread, sliced', 'Tea')]);
    $this->assertSame('update_first', $this->act($this->anna, $anna, 4, $draft, DraftKind::RECORD)['changes'][0]['code']);
    $updated = $this->act($this->anna, $anna, 5, $draft, DraftKind::UPDATE);
    $this->assertSame([['path' => 'text', 'value' => 'Oat milk']], $updated['dropped']);
    $this->assertSame($text('Goat milk', 'Bread, sliced', 'Green tea', 'Salt'), $this->store()->document($draft, (int) $this->store()->draft($draft)['version'])['text']);
  }

  /**
   * The front door: a resend gets its first answer; no access, no note, no
   * such draft, another name for the same note.
   */
  public function testTheFrontDoor(): void {
    $draft = $this->open();
    $channel = $this->channel($this->anna);
    $once = $this->push($this->anna, $channel, 1, $draft, 1, ['title' => 'One']);
    $again = $this->push($this->anna, $channel, 1, $draft, 1, ['title' => 'One']);
    $this->assertSame($once['op'], $again['op']);
    $this->assertSame(2, (int) $this->store()->draft($draft)['version']);
    $this->assertSame(409, $this->send($this->anna, $channel, 1, $draft, 2, ['title' => 'Two'])->status, 'Same number, other changes.');

    $shouted = $this->send($this->anna, $channel, 2, $draft, 2, ['title' => 'Two'], new WorkingCopyTarget('note', 'SHOPPING'));
    $this->assertTrue($shouted->isStored(), 'The kind says which note a name means.');
    $this->process();
    foreach ([new WorkingCopyTarget('note', 'shopping', 'de'), new WorkingCopyTarget('note', 'lost'), new WorkingCopyTarget('letter', 'shopping')] as $i => $none) {
      $this->assertSame(404, $this->send($this->anna, $channel, 3 + $i, $draft, 3, ['title' => 'x'], $none)->status);
    }
    $this->notes()->write('other', ['title' => 'Other', 'text' => '']);
    $this->assertSame(404, $this->send($this->anna, $channel, 6, $draft, 3, ['title' => 'x'], new WorkingCopyTarget('note', 'other'))->status, 'The draft of another note.');
    $stranger = $this->createUser([], 'stranger');
    $this->assertSame(403, $this->send($stranger, $this->channel($stranger), 1, $draft, 3, ['title' => 'x'])->status);
    $this->assertSame(2, (int) $this->container->get('database')->query('SELECT COUNT(*) FROM {aincient_op}')->fetchField(), 'What is refused is not stored.');
  }

  /**
   * While another request holds the note, a batch waits; whoever comes next
   * finishes it. Another note goes on meanwhile.
   */
  public function testABatchWaitsForABusyNote(): void {
    $draft = $this->open();
    $channel = $this->channel($this->anna);
    Database::addConnectionInfo('drafts_second', 'default', Database::getConnectionInfo('default')['default']);
    $second = Database::getConnection('default', 'drafts_second');
    $held = $second->startTransaction();
    $second->query("SELECT [id] FROM {aincient_draft_document} WHERE [kind] = 'note' AND [name] = 'shopping' FOR UPDATE")->fetchField();

    $waiting = $this->send($this->anna, $channel, 1, $draft, 1, ['title' => 'Later']);
    $this->assertFalse($this->container->get('aincient_core.drafts.processor')->process($this->note, TRUE));
    $this->assertSame('queued', $this->answer($waiting->op)['state']);
    $this->assertTrue($this->store()->waits($this->note));
    $this->assertEquals([$this->note], $this->store()->queuedTargets(10));
    $this->assertEquals([$this->note], $this->container->get('aincient_core.drafts.channels')->queuedTargets($channel));

    $this->notes()->write('other', ['title' => 'Other', 'text' => '']);
    $other = new WorkingCopyTarget('note', 'other');
    $free = $this->send($this->ben, $this->channel($this->ben), 1, $this->store()->open($other, 1)['draft'], 1, ['title' => 'Now'], $other);
    $this->assertTrue($this->container->get('aincient_core.drafts.processor')->process($other, TRUE));
    $this->assertSame('done', $this->answer($free->op)['changes'][0]['result']);
    $held->rollBack();

    $this->process();
    $this->assertSame('done', $this->answer($waiting->op)['changes'][0]['result']);
    $this->assertFalse($this->store()->waits($this->note));
  }

  public function testATiedPenKeepsOthersOut(): void {
    $draft = $this->open();
    $pens = $this->container->get('aincient_core.drafts.pens');
    $this->assertNull($pens->choose($this->note, $draft, (int) $this->anna->id(), 'tie', DraftChannels::PERSON));
    $refused = $this->send($this->ben, $ben = $this->channel($this->ben), 1, $draft, 1, ['title' => 'Mine']);
    $this->assertFalse($refused->isStored());
    $this->assertStringContainsString('anna', $refused->refusal?->reason);
    $this->assertNotNull($pens->saveRefusal($this->note, (int) $this->ben->id()), 'Nor past the draft.');
    $this->assertNull($pens->choose($this->note, $draft, (int) $this->anna->id(), 'untie', DraftChannels::PERSON));
    $this->assertSame('done', $this->push($this->ben, $ben, 2, $draft, 1, ['title' => 'Mine'])['changes'][0]['result']);
  }

  /**
   * Record saves the note as its sender; a save from elsewhere is merged in, or
   * asks for Update first when both changed the same.
   */
  public function testRecordAndUpdate(): void {
    $draft = $this->open();
    $channel = $this->channel($this->anna);
    $this->push($this->anna, $channel, 1, $draft, 1, ['title' => 'Groceries']);
    $this->assertSame(['shopping'], $this->store()->unrecordedIn('note', ''));
    $recorded = $this->act($this->anna, $channel, 2, $draft, DraftKind::RECORD);
    $this->assertSame(['done', 'r2'], [$recorded['changes'][0]['result'], $recorded['page']]);
    $this->assertSame(['title' => 'Groceries', 'text' => 'Milk'], $this->saved());
    $this->assertSame((string) $this->anna->id(), $this->notes()->row('shopping')['saved_by']);
    $this->assertSame([], $this->store()->unrecordedIn('note', ''));

    // Another field changed elsewhere: both are kept.
    $this->notes()->write('shopping', ['title' => 'Groceries', 'text' => 'Milk, eggs']);
    $this->push($this->anna, $channel, 3, $draft, 2, ['title' => 'Food']);
    $this->assertSame('done', $this->act($this->anna, $channel, 4, $draft, DraftKind::RECORD)['changes'][0]['result']);
    $this->assertSame(['title' => 'Food', 'text' => 'Milk, eggs'], $this->saved());

    // The same field: refused, then the saved one wins and says what it cost.
    $this->notes()->write('shopping', ['title' => 'Market', 'text' => 'Milk, eggs']);
    $version = (int) $this->store()->draft($draft)['version'];
    $this->push($this->anna, $channel, 5, $draft, $version, ['title' => 'Shop']);
    $refused = $this->act($this->anna, $channel, 6, $draft, DraftKind::RECORD);
    $this->assertSame('rejected', $refused['changes'][0]['result']);
    $this->assertStringContainsString('title', $refused['changes'][0]['reason']);
    $updated = $this->act($this->anna, $channel, 7, $draft, DraftKind::UPDATE);
    $this->assertSame('Shop', $updated['dropped'][0]['value']);
    $this->assertSame('Market', $this->store()->document($draft, $updated['version'])['title']);
    $this->assertSame('Market', $this->saved()['title']);
  }

  public function testStartNew(): void {
    $draft = $this->open();
    $ben = $this->channel($this->ben);
    $this->assertStringContainsString('permission', $this->act($this->ben, $ben, 1, $draft, DraftKind::START_NEW)['changes'][0]['reason']);
    $this->push($this->ben, $ben, 2, $draft, 1, ['text' => 'Bread']);
    $this->act($this->anna, $this->channel($this->anna), 1, $draft, DraftKind::START_NEW, ['reason' => 'Fresh list']);
    $this->assertSame('locked', $this->store()->draft($draft)['state']);
    $late = $this->send($this->ben, $ben, 3, $draft, 2, ['text' => 'Butter']);
    $this->assertSame([409, WorkingCopyRefusal::LOCKED], [$late->status, $late->refusal?->code]);
    $this->assertNotSame($draft, $this->open());
    $this->assertSame(['title' => 'Shopping', 'text' => 'Milk'], $this->store()->open($this->note, 1)['document'], 'From the note as saved.');
    $this->assertSame([$draft], array_map(static fn(array $d): int => (int) $d['id'], $this->container->get('aincient_core.drafts.progress')->locked($this->note)), "Ben's text can still be read.");
  }

  /**
   * Put aside, thrown away, never written: the engine asks the kind and says it
   * in the kind's words.
   */
  public function testPausedDeletedAndUnwritten(): void {
    $draft = $this->open();
    $channel = $this->channel($this->anna);
    $db = $this->container->get('database');
    $waiting = $this->send($this->anna, $channel, 1, $draft, 1, ['title' => 'Later']);
    $db->update('aincient_drafts_test_note')->fields(['paused' => 1])->execute();
    $this->process();
    $this->assertSame('The note is put aside.', $this->answer($waiting->op)['changes'][0]['reason']);
    $refused = $this->send($this->anna, $channel, 2, $draft, 1, ['title' => 'x']);
    $this->assertSame([409, WorkingCopyRefusal::PAUSED, 'The note is put aside.'], [$refused->status, $refused->refusal?->code, $refused->refusal?->reason]);
    $stranger = $this->createUser([], 'stranger');
    $this->assertSame(403, $this->send($stranger, $this->channel($stranger), 1, $draft, 1, ['title' => 'x'])->status);
    $this->assertSame('active', $this->store()->draft($draft)['state'], 'Kept.');
    $db->update('aincient_drafts_test_note')->fields(['paused' => 0])->execute();

    $late = $this->send($this->anna, $channel, 3, $draft, 1, ['title' => 'Late']);
    $db->delete('aincient_drafts_test_note')->execute();
    $this->container->get('aincient_core.drafts.processor')->deleted('note', 'shopping');
    $this->assertSame(['locked', 'The note was thrown away.'], [$this->store()->draft($draft)['state'], $this->store()->draft($draft)['lock_reason']]);
    $this->assertStringContainsString('The note was thrown away.', $this->answer($late->op)['changes'][0]['reason']);

    $db->insert('aincient_drafts_test_note')->fields(['name' => 'empty', 'document' => '{}'])->execute();
    $empty = new WorkingCopyTarget('note', 'empty');
    try {
      $this->store()->open($empty, 1);
      $this->fail('It opened a note nobody wrote.');
    }
    catch (DraftNotWrittenException $e) {
      $this->assertSame('Nobody has written this note yet.', $e->getMessage());
    }
    $this->assertSame(['created' => TRUE, 'refusal' => NULL], $this->container->get('aincient_core.drafts.creation')->create($empty, new DraftSender($this->anna), DraftChannels::PERSON));
    $this->assertSame('empty', $this->store()->open($empty, 1)['document']['title']);
  }

  /**
   * Cron: a locked draft goes after its time, the last one with work stays
   * while there is a note; the draft of a note that is gone ends.
   */
  public function testCleanup(): void {
    $old = [];
    for ($i = 1; $i <= 2; $i++) {
      $old[] = $draft = $this->open();
      $this->push($this->anna, $this->channel($this->anna), 1, $draft, 1, ['title' => "Try $i"]);
      $this->store()->end($draft, (int) $this->anna->id(), '');
    }
    $db = $this->container->get('database');
    $db->update('aincient_draft')->expression('locked_at', '[locked_at] - :days - [id]', [':days' => (DraftPolicy::DEFAULT_RETENTION_DAYS + 1) * self::DAY])->execute();
    $db->update('aincient_draft')->expression('locked_at', '[locked_at] + 10')->condition('id', $old[1])->execute();
    $cleanup = $this->container->get('aincient_core.drafts.cleanup');
    $this->assertSame(1, $cleanup->deleteLocked());
    $this->assertSame([$old[1]], $this->store()->lockedDrafts($this->note), 'The last work is kept.');

    $active = $this->open();
    $db->delete('aincient_drafts_test_note')->execute();
    $this->assertSame(1, $cleanup->endActive());
    $this->assertSame('The note was thrown away.', $this->store()->draft($active)['lock_reason']);
    $this->assertSame(1, $cleanup->deleteLocked());
    $db->update('aincient_draft')->fields(['locked_at' => 1])->execute();
    $this->assertSame(1, $cleanup->deleteLocked());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {aincient_draft_document}')->fetchField(), 'Nothing is left of it.');
  }

  /**
   * A site updated while Anna and Ben were at a note (0649): the draft goes on
   * in the new format, whole; what waited in the old one is refused, said why.
   */
  public function testADraftFromBeforeAnUpdate(): void {
    [$draft, $channel] = $this->inFormat('note/1');
    $this->assertTrue($this->send($this->anna, $channel, 2, $draft, 2, ['title' => 'Waiting'])->isStored());
    $db = $this->container->get('database');
    $db->update('aincient_op')->fields(['format' => 'note/1'])->condition('seq', 2)->execute();
    $this->process();
    $op = (int) $db->query('SELECT [id] FROM {aincient_op} WHERE [seq] = 2')->fetchField();
    $this->assertSame(['format', ['format' => NoteDraft::FORMAT]], [$this->answer($op)['changes'][0]['code'], $this->answer($op)['changes'][0]['facts']]);

    $row = $this->store()->draft($draft);
    $this->assertSame([NoteDraft::FORMAT, 2], [$row['format'], (int) $row['version']], 'The same version, in the new format.');
    $this->assertSame(['title' => 'Shopping', 'text' => 'Milk'], $this->store()->document($draft, 1));
    $this->assertSame(['title' => 'Groceries', 'text' => 'Milk'], $this->store()->document($draft, 2));
    $this->assertSame(['title' => 'Shopping', 'text' => 'Milk'], $this->store()->baseDocument($row));
    $this->assertSame('done', $this->push($this->anna, $channel, 3, $draft, 1, ['text' => 'Milk, bread'])['changes'][0]['result'], 'Typed on an older version: it merges.');
    $this->act($this->anna, $channel, 4, $draft, DraftKind::RECORD);
    $this->assertSame(['title' => 'Groceries', 'text' => 'Milk, bread'], $this->saved());
  }

  /**
   * A batch refused before refusals had codes (h-4a2) is still answered.
   */
  public function testAnAnswerFromBeforeRefusalsHadCodes(): void {
    $draft = $this->open();
    $op = $this->push($this->anna, $this->channel($this->anna), 1, $draft, 1, ['colour' => 'red'])['op'];
    $this->container->get('database')->update('aincient_op')->fields(['reason' => '{"batch":"Only Ben can write right now.","watching":true}'])->condition('id', $op)->execute();
    $this->assertSame([['result' => 'rejected', 'code' => 'rule', 'reason' => 'Only Ben can write right now.']], $this->answer($op)['changes']);
  }

  public function testOpeningUpgradesToo(): void {
    [$draft] = $this->inFormat('note/1');
    $opened = $this->store()->open($this->note, (int) $this->ben->id());
    $this->assertSame([$draft, 2, NoteDraft::FORMAT, ['title' => 'Groceries', 'text' => 'Milk']], array_values($opened));
    $this->assertSame(NoteDraft::FORMAT, $this->store()->draft($draft)['format']);
  }

  /**
   * A format from the future, or a step that fails: nothing is guessed and
   * nothing changed, and only Start new or a deletion ends the draft.
   */
  public function testADraftThatCannotBeRead(): void {
    foreach (['note/3' => 'newer version', 'note/1' => 'could not be converted'] as $format => $why) {
      [$draft, $channel] = $this->inFormat($format);
      $db = $this->container->get('database');
      $db->update('aincient_draft_version')->fields(['document' => '{"odd":"Milk"}'])->condition('draft', $draft)->condition('version', 2)->execute();
      $before = $db->query('SELECT [version], [document] FROM {aincient_draft_version} WHERE [draft] = :d', [':d' => $draft])->fetchAllKeyed();
      try {
        $this->store()->open($this->note, (int) $this->anna->id());
        $this->fail('Opened.');
      }
      catch (WorkingCopyFormatException $e) {
        $this->assertStringContainsString($why, $e->getMessage());
      }
      $answer = $this->push($this->anna, $channel, 2, $draft, 2, ['title' => 'x']);
      $this->assertStringContainsString($why, $answer['changes'][0]['reason']);
      $this->assertStringContainsString($why, $this->act($this->anna, $channel, 3, $draft, DraftKind::RECORD)['changes'][0]['reason']);
      $this->assertSame($format, $this->store()->draft($draft)['format']);
      $this->assertSame($before, $db->query('SELECT [version], [document] FROM {aincient_draft_version} WHERE [draft] = :d', [':d' => $draft])->fetchAllKeyed());
      $this->assertSame('done', $this->act($this->anna, $channel, 4, $draft, DraftKind::START_NEW)['changes'][0]['result']);
      $this->assertNotSame($draft, $this->open());
      $this->assertSame('done', $this->act($this->anna, $channel, 5, $this->open(), DraftKind::START_NEW)['changes'][0]['result']);
    }
  }

  /**
   * What the status report is told (0668): nothing while all is well, then
   * changes that wait, changes lost to a fault of ours, a failing cleanup.
   */
  public function testTheOwnerSeesThatSomethingIsWrong(): void {
    $this->container->get('aincient_core.shared_drafts_preparation')->prepare();
    $health = $this->container->get('aincient_core.drafts.health');
    $db = $this->container->get('database');
    $draft = $this->open();
    $channel = $this->channel($this->anna);
    $this->push($this->anna, $channel, 1, $draft, 1, ['colour' => 'red']);
    $none = ['changes' => 0, 'documents' => []];
    $this->assertSame(['waiting' => $none, 'failed' => $none, 'cleanup' => NULL], $health->check(), 'A refusal is no fault.');
    $this->assertSame([RequirementSeverity::OK, 'Working'], $this->statusRow());

    $waiting = $this->send($this->anna, $channel, 2, $draft, 1, ['title' => 'Two'])->op;
    $this->assertSame($none, $health->check()['waiting'], 'Not for long yet.');
    $db->update('aincient_op')->fields(['received' => time() - DraftHealth::WAITING_SECONDS - 60])->condition('id', $waiting)->execute();
    $this->assertEquals(['changes' => 1, 'documents' => [$this->note]], $health->check()['waiting']);
    $this->assertSame([RequirementSeverity::Warning, 'Something is wrong'], $this->statusRow());

    $db->update('aincient_op')->fields(['state' => 'done', 'outcome' => 'rejected', 'finished' => time(), 'reason' => json_encode(['batch' => new WorkingCopyRefusal(WorkingCopyRefusal::INTERNAL, 'Internal error (logged).')])])->condition('id', $waiting)->execute();
    $this->assertEquals([$none, ['changes' => 1, 'documents' => [$this->note]]], [$health->check()['waiting'], $health->check()['failed']]);
    $db->update('aincient_op')->fields(['finished' => time() - DraftHealth::FAILED_SECONDS - 60])->condition('id', $waiting)->execute();
    $this->assertSame($none, $health->check()['failed']);
  }

  /**
   * A cleanup that fails is remembered from its first failure until it works.
   */
  public function testAFailingCleanupIsRemembered(): void {
    $this->installConfig(['system']);
    $health = $this->container->get('aincient_core.drafts.health');
    $db = $this->container->get('database');
    $cron = fn() => $this->container->get('module_handler')->invoke('aincient_core', 'cron');
    $cron();
    $this->assertNull($health->check()['cleanup']);
    $db->schema()->renameTable('aincient_channel', 'aincient_channel_away');
    $cron();
    $since = $health->check()['cleanup'];
    $this->assertNotNull($since);
    $this->container->get('state')->set(DraftCleanup::FAILING, $since - 100);
    $cron();
    $this->assertSame($since - 100, $health->check()['cleanup'], 'Since the first time.');
    $this->assertSame([RequirementSeverity::Warning, 'Something is wrong'], $this->statusRow());
    $db->schema()->renameTable('aincient_channel_away', 'aincient_channel');
    $cron();
    $this->assertNull($health->check()['cleanup']);
  }

  public function testChangesSayTheirFormat(): void {
    $draft = $this->open();
    $channel = $this->channel($this->anna);
    foreach (['note/1', 'note/3', 'page/1'] as $format) {
      $answer = $this->send($this->anna, $channel, 1, $draft, 1, ['title' => 'x'], NULL, $format);
      $this->assertSame([409, WorkingCopyRefusal::FORMAT, ['format' => NoteDraft::FORMAT]], [$answer->status, $answer->refusal?->code, $answer->refusal?->facts]);
    }
    $none = $this->container->get('aincient_core.drafts.intake')->accept(new DraftSender($this->anna), $this->note, ['channel' => $channel, 'seq' => 1, 'draft' => $draft, 'base_version' => 1, 'changes' => [['op' => 'set', 'field' => 'title', 'value' => 'x']]]);
    $this->assertSame(400, $none->status);
    $this->assertStringContainsString('note/2', $none->refusal?->reason);
    $this->assertSame(0, (int) $this->container->get('database')->query('SELECT COUNT(*) FROM {aincient_op}')->fetchField());
  }

  /**
   * A draft at version 2 as a site with another format left it.
   *
   * @return array{int, string}
   *   The draft and Anna's channel, which sent one batch.
   */
  private function inFormat(string $format): array {
    $draft = $this->open();
    $channel = $this->channel($this->anna);
    $this->push($this->anna, $channel, 1, $draft, 1, ['title' => 'Groceries']);
    $db = $this->container->get('database');
    foreach ([1 => 'Shopping', 2 => 'Groceries'] as $version => $title) {
      $db->update('aincient_draft_version')->fields(['document' => json_encode(['title' => $title, 'body' => 'Milk'])])->condition('draft', $draft)->condition('version', $version)->execute();
    }
    $db->update('aincient_draft')->fields(['format' => $format, 'base_document' => '{"title":"Shopping","body":"Milk"}'])->condition('id', $draft)->execute();
    return [$draft, $channel];
  }

  /**
   * @return array{\Drupal\Core\Extension\Requirement\RequirementSeverity, string}
   */
  private function statusRow(): array {
    $row = $this->container->get('module_handler')->invoke('aincient_core', 'runtime_requirements')['aincient_core_shared_drafts'];
    return [$row['severity'], (string) $row['value']];
  }

  private function notes(): NoteDraft {
    return $this->container->get('aincient_drafts_test.note');
  }

  private function saved(): array {
    return json_decode($this->notes()->row('shopping')['document'], TRUE);
  }

  private function store(): DraftStore {
    return $this->container->get('aincient_core.drafts.store');
  }

  private function open(): int {
    return $this->store()->open($this->note, (int) $this->anna->id())['draft'];
  }

  private function channel(AccountInterface $account): string {
    return $this->container->get('aincient_core.drafts.channels')->open((int) $account->id(), DraftChannels::PERSON, 'editor');
  }

  /**
   * The front door alone.
   *
   * @param array<string, string> $fields
   *   What to write, by field.
   */
  private function send(AccountInterface $account, string $channel, int $seq, int $draft, int $base, array $fields, ?WorkingCopyTarget $target = NULL, string $format = NoteDraft::FORMAT): IntakeAnswer {
    $changes = [];
    foreach ($fields as $field => $value) {
      $changes[] = ['op' => 'set', 'field' => $field, 'value' => $value];
    }
    return $this->container->get('aincient_core.drafts.intake')->accept(new DraftSender($account), $target ?? $this->note, ['channel' => $channel, 'seq' => $seq, 'draft' => $draft, 'base_version' => $base, 'format' => $format, 'changes' => $changes]);
  }

  private function push(AccountInterface $account, string $channel, int $seq, int $draft, int $base, array $fields): array {
    $stored = $this->send($account, $channel, $seq, $draft, $base, $fields);
    $this->assertTrue($stored->isStored(), (string) $stored->refusal?->reason);
    $this->process();
    return $this->answer($stored->op);
  }

  private function act(AccountInterface $account, string $channel, int $seq, int $draft, string $kind, array $extra = []): array {
    $stored = $this->container->get('aincient_core.drafts.intake')->accept(new DraftSender($account), $this->note, ['kind' => $kind, 'channel' => $channel, 'seq' => $seq, 'draft' => $draft] + $extra);
    if (!$stored->isStored()) {
      return ['changes' => [['result' => 'rejected'] + $stored->refusal->toArray()]];
    }
    $this->process();
    return $this->answer($stored->op);
  }

  private function process(): void {
    $this->container->get('aincient_core.drafts.processor')->process($this->note);
  }

  private function answer(int $op): array {
    return $this->container->get('aincient_core.drafts.answers')->answer($op);
  }

}
