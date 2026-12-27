<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_brand\Kernel;

use Drupal\aincient_brand\Controller\BrandController;
use Drupal\aincient_brand\WorkingCopy\BrandDraftContent;
use Drupal\aincient_brand\WorkingCopy\BrandDraftLifecycle;
use Drupal\aincient_core\WorkingCopy\Access\DraftGrants;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\Engine\IntakeAnswer;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\BrandRepository;
use Drupal\aincient_pages\ChromeRepository;
use Drupal\aincient_pages\Controller\BrandHistoryController;
use Drupal\aincient_pages\Controller\ChromeController;
use Drupal\aincient_pages\SiteIdentity;
use Drupal\Core\Config\DatabaseStorage;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The brand as a shared draft (0671): design and identity in one document, and
 * a Record puts all of it live, or none.
 *
 * @group aincient_brand
 */
#[RunTestsInSeparateProcesses]
final class BrandDraftTest extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'file', 'image', 'media', 'key', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_chat', 'aincient_brand',
  ];

  private const STUDIO = 'use aincient studio design_system';

  private WorkingCopyTarget $brand;

  private AccountInterface $anna;

  private AccountInterface $ben;

  protected function setUp(): void {
    parent::setUp();
    // Nobody asks Google here.
    $this->container->set('http_client', new Client(['handler' => static fn(RequestInterface $r) => Create::rejectionFor(new ConnectException('offline', $r))]));
    $this->installEntitySchema('user');
    $this->installEntitySchema('aincient_brand_revision');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('aincient_core', ['aincient_draft_document', 'aincient_draft', 'aincient_draft_version', 'aincient_channel', 'aincient_op', 'aincient_draft_actor']);
    $this->installConfig(['system', 'workflows', 'content_moderation', 'aincient_pages']);
    $this->createUser();
    $this->anna = $this->createUser([self::STUDIO, DraftGrants::START_NEW], 'anna');
    $this->ben = $this->createUser([self::STUDIO, DraftGrants::MACHINE_RECORD], 'ben');
    $this->design()->update(['brand_primary' => '#112233']);
    $this->identity()->update(['name' => 'Acme', 'tone' => "Plain.\n\nShort."], '');
    $this->brand = new WorkingCopyTarget(BrandDraftLifecycle::KIND, BrandDraftLifecycle::NAME);
  }

  public function testTheDocumentIsTheBrandAsSaved(): void {
    $document = $this->store()->open($this->brand, (int) $this->anna->id())['document'];
    $this->assertSame('#112233', $document['tokens']['brand_primary']);
    $this->assertSame('', $document['tokens']['neutral_border'] ?? NULL, 'Every token has its place; empty is the shipped value.');
    $this->assertSame('Acme', $document['identity']['name']);
    $this->assertSame(['header' => ['logo_position', 'logo_size', 'logo_variant'], 'footer' => ['logo_size', 'logo_variant']], array_map(array_keys(...), $document['layout']));
    $this->assertArrayNotHasKey('status', $document);
  }

  /**
   * Two people, one draft, one Publish: everything they did is live at once,
   * with one history entry that says who took part.
   */
  public function testTwoPeoplePublishOnce(): void {
    $draft = $this->open();
    [$anna, $ben] = [$this->channel($this->anna), $this->channel($this->ben)];
    $this->assertSame('done', $this->push($this->anna, $anna, 1, $draft, 1, [self::tokens(['brand_primary' => '#ff0000'])])['changes'][0]['result']);
    $both = $this->push($this->ben, $ben, 1, $draft, 1, [
      self::tokens(['neutral_border' => '#00ff00']),
      ['op' => 'set_identity', 'fields' => ['name' => 'Acme & Co']],
      ['op' => 'set_layout', 'header' => ['logo_size' => 'large']],
    ]);
    $this->assertSame(['done', 'done', 'done'], array_column($both['changes'], 'result'));
    $clash = $this->push($this->ben, $ben, 2, $draft, 1, [self::tokens(['brand_primary' => '#0000ff'])]);
    $this->assertSame(['conflict', 'tokens/brand_primary', 'anna'], [$clash['changes'][0]['code'], $clash['changes'][0]['facts']['path'], $clash['changes'][0]['facts']['by']]);
    $this->assertSame('#112233', $this->design()->tokens()['brand_primary'], 'Nothing is live before Publish.');

    $entries = count($this->history());
    $recorded = $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD);
    $this->assertSame('done', $recorded['changes'][0]['result']);
    $this->assertSame(['#ff0000', '#00ff00'], [$this->design()->tokens()['brand_primary'], $this->design()->tokens()['neutral_border']]);
    $this->assertSame('Acme & Co', $this->identity()->name());
    $this->assertSame('large', $this->container->get('aincient_pages.chrome_repository')->header()['logo_size']);

    $history = $this->history();
    $this->assertCount($entries + 1, $history);
    $this->assertSame((string) $this->anna->id(), (string) $history[0]->get('uid')->target_id);
    $this->assertStringContainsString('2 tokens', (string) $history[0]->get('summary')->value);
    $this->assertStringContainsString('name', (string) $history[0]->get('summary')->value);
    $this->assertStringNotContainsString('ben', (string) $history[0]->get('summary')->value, 'Names are looked up, never stored (0650).');
    $this->assertEqualsCanonicalizing([(int) $this->anna->id(), (int) $this->ben->id()], array_column($history[0]->tookPart(), 'sender'));
    $this->assertSame('anna with ben', (string) BrandHistoryController::create($this->container)->list()['#rows'][0][1]);
    $this->assertFalse($this->store()->unrecorded($this->store()->draft($draft)));
  }

  /**
   * The name alone has a history entry too: it says who changed what.
   */
  public function testAnIdentityChangeAloneIsInTheHistory(): void {
    $draft = $this->open();
    $anna = $this->channel($this->anna);
    $entries = count($this->history());
    $this->push($this->anna, $anna, 1, $draft, 1, [['op' => 'set_identity', 'fields' => ['tagline' => 'We care']]]);
    $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD);
    $this->assertCount($entries + 1, $this->history());
    $this->assertStringContainsString('tagline', (string) $this->history()[0]->get('summary')->value);
  }

  /**
   * An earlier brand goes into the draft whole: design, name, texts and the
   * logo's place (0675). An entry that holds the design alone leaves the rest.
   */
  public function testAnEarlierBrandGoesIntoTheDraft(): void {
    $draft = $this->open();
    $anna = $this->channel($this->anna);
    $change = fn(int $seq, string $colour, string $name, string $size) => $this->push($this->anna, $anna, $seq, $draft, $this->version($draft), [
      self::tokens(['brand_primary' => $colour]),
      ['op' => 'set_identity', 'fields' => ['name' => $name]],
      ['op' => 'set_layout', 'header' => ['logo_size' => $size]],
    ]);
    $change(1, '#ff0000', 'First', 'large');
    $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD);
    $first = (int) $this->history()[0]->id();
    $change(3, '#0000ff', 'Second', 'small');
    $this->act($this->anna, $anna, 4, $draft, DraftKind::RECORD);

    $lifecycle = $this->container->get('aincient_core.working_copy_kinds')->get(BrandDraftLifecycle::KIND)->lifecycle;
    $offered = $lifecycle->versions($this->brand);
    $this->assertSame([$first, ''], [$offered[0]['id'], $offered[0]['state']]);
    $put = $this->act($this->anna, $anna, 5, $draft, DraftKind::VERSION, ['from' => $first, 'seen' => $this->version($draft)]);
    $this->assertSame('done', $put['changes'][0]['result'], $put['changes'][0]['reason'] ?? '');
    $now = $this->store()->document($draft, $this->version($draft));
    $this->assertSame(['#ff0000', 'First', 'large'], [$now['tokens']['brand_primary'], $now['identity']['name'], $now['layout']['header']['logo_size']]);
    $this->assertSame('Second', $this->identity()->name(), 'Nothing is live before Publish.');

    // As written before 0.45.0.
    $old = $this->history()[1];
    $old->set('data', json_encode(['tokens' => ['brand_primary' => '#00ff00']]))->save();
    $this->assertSame('Design only', $lifecycle->versions($this->brand)[0]['state']);
    $this->act($this->anna, $anna, 6, $draft, DraftKind::VERSION, ['from' => (int) $old->id(), 'seen' => $this->version($draft)]);
    $now = $this->store()->document($draft, $this->version($draft));
    $this->assertSame(['#00ff00', 'First', 'large'], [$now['tokens']['brand_primary'], $now['identity']['name'], $now['layout']['header']['logo_size']]);
  }

  /**
   * Heading font by one, body font by the other: no clash, and the list of web
   * fonts follows from both.
   */
  public function testTwoFontsByTwoPeople(): void {
    $draft = $this->open();
    $this->push($this->anna, $anna = $this->channel($this->anna), 1, $draft, 1, [self::tokens(['font_family_display' => '"Lora", Georgia, serif'])]);
    $second = $this->push($this->ben, $this->channel($this->ben), 1, $draft, 1, [self::tokens(['font_family_base' => '"Inter", sans-serif'])]);
    $this->assertSame('done', $second['changes'][0]['result']);
    $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD);
    $this->assertEqualsCanonicalizing(['Lora', 'Inter'], $this->design()->fontFamilies());
  }

  /**
   * A long text merges by paragraph; an empty token goes back to the shipped
   * value.
   */
  public function testLongTextsAndTheShippedValue(): void {
    $draft = $this->open();
    [$anna, $ben] = [$this->channel($this->anna), $this->channel($this->ben)];
    $this->push($this->anna, $anna, 1, $draft, 1, [['op' => 'set_identity', 'fields' => ['tone' => "Warm.\n\nShort."]], self::tokens(['brand_primary' => ''])]);
    $this->assertSame('done', $this->push($this->ben, $ben, 1, $draft, 1, [['op' => 'set_identity', 'fields' => ['tone' => "Plain.\n\nVery short."]]])['changes'][0]['result']);
    $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD);
    $this->assertSame("Warm.\n\nVery short.", $this->identity()->guidelines()['tone']);
    $this->assertArrayNotHasKey('brand_primary', $this->design()->tokens());
    $this->assertStringContainsString('brand_primary → shipped value', (string) $this->history()[0]->get('summary')->value);
  }

  public function testWhatDoesNotFitIsRefusedWithWhy(): void {
    $draft = $this->open();
    $anna = $this->channel($this->anna);
    $wrong = [
      [self::tokens(['nonsense' => '#fff']), 'nonsense'],
      [self::tokens(['brand_primary' => 'url(http://x)']), 'brand_primary'],
      [['op' => 'set_identity', 'fields' => ['logo' => 'https://example.com/x.png']], 'logo'],
      [['op' => 'set_identity', 'fields' => ['mail' => 'a@example.com']], 'mail'],
      [['op' => 'set_layout', 'header' => ['sticky' => FALSE]], 'sticky'],
      [['op' => 'set_tokens', 'tokens' => []], 'tokens'],
      [['op' => 'reset'], 'reset'],
    ];
    foreach ($wrong as $i => [$op, $names]) {
      $answer = $this->push($this->anna, $anna, $i + 1, $draft, 1, [$op])['changes'][0];
      $this->assertSame(['rejected', BrandDraftContent::REFUSED], [$answer['result'], $answer['code'] ?? NULL], $names);
      $this->assertStringContainsString($names, $answer['reason']);
    }
    $this->assertSame(1, (int) $this->store()->draft($draft)['version']);
  }

  /**
   * The stage counts at once and is no change of the brand; a colour saved
   * elsewhere is one, and is merged in.
   */
  public function testChangesOutsideTheDraft(): void {
    $lifecycle = $this->container->get('aincient_brand.draft_lifecycle');
    $draft = $this->open();
    $anna = $this->channel($this->anna);
    $before = $lifecycle->fingerprint($this->brand);
    $this->design()->setStatus('polish', TRUE);
    $this->identity()->updateSite(['mail' => 'hello@example.com']);
    $this->container->get('aincient_pages.chrome_repository')->update(['header' => ['sticky' => FALSE]]);
    $this->assertSame($before, $lifecycle->fingerprint($this->brand));

    $this->design()->update(['neutral_border' => '#00ff00']);
    $this->assertNotSame($before, $lifecycle->fingerprint($this->brand));
    $this->push($this->anna, $anna, 1, $draft, 1, [self::tokens(['brand_primary' => '#ff0000'])]);
    $this->assertSame('done', $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD)['changes'][0]['result']);
    $this->assertSame(['#ff0000', '#00ff00'], [$this->design()->tokens()['brand_primary'], $this->design()->tokens()['neutral_border']]);
    $this->assertSame(['stage' => 'polish', 'locked' => TRUE], $this->design()->status());
    $this->assertSame('hello@example.com', $this->identity()->site()['mail']);
    $this->assertFalse($this->container->get('aincient_pages.chrome_repository')->header()['sticky']);
  }

  /**
   * A machine writes in the draft and never publishes, not even with the
   * permission to record (0589).
   */
  public function testAMachineNeverPublishes(): void {
    $draft = $this->open();
    $machine = $this->channel($this->ben, DraftChannels::MACHINE);
    $this->assertSame('done', $this->push($this->ben, $machine, 1, $draft, 1, [self::tokens(['brand_primary' => '#ff0000'])])['changes'][0]['result']);
    $refused = $this->act($this->ben, $machine, 2, $draft, DraftKind::RECORD)['changes'][0];
    $this->assertSame(['rejected', BrandDraftLifecycle::PEOPLE_PUBLISH], [$refused['result'], $refused['code']]);
    $this->assertSame('#112233', $this->design()->tokens()['brand_primary']);
    $this->assertSame('done', $this->act($this->anna, $this->channel($this->anna), 1, $draft, DraftKind::RECORD)['changes'][0]['result']);
    $this->assertSame('#ff0000', $this->design()->tokens()['brand_primary']);
  }

  /**
   * All or none: a Publish that breaks half way leaves the brand as it was, for
   * this request and, through the config cache, for every other.
   */
  public function testAPublishTakenBackLeavesNothingBehind(): void {
    $lifecycle = $this->container->get('aincient_brand.draft_lifecycle');
    $base = $lifecycle->loadBase($this->brand);
    $document = $base->document;
    $document['tokens']['brand_primary'] = '#ff0000';
    $document['identity']['name'] = 'Half';
    $document['layout']['header']['logo_size'] = 'large';

    $transaction = $this->container->get('database')->startTransaction();
    $savepoint = $this->container->get('database')->startTransaction();
    $this->assertTrue($lifecycle->record($this->brand, $document, $base->fingerprint, ['shown' => TRUE])->isRecorded());
    $savepoint->rollBack();
    unset($savepoint);
    $this->assertSame($base->fingerprint, $lifecycle->fingerprint($this->brand), 'The next change in this run sees the brand as it is.');
    $transaction->commitOrRelease();
    unset($transaction);

    $this->assertSame(['#112233', 'Acme', 'medium'], [$this->design()->tokens()['brand_primary'], $this->identity()->name(), $this->container->get('aincient_pages.chrome_repository')->header()['logo_size']]);
    $cached = $this->container->get('config.storage');
    $this->assertSame('#112233', $cached->read(BrandRepository::CONFIG)['tokens']['brand_primary']);
    $this->assertSame('Acme', $cached->read(SiteIdentity::CONFIG)['guidelines']['name']);
    $this->assertNotSame('large', $cached->read(ChromeRepository::CONFIG)['header']['logo_size'] ?? NULL);
  }

  public function testASaveInBetweenIsRefused(): void {
    $lifecycle = $this->container->get('aincient_brand.draft_lifecycle');
    $base = $lifecycle->loadBase($this->brand);
    $this->design()->update(['brand_primary' => '#abcdef']);
    $refused = $lifecycle->record($this->brand, $base->document, $base->fingerprint, ['shown' => TRUE]);
    $this->assertSame('saved_meanwhile', $refused->refusal?->code);
  }

  /**
   * A draft from before an update has other tokens than the site has today. It
   * still takes two people's work, and a token that is gone does not stop its
   * Publish.
   */
  public function testADraftOutlivesAnUpdateOfTheTokens(): void {
    $draft = $this->open();
    // As that draft was written: without a token of today, with one of then.
    foreach (['aincient_draft_version' => ['document', 'draft'], 'aincient_draft' => ['base_document', 'id']] as $table => [$column, $key]) {
      $database = $this->container->get('database');
      $document = json_decode((string) $database->query("SELECT [$column] FROM {{$table}} WHERE [$key] = :id", [':id' => $draft])->fetchField(), TRUE);
      if ($document !== NULL) {
        unset($document['tokens']['neutral_border']);
        $document['tokens']['old_token'] = '';
        $database->update($table)->fields([$column => json_encode($document)])->condition($key, $draft)->execute();
      }
    }
    [$anna, $ben] = [$this->channel($this->anna), $this->channel($this->ben)];
    $this->assertSame('done', $this->push($this->anna, $anna, 1, $draft, 1, [self::tokens(['brand_primary' => '#ff0000'])])['changes'][0]['result']);
    $second = $this->push($this->ben, $ben, 1, $draft, 1, [['op' => 'set_identity', 'fields' => ['name' => 'Acme & Co']], self::tokens(['neutral_border' => '#00ff00'])]);
    $this->assertSame(['done', 'done'], array_column($second['changes'], 'result'), 'Nothing clashes.');
    // Saved elsewhere meanwhile: a token new to the draft is no clash either.
    $this->design()->update(['neutral_surface' => '#fefefe']);
    $this->assertSame('done', $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD)['changes'][0]['result']);
    $this->assertSame(['#ff0000', '#00ff00', '#fefefe'], [$this->design()->tokens()['brand_primary'], $this->design()->tokens()['neutral_border'], $this->design()->tokens()['neutral_surface']]);
    $this->assertSame('Acme & Co', $this->identity()->name());
  }

  /**
   * A changed token that an update took away is nobody's to mend any more.
   */
  public function testAGoneTokenDoesNotStopThePublish(): void {
    $lifecycle = $this->container->get('aincient_brand.draft_lifecycle');
    $base = $lifecycle->loadBase($this->brand);
    $document = $base->document;
    $document['tokens']['old_token'] = '#123456';
    $document['tokens']['brand_primary'] = '#ff0000';
    $this->assertTrue($lifecycle->record($this->brand, $document, $base->fingerprint, ['shown' => TRUE])->isRecorded());
    $this->assertSame('#ff0000', $this->design()->tokens()['brand_primary']);
    $this->assertArrayNotHasKey('old_token', $this->design()->tokens());
  }

  public function testNothingToPublishLeavesNoHistoryEntry(): void {
    $lifecycle = $this->container->get('aincient_brand.draft_lifecycle');
    $base = $lifecycle->loadBase($this->brand);
    $entries = count($this->history());
    $document = $base->document;
    unset($document['tokens']['neutral_border']);
    $this->assertTrue($lifecycle->record($this->brand, $document, $base->fingerprint, ['shown' => TRUE])->isRecorded());
    $this->assertCount($entries, $this->history());
  }

  /**
   * Another request's save read the brand before a Publish went through. It
   * writes only its own part, or the Publish would be undone without a word.
   */
  public function testASaveElsewhereKeepsWhatWasPublished(): void {
    // What this request read of them before.
    $this->design()->tokens();
    $this->identity()->name();
    $chrome = $this->container->get('aincient_pages.chrome_repository');
    $chrome->header();
    foreach ([BrandRepository::CONFIG, SiteIdentity::CONFIG, ChromeRepository::CONFIG] as $name) {
      $this->container->get('config.factory')->getEditable($name);
      $this->container->get('config.storage')->read($name);
    }
    // Another process publishes: neither the request nor its cache knows.
    $stored = new DatabaseStorage($this->container->get('database'), 'config');
    $stored->write(BrandRepository::CONFIG, ['tokens' => ['brand_primary' => '#ff0000']] + $stored->read(BrandRepository::CONFIG));
    $stored->write(SiteIdentity::CONFIG, ['guidelines' => ['name' => 'Published'], 'logo' => 'media:7'] + $stored->read(SiteIdentity::CONFIG));
    $stored->write(ChromeRepository::CONFIG, ['header' => ['logo_size' => 'large']] + ($stored->read(ChromeRepository::CONFIG) ?: []));

    $this->design()->setStatus('polish', FALSE);
    $this->identity()->updateSite(['mail' => 'hello@example.com']);
    $chrome->update(['header' => ['sticky' => FALSE]]);

    $this->assertSame('#ff0000', $stored->read(BrandRepository::CONFIG)['tokens']['brand_primary']);
    $this->assertSame('polish', $stored->read(BrandRepository::CONFIG)['status']['stage']);
    $this->assertSame(['Published', 'media:7', 'hello@example.com'], [$stored->read(SiteIdentity::CONFIG)['guidelines']['name'], $stored->read(SiteIdentity::CONFIG)['logo'], $stored->read(SiteIdentity::CONFIG)['site']['mail']]);
    $this->assertSame('large', $stored->read(ChromeRepository::CONFIG)['header']['logo_size']);
  }

  /**
   * An image only the draft has: whoever deletes it is told.
   */
  public function testAnImageInTheDraftIsInUse(): void {
    $this->installEntitySchema('node');
    $this->installEntitySchema('media');
    $usage = $this->container->get('aincient_pages.media_usage');
    $draft = $this->open();
    $this->assertSame([], $usage->placements(42));
    $this->push($this->anna, $this->channel($this->anna), 1, $draft, 1, [['op' => 'set_identity', 'fields' => ['logo' => 'media:42']]]);
    $this->assertSame(['Shared draft: the brand'], $usage->placements(42));
    $this->assertSame([], $usage->placements(4), 'media:42 is not media:4.');
  }

  /**
   * The list before Publish: what changes, in words, by whom, and colours that
   * do not go together although nobody chose both.
   */
  public function testTheListBeforePublish(): void {
    $goingLive = $this->container->get('aincient_brand.going_live');
    $this->setCurrentUser($this->anna);
    $asked = fn(): array => json_decode((string) BrandController::create($this->container)->goingLive()->getContent(), TRUE);
    $this->assertSame([], $asked()['changes']);
    $this->assertStringContainsString('"shown":{}', (string) BrandController::create($this->container)->goingLive()->getContent(), 'An object, also with nothing in it.');
    $this->assertSame([], $goingLive->of($this->anna)['changes'], 'No draft, nothing to publish.');
    $this->design()->update(['brand_primary' => 'var(--color-blue-700)', 'brand_primary_foreground' => 'var(--color-blue-50)']);
    $draft = $this->open();
    [$anna, $ben] = [$this->channel($this->anna), $this->channel($this->ben)];
    $machine = $this->channel($this->ben, DraftChannels::MACHINE);
    $this->push($this->anna, $anna, 1, $draft, 1, [self::tokens(['brand_primary' => 'var(--color-blue-200)'])]);
    $this->push($this->ben, $ben, 1, $draft, 1, [['op' => 'set_identity', 'fields' => ['name' => 'Acme & Co', 'tone' => '']], ['op' => 'set_layout', 'footer' => ['logo_size' => 'large']]]);
    $this->push($this->ben, $machine, 1, $draft, 1, [self::tokens(['neutral_border' => '#00ff00'])]);
    // Changed and changed back: took part, with nothing of it in the list.
    $carla = $this->createUser([self::STUDIO], 'carla');
    $hers = $this->channel($carla);
    $this->push($carla, $hers, 1, $draft, 1, [self::tokens(['neutral_surface' => '#eeeeee'])]);
    $now = (int) $this->container->get('aincient_core.drafts.store')->draft($draft)['version'];
    $this->push($carla, $hers, 2, $draft, $now, [self::tokens(['neutral_surface' => '#fcfaf7'])]);

    $list = $goingLive->of($this->anna);
    $this->assertEquals(json_decode(json_encode($list), TRUE), $asked(), 'The console is told the same.');
    $said = array_column($list['changes'], NULL, 'label');
    $label = fn(string $token): string => $this->container->get('aincient_pages.design_tokens')->get($token)['label'];
    $this->assertSame(['Blue 200 (was: Blue 700)', ['You']], [$said[$label('brand_primary')]['text'], $said[$label('brand_primary')]['by']]);
    $this->assertSame(['#00ff00 (was: The shipped value)', ['ben’s assistant']], [$said[$label('neutral_border')]['text'], $said[$label('neutral_border')]['by']]);
    $this->assertSame(['Acme & Co', ['ben']], [$said['Name']['text'], $said['Name']['by']]);
    $this->assertSame(['', "Plain.\n\nShort."], [$said['Tone of voice']['text'], $said['Tone of voice']['gone']]);
    $this->assertSame('Large (was: Medium)', $said['Logo size in the footer']['text']);
    $this->assertCount(5, $list['changes']);
    $this->assertSame(['carla'], $list['others']);
    $this->assertNotEmpty($list['advice']);
    $this->assertStringContainsString($label('brand_primary'), implode(' ', $list['advice']));

    // Somebody goes on typing: the Publish of what was shown is refused.
    $this->push($this->ben, $ben, 2, $draft, 1, [['op' => 'set_identity', 'fields' => ['tagline' => 'New']]]);
    $this->assertSame('not_as_shown', $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD, ['shown' => array_diff_key($list['shown'], ['draft' => 1])])['changes'][0]['code']);
    $this->assertSame('Acme', $this->identity()->name());
    $again = $goingLive->of($this->anna);
    $this->assertSame('done', $this->act($this->anna, $anna, 3, $draft, DraftKind::RECORD, ['shown' => array_diff_key($again['shown'], ['draft' => 1])])['changes'][0]['result']);
    $after = $goingLive->of($this->anna);
    $this->assertSame([[], [], []], [$after['changes'], $after['others'], $after['advice']], 'What is hard to read on the site already is not told again.');
  }

  /**
   * How far the design is, and whether it is locked: each can be said alone.
   */
  public function testStageAndLock(): void {
    $say = function (array $body): array {
      $answer = BrandController::create($this->container)->setStatus(Request::create('/', 'POST', [], [], [], [], json_encode($body)));
      return [$answer->getStatusCode(), $this->design()->status()['stage'], $this->design()->status()['locked']];
    };
    [$first, $other] = [BrandRepository::STAGES[0], BrandRepository::STAGE_POLISH];
    $this->assertSame([200, $first, FALSE], $say(['stage' => $first, 'locked' => FALSE]));
    $this->assertSame([200, $first, TRUE], $say(['locked' => TRUE]));
    $this->assertSame([200, $other, TRUE], $say(['stage' => $other]));
    $this->assertSame([422, $other, TRUE], $say(['stage' => 'nonsense', 'locked' => FALSE]));
  }

  /**
   * Recording the brand puts it live, so it says what somebody looked at.
   */
  public function testAPublishWithoutTheListIsRefused(): void {
    $draft = $this->open();
    $anna = $this->channel($this->anna);
    $this->push($this->anna, $anna, 1, $draft, 1, [self::tokens(['brand_primary' => '#ff0000'])]);
    $this->assertSame('not_as_shown', $this->act($this->anna, $anna, 2, $draft, DraftKind::RECORD, [])['changes'][0]['code']);
    $this->assertSame('#112233', $this->design()->tokens()['brand_primary']);
    $this->assertSame('done', $this->act($this->anna, $anna, 3, $draft, DraftKind::RECORD)['changes'][0]['result']);
  }

  /**
   * A console from before the update would publish past the draft.
   */
  public function testAnOldConsoleIsAskedToLoadAgain(): void {
    $brand = BrandController::create($this->container)->save();
    $chrome = ChromeController::create($this->container);
    $answers = [$brand];
    foreach ([['identity' => ['guidelines' => ['name' => 'Old']]], ['identity' => ['logo' => '']], ['chrome' => ['footer' => ['logo_size' => 'large']]]] as $body) {
      $answers[] = $chrome->save(Request::create('/atelier/chrome/save', 'POST', content: json_encode($body)));
    }
    foreach ($answers as $answer) {
      $this->assertSame([422, 'reload'], [$answer->getStatusCode(), json_decode($answer->getContent(), TRUE)['code']]);
    }
    $this->assertSame('Acme', $this->identity()->name());
  }

  /**
   * Who may: the Identity studio's permission, and only while it is on.
   */
  public function testWhoMayDraft(): void {
    $access = $this->container->get('aincient_brand.draft_access');
    $stranger = $this->createUser(['access content'], 'stranger');
    $this->assertTrue($access->mayDraft($this->anna));
    $this->assertFalse($access->mayDraft($stranger));
    $this->assertFalse($access->access($this->brand, $stranger, 'view')->isAllowed());
    $this->container->get('aincient_chat.studio_switch')->setEnabled('design_system', FALSE);
    $this->assertFalse($access->mayDraft($this->anna));
    $this->assertFalse($access->access($this->brand, $this->anna, 'update')->isAllowed());
  }

  public function testThereIsOneBrand(): void {
    $lifecycle = $this->container->get('aincient_brand.draft_lifecycle');
    $this->assertEquals($this->brand, $lifecycle->canonical($this->brand));
    $this->assertNull($lifecycle->canonical(new WorkingCopyTarget('brand', 'other')));
    $this->assertNull($lifecycle->canonical(new WorkingCopyTarget('brand', BrandDraftLifecycle::NAME, 'de')));
  }

  public function testAChangeIsToldInTheStudiosWords(): void {
    $content = $this->container->get('aincient_brand.draft_content');
    $before = $after = $this->container->get('aincient_brand.draft_lifecycle')->loadBase($this->brand)->document;
    $after['tokens']['brand_primary'] = '#ff0000';
    $after['identity']['name'] = '';
    $label = $this->container->get('aincient_pages.design_tokens')->get('brand_primary')['label'];
    $this->assertSame([['label' => $label, 'text' => '#ff0000'], ['label' => 'Name', 'text' => '']], $content->describe($before, $after));
  }

  /**
   * @param array<string, string> $tokens
   */
  private static function tokens(array $tokens): array {
    return ['op' => 'set_tokens', 'tokens' => $tokens];
  }

  private function design(): BrandRepository {
    return $this->container->get('aincient_pages.brand');
  }

  private function identity(): SiteIdentity {
    return $this->container->get('aincient_pages.site_identity');
  }

  private function store(): DraftStore {
    return $this->container->get('aincient_core.drafts.store');
  }

  /**
   * @return list<\Drupal\aincient_pages\Entity\BrandRevision>
   */
  private function history(): array {
    return $this->container->get('aincient_pages.brand_revisioner')->recent();
  }

  private function open(): int {
    return $this->store()->open($this->brand, (int) $this->anna->id())['draft'];
  }

  private function channel(AccountInterface $account, string $kind = DraftChannels::PERSON): string {
    return $this->container->get('aincient_core.drafts.channels')->open((int) $account->id(), $kind, 'editor');
  }

  private function send(AccountInterface $account, string $channel, int $seq, int $draft, int $base, array $changes): IntakeAnswer {
    return $this->container->get('aincient_core.drafts.intake')->accept(new DraftSender($account), $this->brand, ['channel' => $channel, 'seq' => $seq, 'draft' => $draft, 'base_version' => $base, 'format' => BrandDraftContent::FORMAT, 'changes' => $changes]);
  }

  private function push(AccountInterface $account, string $channel, int $seq, int $draft, int $base, array $changes): array {
    $stored = $this->send($account, $channel, $seq, $draft, $base, $changes);
    $this->assertTrue($stored->isStored(), (string) $stored->refusal?->reason);
    $this->process();
    return $this->answer($stored->op);
  }

  /**
   * A Publish without $extra is of the list as it is now.
   */
  private function act(AccountInterface $account, string $channel, int $seq, int $draft, string $kind, ?array $extra = NULL): array {
    $extra ??= $kind !== DraftKind::RECORD ? [] : ['shown' => [
      'version' => (int) $this->store()->draft($draft)['version'],
      'page' => $this->container->get('aincient_brand.draft_lifecycle')->fingerprint($this->brand),
    ]];
    $stored = $this->container->get('aincient_core.drafts.intake')->accept(new DraftSender($account), $this->brand, ['kind' => $kind, 'channel' => $channel, 'seq' => $seq, 'draft' => $draft] + $extra);
    if (!$stored->isStored()) {
      return ['changes' => [['result' => 'rejected'] + $stored->refusal->toArray()]];
    }
    $this->process();
    return $this->answer($stored->op);
  }

  private function version(int $draft): int {
    return (int) $this->store()->draft($draft)['version'];
  }

  private function process(): void {
    $this->container->get('aincient_core.drafts.processor')->process($this->brand);
  }

  private function answer(int $op): array {
    return $this->container->get('aincient_core.drafts.answers')->answer($op);
  }

  /**
   * The assistant's change is written into the draft on the server, as the
   * assistant of its person, and the answer says what became of it (0655).
   */
  public function testTheAssistantWritesInTheDraft(): void {
    $draft = $this->open();
    $applier = $this->container->get('aincient_pages.preview_applier');
    $turn = $this->container->get('aincient_chat.brand_turn_context');
    $this->setCurrentUser($this->ben);
    $about = ['overrides' => ['--brand-primary' => '#112233'], 'fonts' => []];
    $plain = $turn->variables($about);
    $change = ['tokens_json' => json_encode(['brand_primary' => '#ff0000', 'neutral_border' => '#00ff00'])];
    $this->assertArrayNotHasKey('written', $applier->commit($applier->apply($change))['payload'], 'Without an open draft the browser applies it.');
    $this->assertSame(1, (int) $this->store()->draft($draft)['version']);

    $this->assertSame($plain, $turn->variables($about + ['draft' => $draft, 'draft_version' => 1]), 'The agent reads the same with and without a shared draft.');
    // Anna changes one of the two meanwhile: hers stays.
    $this->push($this->anna, $this->channel($this->anna), 1, $draft, 1, [self::tokens(['neutral_border' => '#0000ff'])]);
    $done = $applier->commit($applier->apply($change));
    $label = fn(string $token): string => $this->container->get('aincient_pages.design_tokens')->get($token)['label'];
    $this->assertSame([$label('brand_primary')], $done['payload']['written']['changes']);
    $this->assertSame([[$label('neutral_border'), 'conflict']], array_map(static fn(array $r): array => [$r['label'], $r['code']], $done['payload']['written']['refused']));
    $this->assertStringContainsString('Not in the draft: ' . $label('neutral_border'), $done['summary']);
    $this->assertSame(['#ff0000', '#0000ff'], [$this->tokensNow($draft)['brand_primary'], $this->tokensNow($draft)['neutral_border']]);
    $this->assertSame('#112233', $this->design()->tokens()['brand_primary']);
    // Told once, it writes on what is there now.
    $this->assertSame([], $applier->commit($applier->apply($change))['payload']['written']['refused']);

    $this->push($this->anna, $this->channel($this->anna), 1, $draft, (int) $this->store()->draft($draft)['version'], [self::tokens(['neutral_surface' => '#eeeeee'])]);
    $turn->variables($about + ['draft' => $draft]);
    $back = $applier->commit($applier->apply(['reset' => TRUE]));
    $this->assertSame([$label('brand_primary')], $back['payload']['written']['changes'], 'A reset takes back what this person and their assistant changed.');
    $this->assertEqualsCanonicalizing([$label('neutral_border'), $label('neutral_surface')], $back['payload']['written']['kept']);
    $this->assertSame(['#112233', '#eeeeee'], [$this->tokensNow($draft)['brand_primary'], $this->tokensNow($draft)['neutral_surface']]);
  }

  public function testTheAssistantStopsWhereItMayNotWrite(): void {
    $draft = $this->open();
    $applier = $this->container->get('aincient_pages.preview_applier');
    $turn = $this->container->get('aincient_chat.brand_turn_context');
    $this->setCurrentUser($this->ben);
    $change = ['tokens_json' => json_encode(['brand_primary' => '#ff0000'])];
    $turn->variables(['draft_undecided' => TRUE]);
    $asked = $applier->commit($applier->apply($change));
    $this->assertSame('undecided', $asked['payload']['written']['stopped']['code']);
    $this->assertStringStartsWith('NOTHING of it is in the draft', $asked['summary']);

    $turn->variables(['draft' => $draft]);
    $this->act($this->anna, $this->channel($this->anna), 1, $draft, DraftKind::START_NEW);
    $this->assertSame('locked', $applier->commit($applier->apply($change))['payload']['written']['stopped']['code']);

    // The next turn is about no draft at all.
    $turn->variables(NULL);
    $this->assertArrayNotHasKey('written', $applier->commit($applier->apply($change))['payload']);
    $this->setCurrentUser($this->createUser([], 'dora'));
    $turn->variables(['draft' => $this->open()]);
    $this->assertNotNull($applier->commit($applier->apply($change))['payload']['written']['stopped']);
  }

  private function tokensNow(int $draft): array {
    return $this->store()->document($draft, (int) $this->store()->draft($draft)['version'])['tokens'];
  }

  /**
   * The editor has the format and the long texts in its own code: both change
   * together (as PageFormatTest for pages).
   */
  public function testTheEditorSpeaksTodaysFormat(): void {
    $chat = $this->container->get('extension.list.module')->getPath('aincient_chat');
    $editor = file_get_contents($chat . '/chat-ui/src/brand-ops.ts');
    $this->assertStringContainsString('BRAND_FORMAT = "' . BrandDraftContent::FORMAT . '"', $editor);
    $this->assertStringContainsString('LONG = ["' . implode('", "', BrandDraftContent::LONG) . '"]', $editor);
  }

}
