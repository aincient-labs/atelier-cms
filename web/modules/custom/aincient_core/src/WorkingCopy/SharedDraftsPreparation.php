<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\State\StateInterface;

/**
 * Makes what older releases wrote readable for shared drafts (0639, 0656).
 *
 * A step of every install and upgrade, after the updates and the config import
 * (docker/converge.sh). It runs each time: a site may have been on an older
 * release in between.
 */
final class SharedDraftsPreparation {

  public const KEY = 'aincient.shared_drafts';

  public function __construct(
    private readonly StateInterface $state,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Whether it ever succeeded here: people may have work in shared drafts.
   */
  public function done(): bool {
    return (bool) $this->state->get(self::KEY, FALSE);
  }

  /**
   * Calls hook_aincient_shared_drafts_prepare(), where the owner of a kind of
   * document does its part. A hook must be safe to run again, and throws when
   * its documents cannot be made ready.
   */
  public function prepare(): void {
    $this->moduleHandler->invokeAll('aincient_shared_drafts_prepare');
    $this->state->set(self::KEY, TRUE);
  }

}
