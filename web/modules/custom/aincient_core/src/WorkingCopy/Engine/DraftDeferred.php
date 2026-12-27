<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\DestructableInterface;
use Psr\Log\LoggerInterface;

/**
 * Pages to process after the response is sent (0627): a push that found the
 * page lock busy answers 202 at once and leaves its page here; on kernel
 * terminate this tries the same `process(page)` for a short while.
 * What it cannot finish, the next status check or cron does (S10).
 *
 * Only where PHP can end the response before terminate (PHP-FPM, LiteSpeed:
 * `fastcgi_finish_request`). Under Apache mod_php (the appliance) the client
 * only has its 202 once the script ends, so waiting here would hold the
 * answer and a worker; there it does nothing and status/cron finish the
 * page. The wait is bounded either way: NOWAIT tries, never a blocking lock.
 */
final class DraftDeferred implements DestructableInterface {

  /**
   * @var array<string, \Drupal\aincient_core\WorkingCopy\WorkingCopyTarget>
   */
  private array $targets = [];

  /**
   * NOWAIT tries after the response, and the pause between them.
   */
  private const TRIES = 10;

  private const PAUSE_US = 200000;

  /**
   * @param bool|null $finishesEarly
   *   Whether the SAPI sends the response before terminate; NULL = detect.
   */
  public function __construct(
    private readonly DraftProcessor $processor,
    private readonly LoggerInterface $logger,
    private ?bool $finishesEarly = NULL,
  ) {
    $this->finishesEarly ??= function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
  }

  /**
   * Leave $target for after the response; FALSE when this SAPI cannot send
   * the response first (status and cron finish it instead).
   */
  public function add(WorkingCopyTarget $target): bool {
    if (!$this->finishesEarly) {
      return FALSE;
    }
    $this->targets[$target->kind . ':' . $target->name . ':' . $target->variant] = $target;
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    $targets = $this->targets;
    $this->targets = [];
    foreach ($targets as $target) {
      try {
        for ($try = 1; !$this->processor->process($target, TRUE) && $try < self::TRIES; $try++) {
          usleep(self::PAUSE_US);
        }
      }
      catch (\Throwable $e) {
        $this->logger->error('Shared drafts: processing @document after the response failed; status or cron will retry: @message', [
          '@document' => $target->label(),
          '@message' => $e->getMessage(),
          'exception' => $e,
        ]);
      }
    }
  }

}
