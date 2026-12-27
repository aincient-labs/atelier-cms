<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\WorkingCopyKind;
use Drupal\aincient_core\WorkingCopy\WorkingCopyKinds;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Drafts, their versions and the document's lock (docs/shared-drafts.md).
 *
 * The lock is the `aincient_draft_document` row of a canonical target: every
 * write to a document's drafts (processing, opening a draft, later Start new,
 * Record and delete) takes it first, so they run one at a time per document.
 * Every method that changes rows expects the caller to hold that lock in an
 * open transaction, except {@see open()}, which takes it itself.
 */
final class DraftStore {

  /**
   * The largest id of the 32-bit serial columns (draft, op): a bigger value
   * is no row, never sent to PostgreSQL (it refuses an out-of-range integer
   * with an error, not a miss).
   */
  public const MAX_ID = 2147483647;

  /**
   * A draft row with the name of its document: what {@see self::draft()} and
   * {@see self::target()} work with.
   */
  private const ROW = 'SELECT d.*, t.[kind], t.[name], t.[variant] FROM {aincient_draft} d INNER JOIN {aincient_draft_document} t ON t.[id] = d.[document]';

  /**
   * How many edits {@see editsWithMachines()} reads at a time.
   */
  private const EDITS_CHUNK = 200;

  /**
   * Whether $id can be a serial id.
   */
  public static function validId(int $id): bool {
    return $id >= 1 && $id <= self::MAX_ID;
  }

  public function __construct(
    private readonly Connection $database,
    private readonly WorkingCopyKinds $kinds,
    private readonly TimeInterface $time,
  ) {}

  /**
   * The canonical target a draft row is of.
   */
  public function target(array $draft): WorkingCopyTarget {
    return new WorkingCopyTarget((string) $draft['kind'], (string) $draft['name'], (string) $draft['variant']);
  }

  /**
   * Whether a draft row is of this document (canonical).
   */
  public function isOf(array $draft, WorkingCopyTarget $target): bool {
    return $draft['kind'] === $target->kind && $draft['name'] === $target->name && $draft['variant'] === $target->variant;
  }

  /**
   * The connection this store writes through.
   */
  public function connection(): Connection {
    return $this->database;
  }

  /**
   * Take the document's lock in the caller's open transaction.
   *
   * `SELECT … FOR UPDATE`, with `NOWAIT` when asked.
   *
   * @return int|false|null
   *   The document's id when held, FALSE when busy (only with $nowait), NULL
   *   when it has no row (it never had a draft, or cleanup took the row with
   *   the last one).
   */
  public function lock(WorkingCopyTarget $target, bool $nowait = FALSE): int|false|null {
    $sql = 'SELECT [id] FROM {aincient_draft_document} WHERE [kind] = :kind AND [name] = :name AND [variant] = :variant FOR UPDATE' . ($nowait ? ' NOWAIT' : '');
    try {
      $found = $this->database->query($sql, self::key($target))->fetchField();
    }
    catch (\Exception $e) {
      if ($nowait && self::isLockBusy($e)) {
        return FALSE;
      }
      throw $e;
    }
    return $found === FALSE ? NULL : (int) $found;
  }

  /**
   * PostgreSQL 55P03 (lock_not_available).
   */
  public static function isLockBusy(\Exception $e): bool {
    $previous = $e->getPrevious() ?? $e;
    $code = $previous instanceof \PDOException ? (string) ($previous->errorInfo[0] ?? $previous->getCode()) : (string) $e->getCode();
    return $code === '55P03';
  }

  /**
   * Take the document's lock, making its row first when it has none. Waits for
   * whoever holds it; needs the caller's transaction.
   *
   * @return int
   *   The document's id. It stays until the caller's transaction ends: the row
   *   only goes under this lock.
   */
  public function hold(WorkingCopyTarget $target): int {
    // Again when cleanup, which held the lock, took the row away meanwhile.
    for ($try = 0; $try < 5; $try++) {
      $id = $this->lock($target);
      if (is_int($id)) {
        return $id;
      }
      // Nothing to do when another request makes the row first.
      $this->database->query('INSERT INTO {aincient_draft_document} ([kind], [name], [variant]) VALUES (:kind, :name, :variant) ON CONFLICT ([kind], [name], [variant]) DO NOTHING', self::key($target));
    }
    throw new \RuntimeException('The lock row of ' . $target->label() . ' keeps vanishing.');
  }

