<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Records and restores brand revisions.
 *
 * snapshot() is called from the config-save subscriber on every brand save, so
 * the history captures every write path (the no-AI form, the brand studio Publish endpoint,
 * the BrandRepository, config import) without instrumenting each writer.
 * restore() writes a past snapshot back to config — which itself fires another
 * save, so a restore is just another point in the history.
 */
final class BrandRevisioner {

  /**
   * Keep at most this many revisions; the oldest are pruned on each snapshot.
   */
  public const MAX_REVISIONS = 50;

  public const ENTITY_TYPE = 'aincient_brand_revision';

  /**
   * What a snapshot holds beside the design config's own keys.
   */
  private const IDENTITY = 'identity';

  private const LAYOUT = 'layout';

  /**
   * The brand's part of the identity config; the rest are site settings.
   */
  private const IDENTITY_KEYS = ['guidelines', 'logo', 'logo_dark', 'favicon', 'footer_note'];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * The last snapshot of a Publish still going on; NULL outside one.
   *
   * @var array{data?: array, summary?: string}|null
   */
  private ?array $publishing = NULL;

  private function storage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage(self::ENTITY_TYPE);
  }

  /**
   * Record a snapshot of the brand config as it now stands.
   *
   * Dedupes: if the data is byte-identical to the most recent revision, nothing
   * is written. Prunes to MAX_REVISIONS afterwards.
   */
  public function snapshot(array $data, string $summary): void {
    if ($this->publishing !== NULL) {
      $this->publishing = ['data' => $data, 'summary' => $summary];
      return;
    }
    $json = $this->whole($data);
    $latest = $this->latest();
    if ($latest && $latest->get('data')->value === $json) {
      return;
    }
    $this->add($json, $summary);
  }

  /**
   * One entry for a Publish of several people's work, whatever it saves: also
   * when only the identity changed.
   *
   * @param list<array{sender: int, machine: bool, type: string}> $tookPart
   *   Account ids, never names (0650).
   * @param string $also
   *   What changed beside the design.
   * @param callable(): void $write
   *   Saves the brand.
   */
  public function publishing(array $tookPart, string $also, callable $write): void {
    $this->publishing = [];
    try {
      $write();
      $design = $this->publishing;
    }
    finally {
      $this->publishing = NULL;
    }
    $data = $design['data'] ?? $this->configFactory->get(BrandRepository::CONFIG)->getRawData();
    $this->add($this->whole($data), implode(', ', array_filter([$design['summary'] ?? '', $also])), $tookPart);
  }

  /**
   * The snapshot of $design with the identity and the logo's place as they are
   * now (0675). Entries from before 0.45.0 hold the design alone.
   */
  private function whole(array $design): string {
    return json_encode($design + [
      self::IDENTITY => array_intersect_key($this->configFactory->get(SiteIdentity::CONFIG)->getRawData(), array_flip(self::IDENTITY_KEYS)),
      self::LAYOUT => self::logo($this->configFactory->get(ChromeRepository::CONFIG)->getRawData()),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

  /**
   * The part of the header's and footer's settings that is the brand's.
   */
  private static function logo(array $chrome): array {
    return array_map(
      static fn(array $settings): array => array_filter($settings, static fn(string $key): bool => str_starts_with($key, 'logo_'), ARRAY_FILTER_USE_KEY),
      array_filter(array_intersect_key($chrome, ['header' => 1, 'footer' => 1]), is_array(...)),
    );
  }

  /**
   * What a snapshot holds; NULL for the parts it does not.
   *
   * @return array{design: array, identity: array|null, layout: array|null}|null
   */
  public function read(int $id): ?array {
    $revision = $this->storage()->load($id);
    $data = $revision === NULL ? NULL : json_decode((string) $revision->get('data')->value, TRUE);
    if (!is_array($data)) {
      return NULL;
    }
    // A snapshot from before 0663 still carries the removed delivery setting.
    $design = array_diff_key($data, [self::IDENTITY => 1, self::LAYOUT => 1, 'font_delivery' => 1]);
    return ['design' => $design, 'identity' => $data[self::IDENTITY] ?? NULL, 'layout' => $data[self::LAYOUT] ?? NULL];
  }

  private function add(string $json, string $summary, array $tookPart = []): void {
    $this->storage()->create([
      'uid' => $this->currentUser->id(),
      'summary' => mb_substr($summary, 0, 512),
      'data' => $json,
      'took_part' => $tookPart === [] ? NULL : json_encode($tookPart),
    ])->save();
    $this->prune();
  }

  /**
   * The most recent revision, or NULL.
   */
  public function latest(): ?ContentEntityInterface {
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    /** @var \Drupal\Core\Entity\ContentEntityInterface|null $entity */
    $entity = $ids ? $this->storage()->load((int) reset($ids)) : NULL;
    return $entity;
  }

  /**
   * Recent revisions, newest first.
   *
   * @return \Drupal\aincient_pages\Entity\BrandRevision[]
   *   The loaded revision entities.
   */
  public function recent(int $limit = self::MAX_REVISIONS): array {
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->sort('id', 'DESC')
      ->range(0, $limit)
      ->execute();
    return $ids ? array_values($this->storage()->loadMultiple($ids)) : [];
  }

  /**
   * Restore the brand to the snapshot with the given id, live at once.
   *
   * Writes the stored snapshot back to config verbatim; the resulting save is
   * itself snapshotted by the subscriber, so the restore appears in history and
   * remains reversible.
   *
   * @return bool
   *   TRUE if the revision was found and restored.
   */
  public function restore(int $id): bool {
    $found = $this->read($id);
    if ($found === NULL) {
      return FALSE;
    }
    // One entry for all of it, whatever it saves.
    $this->publishing([], 'an earlier brand restored', function () use ($found): void {
      if ($found['identity'] !== NULL) {
        $identity = $this->configFactory->getEditable(SiteIdentity::CONFIG);
        $identity->setData($found['identity'] + array_diff_key($identity->getRawData(), array_flip(self::IDENTITY_KEYS)))->save();
      }
      if ($found['layout'] !== NULL) {
        $chrome = $this->configFactory->getEditable(ChromeRepository::CONFIG);
        $chrome->setData(array_replace_recursive($chrome->getRawData(), $found['layout']))->save();
      }
      $this->configFactory->getEditable(BrandRepository::CONFIG)->setData($found['design'])->save();
    });
    return TRUE;
  }

  /**
   * Delete revisions beyond MAX_REVISIONS, keeping the newest.
   */
  private function prune(): void {
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->sort('id', 'DESC')
      ->range(self::MAX_REVISIONS, 1000000)
      ->execute();
    if ($ids) {
      $this->storage()->delete($this->storage()->loadMultiple($ids));
    }
  }

}
