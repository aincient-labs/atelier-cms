<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;

/**
 * How shared drafts are doing (0668): what an owner would want to know, from
 * what the tables already hold. The status report shows it; whatever tells
 * somebody later asks the same.
 */
final class DraftHealth {

  /**
   * A change is answered in seconds; cron picks up one that was left.
   */
  public const WAITING_SECONDS = 600;

  /**
   * How long answered changes are kept ({@see DraftCleanup::POOL_DAYS}).
   */
  public const FAILED_SECONDS = DraftCleanup::POOL_DAYS * 86400;

  /**
   * How many documents are named.
   */
  private const NAMED = 5;

  public function __construct(
    private readonly DraftStore $store,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
  ) {}

  /**
   * @return array{waiting: array{changes: int, documents: list<\Drupal\aincient_core\WorkingCopy\WorkingCopyTarget>}, failed: array{changes: int, documents: list<\Drupal\aincient_core\WorkingCopy\WorkingCopyTarget>}, cleanup: int|null}
   *   `waiting`: changes nobody answered for too long. `failed`: changes lost
   *   to an internal error lately. `documents`: where, a few of them.
   *   `cleanup`: since when cron's cleanup fails, or NULL.
   */
  public function check(): array {
    $now = $this->time->getRequestTime();
    $since = $this->state->get(DraftCleanup::FAILING);
    return [
      'waiting' => $this->count('o.[state] = :queued AND o.[received] < :before', [':queued' => 'queued', ':before' => $now - self::WAITING_SECONDS]),
      'failed' => $this->count('o.[state] = :done AND o.[outcome] = :rejected AND o.[finished] > :after AND o.[reason] LIKE :internal', [
        ':done' => 'done',
        ':rejected' => 'rejected',
        ':after' => $now - self::FAILED_SECONDS,
        ':internal' => '%"code":"' . WorkingCopyRefusal::INTERNAL . '"%',
      ]),
      'cleanup' => $since === NULL ? NULL : (int) $since,
    ];
  }

  /**
   * @return array{changes: int, documents: list<\Drupal\aincient_core\WorkingCopy\WorkingCopyTarget>}
   */
  private function count(string $where, array $args): array {
    $from = 'FROM {aincient_op} o INNER JOIN {aincient_draft} d ON d.[id] = o.[draft] INNER JOIN {aincient_draft_document} t ON t.[id] = d.[document] WHERE ' . $where;
    $database = $this->store->connection();
    $changes = (int) $database->query("SELECT COUNT(*) $from", $args)->fetchField();
    $rows = $changes === 0 ? [] : $database->queryRange("SELECT DISTINCT t.[kind], t.[name], t.[variant] $from ORDER BY t.[kind], t.[name], t.[variant]", 0, self::NAMED, $args)->fetchAll();
    return [
      'changes' => $changes,
      'documents' => array_map(static fn(object $row): WorkingCopyTarget => new WorkingCopyTarget((string) $row->kind, (string) $row->name, (string) $row->variant), $rows),
    ];
  }

}
