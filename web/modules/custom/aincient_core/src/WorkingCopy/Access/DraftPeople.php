<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Access;

use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\user\UserDataInterface;

/**
 * What people are told about the accounts in a shared draft. The engine knows
 * them as numbers only.
 */
final class DraftPeople {

  /**
   * Where the console keeps the name a person chose (user.data).
   */
  public const NAME_MODULE = 'aincient_chat';
  public const NAME_KEY = 'display_name';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly ?UserDataInterface $userData = NULL,
    private readonly ?FileUrlGeneratorInterface $fileUrls = NULL,
  ) {}

  /**
   * What the others call an account: the name its person chose in the console,
   * else the account's display name; "someone" when it is gone.
   */
  public function displayName(int $uid): string {
    return $this->nameOf($uid) ?? 'someone';
  }

  /**
   * The same name, or NULL when the account is gone.
   */
  public function nameOf(int $uid): ?string {
    $account = $uid > 0 ? $this->entityTypeManager->getStorage('user')->load($uid) : NULL;
    if (!$account instanceof AccountInterface) {
      return NULL;
    }
    $chosen = $this->userData?->get(self::NAME_MODULE, $uid, self::NAME_KEY);
    return is_string($chosen) && trim($chosen) !== '' ? trim($chosen) : (string) $account->getDisplayName();
  }

  /**
   * One who took part, for $me: "You", "Ben", "Your assistant" or "Ben’s
   * assistant".
   *
   * @param array{sender: int, machine: bool} $who
   *   {@see \Drupal\aincient_core\WorkingCopy\Engine\DraftStore::participant()}.
   */
  public function nameFor(array $who, int $me): string {
    if ($who['sender'] === $me) {
      return $who['machine'] ? 'Your assistant' : 'You';
    }
    $name = $this->nameOf($who['sender']);
    if ($name === NULL) {
      return $who['machine'] ? 'The assistant of a deleted account' : 'a deleted account';
    }
    return $who['machine'] ? $name . '’s assistant' : $name;
  }

  /**
   * Who took part in a version besides the account that saved it: "Ben, Carla
   * and the assistant" ("" when nobody did). Names are looked up now, never
   * stored, so a deleted account leaves none behind (0650).
   *
   * @param list<array{sender: int, machine: bool}> $tookPart
   *   {@see \Drupal\aincient_core\WorkingCopy\Engine\DraftStore::tookPart()}.
   */
  public function others(array $tookPart, int $savedBy): string {
    $people = $agents = [];
    foreach ($tookPart as ['sender' => $uid, 'machine' => $machine]) {
      if ($uid === $savedBy) {
        if ($machine) {
          $agents[$uid] = 'the assistant';
        }
        continue;
      }
      $name = $this->nameOf($uid);
      if ($machine) {
        $agents[$uid] = $name === NULL ? 'the assistant of a deleted account' : $name . '’s assistant';
      }
      else {
        $people[$uid] = $name ?? 'a deleted account';
      }
    }
    $names = [...array_values($people), ...array_values($agents)];
    $last = array_pop($names);
    return $names === [] ? (string) $last : implode(', ', $names) . ' and ' . $last;
  }

  /**
   * The URL of an account's profile photo, small where the site has the
   * "thumbnail" image style; NULL without a photo.
   */
  public function picture(int $uid): ?string {
    $account = $uid > 0 ? $this->entityTypeManager->getStorage('user')->load($uid) : NULL;
    if ($this->fileUrls === NULL || !$account instanceof FieldableEntityInterface || !$account->hasField('user_picture')) {
      return NULL;
    }
    $file = $account->get('user_picture')->entity;
    if (!$file instanceof FileInterface) {
      return NULL;
    }
    $uri = (string) $file->getFileUri();
    $style = $this->entityTypeManager->hasDefinition('image_style') ? $this->entityTypeManager->getStorage('image_style')->load('thumbnail') : NULL;
    return $style === NULL ? $this->fileUrls->generateString($uri) : $this->fileUrls->transformRelative($style->buildUrl($uri));
  }

  /**
   * Why a draft takes no changes any more: "Locked by <name>, <time>", plus the
   * reason when one was given (0627); one no person locked (the document was
   * deleted, it ended idle) says "Ended <time>: <why>".
   *
   * Facts: `by` (NULL: no person), `at` (seconds), `why` ("" without one).
   */
  public function locked(array $draft): WorkingCopyRefusal {
    $at = (int) ($draft['locked_at'] ?? 0);
    $when = $this->dateFormatter->format($at, 'custom', 'j M Y, H:i');
    $why = trim((string) ($draft['lock_reason'] ?? ''));
    $by = (int) ($draft['locked_by'] ?? 0);
    $name = $by > 0 ? $this->displayName($by) : NULL;
    $head = $name === NULL ? sprintf('Ended %s', $when) : sprintf('Locked by %s, %s', $name, $when);
    return new WorkingCopyRefusal(WorkingCopyRefusal::LOCKED, $head . ($why === '' ? '.' : ': ' . $why), ['by' => $name, 'at' => $at, 'why' => $why]);
  }

}
