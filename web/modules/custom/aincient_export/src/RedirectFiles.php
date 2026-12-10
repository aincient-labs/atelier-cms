<?php

declare(strict_types=1);

namespace Drupal\aincient_export;

/**
 * Writes one redirect list in every host's format (DECISIONS 0556, C-08).
 *
 * A static export is hosted anywhere, so it carries its redirects in each
 * format the common hosts read: `_redirects` (Netlify, Cloudflare Pages),
 * `vercel.json`, an nginx and an Apache snippet, and, for a host that reads
 * none of them, an instant-refresh page with a canonical link at each old
 * address. A frozen snapshot instead carries a map the edge answers from
 * (`.atelier-redirects.json`) and one marker per old address, so the edge
 * knows which misses to ask about without running PHP for any other path.
 *
 * Pure: entries in, files out; nothing here reads Drupal.
 */
final class RedirectFiles {

  /** The map a frozen snapshot answers old addresses from. */
  public const MAP = '.atelier-redirects.json';

  /** Per old address: `<MOVED><old>/index.html`, the edge's marker. */
  public const MOVED = '.atelier-moved';

  /**
   * @param list<array{source: string, target: string, status: int}> $entries
   *   Source = root-relative old address, language prefix included, maybe a
   *   query; target = where it goes (root-relative or absolute).
   * @param array<string, string> $pages
   *   The exported pages (path => file): an old address that is a page again
   *   gets no refresh page or marker, the page wins.
   * @param callable(string, string): void $write
   *   Writes file contents to a path relative to the export root.
   *
   * @return list<string> the files written, relative to the export root.
   */
  public static function write(array $entries, array $pages, string $baseUrl, bool $snapshot, callable $write): array {
    $entries = self::dedupe($entries);
    if ($entries === []) {
      return [];
    }
    $files = [];
    if ($snapshot) {
      $map = [];
      foreach ($entries as $e) {
        if (!self::isPage($e['source'], $pages) && !str_contains($e['source'], '?') && self::fileSafe($e['source'])) {
          $map[self::bare($e['source'])] = ['to' => $e['target'], 'status' => $e['status']];
          $write(self::MOVED . self::bare($e['source']) . '/index.html', self::refreshPage($e['target'], $baseUrl));
        }
      }
      $write(self::MAP, json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
      return [self::MAP];
    }

    $write('_redirects', implode("\n", array_map(
      static fn(array $e): string => sprintf('%s %s %d', self::spaceless($e['source']), self::spaceless($e['target']), $e['status']),
      $entries,
    )) . "\n");
    $files[] = '_redirects';

    $vercel = array_map(static fn(array $e): array => [
      'source' => $e['source'],
      'destination' => $e['target'],
      'statusCode' => $e['status'],
    ], array_values(array_filter($entries, static fn(array $e): bool => !str_contains($e['source'], '?'))));
    $write('vercel.json', json_encode(['redirects' => $vercel], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    $files[] = 'vercel.json';

    $nginx = ["# Atelier redirects. Include inside your site's server { } block.", ''];
    $apache = ["# Atelier redirects (mod_alias). Include in your vhost or .htaccess.", ''];
    foreach ($entries as $e) {
      if (str_contains($e['source'], '?') || !self::safeForConfig($e['source']) || !self::safeForConfig($e['target'])) {
        $nginx[] = '# skipped (needs a hand-written rule): ' . self::comment($e['source']);
        $apache[] = '# skipped (needs a hand-written rule): ' . self::comment($e['source']);
        continue;
      }
      $nginx[] = sprintf('location = "%s" { return %d "%s"; }', self::bare($e['source']), $e['status'], $e['target']);
      $apache[] = sprintf('RedirectMatch %d "^%s$" "%s"', $e['status'], preg_quote(self::bare($e['source']), '"'), $e['target']);
    }
    $write('redirects.nginx.conf', implode("\n", $nginx) . "\n");
    $write('redirects.apache.conf', implode("\n", $apache) . "\n");
    $files[] = 'redirects.nginx.conf';
    $files[] = 'redirects.apache.conf';

    foreach ($entries as $e) {
      if (str_contains($e['source'], '?') || self::isPage($e['source'], $pages) || self::bare($e['source']) === '/' || !self::fileSafe($e['source'])) {
        continue;
      }
      $file = ltrim(self::bare($e['source']), '/') . '/index.html';
      $write($file, self::refreshPage($e['target'], $baseUrl));
      $files[] = $file;
    }
    return $files;
  }

  /**
   * The page an old address serves where the host has no redirect rule:
   * an instant refresh, a canonical link to the new address, and a plain link.
   */
  public static function refreshPage(string $target, string $baseUrl): string {
    $abs = preg_match('#^[a-z][a-z0-9+.-]*://#i', $target) ? $target : rtrim($baseUrl, '/') . $target;
    $t = htmlspecialchars($target, ENT_QUOTES | ENT_HTML5);
    $a = htmlspecialchars($abs, ENT_QUOTES | ENT_HTML5);
    return "<!DOCTYPE html>\n<html><head><meta charset=\"utf-8\"><title>Moved</title>"
      . "<link rel=\"canonical\" href=\"$a\"><meta name=\"robots\" content=\"noindex\">"
      . "<meta http-equiv=\"refresh\" content=\"0; url=$t\"></head>"
      . "<body><p>This page has moved to <a href=\"$t\">$t</a>.</p></body></html>\n";
  }

  /**
   * One entry per source; the first wins (redirect entities come before
   * render-time redirects).
   *
   * @return list<array{source: string, target: string, status: int}>
   */
  private static function dedupe(array $entries): array {
    $seen = [];
    $out = [];
    foreach ($entries as $e) {
      $source = '/' . ltrim((string) $e['source'], '/');
      $target = (string) $e['target'];
      $status = (int) $e['status'];
      if ($target === '' || isset($seen[$source]) || $target === $source || $status < 300 || $status > 308) {
        continue;
      }
      $seen[$source] = TRUE;
      $out[] = ['source' => $source, 'target' => $target, 'status' => $status];
    }
    return $out;
  }

  /** The decoded path, without a trailing slash (but "/" stays "/"). */
  private static function bare(string $source): string {
    $path = rawurldecode((string) parse_url('http://x' . $source, PHP_URL_PATH));
    return $path === '/' ? '/' : rtrim($path, '/');
  }

  /**
   * True when the old address can name a file inside the export: no `.` or
   * `..` segment (an owner-typed source must never write outside the root),
   * no NUL, and not the root itself.
   */
  private static function fileSafe(string $source): bool {
    $bare = self::bare($source);
    if ($bare === '/' || str_contains($bare, "\0") || str_contains($bare, '\\')) {
      return FALSE;
    }
    foreach (explode('/', trim($bare, '/')) as $segment) {
      if ($segment === '' || $segment === '.' || $segment === '..') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /** @param array<string, string> $pages */
  private static function isPage(string $source, array $pages): bool {
    $bare = self::bare($source);
    return isset($pages[$bare]) || isset($pages[$bare . '/']);
  }

  /**
   * True when a value can be written into a quoted nginx/Apache argument
   * as-is: no quote, backslash, variable sigil, brace or control character.
   */
  private static function safeForConfig(string $value): bool {
    return !preg_match('/["\\\\$`{}\x00-\x20\x7f]/', self::bare($value) . (parse_url('http://x' . $value, PHP_URL_QUERY) ?? ''))
      && !preg_match('/["\\\\$`{}\x00-\x20\x7f]/', $value);
  }

  /** `_redirects` splits on whitespace: encode it. */
  private static function spaceless(string $value): string {
    return str_replace([' ', "\t"], ['%20', '%09'], $value);
  }

  private static function comment(string $value): string {
    return preg_replace('/[\x00-\x1f\x7f]/', '', $value) ?? '';
  }

}
