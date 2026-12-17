<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\Core\Path\PathValidatorInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * What a link points at, and whether a site path answers (DECISIONS 0576).
 *
 * The one home for "does this link go somewhere on this site": the Checks
 * links check reports a path that does not resolve, and the page agent's
 * preview_page refuses to write one it invented. Router-only, no HTTP, and
 * access-free — a page the current user may not view still resolves.
 */
final class LinkTarget {

  public function __construct(
    private readonly PathValidatorInterface $pathValidator,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * Classify an href.
   *
   * @return string
   *   `token` (an entity:node:<id> page token — the reference lint judges it),
   *   `fragment` (a non-empty same-page `#x`), `external` (another host),
   *   `internal` (a path on this site — resolve it), or `skip` (empty, a bare
   *   `#`, mailto:, tel:, javascript:, data:).
   */
  public function classify(string $href): string {
    $href = trim($href);
    if ($href === '') {
      return 'skip';
    }
    if (preg_match('/^entity:node:\d+$/', $href)) {
      return 'token';
    }
    if ($href[0] === '#') {
      return $href === '#' ? 'skip' : 'fragment';
    }
    if (preg_match('#^(mailto:|tel:|javascript:|data:)#i', $href)) {
      return 'skip';
    }
    // Protocol-relative (//host/…): the host is ambiguous → external.
    if (str_starts_with($href, '//')) {
      return 'external';
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $href)) {
      $host = parse_url($href, PHP_URL_HOST);
      $self = $this->requestStack->getCurrentRequest()?->getHost() ?? '';
      return ($host !== NULL && $self !== '' && strcasecmp((string) $host, $self) === 0)
        ? 'internal'
        : 'external';
    }
    return 'internal';
  }

  /**
   * An internal href reduced to a router-resolvable path (host, query,
   * fragment and the install base path stripped), or NULL when it has none.
   */
  public function internalPath(string $href): ?string {
    $path = parse_url(trim($href), PHP_URL_PATH);
    if ($path === NULL || $path === FALSE || $path === '') {
      return NULL;
    }
    $base = rtrim(base_path(), '/');
    if ($base !== '' && str_starts_with($path, $base . '/')) {
      $path = substr($path, strlen($base));
    }
    return $path;
  }

  /**
   * TRUE when a route or alias answers the path (access-free).
   */
  public function pathResolves(string $path): bool {
    return (bool) $this->pathValidator->getUrlIfValidWithoutAccessCheck($path);
  }

  /**
   * An internal href that leads nowhere: no route or alias answers its path.
   * FALSE for every other kind (tokens, fragments, external, skipped).
   */
  public function isDeadInternal(string $href): bool {
    if ($this->classify($href) !== 'internal') {
      return FALSE;
    }
    $path = $this->internalPath($href);
    return $path !== NULL && !$this->pathResolves($path);
  }

}
