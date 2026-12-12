<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_site\Redirects;

use Drupal\aincient_pages\PageRef;
use Drupal\aincient_pages\Redirects;

/**
 * Turns the Redirects agent's proposed changes into the `redirects_draft` card.
 *
 * The agent never writes a redirect (DECISIONS 0560, room:D-05): it proposes
 * adds, edits and deletes; this checks each one against the store's own rules
 * ({@see Redirects::check()}, the same ones a save applies) WITHOUT writing,
 * and returns a widget envelope. The card lists every change, old and new
 * address in full, and the owner's Apply saves them through the room's own
 * routes under the owner's permission. A change that would be refused is kept
 * in the card with its reason and is not applied.
 */
final class RedirectsProposer {

  /** At most this many changes per proposal (a card a person can read). */
  public const MAX = 50;

  public function __construct(
    private readonly Redirects $redirects,
    private readonly ?PageRef $pageRef = NULL,
  ) {}

  /**
   * @return array{__widget__: string, payload: array<string, mixed>, summary: string}|array{error: string}
   */
  public function propose(?string $json): array {
    $changes = json_decode((string) $json, TRUE);
    if (!is_array($changes) || !array_is_list($changes) || $changes === []) {
      return ['error' => 'Error: changes_json must be a non-empty JSON array of changes, e.g. [{"action":"add","from":"/old","to":"/new"}].'];
    }
    if (count($changes) > self::MAX) {
      return ['error' => sprintf('Error: at most %d changes per proposal; split the rest into a second one.', self::MAX)];
    }

    $rows = [];
    $seen = [];
    foreach ($changes as $change) {
      $rows[] = $this->row(is_array($change) ? $change : [], $seen);
    }
    $ok = count(array_filter($rows, static fn (array $r): bool => !isset($r['error'])));
    $refused = count($rows) - $ok;
    $summary = sprintf('%d change%s ready to apply', $ok, $ok === 1 ? '' : 's')
      . ($refused ? sprintf(', %d that can’t be applied', $refused) : '') . '.';
    return [
      '__widget__' => 'redirects_draft',
      'payload' => ['changes' => $rows, 'summary' => $summary],
      'summary' => $summary . ' Nothing changes until the owner applies it.',
    ];
  }

  /**
   * One proposed change, checked.
   *
   * @param array<string, mixed> $change
   * @param array<string, true> $seen
   *   Old addresses already claimed by this proposal.
   */
  private function row(array $change, array &$seen): array {
    $action = (string) ($change['action'] ?? '');
    $id = isset($change['id']) && is_numeric($change['id']) ? (int) $change['id'] : NULL;
    $status = isset($change['status']) && is_numeric($change['status']) ? (int) $change['status'] : NULL;
    // A page target in any spelling: id, `entity:node:<id>` (find_reference),
    // `/node/<id>` or its address (0563 m5).
    $pageRaw = $change['page'] ?? NULL;
    $page = is_int($pageRaw) || is_string($pageRaw)
      ? ($this->pageRef?->nid($pageRaw) ?? PageRef::parse($pageRaw))
      : NULL;
    $to = isset($change['to']) && is_string($change['to']) ? trim($change['to']) : NULL;
    $from = isset($change['from']) && is_string($change['from']) ? trim($change['from']) : NULL;

    if (!in_array($action, ['add', 'edit', 'delete'], TRUE)) {
      return ['action' => $action, 'from' => (string) $from, 'error' => 'Unknown action; use add, edit or delete.'];
    }

    $current = $id !== NULL ? $this->redirects->get($id) : NULL;
    if ($action !== 'add' && $current === NULL) {
      return ['action' => $action, 'id' => $id, 'from' => (string) $from, 'error' => $id === NULL ? 'Name the redirect by its id.' : 'That redirect no longer exists.'];
    }

    if ($action === 'delete') {
      return [
        'action' => 'delete',
        'id' => $id,
        'from' => $current['from'],
        'to' => $current['to'],
        'page' => $current['page'],
        'page_title' => $current['page_title'],
        'status' => $current['status'],
      ];
    }

    $data = [
      'from' => $from ?? ($current['from'] ?? ''),
      'status' => $status ?? ($current['status'] ?? 301),
    ];
    if ($page !== NULL) {
      $data['page'] = $page;
    }
    elseif ($to !== NULL) {
      $data['to'] = $to;
    }
    elseif ($current !== NULL) {
      $current['page'] ? $data['page'] = $current['page'] : $data['to'] = $current['to'];
    }

    $row = [
      'action' => $action,
      'id' => $action === 'edit' ? $id : NULL,
      'from' => $data['from'],
      'to' => $data['to'] ?? '',
      'page' => $data['page'] ?? NULL,
      'page_title' => NULL,
      'status' => (int) $data['status'],
    ];
    if ($action === 'edit') {
      $row['was'] = ['from' => $current['from'], 'to' => $current['to'], 'status' => $current['status']];
    }
    try {
      $checked = $this->redirects->check($data, $action === 'edit' ? $id : NULL);
      $key = $checked['langcode'] . ':' . $checked['path'];
      if (isset($seen[$key])) {
        throw new \InvalidArgumentException('This proposal already sends that old address somewhere.');
      }
      $seen[$key] = TRUE;
      if ($row['page'] !== NULL) {
        $row['page_title'] = $this->redirects->pageTitle($row['page']);
      }
    }
    catch (\InvalidArgumentException $e) {
      $row['error'] = $e->getMessage();
    }
    return $row;
  }

}
