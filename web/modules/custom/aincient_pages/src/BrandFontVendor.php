<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Aincient\PageModel\FontCatalogue;
use Aincient\PageModel\FontPairings;
use Aincient\PageModel\FontRecord;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Puts the brand's fonts on this site, so visitors never load them from Google.
 *
 * A font is either bundled (it ships in aincient_pages/fonts) or downloaded
 * from Google Fonts to the server, once, when it is picked (DECISIONS 0663).
 * Each family is its own download, under public://aincient/fonts/<slug>/, with
 * its licence in public://aincient/fonts/licenses/<slug>.txt: one that fails
 * takes no other with it. A failure is recorded with its reason until a later
 * try succeeds; the site never falls back to linking Google.
 */
final class BrandFontVendor {

  /**
   * The public:// subdirectory holding every downloaded family.
   */
  private const BASE = 'public://aincient/fonts';

  /**
   * State key: family => ['reason' => string, 'time' => int] of the last failure.
   */
  public const FAILURES = 'aincient_pages.font_failures';

  /**
   * Why a download failed.
   */
  public const OFFLINE = 'offline';
  public const INTERRUPTED = 'interrupted';
  public const UNKNOWN = 'unknown';
  public const TOO_LARGE = 'too_large';
  public const INVALID = 'invalid';
  public const NOT_SAVED = 'not_saved';

  /**
   * Limits for one family. The largest real ones (Japanese, Korean) come in
   * about 120 parts and under 10 MB as variable fonts.
   */
  private const MAX_FILES = 260;
  private const MAX_BYTES = 30 * 1024 * 1024;
  private const MAX_SECONDS = 120;

  /**
   * How long cron leaves a font alone that trying again will hardly bring:
   * Google does not have it, or it is too large.
   */
  private const LONG_WAIT = 86400;

  /**
   * A real desktop UA so css2 serves woff2 subsets (not the legacy TTF).
   */
  private const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
    . '(KHTML, like Gecko) Chrome/120.0 Safari/537.36';

  public function __construct(
    private readonly ClientInterface $http,
    private readonly FileSystemInterface $fileSystem,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly LoggerInterface $logger,
    private readonly ModuleExtensionList $modules,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
    private readonly FontCatalogue $catalogue,
  ) {}

  /**
   * The local stylesheet of a family, or NULL when this site does not have it.
   *
   * '' for the default pair (Fraunces + Schibsted Grotesk): the always-on
   * brand-fonts stylesheet already carries it. A pure read, safe on render.
   */
  public function href(string $family): ?string {
    $family = $this->canonical($family);
    if (!BrandRepository::isFontName($family)) {
      return NULL;
    }
    if (in_array($family, FontPairings::DEFAULT_FAMILIES, TRUE)) {
      return '';
    }
    $slug = FontPairings::slug($family);
    if (in_array($family, FontPairings::bundledFamilies(), TRUE)) {
      $css = $this->modules->getPath('aincient_pages') . "/fonts/pairings/$slug.css";
      if (is_file($css)) {
        return $this->fileUrlGenerator->generateString($css);
      }
    }
    $uri = self::BASE . "/$slug/$slug.css";
    return $slug !== '' && is_file($uri) ? $this->fileUrlGenerator->generateString($uri) : NULL;
  }

  /**
   * The stylesheets to link for a list of families, without the ones missing.
   *
   * @param list<string> $families
   *   Family names.
   *
   * @return array<string, string>
   *   Family => stylesheet URL. The default pair needs none, so is not listed.
   */
  public function hrefs(array $families): array {
    $hrefs = [];
    foreach ($families as $family) {
      $href = $this->href($family);
      if ($href !== NULL && $href !== '') {
        $hrefs[$this->canonical($family)] = $href;
      }
    }
    return $hrefs;
  }

  /**
   * Whether the site can show the font: bundled or downloaded.
   */
  public function has(string $family): bool {
    return $this->href($family) !== NULL;
  }

