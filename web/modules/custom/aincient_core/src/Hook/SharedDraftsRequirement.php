<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Hook;

use Drupal\aincient_core\WorkingCopy\Engine\DraftHealth;
use Drupal\aincient_core\WorkingCopy\SharedDraftsPreparation;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The status report says how shared drafts are doing (0668).
 */
final class SharedDraftsRequirement {

  use StringTranslationTrait;

  public function __construct(
    #[Autowire(service: 'aincient_core.shared_drafts_preparation')]
    private readonly SharedDraftsPreparation $preparation,
    #[Autowire(service: 'aincient_core.drafts.health')]
    private readonly DraftHealth $health,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    ['waiting' => $waiting, 'failed' => $failed, 'cleanup' => $cleanup] = $this->health->check();
    $where = static fn(array $found): string => implode(', ', array_map(static fn($document): string => $document->label(), $found['documents']));
    $problems = [];
    if (!$this->preparation->done()) {
      $problems[] = $this->t('Pages written by an older release may open at an earlier version. Run "drush aincient:prepare-shared-drafts".');
    }
    if ($waiting['changes'] > 0) {
      $problems[] = $this->formatPlural($waiting['changes'], '1 change has waited for more than 10 minutes (@where). Run cron; if it stays, look in the log.', '@count changes have waited for more than 10 minutes (@where). Run cron; if they stay, look in the log.', ['@where' => $where($waiting)]);
    }
    if ($failed['changes'] > 0) {
      $problems[] = $this->formatPlural($failed['changes'], '1 change of the last 7 days was lost to an internal error (@where). Whoever made it was told. The log has the cause.', '@count changes of the last 7 days were lost to an internal error (@where). Whoever made them was told. The log has the cause.', ['@where' => $where($failed)]);
    }
    if ($cleanup !== NULL) {
      $problems[] = $this->t('The cleanup of old drafts has failed since @date. The log has the cause.', ['@date' => $this->dateFormatter->format($cleanup, 'short')]);
    }
    return [
      'aincient_core_shared_drafts' => [
        'title' => $this->t('Edits in shared drafts'),
        'value' => $problems === [] ? $this->t('Working') : $this->t('Something is wrong'),
        'severity' => $problems === [] ? RequirementSeverity::OK : RequirementSeverity::Warning,
      ] + ($problems === [] ? [] : ['description' => ['#theme' => 'item_list', '#items' => $problems]]),
    ];
  }

}