  /**
   * Drop a document's row once it has no drafts left. Under its lock, which
   * goes with it: {@see self::hold()} makes a new one.
   */
  public function dropDocument(WorkingCopyTarget $target): void {
    $this->database->query(
      'DELETE FROM {aincient_draft_document} WHERE [kind] = :kind AND [name] = :name AND [variant] = :variant AND [active_draft] IS NULL AND NOT EXISTS (SELECT 1 FROM {aincient_draft} d WHERE d.[document] = {aincient_draft_document}.[id])',
      self::key($target),
    );
  }

  /**
   * @return array<string, string>
   */
  private static function key(WorkingCopyTarget $target): array {
    return [':kind' => $target->kind, ':name' => $target->name, ':variant' => $target->variant];
  }

  /**
   * The page's active draft, opened from the page's latest revision when it
   * has none: what a client loads before its first batch.
   *
   * $target must be canonical; the caller has checked the account may edit
   * the page. Takes the document's lock itself.
   *
   * @param int $by
   *   Who opens it.
   *
   * @return array{draft: int, version: int, format: string, document: array}
   *
   * @throws \Drupal\aincient_core\WorkingCopy\Engine\DraftNotWrittenException
   *   When it was never written ({@see DraftCreation}).
   * @throws \Drupal\aincient_core\WorkingCopy\WorkingCopyFormatException
   *   When its active draft is in a format this code cannot read.
   */
  public function open(WorkingCopyTarget $target, int $by): array {
    $type = $this->kinds->get($target->kind) ?? throw new \InvalidArgumentException('Nothing serves ' . $target->kind . '.');
    $transaction = $this->database->startTransaction();
    try {
      $document = $this->hold($target);
      $active = $this->activeDraft($target);
      $format = $type->content->formats()->current();
      if ($active !== NULL) {
        $active = $this->upgrade($type, $active);
        // Changed elsewhere (outside shared drafts) with
        // nothing in the draft to keep: show the page as it is now.
        if (!$type->lifecycle->gone($target, (string) $active['base']) && $this->outdated($active, $type->lifecycle->fingerprint($target))) {
          $page = $type->lifecycle->loadBase($target);
          $this->moveBase((int) $active['id'], $page->fingerprint, $page->document);
          $active['version'] = $this->save((int) $active['id'], (int) $active['version'], $page->document);
          $this->setRecorded((int) $active['id'], (int) $active['version']);
        }
        $opened = ['draft' => (int) $active['id'], 'version' => (int) $active['version'], 'format' => $format, 'document' => $this->document((int) $active['id'], (int) $active['version'])];
        $transaction->commitOrRelease();
        return $opened;
      }
      if (!$type->lifecycle->written($target)) {
        throw new DraftNotWrittenException($type->lifecycle->explain(WorkingCopyLifecycleInterface::UNWRITTEN));
      }
      $base = $type->lifecycle->loadBase($target);
      $now = $this->time->getRequestTime();
      $id = (int) $this->database->insert('aincient_draft')->fields([
        'document' => $document,
        'format' => $format,
        'state' => 'active',
        'base' => $base->fingerprint,
        'base_document' => json_encode($base->document, JSON_THROW_ON_ERROR),
        'version' => 1,
        'recorded_version' => 1,
        'created_by' => $by,
        'created' => $now,
        'changed' => $now,
      ])->execute();
      $this->insertVersion($id, 1, $base->document);
      $this->database->update('aincient_draft_document')
        ->fields(['active_draft' => $id])
        ->condition('id', $document)
        ->execute();
      $transaction->commitOrRelease();
      return ['draft' => $id, 'version' => 1, 'format' => $format, 'document' => $base->document];
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * The documents (canonical targets) with any batch still queued, oldest
   * batch first.
   *
   * @return list<\Drupal\aincient_core\WorkingCopy\WorkingCopyTarget>
   */
  public function queuedTargets(int $limit): array {
    $rows = $this->database->queryRange(
      'SELECT t.[kind], t.[name], t.[variant], MIN(o.[id]) AS first_op FROM {aincient_op} o INNER JOIN {aincient_draft} d ON d.[id] = o.[draft] INNER JOIN {aincient_draft_document} t ON t.[id] = d.[document] WHERE o.[state] = :queued GROUP BY t.[id], t.[kind], t.[name], t.[variant] ORDER BY first_op',
      0,
      $limit,
      [':queued' => 'queued'],
    )->fetchAll();
    return array_map(fn(object $row): WorkingCopyTarget => $this->target((array) $row), $rows);
  }

  /**
   * The page's active draft row, or NULL.
   */
  public function activeDraft(WorkingCopyTarget $target): ?array {
    $row = $this->database->query(
      self::ROW . ' WHERE t.[kind] = :kind AND t.[name] = :name AND t.[variant] = :variant AND d.[id] = t.[active_draft] AND d.[state] = :active',
      self::key($target) + [':active' => 'active'],
    )->fetchAssoc();
    return $row === FALSE ? NULL : $row;
  }

  /**
   * A draft row by id, with its document's kind, name and variant, or NULL.
   */
  public function draft(int $id): ?array {
    if (!self::validId($id)) {
      return NULL;
    }
    $row = $this->database->query(self::ROW . ' WHERE d.[id] = :id', [':id' => $id])->fetchAssoc();
    return $row === FALSE ? NULL : $row;
  }

  /**
   * The document of a draft at a version, or NULL when that version is not
   * kept.
   */
  public function document(int $draft, int $version): ?array {
    $json = $this->database->select('aincient_draft_version', 'v')
      ->fields('v', ['document'])
      ->condition('draft', $draft)
      ->condition('version', $version)
      ->execute()
      ->fetchField();
    return is_string($json) ? json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR) : NULL;
  }

  /**
   * Whether a version of a draft is kept.
   */
  public function hasVersion(int $draft, int $version): bool {
    return (bool) $this->database->select('aincient_draft_version', 'v')
      ->condition('draft', $draft)
      ->condition('version', $version)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Bring a draft to today's format, whole: every version and its base (0649).
   * Under the document's lock. Its version numbers stay, nothing is recorded.
   *
   * @return array
   *   The draft row as it is now.
   *
   * @throws \Drupal\aincient_core\WorkingCopy\WorkingCopyFormatException
   *   When it cannot be read; nothing is changed then.
   */
  public function upgrade(WorkingCopyKind $type, array $draft): array {
    $formats = $type->content->formats();
    $from = (string) $draft['format'];
    if ($from === $formats->current()) {
      return $draft;
    }
    $id = (int) $draft['id'];
    $versions = $this->database->query('SELECT [version], [document] FROM {aincient_draft_version} WHERE [draft] = :draft', [':draft' => $id])->fetchAllKeyed();
    $base = $this->baseDocument($draft);
    // All of it first, then write: a step that fails leaves no half.
    $upgraded = array_map(static fn(string $json): array => $formats->upgrade(json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR), $from), $versions);
    $base = $base === NULL ? NULL : $formats->upgrade($base, $from);
    foreach ($upgraded as $version => $document) {
      $this->database->update('aincient_draft_version')
        ->fields(['document' => json_encode($document, JSON_THROW_ON_ERROR)])
        ->condition('draft', $id)
        ->condition('version', $version)
        ->execute();
    }
    $fields = ['format' => $formats->current(), 'base_document' => $base === NULL ? NULL : json_encode($base, JSON_THROW_ON_ERROR)];
    $this->database->update('aincient_draft')->fields($fields)->condition('id', $id)->execute();
    return $fields + $draft;
  }

  /**
   * Store $document as the draft's next version. Under the document's lock.
   *
   * @return int
   *   The new version.
   */
  public function save(int $draft, int $current, array $document): int {
    $next = $current + 1;
    $this->insertVersion($draft, $next, $document);
    $this->database->update('aincient_draft')
      ->fields(['version' => $next, 'changed' => $this->time->getRequestTime()])
      ->condition('id', $draft)
      ->execute();
    return $next;
  }

  /**
   * Keep a batch's changes with what they changed named by its id
   * ({@see WorkingCopyContentInterface::named()}). What tells a repeated batch
   * from another one is the hash of what was sent, which stays.
   */
  public function keepAs(int $op, array $changes): void {
    $this->database->update('aincient_op')->fields(['changes' => json_encode($changes, JSON_THROW_ON_ERROR)])->condition('id', $op)->execute();
  }

  /**
   * The edits a Record of this draft is about to write, in the order they
   * were applied, when machines made some of them; none when people made
   * them all. Edits older than the pool keeps ({@see DraftCleanup::POOL_DAYS})
   * are not in it. Read in chunks: this runs under the document's lock.
   *
   * @return iterable<array{machine: bool, changes: list<array>}>
   */
  public function editsWithMachines(array $draft): iterable {
    $from = "FROM {aincient_op} o LEFT JOIN {aincient_channel} c ON c.[id] = o.[channel] WHERE o.[draft] = :draft AND o.[kind] IN (:edit[]) AND o.[result_version] > :after";
    $args = [':draft' => (int) $draft['id'], ':edit[]' => DraftKind::WORK, ':after' => (int) $draft['recorded_version']];
    if (!$this->database->queryRange("SELECT 1 $from AND c.[kind] = :machine", 0, 1, $args + [':machine' => DraftChannels::MACHINE])->fetchField()) {
      return;
    }
    do {
      $rows = $this->database->queryRange("SELECT o.[changes], o.[result_version], c.[kind] $from ORDER BY o.[result_version]", 0, self::EDITS_CHUNK, $args)->fetchAll();
      foreach ($rows as $row) {
        $args[':after'] = (int) $row->result_version;
        yield [
          'machine' => $row->kind === DraftChannels::MACHINE,
          'changes' => json_decode((string) $row->changes, TRUE, 512, JSON_THROW_ON_ERROR),
        ];
      }
    } while (count($rows) === self::EDITS_CHUNK);
  }

  /**
   * The edits kept of $target's drafts, received at $since or later, in the
   * order they were applied, with who sent them. Of an ended draft only what
   * was recorded: the rest of it went nowhere.
   *
   * @return iterable<array{who: array{sender: int, machine: bool, type: string}, changes: list<array>}>
   */
  public function editsSince(WorkingCopyTarget $target, int $since): iterable {
    $after = 0;
    do {
      $rows = $this->database->queryRange(
        "SELECT o.[id], o.[changes], c.[uid], c.[kind], c.[type] FROM {aincient_op} o INNER JOIN {aincient_channel} c ON c.[id] = o.[channel] INNER JOIN {aincient_draft} d ON d.[id] = o.[draft] INNER JOIN {aincient_draft_document} t ON t.[id] = d.[document] WHERE t.[kind] = :kind AND t.[name] = :name AND t.[variant] = :variant AND o.[kind] IN (:edit[]) AND o.[result_version] IS NOT NULL AND o.[received] >= :since AND (d.[state] = :active OR o.[result_version] <= d.[recorded_version]) AND o.[id] > :after ORDER BY o.[id]",
        0,
        self::EDITS_CHUNK,
        [':kind' => $target->kind, ':name' => $target->name, ':variant' => $target->variant, ':edit[]' => DraftKind::WORK, ':since' => $since, ':active' => 'active', ':after' => $after],
      )->fetchAll();
      foreach ($rows as $row) {
        $after = (int) $row->id;
        yield [
          'who' => self::participant((int) $row->uid, (string) $row->kind, (string) $row->type),
          'changes' => json_decode((string) $row->changes, TRUE, 512, JSON_THROW_ON_ERROR),
        ];
      }
    } while (count($rows) === self::EDITS_CHUNK);
  }

  /**
   * Who changed this draft after $version, each once.
   *
   * @return list<array{sender: int, machine: bool, type: string}>
   */
  public function writersSince(int $draft, int $version): array {
    $rows = $this->database->query(
      "SELECT DISTINCT c.[uid], c.[kind], c.[type] FROM {aincient_op} o INNER JOIN {aincient_channel} c ON c.[id] = o.[channel] WHERE o.[draft] = :draft AND o.[kind] IN (:edit[]) AND o.[outcome] <> 'rejected' AND o.[result_version] > :version",
      [':draft' => $draft, ':edit[]' => DraftKind::WORK, ':version' => $version],
    )->fetchAll();
    return array_map(static fn(object $row): array => self::participant((int) $row->uid, (string) $row->kind, (string) $row->type), $rows);
  }

  /**
   * The edits of this draft that were not recorded yet, in the order they were
   * applied, with who sent them.
   *
   * @return iterable<array{who: array{sender: int, machine: bool, type: string}, changes: list<array>}>
   */
  public function unrecordedEdits(array $draft): iterable {
    $after = (int) $draft['recorded_version'];
    do {
      $rows = $this->database->queryRange(
        'SELECT o.[changes], o.[result_version], c.[uid], c.[kind], c.[type] FROM {aincient_op} o INNER JOIN {aincient_channel} c ON c.[id] = o.[channel] WHERE o.[draft] = :draft AND o.[kind] IN (:edit[]) AND o.[result_version] > :after ORDER BY o.[result_version]',
        0,
        self::EDITS_CHUNK,
        [':draft' => (int) $draft['id'], ':edit[]' => DraftKind::WORK, ':after' => $after],
      )->fetchAll();
      foreach ($rows as $row) {
        $after = (int) $row->result_version;
        yield ['who' => self::participant((int) $row->uid, (string) $row->kind, (string) $row->type), 'changes' => json_decode((string) $row->changes, TRUE, 512, JSON_THROW_ON_ERROR)];
      }
    } while (count($rows) === self::EDITS_CHUNK);
  }

  /**
   * Who has an edit in what a Record of this draft is about to write, in the
   * order they came in (0650). Also when all of it was changed again: they
   * took part. One entry per account, and one per kind of agent working for it.
   *
   * @return list<array{sender: int, machine: bool, type: string}>
   *   `type`: what opened the channel ({@see DraftChannels::open()}).
   */
  public function tookPart(array $draft): array {
    $rows = $this->database->query(
      'SELECT c.[uid], c.[kind], CASE WHEN c.[kind] = :machine THEN c.[type] ELSE :none END AS type, MIN(o.[result_version]) AS first FROM {aincient_op} o INNER JOIN {aincient_channel} c ON c.[id] = o.[channel] WHERE o.[draft] = :draft AND o.[kind] IN (:edit[]) AND o.[result_version] > :after GROUP BY 1, 2, 3 ORDER BY first',
      [':machine' => DraftChannels::MACHINE, ':none' => '', ':draft' => (int) $draft['id'], ':edit[]' => DraftKind::WORK, ':after' => (int) $draft['recorded_version']],
    )->fetchAll();
    return array_map(static fn(object $row): array => self::participant((int) $row->uid, (string) $row->kind, (string) $row->type), $rows);
  }

  /**
   * One entry of {@see self::tookPart()}.
   *
   * @return array{sender: int, machine: bool, type: string}
   */
  public static function participant(int $sender, string $kind, string $type): array {
    $machine = $kind === DraftChannels::MACHINE;
    return ['sender' => $sender, 'machine' => $machine, 'type' => $machine ? $type : ''];
  }

  /**
   * The variants of a name whose active draft holds unrecorded changes.
   *
   * @return array<string, array>
   *   Draft rows, by variant.
   */
  public function unrecordedOf(string $kind, string $name): array {
    $ids = $this->database->query('SELECT [variant], [active_draft] FROM {aincient_draft_document} WHERE [kind] = :kind AND [name] = :name AND [active_draft] IS NOT NULL ORDER BY [variant]', [':kind' => $kind, ':name' => $name])->fetchAllKeyed();
    return array_filter(array_map(fn($id): ?array => $this->draft((int) $id), $ids), fn(?array $draft): bool => $draft !== NULL && $this->unrecorded($draft));
  }

  /**
   * The active (or locked) drafts of a kind that hold $text somewhere, newest
   * first: the name, the document as JSON, and the variant.
   *
   * @return \Generator<array{string, string, string}>
   */
  public function mentioning(string $kind, string $text, string $state = 'active'): \Generator {
    $like = '%' . $this->database->escapeLike($text) . '%';
    $rows = $this->database->query('SELECT [t].[name], [t].[variant], [v].[document] FROM {aincient_draft} [d] INNER JOIN {aincient_draft_document} [t] ON [t].[id] = [d].[document] INNER JOIN {aincient_draft_version} [v] ON [v].[draft] = [d].[id] AND [v].[version] = [d].[version] WHERE [t].[kind] = :kind AND [d].[state] = :state AND [v].[document] LIKE :like ORDER BY [d].[id] DESC', [':kind' => $kind, ':state' => $state, ':like' => $like]);
    foreach ($rows as $row) {
      yield [(string) $row->name, (string) $row->document, (string) $row->variant];
    }
  }

  /**
   * Remember that the page holds the draft up to $version. Under the document's lock.
   */
  public function setRecorded(int $draft, int $version): void {
    $this->database->update('aincient_draft')->fields(['recorded_version' => $version])->condition('id', $draft)->execute();
  }

  /**
   * Whether the page moved on while the draft holds nothing of its own: it
   * then only shows an old page.
   */
  public function outdated(array $draft, string $fingerprint): bool {
    return $fingerprint !== WorkingCopyLifecycleInterface::GONE && $fingerprint !== (string) $draft['base'] && !$this->hasQueued((int) $draft['id']) && !$this->unrecorded($draft);
  }

  /**
   * Whether a batch for the page waits to be processed.
   */
  public function waits(WorkingCopyTarget $target): bool {
    return (bool) $this->database->queryRange(
      'SELECT 1 FROM {aincient_draft_document} t INNER JOIN {aincient_draft} d ON d.[document] = t.[id] INNER JOIN {aincient_op} o ON o.[draft] = d.[id] WHERE t.[kind] = :kind AND t.[name] = :name AND t.[variant] = :variant AND o.[state] = :queued',
      0,
      1,
      self::key($target) + [':queued' => 'queued'],
    )->fetchField();
  }

  private function hasQueued(int $draft): bool {
    return (bool) $this->database->queryRange('SELECT 1 FROM {aincient_op} WHERE [draft] = :draft AND [state] = :queued', 0, 1, [':draft' => $draft, ':queued' => 'queued'])->fetchField();
  }

  /**
   * Whether the draft holds anything its base (the page as last recorded or
   * opened) does not.
   */
  public function unrecorded(array $draft): bool {
    $head = $this->document((int) $draft['id'], (int) $draft['version']);
    $base = $this->baseDocument($draft);
    return $head === NULL || $base === NULL || WorkingCopyPatch::diff($base, $head) !== [];
  }

  /**
   * The names of a kind whose active draft in this variant holds unrecorded
   * changes.
   *
   * @return list<string>
   */
  public function unrecordedIn(string $kind, string $variant): array {
    $ids = $this->database->query('SELECT [name], [active_draft] FROM {aincient_draft_document} WHERE [kind] = :kind AND [variant] = :variant AND [active_draft] IS NOT NULL ORDER BY [id]', [':kind' => $kind, ':variant' => $variant])->fetchAll();
    $names = [];
    foreach ($ids as $row) {
      $draft = $this->draft((int) $row->active_draft);
      if ($draft !== NULL && $this->unrecorded($draft)) {
        $names[] = (string) $row->name;
      }
    }
    return $names;
  }

  /**
   * The queued batches of every draft of a document, by arrival.
   *
   * @return list<array>
   */
  public function queued(WorkingCopyTarget $target): array {
    return $this->database->query(
      'SELECT o.* FROM {aincient_draft_document} t INNER JOIN {aincient_draft} d ON d.[document] = t.[id] INNER JOIN {aincient_op} o ON o.[draft] = d.[id] WHERE t.[kind] = :kind AND t.[name] = :name AND t.[variant] = :variant AND o.[state] = :queued ORDER BY o.[id]',
      self::key($target) + [':queued' => 'queued'],
    )->fetchAll(FetchAs::Associative);
  }

  /**
   * The ids of a document's locked drafts, the last locked first.
   *
   * @return list<int>
   */
  public function lockedDrafts(WorkingCopyTarget $target): array {
    return array_map('intval', $this->database->query(
      'SELECT d.[id] FROM {aincient_draft_document} t INNER JOIN {aincient_draft} d ON d.[document] = t.[id] WHERE t.[kind] = :kind AND t.[name] = :name AND t.[variant] = :variant AND d.[state] = :locked ORDER BY d.[locked_at] DESC, d.[id] DESC',
      self::key($target) + [':locked' => 'locked'],
    )->fetchCol());
  }

  /**
   * The page's document at the draft's base fingerprint: what Record and
   * update from page merge against. Version 1 for a draft stored before the
   * column existed (it was never recorded, so its base is where it started).
   */
  public function baseDocument(array $draft): ?array {
    $json = $draft['base_document'] ?? NULL;
    return is_string($json) && $json !== '' ? json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR) : $this->document((int) $draft['id'], 1);
  }

