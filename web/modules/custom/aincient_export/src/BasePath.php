<?php

declare(strict_types=1);

namespace Drupal\aincient_export;

/**
 * An export base URL split into origin and sub-path prefix (atelier-cms#56).
 *
 * A GitHub Pages project site lives at `https://<user>.github.io/<repo>/`, so
 * its base URL carries a path. Drupal can't be rendered at that path (every
 * page 404s), so the export renders against the ORIGIN and then rewrites
 * every site-root address in what it writes — `/about` becomes `/repo/about`,
 * `https://<user>.github.io/about` becomes `https://<user>.github.io/repo/about`.
 *
 * Only markup is touched: attribute values inside tags (not text, not script
 * bodies), `srcset` candidates, CSS `url()` / `@import`, a meta refresh URL,
 * and JSON-LD. External and protocol-relative URLs, fragments and data: URIs
 * stay as they are. With no prefix every method returns its input unchanged.
 */
final class BasePath {

  private function __construct(
    public readonly string $origin,
    public readonly string $prefix,
  ) {}

  public static function fromBaseUrl(string $baseUrl): self {
    $baseUrl = rtrim(trim($baseUrl), '/');
    $parts = parse_url($baseUrl);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
      return new self($baseUrl, '');
    }
    $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $path = rtrim($parts['path'] ?? '', '/');
    return new self($origin, $path === '' ? '' : '/' . ltrim($path, '/'));
  }

  public function hasPrefix(): bool {
    return $this->prefix !== '';
  }

  /**
   * One URL: site-root or same-origin absolute gets the prefix.
   */
  public function url(string $url): string {
    if ($this->prefix === '') {
      return $url;
    }
    $trimmed = ltrim($url);
    if ($trimmed !== '' && $trimmed[0] === '/' && !str_starts_with($trimmed, '//')) {
      return $this->prefix . $trimmed;
    }
    if ($trimmed === $this->origin) {
      return $this->origin . $this->prefix . '/';
    }
    foreach (['/', '?', '#'] as $next) {
      if (str_starts_with($trimmed, $this->origin . $next)) {
        return $this->origin . $this->prefix . substr($trimmed, strlen($this->origin));
      }
    }
    return $url;
  }

  /**
   * A site-root path (redirect targets): absolute same-origin URLs too.
   */
  public function path(string $path): string {
    return $this->url($path);
  }

  public function html(string $html): string {
    if ($this->prefix === '') {
      return $html;
    }
    // Script and style bodies are not markup: split them out first.
    $segments = preg_split('#(<script\b[^>]*>.*?</script\s*>|<style\b[^>]*>.*?</style\s*>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($segments === FALSE) {
      return $html;
    }
    foreach ($segments as $i => $segment) {
      if ($i % 2 === 0) {
        $segments[$i] = $this->tags($segment);
        continue;
      }
      // A <script> or <style>: rewrite its opening tag; a style body as CSS,
      // a JSON-LD body by its same-origin absolute URLs.
      if (!preg_match('#^(<[^>]*>)(.*?)(</(?:script|style)\s*>)$#is', $segment, $m)) {
        continue;
      }
      $open = $this->tags($m[1]);
      $body = $m[2];
      if (stripos($m[1], '<style') === 0) {
        $body = $this->css($body);
      }
      elseif (preg_match('#type\s*=\s*["\']application/ld\+json["\']#i', $m[1])) {
        $body = $this->jsonLd($body);
      }
      $segments[$i] = $open . $body . $m[3];
    }
    return implode('', $segments);
  }

  public function css(string $css): string {
    if ($this->prefix === '') {
      return $css;
    }
    $css = (string) preg_replace_callback(
      '#url\(\s*(["\']?)([^"\')]+)\1\s*\)#i',
      fn (array $m): string => 'url(' . $m[1] . $this->url($m[2]) . $m[1] . ')',
      $css,
    );
    return (string) preg_replace_callback(
      '#@import\s+(["\'])([^"\']+)\1#i',
      fn (array $m): string => '@import ' . $m[1] . $this->url($m[2]) . $m[1],
      $css,
    );
  }

  /**
   * Every opening tag's attribute values in a markup segment.
   */
  private function tags(string $markup): string {
    return (string) preg_replace_callback('#<[a-zA-Z][^<>]*>#', function (array $tag): string {
      $isRefresh = (bool) preg_match('#http-equiv\s*=\s*["\']?refresh#i', $tag[0]);
      return (string) preg_replace_callback(
        '#(\s)([a-zA-Z_:][-a-zA-Z0-9_:.]*)(\s*=\s*)(["\'])(.*?)\4#s',
        function (array $a) use ($isRefresh): string {
          $name = strtolower($a[2]);
          $value = $a[5];
          if ($name === 'srcset' || $name === 'imagesrcset') {
            $value = $this->srcset($value);
          }
          elseif ($name === 'style') {
            $value = $this->css($value);
          }
          elseif ($isRefresh && $name === 'content') {
            $value = (string) preg_replace_callback('#(url\s*=\s*)(\S+)#i', fn (array $r): string => $r[1] . $this->url($r[2]), $value);
          }
          else {
            $value = $this->url($value);
          }
          return $a[1] . $a[2] . $a[3] . $a[4] . $value . $a[4];
        },
        $tag[0],
      );
    }, $markup);
  }

  private function srcset(string $srcset): string {
    $candidates = array_map(function (string $candidate): string {
      $candidate = trim($candidate);
      $parts = preg_split('/\s+/', $candidate, 2);
      return $this->url($parts[0]) . (isset($parts[1]) ? ' ' . $parts[1] : '');
    }, explode(',', $srcset));
    return implode(', ', $candidates);
  }

  private function jsonLd(string $json): string {
    $origin = preg_quote(str_replace('/', '\/', $this->origin), '#');
    $plain = preg_quote($this->origin, '#');
    $prefix = $this->prefix;
    $json = (string) preg_replace("#$plain(?=[/?\"\#])#", $this->origin . $prefix, $json);
    // JSON may escape slashes: https:\/\/host\/path.
    return (string) preg_replace("#$origin(?=\\\\/|[?\"\#])#", str_replace('/', '\/', $this->origin . $prefix), $json);
  }

}
