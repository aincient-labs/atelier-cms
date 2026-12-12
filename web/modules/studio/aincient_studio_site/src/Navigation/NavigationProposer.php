<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_site\Navigation;

use Drupal\aincient_pages\PageRef;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Turns the Navigation agent's proposed menu and special-page changes into the
 * `navigation_draft` card (DECISIONS 0563 m6).
 *
 * Menus and special pages go live with the room's Publish, so the agent never
 * stages them itself: it proposes, the card lists every change in full, and the
 * owner's Apply puts them into the room's draft, where Publish makes them live.
 * Every change is checked here (the menu, the page behind a link, the link text)
 * and nothing is written. Links already in a menu are named by their text, as
 * LIVE CHROME STATE shows them; the card finds them in the owner's draft at
 * Apply, since that draft may hold edits this request cannot see.
 */
final class NavigationProposer {

  /**
   * At most this many changes per proposal.
   */
  public const MAX_CHANGES = 30;

  /**
   * The menus the room edits, by the name the agent uses.
   */
  public const MENUS = ['main' => 'header menu', 'footer' => 'footer menu'];

  /**
   * The special pages, by the key the room's draft uses.
   */
  public const ROLES = ['front' => 'front page', 'page_404' => '“not found” page', 'page_403' => '“access denied” page'];

  public function __construct(
    private readonly PageRef $pageRef,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Check a proposal; returns the widget envelope, or ['error' => …].
   */
  public function propose(string $changesJson): array {
    $changes = json_decode($changesJson, TRUE);
    if (!is_array($changes) || !array_is_list($changes) || $changes === []) {
      return ['error' => 'Error: changes_json must be a non-empty JSON array of changes.'];
    }
    if (count($changes) > self::MAX_CHANGES) {
      return ['error' => 'Error: propose at most ' . self::MAX_CHANGES . ' changes at a time.'];
    }
    $rows = [];
    foreach ($changes as $change) {
      $rows[] = is_array($change) ? $this->row($change) : ['action' => '', 'error' => 'Each change is an object.'];
    }
    $ok = count(array_filter($rows, static fn(array $r): bool => !isset($r['error'])));
    $bad = count($rows) - $ok;
    $summary = sprintf('%d change%s ready to apply', $ok, $ok === 1 ? '' : 's')
      . ($bad ? sprintf(', %d that can’t be applied', $bad) : '') . '.';
    $notes = array_values(array_filter(array_column($rows, 'notice')));
    return [
      '__widget__' => 'navigation_draft',
      'payload' => ['changes' => $rows, 'summary' => $summary],
      'summary' => 'Shown to the user as a card they apply and then publish (nothing changed yet): ' . $summary
        . ($notes ? ' Note: ' . implode(' ', $notes) : ''),
    ];
  }

  /**
   * One proposed change, checked.
   *
   * @param array<string, mixed> $change
   */
  private function row(array $change): array {
    $action = (string) ($change['action'] ?? '');
    $text = static fn(string $key): string => is_string($change[$key] ?? NULL) ? trim(preg_replace('/\s+/', ' ', $change[$key])) : '';

    if ($action === 'set_special') {
      $role = (string) ($change['role'] ?? '');
      if (!isset(self::ROLES[$role])) {
        return ['action' => $action, 'role' => $role, 'error' => 'Unknown special page; use front, page_404 or page_403.'];
      }
      $raw = $change['page'] ?? '';
      if ($raw === '' || $raw === NULL) {
        return ['action' => $action, 'role' => $role, 'page' => NULL];
      }
      $page = $this->page($raw);
      if ($page === NULL) {
        return ['action' => $action, 'role' => $role, 'error' => 'No such page. Name one from the site structure (entity:node:<id>).'];
      }
      $row = ['action' => $action, 'role' => $role] + $page;
      if ($page['page_status'] === 'draft') {
        $row['notice'] = $role === 'front'
          ? sprintf('"%s" is a draft: visitors get “access denied” at the site’s address until it is published.', $page['page_title'])
          : sprintf('"%s" is a draft: visitors do not see it until it is published.', $page['page_title']);
      }
      return $row;
    }

    if (!in_array($action, ['add_link', 'rename_link', 'remove_link'], TRUE)) {
      return ['action' => $action, 'error' => 'Unknown action; use add_link, rename_link, remove_link or set_special.'];
    }
    $menu = (string) ($change['menu'] ?? 'main');
    if (!isset(self::MENUS[$menu])) {
      return ['action' => $action, 'menu' => $menu, 'error' => 'Unknown menu; use main (the header) or footer.'];
    }
    $row = ['action' => $action, 'menu' => $menu];

    if ($action !== 'add_link') {
      $link = $text('link');
      if ($link === '') {
        return $row + ['error' => 'Name the link by its text, as the menu shows it.'];
      }
      $row['link'] = $link;
      if ($action === 'remove_link') {
        return $row;
      }
    }

    $title = $text('title');
    if ($title === '' || mb_strlen($title) > 128) {
      return $row + ['error' => 'The link text is 1–128 characters.'];
    }
    $row['title'] = $title;
    if ($action === 'rename_link') {
      return $row;
    }

    foreach (['under', 'after'] as $key) {
      if ($text($key) !== '') {
        $row[$key] = $text($key);
      }
    }
    $url = $text('url');
    $pageRaw = $change['page'] ?? NULL;
    // A site path that is a page links the page, so it follows the page's address.
    if (($pageRaw === NULL || $pageRaw === '') && str_starts_with($url, '/') && $this->pageRef->nid($url) !== NULL) {
      $pageRaw = $url;
      $url = '';
    }
    if ($pageRaw !== NULL && $pageRaw !== '') {
      $page = $this->page($pageRaw);
      if ($page === NULL) {
        return $row + ['error' => 'No such page. Name one from the site structure (entity:node:<id>).'];
      }
      $row += $page;
      $row['url'] = PageRef::token($page['page']);
      if ($page['page_status'] === 'draft') {
        $row['notice'] = sprintf('"%s" is a draft: its menu link stays hidden from visitors until it is published.', $page['page_title']);
      }
      return $row;
    }
    if ($url === '' || !preg_match('#^(https?://\S+|/\S*)$#i', $url)) {
      return $row + ['error' => 'Link to a page ("page": "entity:node:<id>"), a site path like /contact, or a full https:// URL.'];
    }
    $row['url'] = $url;
    return $row;
  }

  /**
   * A page in any spelling, described for the card, or NULL.
   *
   * @return array{page:int, page_title:string, page_address:string, page_status:string}|null
   */
  private function page(mixed $raw): ?array {
    $nid = is_int($raw) || is_string($raw) ? $this->pageRef->nid($raw) : NULL;
    $node = $nid !== NULL ? $this->entityTypeManager->getStorage('node')->load($nid) : NULL;
    if ($node === NULL) {
      return NULL;
    }
    return [
      'page' => $nid,
      'page_title' => (string) $node->label(),
      'page_address' => $this->pageRef->address($nid),
      'page_status' => $node instanceof EntityPublishedInterface && !$node->isPublished() ? 'draft' : 'published',
    ];
  }

}
