<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Hook;

use Drupal\aincient_core\Once\Once;
use Drupal\Core\Hook\Attribute\Hook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Forgets the old answers to work that is done once.
 */
final class OnceCron {

  public function __construct(
    #[Autowire(service: 'aincient_core.once')]
    private readonly Once $once,
  ) {}

  #[Hook('cron')]
  public function cron(): void {
    $this->once->cleanUp();
  }

}
