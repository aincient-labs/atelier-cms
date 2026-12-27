<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * The tunable part of shared drafts (0624, 0627): intake limits and
 * cleanup.
 *
 * Read from config `aincient_core.shared_drafts` when the site has it (the
 * settings form {@see \Drupal\aincient_core\Form\SharedDraftsForm} writes
 * it; it is owner config, fenced from converge's import by config_ignore);
 * otherwise the defaults below. A configured limit never goes past the
 * engine's ceiling: policy only narrows.
 */
final class DraftPolicy {

  public const CONFIG = 'aincient_core.shared_drafts';

  /**
   * Engine ceilings, not tunable.
   */
  public const CEILING_CHANGES = 1000;

  public const CEILING_CHANGE_BYTES = 1048576;

  public const CEILING_PER_MINUTE = 600;

  public const CEILING_CHANNELS_PER_HOUR = 600;

  /**
   * Defaults (0624).
   */
  public const DEFAULT_CHANGES = 200;

  /**
   * An article's whole text travels as one change.
   */
  public const DEFAULT_CHANGE_BYTES = 524288;

  public const DEFAULT_PER_MINUTE = 60;

  /**
   * Channels one account may open an hour (0629).
   */
  public const DEFAULT_CHANNELS_PER_HOUR = 30;

  /**
   * Cleanup defaults (0627): locked drafts go after 30 days; an idle active
   * draft is kept, or when that is off ends after 7 idle days.
   */
  public const DEFAULT_RETENTION_DAYS = 30;

  public const DEFAULT_IDLE_DAYS = 7;

  /**
   * The longest retention or idle limit a site can set, in days.
   */
  public const CEILING_DAYS = 3650;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * The most changes one batch may carry.
   */
  public function maxChanges(): int {
    return $this->limit('limits.changes', self::DEFAULT_CHANGES, self::CEILING_CHANGES);
  }

  /**
   * The most bytes one change may take, as JSON.
   */
  public function maxChangeBytes(): int {
    return $this->limit('limits.change_bytes', self::DEFAULT_CHANGE_BYTES, self::CEILING_CHANGE_BYTES);
  }

  /**
   * The most batches one channel may send a minute.
   */
  public function perMinute(): int {
    return $this->limit('limits.per_minute', self::DEFAULT_PER_MINUTE, self::CEILING_PER_MINUTE);
  }

  /**
   * The most channels one account may open an hour (0629): stops a runaway
   * loop, never a person opening tabs.
   */
  public function channelsPerHour(): int {
    return $this->limit('limits.channels_per_hour', self::DEFAULT_CHANNELS_PER_HOUR, self::CEILING_CHANNELS_PER_HOUR);
  }

  /**
   * Days a locked draft is kept before cron deletes it, or NULL when locked
   * drafts are never deleted (retention turned off, 0627).
   */
  public function retentionDays(): ?int {
    if ($this->flag('cleanup.delete_locked', TRUE) === FALSE) {
      return NULL;
    }
    return $this->limit('cleanup.retention_days', self::DEFAULT_RETENTION_DAYS, self::CEILING_DAYS);
  }

  /**
   * Whether each document's latest locked draft is kept (default on), while
   * the document exists (0631).
   */
  public function keepLatestLocked(): bool {
    return $this->flag('cleanup.keep_latest_locked', TRUE);
  }

  /**
   * Whether an idle active draft is kept however long it rests (default on).
   */
  public function keepIdleActive(): bool {
    return $this->flag('cleanup.keep_idle_active', TRUE);
  }

  /**
   * Days without changes after which an active draft with nothing
   * unrecorded ends, when {@see keepIdleActive()} is off.
   */
  public function idleDays(): int {
    return $this->limit('cleanup.idle_days', self::DEFAULT_IDLE_DAYS, self::CEILING_DAYS);
  }

  private function limit(string $key, int $default, int $ceiling): int {
    $value = $this->configFactory->get(self::CONFIG)->get($key);
    $value = is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    return min($value, $ceiling);
  }

  private function flag(string $key, bool $default): bool {
    $value = $this->configFactory->get(self::CONFIG)->get($key);
    return $value === NULL ? $default : (bool) $value;
  }

}
