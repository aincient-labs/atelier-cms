<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Logger;

use Drupal\Core\EventSubscriber\ExceptionLoggingSubscriber;
use Drupal\Core\Utility\Error;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Core's logging of an uncaught exception, without its second line.
 *
 * Core also writes the exception's message straight to the error log, and the
 * message of a failed query holds page text. {@see ContainerLog} writes the
 * same event there without it (0668).
 */
final class QuietExceptionLogging extends ExceptionLoggingSubscriber {

  /**
   * {@inheritdoc}
   */
  public function onError(ExceptionEvent $event): void {
    $error = Error::decodeException($event->getThrowable());
    $this->logger->get('php')->log($error['severity_level'], Error::DEFAULT_ERROR_MESSAGE, $error);
  }

}