  /**
   * Where a font stands, for people: bundled, downloaded, failed or missing.
   *
   * @return array{name: string, state: string, reason: string}
   */
  public function status(string $family): array {
    $family = $this->canonical($family);
    $state = match (TRUE) {
      in_array($family, [...FontPairings::DEFAULT_FAMILIES, ...FontPairings::bundledFamilies()], TRUE) && $this->has($family) => 'bundled',
      $this->has($family) => 'downloaded',
      isset($this->failures()[$family]) => 'failed',
      default => 'missing',
    };
    return [
      'name' => $family,
      'state' => $state,
      'reason' => $state === 'failed' ? $this->reasonText($family, $this->failures()[$family]['reason']) : '',
    ];
  }

  /**
   * Downloads every family the site does not have; each one on its own.
   *
   * Makes outbound requests: call it on a save, a retry or cron, never on
   * render.
   *
   * @param list<string> $families
   *   Family names.
   * @param int $wait
   *   Skip a family whose last try failed less than this many seconds ago.
   * @param list<string> $now
   *   Families to try whatever happened before: the ones just picked.
   *
   * @return array{downloaded: list<string>, failed: list<string>}
   *   What arrived and what did not.
   */
  public function ensure(array $families, int $wait = 0, array $now = []): array {
    $result = ['downloaded' => [], 'failed' => []];
    $offline = FALSE;
    $now = array_map($this->canonical(...), $now);
    foreach (array_unique(array_map($this->canonical(...), $families)) as $family) {
      if ($this->has($family)) {
        $this->remember($family, NULL);
        continue;
      }
      $failure = $this->failures()[$family] ?? NULL;
      if ($wait > 0 && $failure && !in_array($family, $now, TRUE)) {
        $pause = in_array($failure['reason'], [self::UNKNOWN, self::TOO_LARGE], TRUE) ? max($wait, self::LONG_WAIT) : $wait;
        if ($failure['time'] > $this->time->getCurrentTime() - $pause) {
          continue;
        }
      }
      // Google did not answer for the family before: don't wait for it again.
      $reason = $offline ? self::OFFLINE : $this->download($family);
      $offline = $offline || $reason === self::OFFLINE;
      $this->remember($family, $reason);
      $result[$reason === NULL ? 'downloaded' : 'failed'][] = $family;
      if ($reason !== NULL) {
        $this->logger->warning('Brand font: @why', ['@why' => $this->reasonText($family, $reason)]);
      }
    }
    return $result;
  }

  /**
   * Splits the sets downloaded before 0663 (one directory per set of families,
   * named by a hash) into one directory per family.
   *
   * Keeps a self-hosting site's fonts through the upgrade without a request.
   */
  public function adoptOldSets(): void {
    foreach (is_dir(self::BASE) ? scandir(self::BASE) : [] as $name) {
      $dir = self::BASE . "/$name";
      $css = "$dir/fonts.css";
      if (!preg_match('/^[0-9a-f]{16}$/', $name) || !is_file($css)) {
        continue;
      }
      $families = [];
      foreach ($this->parse((string) file_get_contents($css)) as $face) {
        $families[$face['family']][] = $face;
      }
      foreach ($families as $family => $faces) {
        $family = $this->canonical((string) $family);
        if (!BrandRepository::isFontName($family) || $this->has($family)) {
          continue;
        }
        $bodies = array_map(static fn (array $face): string => (string) @file_get_contents($dir . '/' . basename($face['url'])), $faces);
        if (!in_array('', $bodies, TRUE)) {
          $this->save($family, $faces, $bodies);
        }
      }
    }
  }

  /**
   * Why a font is not there, in a sentence a site owner can act on.
   */
  public function reasonText(string $family, string $reason): string {
    return match ($reason) {
      self::UNKNOWN => sprintf('Google Fonts has no font called “%s”.', $family),
      self::TOO_LARGE => sprintf('“%s” is too large to download.', $family),
      self::INVALID => sprintf('Google Fonts sent something other than a font for “%s”.', $family),
      self::NOT_SAVED => sprintf('“%s” could not be saved on this server.', $family),
      self::INTERRUPTED => sprintf('“%s” could not be downloaded: Google Fonts refused it or broke off.', $family),
      default => sprintf('“%s” could not be downloaded: this server could not reach Google Fonts.', $family),
    };
  }

