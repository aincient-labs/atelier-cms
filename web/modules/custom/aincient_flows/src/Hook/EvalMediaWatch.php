<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Notes the media this PHP process creates while an agent eval runs.
 *
 * The eval deletes what its agent made. A person's upload, or another run's
 * picture, comes from another process and so never gets on the list. Outside
 * an eval nothing is noted.
 */
final class EvalMediaWatch {

  /** @var \Closure(int): void|null Told each new media id. */
  private static ?\Closure $told = NULL;

  /**
   * Tell $told each media item created from now on; NULL stops it.
   */
  public static function tell(?\Closure $told): void {
    self::$told = $told;
  }

  #[Hook('media_insert')]
  public function insert(EntityInterface $media): void {
    if (self::$told !== NULL) {
      (self::$told)((int) $media->id());
    }
  }

}
