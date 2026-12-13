<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Aincient\PageModel\FontPairings;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Self-hosts a site's chosen brand web fonts so the PUBLIC pages never hot-link
 * Google — the operator's privacy-first delivery option (the alternative is the
 * consent-gated Google delivery; see {@see BrandRepository::fontDelivery}).
 *
 * Mirrors the self-hosted emoji font (DECISIONS 0058), but for the user-chosen,
 * RUNTIME-variable brand families: on brand save we fetch Google's already-
 * optimised, unicode-range-subset woff2 chunks for the configured families,
 * vendor them under public://aincient/fonts/<key>/, and rewrite the CSS to local
 * URLs. Visitors then load the brand font from OUR origin — no third-party
 * request, so no consent banner is needed for fonts.
 *
 * Content-addressed by the family set (the <key> is a hash of the sorted family
 * names), so re-saving the same fonts is a no-op and a font change vendors a
 * fresh set without clobbering the old one. Best-effort: any fetch failure
 * returns NULL and the caller falls back to the system font stack — we NEVER
 * silently fall back to hot-linking Google (that would defeat the point).
 */
final class BrandFontVendor {

  /**
   * The public:// subdirectory holding every vendored family set.
   */
  private const BASE = 'public://aincient/fonts';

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
  ) {}

  /**
   * Splits brand families into bundled stylesheets and the rest (DECISIONS 0513).
   *
   * A family a curated pairing uses ships in aincient_pages/fonts/pairings/ and
   * loads from this site's own origin, so it needs no consent and no outbound
   * request. The always-on default pair (Fraunces + Schibsted Grotesk) needs no
   * link at all: the brand-fonts library already carries it. Everything else
   * goes back to the caller's delivery mode (Google, consent-gated, or self-host).
   *
   * @param list<string> $families
   *   The brand's configured families.
   *
   * @return array{hrefs: list<string>, rest: list<string>}
   *   Stylesheet URLs for the bundled families, and the families left over.
   */
  public function bundled(array $families): array {
    $bundled = FontPairings::bundledFamilies();
    $dir = $this->modules->getPath('aincient_pages') . '/fonts/pairings';
    $hrefs = [];
    $rest = [];
    foreach ($families as $family) {
      $family = trim($family);
      if (in_array($family, FontPairings::DEFAULT_FAMILIES, TRUE)) {
        continue;
      }
      $css = $dir . '/' . FontPairings::slug($family) . '.css';
      if (in_array($family, $bundled, TRUE) && is_file($css)) {
        $hrefs[] = $this->fileUrlGenerator->generateString($css);
        continue;
      }
      $rest[] = $family;
    }
    return ['hrefs' => array_values(array_unique($hrefs)), 'rest' => $rest];
  }

  /**
   * Every curated pairing family mapped to its bundled, same-origin stylesheet.
   *
   * The console's CSP allows fonts and stylesheets from 'self' only, so the
   * Brand studio's pairing gallery and preview load these instead of Google
   * Fonts (which the CSP blocked, leaving every option in one fallback face).
   * A family whose file is missing is left out; the caller falls back.
   *
   * @return array<string, string>
   *   Family name => stylesheet URL.
   */
  public function bundledHrefs(): array {
    $map = [];
    $families = FontPairings::bundledFamilies();
    $hrefs = $this->bundled($families)['hrefs'];
    foreach ($families as $family) {
      $slug = FontPairings::slug($family);
      foreach ($hrefs as $href) {
        if (str_ends_with(parse_url($href, PHP_URL_PATH) ?: $href, '/' . $slug . '.css')) {
          $map[$family] = $href;
        }
      }
    }
    ksort($map);
    return $map;
  }

  /**
   * The public URL of the already-vendored stylesheet for $families, or NULL if
   * it hasn't been vendored yet. A pure read — never fetches (safe on the hot
   * render path; vendoring happens on save via {@see ensure}).
   */
  public function vendoredHref(array $families): ?string {
    $families = $this->normalise($families);
    if (!$families) {
      return NULL;
    }
    $uri = self::BASE . '/' . $this->key($families) . '/fonts.css';
    return is_file($this->fileSystem->realpath($uri) ?: '') ? $this->fileUrlGenerator->generateString($uri) : NULL;
  }

  /**
   * Ensure $families are vendored locally; returns the stylesheet URL or NULL.
   *
   * Idempotent: if the set is already vendored it returns immediately; otherwise
   * it fetches + writes it. Call on brand save (NOT on render). Outbound HTTP, so
   * never invoke it from a cacheable render path.
   */
  public function ensure(array $families): ?string {
    $families = $this->normalise($families);
    if (!$families) {
      return NULL;
    }
    $existing = $this->vendoredHref($families);
    if ($existing !== NULL) {
      return $existing;
    }
    return $this->build($families);
  }

  /**
   * Fetch Google's subset woff2 for $families, vendor them, write fonts.css.
   */
  private function build(array $families): ?string {
    $key = $this->key($families);
    $dir = self::BASE . '/' . $key;
    if (!$this->fileSystem->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      $this->logger->warning('Could not prepare brand-font directory @dir', ['@dir' => $dir]);
      return NULL;
    }

    $css = $this->fetch($this->cssUrl($families));
    if ($css === NULL) {
      return NULL;
    }

    preg_match_all('/@font-face\s*\{([^}]*)\}/s', $css, $blocks);
    $out = "/* GENERATED self-hosted brand fonts — served from our origin, never\n"
      . "   Google, so the public site leaks no visitor IP. Vendored on brand save\n"
      . "   by Drupal\\aincient_pages\\BrandFontVendor. Families: "
      . implode(', ', $families) . ". */\n\n";
    $count = 0;
    foreach ($blocks[1] as $block) {
      if (!preg_match('/url\(([^)]+)\)/', $block, $u)) {
        continue;
      }
      $woff2 = $this->fetch(trim($u[1], "'\" "), "$dir/font.$count.woff2");
      if ($woff2 === NULL) {
        return NULL;
      }
      // Preserve the per-block family/style/weight/range verbatim — a multi-
      // family request returns one block per (family × axis × subset).
      $family = preg_match('/font-family:\s*([^;]+);/', $block, $f) ? trim($f[1]) : '';
      $style = preg_match('/font-style:\s*([^;]+);/', $block, $s) ? trim($s[1]) : 'normal';
      $weight = preg_match('/font-weight:\s*([^;]+);/', $block, $w) ? trim($w[1]) : '400';
      $range = preg_match('/unicode-range:\s*([^;]+);/', $block, $r) ? trim($r[1]) : '';
      $out .= "@font-face {\n"
        . ($family !== '' ? "  font-family: $family;\n" : '')
        . "  font-style: $style;\n"
        . "  font-weight: $weight;\n"
        . "  font-display: swap;\n"
        . "  src: url(font.$count.woff2) format('woff2');\n"
        . ($range !== '' ? "  unicode-range: $range;\n" : '')
        . "}\n";
      $count++;
    }

    if ($count === 0) {
      $this->logger->warning('No @font-face blocks parsed for brand fonts (@f)', ['@f' => implode(', ', $families)]);
      return NULL;
    }

    $uri = "$dir/fonts.css";
    if ($this->fileSystem->saveData($out, $uri, FileExists::Replace) === FALSE) {
      return NULL;
    }
    $this->logger->info('Vendored @n brand-font chunk(s) for @f', ['@n' => $count, '@f' => implode(', ', $families)]);
    return $this->fileUrlGenerator->generateString($uri);
  }

  /**
   * GET a URL with the desktop UA; write to $out if given. NULL on any failure.
   */
  private function fetch(string $url, ?string $out = NULL): ?string {
    try {
      $options = ['headers' => ['User-Agent' => self::UA], 'timeout' => 15];
      if ($out !== NULL) {
        $options['sink'] = $this->fileSystem->realpath($out) ?: $out;
        $this->http->request('GET', $url, $options);
        return '';
      }
      return (string) $this->http->request('GET', $url, $options)->getBody();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Brand-font fetch failed (@url): @msg', ['@url' => $url, '@msg' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * The Google css2 URL for $families — IDENTICAL weights to
   * {@see BrandRepository::fontLinkHref} so self-host and Google delivery fetch
   * the same glyph set.
   */
  private function cssUrl(array $families): string {
    $parts = [];
    foreach ($families as $name) {
      $parts[] = 'family=' . str_replace(' ', '+', $name) . ':wght@400;500;600;700;800';
    }
    return 'https://fonts.googleapis.com/css2?' . implode('&', $parts) . '&display=swap';
  }

  /**
   * A stable directory key for a family set (order-independent).
   */
  private function key(array $families): string {
    $sorted = $families;
    sort($sorted);
    return substr(hash('sha256', implode('|', $sorted)), 0, 16);
  }

  /**
   * Trim + validate family names (the same gate the config writer applies).
   *
   * @return string[]
   */
  private function normalise(array $families): array {
    return array_values(array_filter(array_map('trim', $families), [BrandRepository::class, 'isFontName']));
  }

}
