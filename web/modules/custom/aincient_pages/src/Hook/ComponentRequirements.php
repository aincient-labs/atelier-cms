<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Hook;

use Drupal\aincient_pages\Theme\TolerantComponentManager;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Theme\ComponentPluginManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Says on the status report which components are left out, and why.
 */
final class ComponentRequirements {

  use StringTranslationTrait;

  public function __construct(
    #[Autowire(service: 'plugin.manager.sdc')]
    private readonly ComponentPluginManager $components,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $leftOut = $this->components instanceof TolerantComponentManager ? $this->components->leftOut() : [];
    if ($leftOut === []) {
      return [];
    }
    return [
      'aincient_pages_components' => [
        'title' => $this->t('Atelier components'),
        'value' => $this->formatPlural(count($leftOut), '1 component is left out', '@count components are left out'),
        'description' => [
          '#theme' => 'item_list',
          '#items' => [
            ...array_map(static fn(string $id, string $why): string => "$id: $why", array_keys($leftOut), $leftOut),
            $this->t('Sections that use such a component are not shown to visitors, but they stay on their pages; where it only replaces another one, that one is shown. It comes back when the pack is repaired and the caches are cleared.'),
          ],
        ],
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

}
