<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\path_alias\AliasManagerInterface;

/**
 * The owner's redirects and the missing-addresses log (DECISIONS 0556, m3-1/2).
 *
 * Redirects are the redirect module's entities, the same ones a page move
 * creates, so the Redirects view lists those too. An old address is stored
 * as the module does: without the language prefix, with the language set.
 * A target that is a page's address is stored as the page (`internal:/node/N`)
 * so it keeps working when that page moves again.
 *
 * The missing-addresses log keeps the addresses visitors asked for that the
 * live site does not have: path, language, count, last seen; 90 days; capped,
 * so a scanner cannot fill the database. A frozen site serves its 404 from the
 * edge without PHP, so the log is live sites only by construction (C-05).
 */
final class Redirects {

  public const TABLE = 'aincient_missing_address';

  public const KEEP_DAYS = 90;

  /** Rows beyond this lose their least recently seen. */
  public const MAX_ROWS = 5000;

  /** Paths never logged: the console, Drupal's own, files and probes. */
  private const NOT_LOGGED = '#^/(atelier|user|api|session|admin|system|sites|core|modules|themes|profiles|vendor|libraries|batch|cron)(/|$)|\.(php[0-9]?|phtml|env|ini|sql|bak|ya?ml|git|xml)$|(^|/)\.#i';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly LanguageManagerInterface $languageManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ?AliasManagerInterface $aliasManager,
    private readonly TimeInterface $time,
  ) {}

  public function available(): bool {
    return $this->entityTypeManager->hasDefinition('redirect') && $this->aliasManager !== NULL;
  }

  /**
   * Redirects, newest first.
   *
   * @return array{items: list<array<string, mixed>>, total: int}
   */
  public function list(string $search = '', int $offset = 0, int $limit = 50): array {
    $storage = $this->entityTypeManager->getStorage('redirect');
    $query = fn() => $storage->getQuery()->accessCheck(FALSE);
    $q = $query();
    if ($search !== '') {
      $or = $q->orConditionGroup()
        ->condition('redirect_source.path', '%' . $this->database->escapeLike(ltrim($search, '/')) . '%', 'LIKE')
        ->condition('redirect_redirect.uri', '%' . $this->database->escapeLike($search) . '%', 'LIKE');
      $q->condition($or);
    }
    $total = (int) (clone $q)->count()->execute();
    $ids = $q->sort('rid', 'DESC')->range(max(0, $offset), max(1, min(200, $limit)))->execute();
    $items = [];
    foreach ($storage->loadMultiple($ids) as $redirect) {
      $items[] = $this->item($redirect);
    }
    return ['items' => $items, 'total' => $total];
  }

  /**
   * One redirect as the Redirects view shows it.
   *
   * @param \Drupal\redirect\Entity\Redirect $redirect
   */
  public function item($redirect): array {
    $uri = (string) ($redirect->getRedirect()['uri'] ?? '');
    $page = preg_match('#^(?:internal:/node/|entity:node/)(\d+)$#', $uri, $m) ? (int) $m[1] : NULL;
    try {
      $to = $redirect->getRedirectUrl()?->toString() ?? '';
    }
    catch (\Throwable) {
      $to = $uri;
    }
    $langcode = $redirect->language()->getId();
    return [
      'id' => (int) $redirect->id(),
      'from' => $this->prefix($langcode) . $redirect->getSourcePathWithQuery(),
      'to' => $to,
      'page' => $page,
      'page_title' => $page ? $this->entityTypeManager->getStorage('node')->load($page)?->label() : NULL,
      'status' => (int) $redirect->getStatusCode(),
      'langcode' => $langcode,
      'created' => (int) $redirect->getCreated(),
    ];
  }

  /**
   * Create or change a redirect. Old address may carry a language prefix.
   *
   * @param array{from?: string, to?: string, page?: int|null, status?: int} $data
   *
   * @throws \InvalidArgumentException with a message the owner can act on.
   */
  public function save(array $data, ?int $id = NULL): array {
    $storage = $this->entityTypeManager->getStorage('redirect');
    $redirect = $id !== NULL ? $storage->load($id) : $storage->create(['type' => 'redirect']);
    if ($redirect === NULL) {
      throw new \InvalidArgumentException('That redirect no longer exists.');
    }
    ['path' => $path, 'query' => $query, 'langcode' => $langcode, 'target' => $target, 'status' => $status] = $this->check($data, $id);
    $redirect->setSource($path, $query);
    $redirect->set('redirect_redirect', ['uri' => $target]);
    $redirect->setLanguage($langcode);
    $redirect->setStatusCode($status);
    $redirect->save();
    $this->resolveMissing($this->prefix($langcode) . '/' . $path);
    return $this->item($redirect);
  }

  /**
   * Every rule save() applies, without writing (the Redirects agent's
   * proposals are checked by exactly these, DECISIONS 0560 room:D-05).
   *
   * @param array{from?: string, to?: string, page?: int|null, status?: int} $data
   * @param int|null $id
   *   The redirect being edited; NULL for a new one.
   *
   * @return array{path: string, query: array<string, mixed>, langcode: string, target: string, status: int}
   *
   * @throws \InvalidArgumentException with a message the owner can act on.
   */
  public function check(array $data, ?int $id = NULL): array {
    $storage = $this->entityTypeManager->getStorage('redirect');
    if ($id !== NULL && $storage->load($id) === NULL) {
      throw new \InvalidArgumentException('That redirect no longer exists.');
    }
    [$path, $query, $langcode] = $this->parseFrom((string) ($data['from'] ?? ''));
    $target = $this->target((string) ($data['to'] ?? ''), isset($data['page']) ? (int) $data['page'] : NULL, $langcode);
    $status = (int) ($data['status'] ?? 301);
    if (!in_array($status, [301, 302, 303, 307, 308], TRUE)) {
      throw new \InvalidArgumentException('Use 301 (moved for good) or 302 (moved for now).');
    }
    if ($target === 'internal:/' . $path) {
      throw new \InvalidArgumentException('An address cannot redirect to itself.');
    }
    $duplicate = $storage->getQuery()->accessCheck(FALSE)
      ->condition('redirect_source.path', $path)
      ->condition('language', $langcode)
      ->execute();
    unset($duplicate[$id ?? 0]);
    if ($duplicate && !$query) {
      throw new \InvalidArgumentException(sprintf('/%s already redirects. Edit that redirect instead.', $path));
    }
    return ['path' => $path, 'query' => $query, 'langcode' => $langcode, 'target' => $target, 'status' => $status];
  }

  /**
   * A page's title, or NULL when it is gone.
   */
  public function pageTitle(int $page): ?string {
    return $this->entityTypeManager->getStorage('node')->load($page)?->label();
  }

  /**
   * One redirect as item() gives it, or NULL when it is gone.
   */
  public function get(int $id): ?array {
    $redirect = $this->entityTypeManager->getStorage('redirect')->load($id);
    return $redirect !== NULL ? $this->item($redirect) : NULL;
  }

  public function delete(int $id): bool {
    $redirect = $this->entityTypeManager->getStorage('redirect')->load($id);
    $redirect?->delete();
    return $redirect !== NULL;
  }

  /**
   * Import `old,new[,status]` lines. A header row, blank lines and `#`
   * comments are skipped; a bad line is reported, the rest still imports.
   *
   * @return array{created: int, updated: int, skipped: list<array{line: int, text: string, reason: string}>}
   */
  public function import(string $csv): array {
    $out = ['created' => 0, 'updated' => 0, 'skipped' => []];
    $lines = preg_split('/\r\n|\r|\n/', $csv) ?: [];
    if (count($lines) > 5000) {
      throw new \InvalidArgumentException('Import at most 5000 lines at a time.');
    }
    foreach ($lines as $n => $line) {
      if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
        continue;
      }
      $cells = array_map('trim', str_getcsv($line, str_contains($line, ';') && !str_contains($line, ',') ? ';' : ',', '"', ''));
      if ($n === 0 && !preg_match('#^(/|https?://)#i', $cells[0] ?? '')) {
        continue;
      }
      try {
        [$path, , $langcode] = $this->parseFrom($cells[0] ?? '');
        $existing = $this->entityTypeManager->getStorage('redirect')->getQuery()->accessCheck(FALSE)
          ->condition('redirect_source.path', $path)->condition('language', $langcode)->execute();
        $this->save(['from' => $cells[0] ?? '', 'to' => $cells[1] ?? '', 'status' => (int) (($cells[2] ?? '') !== '' ? $cells[2] : 301)], $existing ? (int) reset($existing) : NULL);
        $out[$existing ? 'updated' : 'created']++;
      }
      catch (\InvalidArgumentException $e) {
        $out['skipped'][] = ['line' => $n + 1, 'text' => mb_substr($line, 0, 200), 'reason' => $e->getMessage()];
      }
    }
    return $out;
  }

  /**
   * Log one address the live site did not have: the path as the visitor
   * asked for it (language prefix included), and the language it resolved to.
   */
  public function logMissing(string $path, string $langcode): void {
    if (strlen($path) > 255 || preg_match(self::NOT_LOGGED, $path) || !mb_check_encoding($path, 'UTF-8')) {
      return;
    }
    $this->database->merge(self::TABLE)
      ->keys(['path' => $path, 'langcode' => $langcode])
      ->fields(['last_seen' => $this->time->getRequestTime()])
      ->insertFields(['path' => $path, 'langcode' => $langcode, 'count' => 1, 'last_seen' => $this->time->getRequestTime()])
      ->expression('count', '[count] + 1')
      ->execute();
  }

  /**
   * The missing addresses, most asked first.
   *
   * @return list<array{path: string, langcode: string, count: int, last_seen: int}>
   */
  public function missing(int $limit = 100): array {
    $rows = $this->database->select(self::TABLE, 'm')
      ->fields('m', ['path', 'langcode', 'count', 'last_seen'])
      ->orderBy('count', 'DESC')
      ->orderBy('last_seen', 'DESC')
      ->range(0, max(1, min(500, $limit)))
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    return array_map(static fn(array $r): array => [
      'path' => (string) $r['path'],
      'langcode' => (string) $r['langcode'],
      'count' => (int) $r['count'],
      'last_seen' => (int) $r['last_seen'],
    ], $rows);
  }

  /**
   * "Map to a page" in one click: a 301 from the missing address to the page.
   */
  public function mapMissing(string $path, int $page): array {
    return $this->save(['from' => $path, 'page' => $page, 'status' => 301]);
  }

  /** Forget a missing address (mapped, or dismissed by the owner). */
  public function resolveMissing(string $path): void {
    $this->database->delete(self::TABLE)->condition('path', $path)->execute();
  }

  /**
   * Cron: drop what was last seen more than 90 days ago, then cap the table.
   */
  public function purge(): void {
    $this->database->delete(self::TABLE)
      ->condition('last_seen', $this->time->getRequestTime() - self::KEEP_DAYS * 86400, '<')
      ->execute();
    $count = (int) $this->database->select(self::TABLE)->countQuery()->execute()->fetchField();
    if ($count > self::MAX_ROWS) {
      $cutoff = $this->database->select(self::TABLE, 'm')->fields('m', ['last_seen'])
        ->orderBy('last_seen', 'DESC')->range(self::MAX_ROWS, 1)->execute()->fetchField();
      $this->database->delete(self::TABLE)->condition('last_seen', (int) $cutoff, '<=')->execute();
    }
  }

  /**
   * An old address split into path (no leading slash, no language prefix),
   * query and language.
   *
   * @return array{0: string, 1: array<string, mixed>, 2: string}
   */
  private function parseFrom(string $from): array {
    $from = trim($from);
    if (preg_match('#^https?://[^/]+(/.*)?$#i', $from, $m)) {
      $from = $m[1] ?? '/';
    }
    if ($from === '' || $from[0] !== '/' || preg_match('/[\x00-\x20\x7f]/', $from)) {
      throw new \InvalidArgumentException('The old address starts with / and has no spaces.');
    }
    $parts = parse_url('http://x' . $from);
    $path = trim(rawurldecode((string) ($parts['path'] ?? '')), '/');
    $query = [];
    parse_str((string) ($parts['query'] ?? ''), $query);
    if ($path === '') {
      throw new \InvalidArgumentException('The front page cannot redirect.');
    }
    $langcode = LanguageInterface::LANGCODE_NOT_SPECIFIED;
    $prefixes = (array) ($this->configFactory->get('language.negotiation')->get('url.prefixes') ?? []);
    foreach ($prefixes as $code => $prefix) {
      if ($prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix . '/')) && $this->languageManager->getLanguage($code)) {
        $langcode = $code;
        $path = ltrim(substr($path, strlen($prefix)), '/');
        break;
      }
    }
    if ($path === '') {
      throw new \InvalidArgumentException('A language\'s front page cannot redirect.');
    }
    return [$path, $query, $langcode];
  }

  /**
   * The redirect target as a link-field URI. A page's address (in the old
   * address's language) becomes the page itself.
   */
  private function target(string $to, ?int $page, string $langcode): string {
    if ($page) {
      if ($this->entityTypeManager->getStorage('node')->load($page) === NULL) {
        throw new \InvalidArgumentException('That page no longer exists.');
      }
      return 'internal:/node/' . $page;
    }
    $to = trim($to);
    if ($to === '') {
      throw new \InvalidArgumentException('Say where the old address goes.');
    }
    if (UrlHelper::isExternal($to)) {
      if (!preg_match('#^https?://#i', $to) || !UrlHelper::isValid($to, TRUE)) {
        throw new \InvalidArgumentException('An outside address starts with https://.');
      }
      return $to;
    }
    if ($to[0] !== '/' || preg_match('/[\x00-\x20\x7f]/', $to)) {
      throw new \InvalidArgumentException('The new address starts with / and has no spaces.');
    }
    $path = (string) parse_url('http://x' . $to, PHP_URL_PATH);
    $lang = $langcode === LanguageInterface::LANGCODE_NOT_SPECIFIED ? NULL : $langcode;
    foreach ((array) ($this->configFactory->get('language.negotiation')->get('url.prefixes') ?? []) as $code => $prefix) {
      if ($prefix !== '' && ($path === '/' . $prefix || str_starts_with($path, '/' . $prefix . '/'))) {
        $lang = $code;
        $path = substr($path, strlen($prefix) + 1) ?: '/';
        break;
      }
    }
    $system = (string) $this->aliasManager?->getPathByAlias(rawurldecode($path), $lang);
    if (preg_match('#^/node/(\d+)$#', $system, $m)) {
      return 'internal:/node/' . $m[1];
    }
    return 'internal:' . $to;
  }

  private function prefix(string $langcode): string {
    $prefix = (string) ($this->configFactory->get('language.negotiation')->get('url.prefixes.' . $langcode) ?? '');
    return $prefix !== '' ? '/' . $prefix : '';
  }

}
