<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Hook;

use Drupal\aincient_core\WorkingCopy\Engine\DraftCleanup;
use Drupal\aincient_core\WorkingCopy\Engine\DraftProcessor;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\Core\Hook\Attribute\Hook;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Cron finishes what no request did (S10, plans/shared-drafts.md m2-3): a
 * batch stored by a push whose request died before processing, or deferred
 * to a terminate that never ran, is processed here. Busy pages are skipped
 * (their holder processes them). Then the cleanup (m3-2, m3-5, m3-7):
 * {@see DraftCleanup}.
 */
final class SharedDraftsCron {

  /**
   * Pages one cron run processes at most.
   */
  private const PAGES_PER_RUN = 200;

  public function __construct(
    #[Autowire(service: 'aincient_core.drafts.store')]
    private readonly DraftStore $store,
    #[Autowire(service: 'aincient_core.drafts.processor')]
    private readonly DraftProcessor $processor,
    #[Autowire(service: 'logger.channel.aincient_core')]
    private readonly LoggerInterface $logger,
    #[Autowire(service: 'aincient_core.drafts.cleanup')]
    private readonly DraftCleanup $cleanup,
  ) {}

  #[Hook('cron')]
  public function cron(): void {
    foreach ($this->store->queuedTargets(self::PAGES_PER_RUN) as $target) {
      try {
        $this->processor->process($target, TRUE);
      }
      catch (\Throwable $e) {
        $this->logger->error('Shared drafts: cron could not process @document: @message', [
          '@document' => $target->label(),
          '@message' => $e->getMessage(),
          'exception' => $e,
        ]);
      }
    }
    try {
      $this->cleanup->run();
    }
    catch (\Throwable $e) {
      $this->logger->error('Shared drafts: cleanup failed: @message', ['@message' => $e->getMessage(), 'exception' => $e]);
    }
  }

}
