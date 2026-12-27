<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Access;

use Drupal\aincient_core\WorkingCopy\Engine\DraftChannels;
use Drupal\aincient_core\WorkingCopy\Engine\DraftKind;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * What a person is told before they join a page's draft (0626): who works on
 * it, whether they are at it now, and what is not saved as a version yet.
 *
 * Reads only: it opens no draft, takes no lock and processes nothing.
 */
final class DraftProgress {

  /**
   * An edit this recent means somebody is working on the draft now.
   */
  public const LIVE_SECONDS = 300;

  /**
   * How many people are named to ask when the account may not start a new
   * draft, and how many locked drafts are looked into.
   */
  private const NAMED = 5;
  private const LOCKED = 20;

  public function __construct(
    private readonly DraftStore $store,
    private readonly DraftGrants $grants,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly DraftPeople $people,
  ) {}

  /**
   * @return array{active: array{draft: int, people: list<array{name: string, agent: bool, you: bool, last: int, live: bool}>, unrecorded: bool}|null, locked: int, ask: bool, may_start_new: bool, owners: list<string>}
   *   `locked` counts the locked drafts that still hold unrecorded work.
   *   `ask`: whether there is anything to decide, that is, somebody else has
   *   unrecorded work in the draft or is working on it now. `owners`: who may
   *   start a new draft, when this account may not.
   */
  public function of(WorkingCopyTarget $target, AccountInterface $account, string $channelKind): array {
    $draft = $this->store->activeDraft($target);
    $active = NULL;
    $ask = FALSE;
    if ($draft !== NULL) {
      $unrecorded = $this->store->unrecorded($draft);
      $people = $this->people($draft, $unrecorded, (int) $account->id());
      $active = ['draft' => (int) $draft['id'], 'people' => $people, 'unrecorded' => $unrecorded];
      $ask = array_filter($people, static fn(array $person): bool => !$person['you']) !== [];
    }
    $may = $this->grants->mayStartNew($account, $channelKind);
    return [
      'active' => $active,
      'locked' => count($this->locked($target)),
      'ask' => $ask,
      'may_start_new' => $may,
      // For a person to ask; a machine's login learns no names from it.
      'owners' => $ask && !$may && $channelKind === DraftChannels::PERSON ? $this->owners() : [],
    ];
  }

  /**
   * Whose edits the draft holds: since its last Record while it has anything
   * unrecorded, and anybody's of the last minutes.
   */
  private function people(array $draft, bool $unrecorded, int $me): array {
    $now = $this->time->getRequestTime();
    $database = $this->store->connection();
    $after = (int) $draft['recorded_version'];
    $rows = $database->query(
      "SELECT c.[uid], c.[kind], MAX(o.[received]) AS last FROM {aincient_op} o INNER JOIN {aincient_channel} c ON c.[id] = o.[channel] WHERE o.[draft] = :draft AND o.[kind] IN (:edit[]) AND o.[outcome] <> 'rejected' AND (o.[received] > :live OR (:unrecorded = 1 AND o.[result_version] > :after)) GROUP BY c.[uid], c.[kind] ORDER BY last DESC",
      [':draft' => (int) $draft['id'], ':edit[]' => DraftKind::WORK, ':live' => $now - self::LIVE_SECONDS, ':unrecorded' => (int) $unrecorded, ':after' => $after],
    )->fetchAll();
    $people = array_map(fn(object $row): array => [
      'name' => $this->people->displayName((int) $row->uid),
      'agent' => $row->kind === DraftChannels::MACHINE,
      'you' => (int) $row->uid === $me,
      'last' => (int) $row->last,
      'live' => (int) $row->last > $now - self::LIVE_SECONDS,
    ], $rows);
    if ($people === [] && $unrecorded) {
      // Nobody left to name (a draft from before edits were kept): whoever
      // started it.
      $by = (int) $draft['created_by'];
      $people[] = ['name' => $this->people->displayName($by), 'agent' => FALSE, 'you' => $by === $me, 'last' => (int) $draft['changed'], 'live' => FALSE];
    }
    return $people;
  }

  /**
   * The page's locked drafts that hold work never recorded, newest first.
   *
   * @return list<array>
   *   Draft rows.
   */
  public function locked(WorkingCopyTarget $target): array {
    $ids = $this->store->lockedDrafts($target);
    rsort($ids);
    $found = [];
    foreach ($ids as $id) {
      $draft = $this->lockedOne($target, $id);
      if ($draft !== NULL) {
        $found[] = $draft;
        if (count($found) === self::LOCKED) {
          break;
        }
      }
    }
    return $found;
  }

  /**
   * One locked draft of the page, when it holds work never recorded.
   */
  public function lockedOne(WorkingCopyTarget $target, int $id): ?array {
    $draft = $this->store->draft($id);
    return $draft !== NULL && $draft['state'] === 'locked' && $this->store->isOf($draft, $target) && $this->store->unrecorded($draft) ? $draft : NULL;
  }

  /**
   * People who may start a new draft, by name.
   *
   * @return list<string>
   */
  private function owners(): array {
    $roles = array_keys(array_filter(
      $this->entityTypeManager->getStorage('user_role')->loadMultiple(),
      static fn($role): bool => $role->id() !== AccountInterface::AUTHENTICATED_ROLE && $role->hasPermission(DraftGrants::START_NEW),
    ));
    if ($roles === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('user');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('status', 1)->condition('roles', $roles, 'IN')->sort('access', 'DESC')->range(0, self::NAMED)->execute();
    return array_values(array_map(static fn($user): string => (string) $user->getDisplayName(), $storage->loadMultiple($ids)));
  }

}
