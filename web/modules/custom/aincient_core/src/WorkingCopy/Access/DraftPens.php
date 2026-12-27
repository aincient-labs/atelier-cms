<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Access;

use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Component\Datetime\TimeInterface;

/**
 * Who is writing in a shared draft, and whether anybody else may (0658).
 *
 * An actor is an account as a person, or as its agent: two of them for each
 * account, however many tabs or channels it has open.
 *
 * - The pen shows who is writing right now. It comes from the changes this
 *   server saved, never from what a client says it is doing. Several actors
 *   can have one.
 * - One actor's pen can be tied to it: everybody else only watches, until
 *   {@see self::TIE_SECONDS} after its last change, or until it is untied.
 *   A person ties it, for themselves or for their own agent.
 * - An actor can also choose to only watch.
 *
 * Whoever may not write is refused at the front door and again under the page
 * lock ({@see DraftGate}); tying takes that lock too. So while a pen is
 * tied nobody else can ever show one: a pen shown there anyway is a fault,
 * and is shown rather than hidden.
 */
final class DraftPens {

  /**
   * A tied pen comes loose this long after its holder's last change.
   */
  public const TIE_SECONDS = 300;

  /**
   * A change this recent means its author is writing now.
   */
  public const WRITING_SECONDS = 20;

  /**
   * Whoever looked at the draft this recently has it open; clients look at
   * least every ten seconds.
   */
  public const HERE_SECONDS = 30;

  /**
   * What a person can choose, {@see self::choose()}.
   */
  public const CHOICES = ['tie', 'untie', 'ask', 'unask', 'decline', 'watch', 'write'];

  /**
   * How often a client's looks are written down.
   */
  private const TOUCH_SECONDS = 8;

  /**
   * While a Record writes the page: already judged, {@see self::judged()}.
   */
  private bool $judged = FALSE;

  public function __construct(
    private readonly DraftStore $store,
    private readonly TimeInterface $time,
    private readonly DraftLogin $login,
    private readonly DraftPeople $people,
  ) {}

  /**
   * Why this actor may not write now, or NULL when it may. Not wrong, only not
   * now: what it wanted to write can be kept and sent later.
   *
   * Facts: `holder` ({name, agent, you} of the tied pen; NULL: it only watches),
   * `agent` (whether the refused one is an assistant).
   *
   * @param array $draft
   *   The draft's row.
   */
  public function refusal(array $draft, int $uid, string $kind): ?WorkingCopyRefusal {
    $holder = $this->holder($draft);
    if ($holder !== NULL && !self::same($holder, $uid, $kind)) {
      return $this->tied($holder, $uid, $kind);
    }
    if ($holder === NULL && $this->watches((int) $draft['id'], $uid, $kind)) {
      $person = $kind === DraftChannels::PERSON;
      return new WorkingCopyRefusal(WorkingCopyRefusal::WATCHING, $person ? 'You only watch right now.' : 'This assistant only watches right now. The person it works for can change that.', ['holder' => NULL, 'agent' => !$person]);
    }
    return NULL;
  }

  /**
   * Why an account may not save or publish the page itself, outside the
   * draft's own path, or NULL when it may: somebody else's pen is tied. The
   * holder's own other half is somebody else too, where the login tells them
   * apart.
   */
  public function saveRefusal(WorkingCopyTarget $target, int $uid): ?WorkingCopyRefusal {
    $draft = $this->judged ? NULL : $this->store->activeDraft($target);
    $holder = $draft === NULL ? NULL : $this->holder($draft);
    if ($holder === NULL) {
      return NULL;
    }
    $person = $this->login->isPerson();
    $kind = $person === NULL ? $holder['kind'] : ($person ? DraftChannels::PERSON : DraftChannels::MACHINE);
    return self::same($holder, $uid, $kind) ? NULL : $this->tied($holder, $uid, $kind);
  }

  /**
   * Untie the pen, whoever holds it: the document no longer takes changes.
   */
  public function loosen(WorkingCopyTarget $target): void {
    $draft = $this->store->activeDraft($target);
    if ($draft !== NULL && $this->holder($draft) !== NULL) {
      $this->untie((int) $draft['id']);
    }
  }