  /**
   * Move the draft's base to the page as it is now (Record, update from
   * page). Under the document's lock.
   */
  public function moveBase(int $draft, string $fingerprint, array $document): void {
    $this->database->update('aincient_draft')
      ->fields([
        'base' => $fingerprint,
        'base_document' => json_encode($document, JSON_THROW_ON_ERROR),
        'changed' => $this->time->getRequestTime(),
      ])
      ->condition('id', $draft)
      ->execute();
  }

  /**
   * End a draft: locked (dead, read-only, never revived, 0626) and no longer
   * the page's active draft. Under the document's lock.
   *
   * @param int|null $uid
   *   Who locked it (Start new), or NULL when no person did (the page was
   *   deleted, it ended idle).
   */
  public function end(int $draft, ?int $uid, string $reason): void {
    $this->database->update('aincient_draft')
      ->fields([
        'state' => 'locked',
        'locked_by' => $uid,
        'locked_at' => $this->time->getRequestTime(),
        'lock_reason' => mb_substr($reason, 0, 255),
        'tied_until' => 0,
      ])
      ->condition('id', $draft)
      ->condition('state', 'active')
      ->execute();
    $this->database->update('aincient_draft_document')
      ->fields(['active_draft' => NULL])
      ->condition('active_draft', $draft)
      ->execute();
  }

