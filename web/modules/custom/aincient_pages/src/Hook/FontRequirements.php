<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Hook;

use Drupal\aincient_pages\BrandRepository;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Says on the status report when a brand font is not on this site (0663).
 */
final class FontRequirements {

  use StringTranslationTrait;

  public function __construct(
    #[Autowire(service: 'aincient_pages.brand')]
    private readonly BrandRepository $brand,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $missing = array_filter($this->brand->fontStatus(), static fn (array $font): bool => in_array($font['state'], ['failed', 'missing'], TRUE));
    if ($missing === []) {
      return [
        'aincient_pages_fonts' => [
          'title' => $this->t('Atelier brand fonts'),
          'value' => $this->t('Every brand font is on this site'),
          'severity' => RequirementSeverity::OK,
        ],
      ];
    }
    return [
      'aincient_pages_fonts' => [
        'title' => $this->t('Atelier brand fonts'),
        'value' => $this->formatPlural(count($missing), '1 brand font is missing', '@count brand fonts are missing'),
        'description' => [
          '#theme' => 'item_list',
          '#items' => [
            ...array_map(static fn (array $font): string => $font['reason'] ?: $font['name'], array_values($missing)),
            $this->t('Visitors see another font meanwhile. Atelier tries again by itself; to try now, use Settings in the console.'),
          ],
        ],
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

}
