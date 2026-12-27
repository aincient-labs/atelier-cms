<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Hook;

use Drupal\aincient_pages\MediaRepository;
use Drupal\Core\Hook\Attribute\Hook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Tells the console which pictures the library takes.
 */
final class UploadLimitsHook {

  public function __construct(
    #[Autowire(service: 'aincient_pages.media')]
    private readonly MediaRepository $media,
  ) {}

  #[Hook('aincient_console_settings_alter')]
  public function settings(array &$settings): void {
    $settings['uploads']['picture'] = $this->media->uploadLimits();
  }

}