  /**
   * Fetches one family. Returns NULL when it is there, else the reason.
   */
  private function download(string $family): ?string {
    if (!BrandRepository::isFontName($family)) {
      return self::UNKNOWN;
    }
    $record = $this->catalogue->find($family);
    // A family that is not in the catalogue (added or renamed by Google since)
    // has no known weights, so ask from the widest form to the narrowest.
    $axes = $record ? [$record->axis()] : [':wght@400..800', ':wght@400;700', ''];
    $css = NULL;
    foreach ($axes as $axis) {
      try {
        $css = (string) $this->http->request('GET', 'https://fonts.googleapis.com/css2?family=' . str_replace(' ', '+', $family) . $axis . '&display=swap', $this->options())->getBody();
        break;
      }
      catch (BadResponseException $e) {
        // 400 and 404: Google answered, and has no such font or weights.
        if (!in_array($e->getResponse()->getStatusCode(), [400, 404], TRUE)) {
          return self::INTERRUPTED;
        }
      }
      catch (\Throwable) {
        // No answer at all: no connection, a time-out, a refused certificate.
        return self::OFFLINE;
      }
    }
    if ($css === NULL) {
      return self::UNKNOWN;
    }

    $faces = $this->parse($css);
    if (count($faces) > self::MAX_FILES) {
      // A static font for a large script: regular and bold are enough.
      $faces = array_values(array_filter($faces, static fn (array $face): bool => in_array($face['weight'], ['400', '700'], TRUE)));
    }
    if (count($faces) > self::MAX_FILES) {
      return self::TOO_LARGE;
    }
    foreach ($faces as $face) {
      if (!str_starts_with($face['url'], 'https://fonts.gstatic.com/')) {
        return self::INVALID;
      }
    }
    if (!$faces) {
      return self::INVALID;
    }

    $bodies = [];
    $bytes = 0;
    $reason = NULL;
    $deadline = microtime(TRUE) + self::MAX_SECONDS;
    // One file that fails settles it, so nothing more is asked for after that.
    $requests = static function () use ($faces, $deadline, &$reason): \Generator {
      foreach ($faces as $i => $face) {
        if ($reason === NULL && microtime(TRUE) > $deadline) {
          $reason = self::INTERRUPTED;
        }
        if ($reason !== NULL) {
          return;
        }
        yield $i => new Request('GET', $face['url']);
      }
    };
    $pool = new Pool($this->http, $requests(), [
      'concurrency' => 8,
      'options' => $this->options(),
      'fulfilled' => function (ResponseInterface $response, int $i) use (&$bodies, &$bytes, &$reason): void {
        if ($reason !== NULL) {
          return;
        }
        $body = (string) $response->getBody();
        $bytes += strlen($body);
        if ($bytes > self::MAX_BYTES) {
          $reason = self::TOO_LARGE;
          $bodies = [];
        }
        elseif (!str_starts_with($body, 'wOF2')) {
          $reason = self::INVALID;
        }
        else {
          $bodies[$i] = $body;
        }
      },
      'rejected' => function () use (&$reason): void {
        $reason ??= self::INTERRUPTED;
      },
    ]);
    $pool->promise()->wait();
    if ($reason !== NULL) {
      return $reason;
    }
    ksort($bodies);
    return $this->save($family, $faces, $bodies) ? NULL : self::NOT_SAVED;
  }

