<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\RevisionLogInterface;

/**
 * Who took part in a page version, as `field_revision_coauthors` keeps it
 * (0650): account ids, never names.
 *
 * `{actor: "person", id: "<uid>"}` or `{actor: "agent", id: "<type>", for:
 * "<uid>"}`, an agent working for that account. Written with `at`, the date of
 * the version: Drupal copies field values into the next version when something
 * else saves the page, and those people had no part in that one.
 */
final class VersionAuthors {

  public const FIELD = 'field_revision_coauthors';

  /**
   * The entries for those who took part.
   *
   * @param list<array{sender: int, machine: bool, type: string}> $tookPart
   *   {@see \Drupal\aincient_core\WorkingCopy\Engine\DraftStore::tookPart()}.
   *
   * @return list<array{actor: string, id: string, for?: string}>|null
   *   NULL for nobody.
   */
  public static function entries(array $tookPart): ?array {
    $entries = [];
    foreach ($tookPart as $one) {
      $entry = $one['machine']
        ? ['actor' => 'agent', 'id' => $one['type'] !== '' ? $one['type'] : 'agent', 'for' => (string) $one['sender']]
        : ['actor' => 'person', 'id' => (string) $one['sender']];
      $entries[implode('-', $entry)] = $entry;
    }
    return array_values($entries) ?: NULL;
  }

  /**
   * Whether an entry says which account took part. One a browser reports (the
   * studio, an agent by name) does not.
   */
  public static function namesAccount(array $entry): bool {
    return match ($entry['actor'] ?? NULL) {
      'person' => TRUE,
      'agent' => isset($entry['for']),
      default => FALSE,
    };
  }

  /**
   * Who took part in this very version.
   *
   * @return list<array{sender: int, machine: bool, type: string}>
   */
  public static function of(ContentEntityInterface $version): array {
    if (!$version instanceof RevisionLogInterface || !$version->hasField(self::FIELD)) {
      return [];
    }
    $at = (string) $version->getRevisionCreationTime();
    $out = [];
    foreach ($version->getUntranslated()->get(self::FIELD) as $item) {
      $entry = json_decode((string) $item->value, TRUE);
      if (!is_array($entry) || !self::namesAccount($entry) || ($entry['at'] ?? NULL) !== $at) {
        continue;
      }
      $machine = $entry['actor'] === 'agent';
      $out[] = ['sender' => (int) ($machine ? $entry['for'] : $entry['id']), 'machine' => $machine, 'type' => $machine ? (string) $entry['id'] : ''];
    }
    return $out;
  }

}
