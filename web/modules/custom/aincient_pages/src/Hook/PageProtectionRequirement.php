<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Hook;

use Drupal\aincient_pages\PageNodeStorage;
use Drupal\aincient_pages\WorkingCopy\PageSaveGuard;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Says so when another module's node storage took the place of ours (0664):
 * pages are then saved without their row being held first.
 */
final class PageProtectionRequirement {

  use StringTranslationTrait;

  public function __construct(
    #[Autowire(service: 'aincient_pages.save_guard')]
    private readonly PageSaveGuard $guard,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $class = (string) $this->entityTypeManager->getDefinition('node')->getStorageClass();
    if (!$this->guard->active() || is_a($class, PageNodeStorage::class, TRUE)) {
      return [];
    }
    return [
      'aincient_pages_save_guard' => [
        'title' => $this->t('Shared drafts'),
        'value' => $this->t('Pages are not fully protected'),
        'description' => $this->t('Another module replaced how pages are stored (@class). When two people save the same page at the same moment, a save can fail, and an old version whose text is still live can be deleted. Remove the module that does this, or tell its maintainer.', ['@class' => $class]),
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

}