  /**
   * Delete a draft with its versions and pool rows. Under the document's lock, in
   * the caller's transaction (cleanup: one transaction per draft).
   */
  public function delete(int $draft): void {
    $this->database->delete('aincient_draft_version')->condition('draft', $draft)->execute();
    $this->database->delete('aincient_op')->condition('draft', $draft)->execute();
    $this->database->delete('aincient_draft_actor')->condition('draft', $draft)->execute();
    $this->database->delete('aincient_draft')->condition('id', $draft)->execute();
  }

  /**
   * Put a "deleted" system batch in the pool for the active draft of each
   * named document (0624, plans/shared-drafts.md m3-4): processing ends the
   * draft and rejects what is left (S7). No page lock needed: the pool is
   * the truth, and a run already holding the lock at most commits one more
   * version before this batch ends the draft (the edge 0624 accepts).
   *
   * @param string|null $variant
   *   One variant, or NULL for all of them.
   *
   * @return list<\Drupal\aincient_core\WorkingCopy\WorkingCopyTarget>
   *   The documents that got a batch.
   */
  public function queueDeleted(string $kind, string $name, ?string $variant): array {
    $drafts = $this->database->query(
      self::ROW . ' WHERE t.[kind] = :kind AND t.[name] = :name AND d.[state] = :active' . ($variant === NULL ? '' : ' AND t.[variant] = :variant'),
      [':kind' => $kind, ':name' => $name, ':active' => 'active'] + ($variant === NULL ? [] : [':variant' => $variant]),
    )->fetchAll(FetchAs::Associative);
    $targets = [];
    foreach ($drafts as $draft) {
      try {
        $this->database->insert('aincient_op')->fields([
          'draft' => (int) $draft['id'],
          'kind' => DraftKind::DELETED,
          // A draft ends once: its id is a unique seq for the system channel.
          'channel' => DraftKind::SYSTEM_CHANNEL,
          'seq' => (int) $draft['id'],
          'hash' => '',
          'base_version' => (int) $draft['version'],
          'changes' => '[]',
          'state' => 'queued',
          'received' => $this->time->getRequestTime(),
        ])->execute();
      }
      catch (IntegrityConstraintViolationException) {
        // Already queued by an earlier delete of the same draft.
      }
      $targets[] = $this->target($draft);
    }
    return $targets;
  }

  private function insertVersion(int $draft, int $version, array $document): void {
    $this->database->insert('aincient_draft_version')->fields([
      'draft' => $draft,
      'version' => $version,
      'document' => json_encode($document, JSON_THROW_ON_ERROR),
      'created' => $this->time->getRequestTime(),
    ])->execute();
  }

}
