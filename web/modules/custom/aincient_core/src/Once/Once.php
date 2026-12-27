<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Once;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Work that is done once, however often it is asked for (docs/requests.md).
 *
 * The browser gives the work a number. The work and the note of its answer are
 * one transaction: both are kept, or neither. Asked for again under the number,
 * the noted answer is given and nothing is done. A lock on the number lives as
 * long as the transaction, so a repeat that comes too early waits a moment, and
 * a process that died holds nobody up.
 *
 * Not for a chat turn, which is no transaction and has a record of its own.
 */
final class Once {

  public const TABLE = 'aincient_once';

  /**
   * How long an answer is kept, in seconds.
   */
  private const KEEP = 7 * 86400;

  /**
   * Looks at the lock, and the pause between two, in microseconds: 5 s.
   */
  private const LOOKS = 20;
  private const PAUSE = 250_000;

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * The table.
   */
  public static function schema(): array {
    return [
      'description' => 'The answers to work that is done once, by the number the browser gave it.',
      'fields' => [
        'uid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
        'number' => ['type' => 'varchar_ascii', 'length' => 36, 'not null' => TRUE],
        'fingerprint' => ['type' => 'varchar_ascii', 'length' => 64, 'not null' => TRUE, 'description' => 'What was asked for.'],
        'status' => ['type' => 'int', 'not null' => TRUE],
        'answer' => ['type' => 'text', 'size' => 'big', 'not null' => TRUE],
        'created' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
      ],
      'primary key' => ['uid', 'number'],
      'indexes' => ['created' => ['created']],
    ];
  }

  /**
   * Do the work, or give the answer it had. An answer of 400 or more, and an
   * exception, undo what was done, and are not noted.
   *
   * @param string|null $number
   *   NULL: one of a page from before 0.45.0. Done, and not noted.
   * @param callable(): Response $work
   *   The work.
   */
  public function run(int $uid, ?string $number, string $fingerprint, callable $work): Response {
    $transaction = $this->database->startTransaction();
    try {
      if ($number !== NULL) {
        for ($look = 1; !$this->lock($uid, $number); $look++) {
          if ($look >= self::LOOKS) {
            $transaction->rollBack();
            return new JsonResponse(['error' => 'This is still being done. Wait a moment.', 'code' => 'working'], 409);
          }
          usleep(self::PAUSE);
        }
        if ($done = $this->find($uid, $number)) {
          $transaction->rollBack();
          return hash_equals($done->fingerprint, $fingerprint)
            ? self::answer($done)
            : new JsonResponse(['error' => 'Something else was sent under this number. Load the page again.', 'code' => 'other_number'], 409);
        }
      }
      $response = $work();
      if ($response->getStatusCode() >= 400) {
        $transaction->rollBack();
        return $response;
      }
      if ($number !== NULL) {
        $this->database->insert(self::TABLE)->fields([
          'uid' => $uid,
          'number' => $number,
          'fingerprint' => $fingerprint,
          'status' => $response->getStatusCode(),
          'answer' => (string) $response->getContent(),
          'created' => $this->time->getCurrentTime(),
        ])->execute();
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $transaction->commitOrRelease();
    return $response;
  }

  /**
   * What became of a number: `unknown`, `working`, or its answer. It may still
   * be on its way when it is unknown.
   */
  public function ask(int $uid, string $number): Response {
    // First: it may end between the two looks.
    $working = $this->isHeld($uid, $number);
    if ($done = $this->find($uid, $number)) {
      return new JsonResponse(['state' => 'done', 'answer' => json_decode($done->answer, TRUE)]);
    }
    return new JsonResponse(['state' => $working ? 'working' : 'unknown']);
  }

  /**
   * Forget old answers. Cron may come between new code and its update.
   */
  public function cleanUp(): void {
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      return;
    }
    $this->database->delete(self::TABLE)->condition('created', $this->time->getCurrentTime() - self::KEEP, '<')->execute();
  }

  private function find(int $uid, string $number): ?object {
    return $this->database->query('SELECT * FROM {' . self::TABLE . '} WHERE [uid] = :uid AND [number] = :number', [':uid' => $uid, ':number' => $number])->fetchObject() ?: NULL;
  }

  private static function answer(object $done): Response {
    return JsonResponse::fromJsonString($done->answer, (int) $done->status);
  }

  private function lock(int $uid, string $number): bool {
    return (bool) $this->database->query('SELECT CASE WHEN pg_try_advisory_xact_lock(hashtextextended(:name, 0)) THEN 1 ELSE 0 END', [':name' => $this->name($uid, $number)])->fetchField();
  }

  private function isHeld(int $uid, string $number): bool {
    return (bool) $this->database->query("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND objsubid = 1 AND granted
      AND database = (SELECT oid FROM pg_database WHERE datname = current_database())
      AND ((CAST(classid AS bigint) << 32) | CAST(objid AS bigint)) = hashtextextended(:name, 0)", [':name' => $this->name($uid, $number)])->fetchField();
  }

  /**
   * With the site's table prefix: sites may share a database.
   */
  private function name(int $uid, string $number): string {
    return $this->database->getPrefix() . 'aincient_core.once:' . $uid . ':' . $number;
  }

}
