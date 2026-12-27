<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Flood\FloodInterface;

/**
 * Channels: the senders of batches (docs/shared-drafts.md, 0624, 0627).
 *
 * Only the server makes a channel, for one account. Whichever login method
 * the request came in by (cookie, OAuth, a token), the channel belongs to the
 * account it resolved to, and every batch it sends is checked as that
 * account. A copied browser tab that reuses a channel is caught by the batch
 * hash (409) and opens a new one.
 */
final class DraftChannels {

  public const PERSON = 'person';

  public const MACHINE = 'machine';

  public const FLOOD_EVENT = 'aincient_core.shared_drafts.channel';

  public function __construct(
    private readonly Connection $database,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
    private readonly DraftPolicy $policy,
    private readonly FloodInterface $flood,
  ) {}

  /**
   * Open a channel for an account.
   *
   * @param int $sender
   *   The account's number.
   * @param string $kind
   *   {@see self::PERSON} (an editor, a form) or {@see self::MACHINE} (an
   *   agent, an MCP client).
   * @param string $type
   *   What opened it, for people reading the pool: editor, chat, mcp…
   *
   * @return string|null
   *   The channel id, or NULL when the account opened as many channels this
   *   hour as policy allows (0629).
   */
  public function open(int $sender, string $kind, string $type): ?string {
    if ($sender < 1) {
      throw new \InvalidArgumentException('Only a signed-in account can open a channel.');
    }
    if ($kind !== self::PERSON && $kind !== self::MACHINE) {
      throw new \InvalidArgumentException('A channel is a person or a machine.');
    }
    $identifier = 'uid:' . $sender;
    if (!$this->flood->isAllowed(self::FLOOD_EVENT, $this->policy->channelsPerHour(), 3600, $identifier)) {
      return NULL;
    }
    $this->flood->register(self::FLOOD_EVENT, 3600, $identifier);
    $id = $this->uuid->generate();
    $now = $this->time->getRequestTime();
    $this->database->insert('aincient_channel')->fields([
      'id' => $id,
      'uid' => $sender,
      'kind' => $kind,
      'type' => self::type($type),
      'opened' => $now,
      'last_seen' => $now,
    ])->execute();
    return $id;
  }

  /**
   * The line an agent on the server writes on for $sender, and the last number
   * used on it. The same one again as long as nothing of it is waiting: a line
   * is who writes, not one conversation.
   *
   * @param bool $fresh
   *   Open a new one: the last was in use.
   *
   * @return array{0: string|null, 1: int}
   *   NULL: too many were opened in the last hour.
   */
  public function agentLine(int $sender, string $type, bool $fresh = FALSE): array {
    $row = $fresh ? FALSE : $this->database->query(
      "SELECT c.[id], (SELECT MAX(o.[seq]) FROM {aincient_op} o WHERE o.[channel] = c.[id]) AS [seq] FROM {aincient_channel} c WHERE c.[uid] = :uid AND c.[kind] = :kind AND c.[type] = :type AND NOT EXISTS (SELECT 1 FROM {aincient_op} q WHERE q.[channel] = c.[id] AND q.[state] = 'queued') ORDER BY c.[last_seen] DESC, c.[id] LIMIT 1",
      [':uid' => $sender, ':kind' => self::MACHINE, ':type' => self::type($type)],
    )->fetchAssoc();
    return $row === FALSE ? [$this->open($sender, self::MACHINE, $type), 0] : [(string) $row['id'], (int) $row['seq']];
  }

  private static function type(string $type): string {
    return substr(preg_replace('/[^a-z0-9_-]/', '', strtolower($type)) ?? '', 0, 32);
  }

  /**
   * A channel row, or NULL.
   *
   * @return array{id: string, uid: string, kind: string, type: string, opened: string, last_seen: string}|null
   */
  public function get(string $id): ?array {
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id) !== 1) {
      return NULL;
    }
    $row = $this->database->select('aincient_channel', 'c')->fields('c')->condition('id', $id)->execute()->fetchAssoc();
    return $row === FALSE ? NULL : $row;
  }

  /**
   * Whether $id is a channel of this account.
   */
  public function belongsTo(string $id, int $sender): bool {
    $row = $this->get($id);
    return $row !== NULL && $sender > 0 && (int) $row['uid'] === $sender;
  }

  /**
   * Lock the channel row in the caller's open transaction, without waiting:
   * FALSE when another request of the same channel holds it (a second batch
   * in flight, 0624); NULL when there is no such channel (cleanup deleted
   * it after the front door looked).
   */
  public function lock(string $id): ?bool {
    try {
      $found = $this->database->query('SELECT [id] FROM {aincient_channel} WHERE [id] = :id FOR UPDATE NOWAIT', [':id' => $id])->fetchField();
    }
    catch (\Exception $e) {
      if (DraftStore::isLockBusy($e)) {
        return FALSE;
      }
      throw $e;
    }
    return $found === FALSE ? NULL : TRUE;
  }

  /**
   * The documents (canonical targets) with a batch of this channel still queued.
   *
   * @return list<\Drupal\aincient_core\WorkingCopy\WorkingCopyTarget>
   */
  public function queuedTargets(string $id): array {
    $rows = $this->database->query(
      'SELECT DISTINCT t.[kind], t.[name], t.[variant] FROM {aincient_op} o INNER JOIN {aincient_draft} d ON d.[id] = o.[draft] INNER JOIN {aincient_draft_document} t ON t.[id] = d.[document] WHERE o.[channel] = :channel AND o.[state] = :queued',
      [':channel' => $id, ':queued' => 'queued'],
    )->fetchAll();
    return array_map(static fn(object $row): WorkingCopyTarget => new WorkingCopyTarget((string) $row->kind, (string) $row->name, (string) $row->variant), $rows);
  }

  /**
   * Mark the channel seen now.
   */
  public function touch(string $id): void {
    $this->database->update('aincient_channel')
      ->fields(['last_seen' => $this->time->getRequestTime()])
      ->condition('id', $id)
      ->execute();
  }

}