  /**
   * Run $write, which saves the page for a batch whose sender was judged
   * under the document's lock: the request it happens in may be anybody's.
   *
   * @template T
   *
   * @param callable(): T $write
   *   The write.
   *
   * @return T
   *   What it returns.
   */
  public function judged(callable $write): mixed {
    $before = $this->judged;
    $this->judged = TRUE;
    try {
      return $write();
    }
    finally {
      $this->judged = $before;
    }
  }

  /**
   * A change of this actor was saved: its tied pen stays tied for another
   * full while. Under the document's lock.
   */
  public function wrote(array $draft, int $uid, string $kind): void {
    $holder = $this->holder($draft);
    if ($holder !== NULL && self::same($holder, $uid, $kind)) {
      $this->update((int) $draft['id'], ['tied_until' => $this->now() + self::TIE_SECONDS]);
    }
  }

  /**
   * This actor has the draft open.
   */
  public function touch(int $draft, int $uid, string $kind): void {
    $now = $this->now();
    $this->store->connection()->query(
      'INSERT INTO {aincient_draft_actor} AS a ([draft], [uid], [kind], [seen]) VALUES (:draft, :uid, :kind, :now) ON CONFLICT ([draft], [uid], [kind]) DO UPDATE SET [seen] = EXCLUDED.[seen] WHERE a.[seen] < :old',
      [':draft' => $draft, ':uid' => $uid, ':kind' => $kind, ':now' => $now, ':old' => $now - self::TOUCH_SECONDS],
    );
  }

