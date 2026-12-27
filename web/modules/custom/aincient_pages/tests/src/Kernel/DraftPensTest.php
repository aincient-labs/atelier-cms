<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\WorkingCopy\Access\DraftGrants;
use Drupal\aincient_core\WorkingCopy\Access\DraftPens;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\Engine\IntakeAnswer;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_drafts_test\TestTokenAuth;
use Drupal\aincient_pages\Exception\PageSaveRefusedException;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\image\Entity\ImageStyle;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who is writing, and the tied pen (0658).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class DraftPensTest extends DraftEngineTestBase {

  private const ME = DraftChannels::PERSON;
  private const AGENT = DraftChannels::MACHINE;

  private NodeInterface $node;
  private int $draft;
  private AccountInterface $anna;
  private AccountInterface $ben;

  /**
   * Channels and the last seq sent on each, by "<uid>-<kind>".
   *
   * @var array<string, array{0: string, 1: int}>
   */
  private array $lines = [];

  protected function setUp(): void {
    parent::setUp();
    $this->node = $this->page();
    [$this->anna, $this->ben] = [$this->editor('Anna'), $this->editor('Ben')];
    $this->draft = $this->open($this->node, $this->anna)['draft'];
  }

  private function pens(): DraftPens {
    return $this->container->get('aincient_core.drafts.pens');
  }

  private function choose(AccountInterface $who, string $do, string $kind = self::ME): ?string {
    return $this->pens()->choose($this->target($this->node), $this->draft, (int) $who->id(), $do, $kind)?->reason;
  }

  /**
   * The front door for one batch of $who, on the newest version.
   */
  private function sendAs(AccountInterface $who, string $kind = self::ME, array $batch = []): IntakeAnswer {
    $key = $who->id() . '-' . $kind;
    $this->lines[$key] ??= [$this->channel($who, $kind), 0];
    $seq = ++$this->lines[$key][1];
    static $n = 0;
    $n++;
    return $this->send($who, $this->target($this->node), $batch + [
      'channel' => $this->lines[$key][0],
      'seq' => $seq,
      'draft' => $this->draft,
    ] + (isset($batch['kind']) ? [] : [
      'base_version' => (int) $this->draftRow($this->draft)['version'],
      'changes' => [['op' => 'update_section', 'id' => self::sectionId($this->document($this->draft, 1), 0), 'props' => ['heading' => 'Edit ' . $n]]],
    ]));
  }

  /**
   * $who changes the page; the outcome in the pool, or the refusal.
   */
  private function write(AccountInterface $who, string $kind = self::ME): string {
    $sent = $this->sendAs($who, $kind);
    if (!$sent->isStored()) {
      return $sent->refusal?->reason;
    }
    $this->process($this->node);
    return $this->row($sent->op)['outcome'];
  }

  /**
   * Everybody with a pen right now, as anyone would see it.
   *
   * @return list<string>
   */
  private function writers(): array {
    $seen = $this->pens()->describe($this->draftRow($this->draft), (int) $this->anna->id(), self::ME);
    return array_values(array_map(static fn(array $a): string => $a['name'] . ($a['agent'] ? '’s assistant' : ''), array_filter($seen['actors'], static fn(array $a): bool => $a['writing'])));
  }

  private function look(AccountInterface $who): array {
    return $this->pens()->describe($this->draftRow($this->draft), (int) $who->id(), self::ME);
  }

  private function actor(array $seen, string $name, bool $agent = FALSE): ?array {
    foreach ($seen['actors'] as $actor) {
      if ($actor['name'] === $name && $actor['agent'] === $agent) {
        return $actor;
      }
    }
    return NULL;
  }

  public function testAPersonShowsTheirPhotoTheirAssistantDoesNot(): void {
    $this->assertNull($this->actor($this->look($this->anna), 'Anna')['picture'], 'No photo field on this site.');

    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    FieldStorageConfig::create(['field_name' => 'user_picture', 'entity_type' => 'user', 'type' => 'image'])->save();
    FieldConfig::create(['field_name' => 'user_picture', 'entity_type' => 'user', 'bundle' => 'user', 'label' => 'Picture'])->save();
    $file = File::create(['uri' => 'public://anna.png', 'status' => 1]);
    $file->save();
    // Loaded before the field was there.
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $account = User::load($this->anna->id());
    $account->set('user_picture', ['target_id' => $file->id()])->save();
    $this->write($this->ben);

    $this->assertStringEndsWith('/anna.png', $this->actor($this->look($this->anna), 'Anna')['picture']);
    $this->assertNull($this->actor($this->look($this->anna), 'Anna', TRUE)['picture']);
    $this->assertNull($this->actor($this->look($this->anna), 'Ben')['picture'], 'No photo was added.');

    // A small version where the site has the style, not the full upload.
    ImageStyle::create(['name' => 'thumbnail', 'label' => 'Thumbnail'])->save();
    $this->assertStringContainsString('/styles/thumbnail/public/anna.png', $this->actor($this->look($this->anna), 'Anna')['picture']);
  }

  /**
   * Move everything back, as if $seconds went by.
   */
  private function wait(int $seconds): void {
    $db = \Drupal::database();
    $db->query('UPDATE {aincient_draft} SET [tied_until] = GREATEST([tied_until] - :s, 0)', [':s' => $seconds]);
    $db->query('UPDATE {aincient_op} SET [finished] = [finished] - :s', [':s' => $seconds]);
    $db->query('UPDATE {aincient_draft_actor} SET [seen] = GREATEST([seen] - :s, 0)', [':s' => $seconds]);
  }

  public function testPeopleGoByTheNameTheyChose(): void {
    $names = fn(): array => array_column($this->pens()->describe($this->draftRow($this->draft), (int) $this->anna->id(), self::ME)['actors'], 'name');
    $this->assertSame(['Anna', 'Anna'], $names());
    $this->container->get('user.data')->set('aincient_chat', (int) $this->anna->id(), 'display_name', 'Anna Sommer');
    $this->assertSame(['Anna Sommer', 'Anna Sommer'], $names());
    $this->container->get('user.data')->delete('aincient_chat', (int) $this->anna->id(), 'display_name');
    $this->assertSame(['Anna', 'Anna'], $names());
  }

  /**
   * The pen is who changed the page just now, several at once.
   */
  public function testThePenShowsWhoIsWriting(): void {
    $this->assertSame([], $this->writers());
    $this->pens()->touch($this->draft, (int) $this->ben->id(), self::ME);
    $seen = $this->look($this->anna);
    $this->assertTrue($this->actor($seen, 'Ben')['here'], 'Ben has it open.');
    $this->assertSame([], $this->writers(), 'Having it open is not writing.');
    $this->assertNotNull($this->actor($seen, 'Anna', TRUE), 'Anna always sees their own assistant.');
    $this->assertNull($this->actor($seen, 'Ben', TRUE), 'Not one that did nothing here.');

    $this->assertSame('applied', $this->write($this->anna));
    $this->assertSame('applied', $this->write($this->ben, self::AGENT));
    $this->assertSame(['Anna', 'Ben’s assistant'], $this->writers());
    $this->assertSame(self::sectionId($this->document($this->draft, 1), 0), $this->actor($this->look($this->anna), 'Ben', TRUE)['section']);

    $this->wait(DraftPens::WRITING_SECONDS + 1);
    $this->assertSame([], $this->writers());
    $this->assertFalse($this->actor($this->look($this->anna), 'Ben', TRUE)['writing']);
    // An edit of no section (description, order) counts as well.
    $sent = $this->sendAs($this->ben, self::AGENT, ['base_version' => (int) $this->draftRow($this->draft)['version'], 'changes' => [['op' => 'set_meta', 'description' => 'About us']]]);
    $this->process($this->node);
    $this->assertContains($this->row($sent->op)['outcome'], ['applied', 'adjusted']);
    $this->wait(DraftPens::WRITING_SECONDS + 1);
    $ben = $this->actor($this->look($this->anna), 'Ben', TRUE);
    $this->assertSame([FALSE, TRUE, NULL], [$ben['writing'], $ben['lately'], $ben['section']]);
    $this->assertFalse($this->actor($this->look($this->ben), 'Ben')['lately'], 'Ben themselves wrote nothing.');
    $this->wait(300);
    $this->assertNull($this->actor($this->look($this->anna), 'Ben'), 'Gone when neither looking nor writing for a while.');
  }

  /**
   * A refused change gives no pen: it is not what a client says it does.
   */
  public function testARefusedChangeGivesNoPen(): void {
    $sent = $this->sendAs($this->ben, self::ME, ['base_version' => 1, 'changes' => [['op' => 'update_section', 'id' => 'nowhere', 'props' => ['heading' => 'x']]]]);
    $this->process($this->node);
    $this->assertSame('rejected', $this->row($sent->op)['outcome']);
    $this->assertSame([], $this->writers());
  }

  /**
   * The rule itself: while a pen is tied, nobody else can get one, however
   * they try.
   */
  public function testWhileAPenIsTiedNobodyElseCanEverShowOne(): void {
    $everybody = [[$this->anna, self::ME], [$this->anna, self::AGENT], [$this->ben, self::ME], [$this->ben, self::AGENT]];
    foreach ($everybody as [$who, $kind]) {
      $this->assertSame('applied', $this->write($who, $kind));
    }
    $this->assertCount(4, $this->writers());
    foreach ($everybody as [$holder, $as]) {
      $name = $holder->getDisplayName() . ($as === self::AGENT ? '’s assistant' : '');
      // Sent before the pen was tied, judged after it.
      $late = [];
      foreach ($everybody as [$who, $kind]) {
        if ([$who, $kind] !== [$holder, $as]) {
          $late[] = $this->sendAs($who, $kind);
        }
      }
      $this->assertNull($this->choose($holder, 'tie', $as));
      $this->assertSame([], array_diff($this->writers(), [$name]), "$name tied the pen: every other pen is gone at once.");
      $version = (int) $this->draftRow($this->draft)['version'];
      $this->process($this->node);
      foreach ($late as $sent) {
        $this->assertSame('rejected', $this->row($sent->op)['outcome']);
        $this->assertSame(WorkingCopyRefusal::WATCHING, $this->answer($sent->op)['changes'][0]['code'], 'The sender may send it again later.');
      }
      foreach ($everybody as [$who, $kind]) {
        if ([$who, $kind] === [$holder, $as]) {
          continue;
        }
        foreach ([[], ['kind' => DraftKind::RECORD], ['kind' => DraftKind::UPDATE], ['kind' => DraftKind::START_NEW]] as $batch) {
          $sent = $this->sendAs($who, $kind, $batch);
          $this->assertSame([409, WorkingCopyRefusal::WATCHING], [$sent->status, $sent->refusal?->code], $sent->refusal?->reason);
          $this->assertStringStartsWith('Only ', $sent->refusal?->reason);
        }
      }
      $this->assertSame($version, (int) $this->draftRow($this->draft)['version']);
      $this->assertSame([], array_diff($this->writers(), [$name]));
      $this->assertSame('applied', $this->write($holder, $as), "$name writes on.");
      $this->assertSame([$name], $this->writers());
      $this->assertNull($this->choose($holder, 'untie'), 'The person, for their assistant too.');
    }
    // And a pen that should not be there is not hidden: were a change of
    // somebody else saved all the same, it would show.
    $this->choose($this->anna, 'tie');
    $op = $this->sendAs($this->anna)->op;
    $this->process($this->node);
    \Drupal::database()->update('aincient_op')->fields(['channel' => $this->lines[$this->ben->id() . '-' . self::ME][0], 'seq' => 999])->condition('id', $op)->execute();
    $this->assertContains('Ben', $this->writers());
  }

  /**
   * Five minutes after the last change; each change starts them again.
   */
  public function testATiedPenComesLooseByItself(): void {
    $this->assertNull($this->choose($this->anna, 'tie'));
    $this->assertSame('Only Anna can write right now.', $this->write($this->ben));
    $this->wait(200);
    $this->assertSame('applied', $this->write($this->anna));
    $this->wait(200);
    $this->assertSame('Only Anna can write right now.', $this->write($this->ben), 'Anna wrote 200 seconds ago.');
    $this->assertEqualsWithDelta(100, $this->look($this->ben)['tied']['left'], 3);
    $this->assertNull($this->choose($this->anna, 'tie'), 'Again, without a change: five more minutes.');
    $this->assertEqualsWithDelta(300, $this->look($this->ben)['tied']['left'], 3);
    $this->wait(301);
    $this->assertNull($this->look($this->ben)['tied']);
    $this->assertSame('applied', $this->write($this->ben));
  }

  /**
   * One pen can be tied at a time, by whoever comes first.
   */
  public function testOnlyTheHolderUntiesIt(): void {
    $this->choose($this->anna, 'tie', self::AGENT);
    $this->assertSame('Only Anna’s assistant can write right now.', $this->choose($this->ben, 'tie'));
    $this->choose($this->ben, 'untie');
    $this->assertSame('Only Anna’s assistant can write right now.', $this->write($this->ben));
    $this->assertSame('Only your assistant can write right now.', $this->write($this->anna));
    $seen = $this->look($this->anna);
    $this->assertSame([TRUE, TRUE], [$seen['tied']['agent'], $seen['tied']['you']]);
    $this->assertNull($this->choose($this->anna, 'tie'), 'Anna takes it over from their own assistant.');
    $this->assertSame('Only Anna can write right now.', $this->write($this->anna, self::AGENT));
    $this->choose($this->anna, 'untie');
    $this->assertSame('applied', $this->write($this->ben));
  }

  /**
   * Others ask, the holder sees it and decides.
   */
  public function testAskingTheHolder(): void {
    $this->choose($this->ben, 'ask');
    $this->assertFalse($this->actor($this->look($this->ben), 'Ben')['asks'], 'Nobody to ask.');
    $this->choose($this->anna, 'tie');
    $this->choose($this->ben, 'ask');
    $this->assertTrue($this->actor($this->look($this->anna), 'Ben')['asks']);
    $this->choose($this->ben, 'unask');
    $this->assertFalse($this->actor($this->look($this->ben), 'Ben')['asks']);
    $this->choose($this->ben, 'ask');
    $this->choose($this->ben, 'decline');
    $this->assertTrue($this->actor($this->look($this->ben), 'Ben')['asks'], 'Only the holder decides.');
    $this->choose($this->anna, 'decline');
    $this->assertFalse($this->actor($this->look($this->ben), 'Ben')['asks']);
    $this->assertNotNull($this->look($this->ben)['tied']);
    $this->choose($this->ben, 'ask');
    $this->choose($this->anna, 'untie');
    $this->choose($this->anna, 'tie');
    $this->assertFalse($this->actor($this->look($this->ben), 'Ben')['asks'], 'An old question is not asked again.');
  }

  /**
   * Anybody can choose to only watch, and set their own assistant to it.
   */
  public function testOnlyWatching(): void {
    $this->choose($this->anna, 'watch', self::AGENT);
    $this->assertStringContainsString('only watches', $this->write($this->anna, self::AGENT));
    $this->assertSame('applied', $this->write($this->anna));
    $this->assertSame('applied', $this->write($this->ben, self::AGENT), 'Only their own.');
    $this->choose($this->ben, 'watch');
    $this->assertSame('You only watch right now.', $this->write($this->ben));
    $this->assertSame(['code' => WorkingCopyRefusal::WATCHING, 'reason' => 'You only watch right now.', 'facts' => ['holder' => NULL, 'agent' => FALSE]], $this->look($this->ben)['refusal']);
    $this->choose($this->ben, 'write');
    $this->assertSame('applied', $this->write($this->ben));
    // Tying a pen means to write; only watching gives it back.
    $this->choose($this->anna, 'tie', self::AGENT);
    $this->assertSame('applied', $this->write($this->anna, self::AGENT));
    $this->choose($this->anna, 'watch', self::AGENT);
    $this->assertNull($this->look($this->anna)['tied']);
  }

  /**
   * Saving and publishing the page itself is refused too, wherever it comes
   * from; another language and work without a person go on.
   */
  public function testThePageCannotBeSavedAround(): void {
    $this->choose($this->anna, 'tie');
    $save = function (): void {
      $node = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($this->node->id());
      $node->setNewRevision();
      $node->set('moderation_state', 'published')->save();
    };
    $this->setCurrentUser($this->ben);
    try {
      $save();
      $this->fail('Ben published around the tied pen.');
    }
    catch (\Exception $e) {
      $refused = $e instanceof PageSaveRefusedException ? $e : $e->getPrevious();
      $this->assertInstanceOf(PageSaveRefusedException::class, $refused);
      $this->assertStringContainsString('Only Anna can write right now.', $refused->getMessage());
    }
    $this->assertNull($this->container->get('aincient_core.drafts.creation')->create(new WorkingCopyTarget('page', (string) $this->node->id(), 'de'), new DraftSender($this->ben), 'person')['refusal'], 'German is another draft.');
    $this->setCurrentUser($this->anna);
    $save();
    $this->assertSame('published', $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($this->node->id())->get('moderation_state')->value);
  }

  /**
   * The holder's own other half is somebody else: tied to the assistant, its
   * person does not save the page in a browser, and the other way round. A
   * Record of the holder goes through in whoever's request it runs.
   */
  public function testTheHoldersOtherHalfDoesNotSaveEither(): void {
    $target = new WorkingCopyTarget('page', (string) $this->node->id(), 'en');
    $pens = $this->container->get('aincient_core.drafts.pens');
    $uid = (int) $this->anna->id();
    $stack = $this->container->get('request_stack');
    $browser = Request::create('/node/1/edit', 'POST');
    $browser->cookies->set($this->container->get('session_configuration')->getOptions($browser)['name'], 'abc');
    $token = Request::create('/api', 'POST');
    $token->headers->set(TestTokenAuth::HEADER, (string) $uid);

    foreach ([[self::AGENT, $token, $browser, 'Only your assistant can write right now.'], [self::ME, $browser, $token, 'Only Anna can write right now.']] as [$kind, $may, $not, $reason]) {
      $this->choose($this->anna, 'tie', $kind);
      $this->assertNull($pens->saveRefusal($target, $uid), 'No login to tell them apart (drush, cron).');
      $stack->push($may);
      $this->assertNull($pens->saveRefusal($target, $uid));
      $stack->pop();
      $stack->push($not);
      $this->assertSame($reason, $pens->saveRefusal($target, $uid)?->reason);
      $this->assertSame(['name' => 'Anna', 'agent' => $kind === self::AGENT, 'you' => TRUE], $pens->saveRefusal($target, $uid)?->facts['holder']);
      $this->assertNull($pens->judged(fn() => $pens->saveRefusal($target, $uid)));
      $stack->pop();
    }
  }

  /**
   * Starting a new draft leaves the tie behind with the old one, and a
   * deleted draft takes its actors with it.
   */
  public function testATieEndsWithItsDraft(): void {
    $lead = $this->createUser([...self::PERMS, DraftGrants::START_NEW], 'Lead');
    $this->choose($lead, 'tie');
    $sent = $this->sendAs($lead, self::ME, ['kind' => DraftKind::START_NEW]);
    $this->process($this->node);
    $this->assertSame('applied', $this->row($sent->op)['outcome']);
    $this->assertStringStartsWith('Locked by Lead, ', $this->choose($lead, 'tie'));
    $old = $this->draft;
    $this->draft = $this->open($this->node, $this->ben)['draft'];
    $this->assertSame('applied', $this->write($this->ben));
    $this->container->get('aincient_core.drafts.store')->delete($old);
    $this->assertSame(0, (int) \Drupal::database()->select('aincient_draft_actor')->condition('draft', $old)->countQuery()->execute()->fetchField());
  }

}