  /**
   * The @font-face blocks of a stylesheet.
   *
   * @return list<array{family: string, style: string, weight: string, range: string, url: string}>
   */
  private function parse(string $css): array {
    preg_match_all('/@font-face\s*\{([^}]*)\}/s', $css, $blocks);
    $faces = [];
    foreach ($blocks[1] as $block) {
      $get = static fn (string $property, string $default = ''): string => preg_match('/' . $property . ':\s*([^;]+);/', $block, $m) ? trim($m[1]) : $default;
      if (!preg_match('/url\(([^)]+)\)/', $block, $url)) {
        continue;
      }
      $faces[] = [
        'family' => trim($get('font-family'), "'\" "),
        'style' => $get('font-style', 'normal'),
        'weight' => $get('font-weight', '400'),
        'range' => $get('unicode-range'),
        'url' => trim($url[1], "'\" "),
      ];
    }
    return $faces;
  }

  /**
   * Writes a family: its licence, its files, and last the stylesheet.
   *
   * The stylesheet is what makes a font count as there, so a write that stops
   * half way leaves a font that is still missing, never a broken one.
   *
   * @param string $family
   *   The family name.
   * @param list<array{family: string, style: string, weight: string, range: string, url: string}> $faces
   *   Its font faces.
   * @param array<int, string> $bodies
   *   The woff2 data, one per face.
   */
  private function save(string $family, array $faces, array $bodies): bool {
    $slug = FontPairings::slug($family);
    $dir = self::BASE . "/$slug";
    $licences = self::BASE . '/licenses';
    $record = $this->catalogue->find($family);
    $css = "/* GENERATED: $family, served from this site and never from Google (DECISIONS 0663).\n   Licence: ../licenses/$slug.txt */\n\n";
    try {
      foreach ([$dir, $licences] as $directory) {
        if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
          return FALSE;
        }
      }
      $this->fileSystem->saveData($this->licence($family, $record), "$licences/$slug.txt", FileExists::Replace);
      foreach ($faces as $i => $face) {
        $this->fileSystem->saveData($bodies[$i], "$dir/$slug.$i.woff2", FileExists::Replace);
        $css .= "@font-face {\n"
          . "  font-family: '$family';\n"
          . "  font-style: {$face['style']};\n"
          . "  font-weight: {$face['weight']};\n"
          . "  font-display: swap;\n"
          . "  src: url($slug.$i.woff2) format('woff2');\n"
          . ($face['range'] !== '' ? "  unicode-range: {$face['range']};\n" : '')
          . "}\n";
      }
      $this->fileSystem->saveData($css, "$dir/$slug.css", FileExists::Replace);
    }
    catch (\Throwable $e) {
      $this->logger->error('Brand font @f: @msg', ['@f' => $family, '@msg' => $e->getMessage()]);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * The licence file for a family.
   */
  private function licence(string $family, ?FontRecord $record): string {
    return $record
      ? $this->catalogue->licenceText($record)
      : "$family, from Google Fonts: https://fonts.google.com/specimen/" . str_replace(' ', '+', $family) . "/license\nThe copyright and licence are also named inside the font files.\n";
  }

  /**
   * Records or clears a family's failure.
   */
  private function remember(string $family, ?string $reason): void {
    $failures = $this->failures();
    if ($reason !== NULL) {
      $failures[$family] = ['reason' => $reason, 'time' => $this->time->getCurrentTime()];
    }
    elseif (isset($failures[$family])) {
      unset($failures[$family]);
    }
    else {
      return;
    }
    $this->state->set(self::FAILURES, $failures);
  }

  /**
   * The recorded failures.
   *
   * @return array<string, array{reason: string, time: int}>
   */
  private function failures(): array {
    return (array) $this->state->get(self::FAILURES, []);
  }

  /**
   * The family name as Google spells it, when the catalogue knows it.
   */
  private function canonical(string $family): string {
    return $this->catalogue->find($family)?->name ?? trim($family);
  }

  /**
   * Request options for every call to Google.
   *
   * @return array<string, mixed>
   */
  private function options(): array {
    return ['headers' => ['User-Agent' => self::UA], 'timeout' => 20, 'connect_timeout' => 5];
  }

}