  /**
   * One choice of the person $uid, for themselves or for their own agent.
   *
   * @param string $do
   *   tie (again: for another full while) · untie · ask (the holder to let
   *   them write) · unask · decline (what others asked) · watch · write.
   * @param string $kind
   *   {@see DraftChannels::PERSON} for themselves, MACHINE for their agent.
   *
   * @return \Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal|null
   *   Why it cannot be, or NULL when it is done.
   */
  public function choose(WorkingCopyTarget $target, int $draftId, int $uid, string $do, string $kind): ?WorkingCopyRefusal {
    $transaction = $this->store->connection()->startTransaction();
    try {
      $this->store->lock($target);
      $draft = $this->store->draft($draftId);
      $refusal = match (TRUE) {
        $draft === NULL => new WorkingCopyRefusal(WorkingCopyRefusal::REOPEN, 'That draft no longer exists.'),
        $draft['state'] !== 'active' => $this->people->locked($draft),
        default => $this->apply($draft, $uid, $do, $kind),
      };
      $transaction->commitOrRelease();
      return $refusal;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  private function apply(array $draft, int $uid, string $do, string $kind): ?WorkingCopyRefusal {
    $id = (int) $draft['id'];
    $holder = $this->holder($draft);
    $mine = $holder !== NULL && $holder['uid'] === $uid;
    switch ($do) {
      case 'tie':
        if ($holder !== NULL && !$mine) {
          return $this->tied($holder, $uid, DraftChannels::PERSON);
        }
        $fields = ['tied_uid' => $uid, 'tied_kind' => $kind, 'tied_until' => $this->now() + self::TIE_SECONDS];
        if ($holder === NULL || $holder['kind'] !== $kind) {
          $fields['tied_version'] = (int) $draft['version'];
          $this->clearAsked($id);
        }
        $this->update($id, $fields);
        // Whoever holds the pen means to write.
        $this->set($id, $uid, $kind, 'watch', 0);
        return NULL;

      case 'untie':
        if ($mine) {
          $this->untie($id);
        }
        return NULL;

      case 'ask':
        if ($holder === NULL || $mine) {
          return NULL;
        }
        $this->set($id, $uid, DraftChannels::PERSON, 'asked', $this->now());
        return NULL;

      case 'unask':
        $this->set($id, $uid, DraftChannels::PERSON, 'asked', 0);
        return NULL;

      case 'decline':
        if ($mine) {
          $this->clearAsked($id);
        }
        return NULL;

      case 'watch':
        if ($mine && $holder['kind'] === $kind) {
          $this->untie($id);
        }
        $this->set($id, $uid, $kind, 'watch', 1);
        return NULL;

      case 'write':
        $this->set($id, $uid, $kind, 'watch', 0);
        return NULL;
    }
    throw new \InvalidArgumentException('Unknown choice: ' . $do);
  }

  /**
   * Everybody at the draft, as $uid sees it.
   *
   * @return array{tied: array{name: string, agent: bool, you: bool, left: int, writing: bool}|null, refusal: array{code: string, reason: string, facts?: array}|null, actors: list<array{key: string, name: string, picture: string|null, agent: bool, you: bool, here: bool, writing: bool, holds: bool, watch: bool, asks: bool, lately: bool, section: string|null}>}
   *   `left`: seconds until the pen comes loose, when nothing more is
   *   changed. `picture`: the person's photo, never on an assistant. `refusal`: why the caller may not write, or NULL. `lately`: changed
   *   something in the last five minutes. `section`: the id of the section last
   *   changed, NULL for the title, the order and the like. `you` is also set for the caller's own
   *   agent. The caller and their agent are always in it.
   */
  public function describe(array $draft, int $uid, string $kind): array {
    $id = (int) $draft['id'];
    $now = $this->now();
    $holder = $this->holder($draft);
    $blank = ['seen' => 0, 'watch' => 0, 'asked' => 0, 'last' => 0, 'version' => 0, 'section' => NULL];
    $actors = [$uid . '-person' => $blank, $uid . '-machine' => $blank];
    if ($holder !== NULL) {
      $actors[$holder['uid'] . '-' . $holder['kind']] = $blank;
    }
    foreach ($this->store->connection()->select('aincient_draft_actor', 'a')->fields('a')->condition('draft', $id)->execute() as $row) {
      $actors[$row->uid . '-' . $row->kind] = ['seen' => (int) $row->seen, 'watch' => (int) $row->watch, 'asked' => (int) $row->asked] + $blank;
    }
    foreach ($this->lastEdits($id, $now - DraftProgress::LIVE_SECONDS) as $key => $edit) {
      $actors[$key] = $edit + ($actors[$key] ?? $blank);
    }
    $out = $names = [];
    foreach ($actors as $key => $actor) {
      [$who, $as] = explode('-', $key);
      $holds = $holder !== NULL && self::same($holder, (int) $who, $as);
      $here = $actor['seen'] >= $now - self::HERE_SECONDS;
      $asks = $holder !== NULL && $actor['asked'] > 0;
      if ((int) $who !== $uid && !$holds && !$here && !$asks && $actor['last'] === 0) {
        continue;
      }
      $out[$key] = [
        'key' => $key,
        'name' => $names[$who] ??= $this->people->displayName((int) $who),
        'picture' => $as === DraftChannels::MACHINE ? NULL : $this->people->picture((int) $who),
        'agent' => $as === DraftChannels::MACHINE,
        'you' => (int) $who === $uid,
        'here' => $here,
        // Edits from before the pen was tied stop counting with it. One saved
        // since by anybody else would be a fault, and shows.
        'writing' => $actor['last'] > $now - self::WRITING_SECONDS && ($holder === NULL || $holds || $actor['version'] > (int) $draft['tied_version']),
        'holds' => $holds,
        'watch' => $actor['watch'] === 1,
        'asks' => $asks,
        'lately' => $actor['last'] > 0,
        'section' => $actor['section'],
      ];
    }
    // The same order for everybody, whoever looks: people keep their place.
    uksort($out, static fn(string $a, string $b): int => [(int) $a, str_ends_with($a, 'machine')] <=> [(int) $b, str_ends_with($b, 'machine')]);
    $tied = $holder === NULL ? NULL : $out[$holder['uid'] . '-' . $holder['kind']];
    return [
      'tied' => $tied === NULL ? NULL : array_intersect_key($tied, ['name' => 1, 'agent' => 1, 'you' => 1, 'writing' => 1]) + ['left' => $holder['until'] - $now],
      'refusal' => $this->refusal($draft, $uid, $kind)?->toArray(),
      'actors' => array_values($out),
    ];
  }

  /**
   * Each actor's last saved change since $since.
   *
   * @return array<string, array{last: int, version: int, section: string|null}>
   *   By actor, "<uid>-<kind>".
   */
  private function lastEdits(int $draft, int $since): array {
    $rows = $this->store->connection()->query(
      "SELECT DISTINCT ON (c.[uid], c.[kind]) c.[uid], c.[kind], o.[finished], o.[result_version], o.[changes] FROM {aincient_op} o INNER JOIN {aincient_channel} c ON c.[id] = o.[channel] WHERE o.[draft] = :draft AND o.[kind] IN (:edit[]) AND o.[state] = 'done' AND o.[outcome] <> 'rejected' AND o.[finished] > :since ORDER BY c.[uid], c.[kind], o.[result_version] DESC",
      [':draft' => $draft, ':edit[]' => DraftKind::WORK, ':since' => $since],
    );
    $out = [];
    foreach ($rows as $row) {
      // Read here, not in SQL: PostgreSQL throws on text it cannot hold.
      $changes = json_decode((string) $row->changes, TRUE);
      $last = is_array($changes) && $changes !== [] ? end($changes) : NULL;
      $section = is_array($last) && is_scalar($last['id'] ?? NULL) ? (string) $last['id'] : NULL;
      $out[$row->uid . '-' . $row->kind] = ['last' => (int) $row->finished, 'version' => (int) $row->result_version, 'section' => $section];
    }
    return $out;
  }

  /**
   * Whose pen is tied now, or NULL.
   *
   * @return array{uid: int, kind: string, until: int}|null
   */
  private function holder(array $draft): ?array {
    return $draft['state'] === 'active' && (int) $draft['tied_until'] > $this->now()
      ? ['uid' => (int) $draft['tied_uid'], 'kind' => (string) $draft['tied_kind'], 'until' => (int) $draft['tied_until']]
      : NULL;
  }

  private static function same(array $holder, int $uid, string $kind): bool {
    return $holder['uid'] === $uid && $holder['kind'] === $kind;
  }

  private function tied(array $holder, int $uid, string $kind): WorkingCopyRefusal {
    $agent = $holder['kind'] === DraftChannels::MACHINE;
    $you = $holder['uid'] === $uid;
    $name = $this->people->displayName($holder['uid']);
    $reason = match (TRUE) {
      $you && $kind === DraftChannels::PERSON => $agent ? 'Only your assistant can write right now.' : 'Only you can write right now.',
      default => sprintf($agent ? 'Only %s’s assistant can write right now.' : 'Only %s can write right now.', $name),
    };
    return new WorkingCopyRefusal(WorkingCopyRefusal::WATCHING, $reason, ['holder' => ['name' => $name, 'agent' => $agent, 'you' => $you], 'agent' => $kind === DraftChannels::MACHINE]);
  }

  private function watches(int $draft, int $uid, string $kind): bool {
    return (bool) $this->store->connection()->query('SELECT [watch] FROM {aincient_draft_actor} WHERE [draft] = :draft AND [uid] = :uid AND [kind] = :kind', [':draft' => $draft, ':uid' => $uid, ':kind' => $kind])->fetchField();
  }

  private function untie(int $draft): void {
    $this->update($draft, ['tied_until' => 0]);
    $this->clearAsked($draft);
  }

  private function clearAsked(int $draft): void {
    $this->store->connection()->update('aincient_draft_actor')->fields(['asked' => 0])->condition('draft', $draft)->condition('asked', 0, '>')->execute();
  }

  private function set(int $draft, int $uid, string $kind, string $field, int $value): void {
    // Not merge(): a look of the same actor may add the row at the same time.
    $this->store->connection()->query(
      "INSERT INTO {aincient_draft_actor} ([draft], [uid], [kind], [$field]) VALUES (:draft, :uid, :kind, :value) ON CONFLICT ([draft], [uid], [kind]) DO UPDATE SET [$field] = EXCLUDED.[$field]",
      [':draft' => $draft, ':uid' => $uid, ':kind' => $kind, ':value' => $value],
    );
  }

  private function update(int $draft, array $fields): void {
    $this->store->connection()->update('aincient_draft')->fields($fields)->condition('id', $draft)->execute();
  }

  private function now(): int {
    return $this->time->getCurrentTime();
  }

}
