<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\BrandFontVendor;
use Drupal\aincient_pages\BrandRepository;
use Drupal\aincient_pages\BrandRevisioner;
use Drupal\aincient_pages\Controller\ChromeController;
use Drupal\KernelTests\KernelTestBase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\RequestInterface;

/**
 * Picked fonts are downloaded to the site, one by one (DECISIONS 0663).
 *
 * Google is a fake here: $served lists the families it has, NULL is offline.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class BrandFontDownloadTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages'];

  /**
   * The families the fake Google serves; NULL when it can't be reached.
   */
  private ?array $served = [];

  /**
   * Every URL asked for.
   *
   * @var list<string>
   */
  private array $requests = [];

  /**
   * What the fake sends as font data.
   */
  private string $body = 'wOF2data';

  /**
   * Families whose font files do not arrive, and how many parts a font has.
   */
  private array $broken = [];
  private int $parts = 2;

  /**
   * Runs on every request: what happens on the site meanwhile.
   */
  private ?\Closure $meanwhile = NULL;

  protected function setUp(): void {
    parent::setUp();
    // Before anything saves config and builds the downloader.
    $this->container->set('http_client', new Client(['handler' => $this->google(...)]));
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function google(RequestInterface $request, array $options): mixed {
    $url = rawurldecode((string) $request->getUri());
    $this->requests[] = $url;
    $this->meanwhile && ($this->meanwhile)();
    if ($this->served === NULL) {
      return Create::rejectionFor(new ConnectException('offline', $request));
    }
    if (str_starts_with($url, 'https://fonts.gstatic.com/')) {
      if (array_filter($this->broken, static fn (string $family): bool => str_contains($url, "/$family/"))) {
        return Create::rejectionFor(new ConnectException('timed out', $request));
      }
      return Create::promiseFor(new Response(200, [], $this->body));
    }
    preg_match('/family=([^:&]+)/', $url, $m);
    $family = str_replace('+', ' ', $m[1]);
    if (!in_array($family, $this->served, TRUE)) {
      // The Guzzle handler is bare, so raise what its http_errors layer would.
      return Create::rejectionFor(new \GuzzleHttp\Exception\ClientException('no such font', $request, new Response(400)));
    }
    $css = '';
    foreach (range(0, $this->parts - 1) as $i) {
      $css .= "@font-face {\n  font-family: '$family';\n  font-style: normal;\n  font-weight: 400;\n  src: url(https://fonts.gstatic.com/s/$family/$i.woff2) format('woff2');\n  unicode-range: U+$i;\n}\n";
    }
    return Create::promiseFor(new Response(200, [], $css));
  }

  private function brand(): BrandRepository {
    return $this->container->get('aincient_pages.brand');
  }

  private function states(): array {
    return array_column($this->brand()->fontStatus(), 'state', 'name');
  }

  public function testAPickedFontIsServedFromTheSiteWithItsLicence(): void {
    $this->served = ['Anton'];
    $this->brand()->update(['font_family_display' => '"Anton", sans-serif'], ['Anton']);

    $this->assertStringContainsString('family=Anton:wght@400&', $this->requests[0], 'Only the weight Anton has is asked for.');
    $hrefs = $this->brand()->fontHrefs();
    $this->assertCount(1, $hrefs);
    $this->assertStringEndsWith('/aincient/fonts/anton/anton.css', $hrefs[0]);
    $css = (string) file_get_contents('public://aincient/fonts/anton/anton.css');
    $this->assertStringContainsString('url(anton.1.woff2)', $css);
    $this->assertStringNotContainsString('gstatic', $css);
    $this->assertFileExists('public://aincient/fonts/anton/anton.1.woff2');
    $this->assertStringContainsString('SIL Open Font License', (string) file_get_contents('public://aincient/fonts/licenses/anton.txt'));

    // Saving again asks for nothing.
    $count = count($this->requests);
    $this->brand()->update(['density' => '1.1']);
    $this->assertCount($count, $this->requests);
  }

  /**
   * A slow download holds nobody's lock: it runs once the save is committed.
   */
  public function testNothingIsDownloadedInsideATransaction(): void {
    $this->served = ['Anton', 'Oswald'];
    $db = $this->container->get('database');
    $this->brand()->update(['font_family_display' => '"Lora", Georgia, serif']);
    $during = [];
    $this->meanwhile = static function () use (&$during, $db): void {
      $during[] = $db->inTransaction();
    };

    $transaction = $db->startTransaction();
    $this->brand()->update(['font_family_display' => 'Anton'], ['Anton']);
    $this->assertSame([], $this->requests);
    $transaction->commitOrRelease();
    unset($transaction);
    $this->assertSame([FALSE], array_values(array_unique($during)));
    $this->assertSame(['Anton' => 'downloaded'], $this->states());

    // A save that is taken back downloads nothing.
    $count = count($this->requests);
    $transaction = $db->startTransaction();
    $this->brand()->update(['font_family_display' => 'Oswald'], ['Oswald']);
    $transaction->rollBack();
    unset($transaction);
    $this->assertCount($count, $this->requests);
  }

  public function testOneFailureLeavesTheOtherFontsAlone(): void {
    $this->served = ['Oswald'];
    $this->brand()->update([], ['Not A Font', 'Oswald']);
    $this->assertSame(['Not A Font' => 'failed', 'Oswald' => 'downloaded'], $this->states());
    $this->assertSame('Google Fonts has no font called “Not A Font”.', $this->brand()->fontStatus()[0]['reason']);
    $this->assertCount(1, $this->brand()->fontHrefs());
  }

  public function testAFontNamedOnlyInATokenIsLoadedToo(): void {
    $this->served = ['Oswald'];
    $this->brand()->update(['font_family_display' => 'Oswald']);
    $this->assertSame([], $this->brand()->fontFamilies());
    $this->assertStringEndsWith('/oswald.css', $this->brand()->fontHrefs()[0]);
  }

  public function testTheOldFontStaysUntilTheNewOneArrives(): void {
    $this->brand()->update(['font_family_display' => '"Lora", Georgia, serif']);
    $this->served = NULL;
    $this->brand()->update(['font_family_display' => 'Anton']);

    $this->assertStringContainsString('--font-family-display:"Lora", Georgia, serif', $this->brand()->cssVariables());
    $this->assertStringNotContainsString('Anton', $this->brand()->cssVariables());
    $this->assertStringEndsWith('/lora.css', $this->brand()->fontHrefs()[0]);
    $this->assertSame(['Anton' => 'failed'], $this->states());
    $this->assertStringContainsString('could not reach Google Fonts', $this->brand()->fontStatus()[0]['reason']);
    $this->assertSame('Anton', $this->brand()->tokens()['font_family_display'], 'The choice itself is kept.');

    // A second save while offline keeps the same stand-in.
    $this->brand()->update(['density' => '1.1']);
    $this->assertStringContainsString('"Lora"', $this->brand()->cssVariables());

    // "Try again" in Settings.
    $this->served = ['Anton'];
    $said = json_decode((string) ChromeController::create($this->container)->retryFonts()->getContent(), TRUE);
    $this->assertSame(['downloaded'], array_column($said['privacy']['fonts'], 'state'));
    $this->assertStringContainsString('--font-family-display:Anton, ui-sans-serif, system-ui, sans-serif', $this->brand()->cssVariables());
    $this->assertSame(['Anton' => 'downloaded'], $this->states());
    $this->assertSame([], $this->container->get('state')->get(BrandFontVendor::FAILURES));
  }

  public function testTheShippedFontStandsInForAFirstPick(): void {
    $this->served = NULL;
    $this->brand()->update(['font_family_display' => 'Anton']);
    $this->assertStringNotContainsString('--font-family-display', $this->brand()->cssVariables());
  }

  public function testAFontWithoutAFallbackGetsItsOwn(): void {
    $this->served = ['Cormorant Garamond'];
    $this->brand()->update(['font_family_display' => 'Cormorant Garamond']);
    $this->assertStringContainsString('--font-family-display:Cormorant Garamond, Georgia, "Times New Roman", serif', $this->brand()->cssVariables());
    $this->assertStringNotContainsString('--tracking-tight', $this->brand()->cssVariables());
  }

  public function testAPosterFontIsNotTightenedUnlessTheBrandSaysSo(): void {
    $this->served = ['Anton'];
    $this->brand()->update(['font_family_display' => 'Anton']);
    $this->assertStringContainsString('--tracking-tight:0em', $this->brand()->cssVariables());
    $this->brand()->update(['tracking_tight' => '-0.01em']);
    $this->assertStringContainsString('--tracking-tight:-0.01em', $this->brand()->cssVariables());
  }

  public function testAnythingButAFontIsRefused(): void {
    $this->served = ['Oswald'];
    $this->body = '<html>sign in to the wifi</html>';
    $this->brand()->update([], ['Oswald']);
    $this->assertSame(['Oswald' => 'failed'], $this->states());
    $this->assertFileDoesNotExist('public://aincient/fonts/oswald/oswald.css');
  }

  public function testCronWaitsBeforeItTriesAgain(): void {
    $this->served = NULL;
    $this->brand()->update([], ['Oswald', 'Anton']);
    $this->assertCount(1, $this->requests, 'One unanswered request is enough to know the server is offline.');
    $this->served = ['Oswald', 'Anton'];
    $this->brand()->update(['density' => '1.1']);
    $this->assertCount(1, $this->requests, 'A save that changes no font does not try again.');
    aincient_pages_cron();
    $this->assertCount(1, $this->requests);
    $this->brand()->fetchFonts(NULL, 0);
    $this->assertSame(['Oswald' => 'downloaded', 'Anton' => 'downloaded'], $this->states());
  }

  public function testOneFontThatStopsHalfWayLeavesTheNextOneAlone(): void {
    $this->served = ['Noto Sans JP', 'Oswald'];
    $this->broken = ['Noto Sans JP'];
    $this->parts = 100;
    $this->brand()->update([], ['Noto Sans JP', 'Oswald']);
    $this->assertSame(['Noto Sans JP' => 'failed', 'Oswald' => 'downloaded'], $this->states());
    $this->assertStringContainsString('refused it or broke off', $this->brand()->fontStatus()[0]['reason']);
    $files = array_filter($this->requests, static fn (string $url): bool => str_contains($url, '/s/Noto Sans JP/'));
    $this->assertLessThanOrEqual(16, count($files), 'The rest is not asked for once a part failed.');
  }

  public function testTheOldFontStaysForANameNobodyKnows(): void {
    $this->brand()->update(['font_family_display' => '"Lora", Georgia, serif']);
    $this->served = [];
    $this->brand()->update(['font_family_display' => '"Satoshi", sans-serif']);
    $this->assertStringContainsString('--font-family-display:"Lora"', $this->brand()->cssVariables());
    $this->assertSame(['Satoshi' => 'failed'], $this->states());

    // A font of the visitor's device is not looked for.
    $count = count($this->requests);
    $this->brand()->update(['font_family_display' => 'Georgia, serif']);
    $this->assertCount($count, $this->requests);
    $this->assertStringContainsString('--font-family-display:Georgia, serif', $this->brand()->cssVariables());
  }

  public function testTheOldFontShowsWhileTheNewOneDownloads(): void {
    $this->brand()->update(['font_family_display' => '"Lora", Georgia, serif']);
    $this->served = ['Oswald'];
    $during = [];
    $this->meanwhile = function () use (&$during): void {
      $during[] = $this->brand()->cssVariables();
    };
    $this->brand()->update(['font_family_display' => 'Oswald']);
    $this->assertStringContainsString('--font-family-display:"Lora"', $during[0]);
    $this->assertStringContainsString('--font-family-display:Oswald', $this->brand()->cssVariables());

    // Once shown, it is the one that stays when the next pick fails.
    $this->meanwhile = NULL;
    $this->served = NULL;
    $this->brand()->update(['font_family_display' => 'Anton']);
    $this->assertStringContainsString('--font-family-display:Oswald', $this->brand()->cssVariables());
  }

  public function testDeviceFontsAndOddNames(): void {
    $this->brand()->update(['font_family_display' => '"Lora", Georgia, serif']);
    foreach (['"Segoe Print", "Bradley Hand", cursive', '"HelveticaNeue-Light", "Helvetica Neue", Arial, sans-serif', 'system-ui, sans-serif', 'ui-serif, serif'] as $value) {
      $this->brand()->update(['font_family_display' => $value]);
      $this->assertStringContainsString("--font-family-display:$value", $this->brand()->cssVariables());
    }
    $this->assertSame([], $this->requests);
    $this->brand()->update(['font_family_display' => '"Lora", Georgia, serif']);
    $this->brand()->update(['font_family_display' => '"Satoshi-Variable", sans-serif']);
    $this->assertSame([], $this->requests, 'A name Google can not have is not asked for.');
    $this->assertStringContainsString('"Lora"', $this->brand()->cssVariables());
    $this->assertSame(['Satoshi-Variable' => 'failed'], $this->states());
  }

  public function testAPageCachedDuringTheDownloadIsRenderedAgain(): void {
    $this->served = ['Oswald'];
    $tag = ['config:' . BrandRepository::CONFIG];
    $table = fn (): int => (int) $this->container->get('database')->query('SELECT invalidations FROM {cachetags} WHERE tag = :tag', [':tag' => $tag[0]])->fetchField();
    $during = NULL;
    $this->meanwhile = function () use (&$during, $table): void {
      $during = $table();
    };
    $this->brand()->update(['font_family_display' => 'Oswald']);
    $this->assertNotNull($during);
    $this->assertGreaterThan($during, $table());
  }

  public function testTheHistoryIsWrittenBeforeTheDownload(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema(BrandRevisioner::ENTITY_TYPE);
    $this->served = ['Oswald'];
    $during = NULL;
    $this->meanwhile = function () use (&$during): void {
      $during = (int) $this->container->get('entity_type.manager')->getStorage(BrandRevisioner::ENTITY_TYPE)->getQuery()->accessCheck(FALSE)->count()->execute();
    };
    $this->brand()->update(['font_family_display' => 'Oswald']);
    $this->assertSame(1, $during);
  }

  /**
   * The update keeps the fonts a self-hosting site has, without a connection.
   */
  public function testTheUpdateKeepsDownloadedSetsAndReportsTheRest(): void {
    $this->served = NULL;
    $this->config('aincient_pages.brand')->set('font_families', ['Roboto Slab', 'Oswald'])->save();
    $old = 'public://aincient/fonts/0123456789abcdef';
    mkdir($old, 0777, TRUE);
    file_put_contents("$old/font.0.woff2", 'wOF2old');
    file_put_contents("$old/fonts.css", "@font-face {\n  font-family: 'Roboto Slab';\n  font-style: normal;\n  font-weight: 400 800;\n  src: url(font.0.woff2) format('woff2');\n}\n");

    $this->container->get('module_handler')->loadInclude('aincient_pages', 'install');
    $message = (string) aincient_pages_update_10024();

    $this->assertSame(['Roboto Slab' => 'downloaded', 'Oswald' => 'failed'], $this->states());
    $this->assertSame('wOF2old', file_get_contents('public://aincient/fonts/roboto-slab/roboto-slab.0.woff2'));
    $this->assertStringContainsString('Apache License', (string) file_get_contents('public://aincient/fonts/licenses/roboto-slab.txt'));
    $this->assertStringContainsString('“Oswald” could not be downloaded', $message);
  }

}
