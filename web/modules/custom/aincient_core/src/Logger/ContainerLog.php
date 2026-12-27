<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Logger;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Logger\RfcLogLevel;
use Psr\Log\LoggerInterface;

/**
 * Warnings and errors of the whole site go to the web server's error log, which
 * in the appliance is the container's log (`atelier app logs`, 0668).
 *
 * Never with what a message was filled with: the message of a failed query
 * holds the values it was called with, so page text, names and addresses. The
 * line has the sentence with its gaps, numbers and code places filled in, and
 * the kind and place of the exception.
 *
 * Only for requests (cron too, which runs after one): drush writes its own.
 */
final class ContainerLog implements LoggerInterface {

  use RfcLoggerTrait;

  /**
   * The gaps core fills with a class, a function or a file, never with content.
   */
  private const PLACES = ['%type', '%function', '%file'];

  /**
   * Core warns here about every address nobody has and every page not allowed:
   * traffic, not trouble, and the access log has the address.
   */
  private const TRAFFIC = ['page not found', 'access denied', 'client error'];

  /**
   * How long a line gets.
   */
  private const LENGTH = 1000;

  /**
   * @param \Closure(string): mixed|null $write
   *   Where a line goes; NULL: the error log, and nowhere on the command line.
   */
  public function __construct(private readonly ?\Closure $write = NULL) {}

  public function log($level, string|\Stringable $message, array $context = []): void {
    $write = $this->write ?? (PHP_SAPI === 'cli' ? NULL : error_log(...));
    if ($write === NULL || !is_int($level) || $level > RfcLogLevel::WARNING) {
      return;
    }
    if ($level === RfcLogLevel::WARNING && in_array($context['channel'] ?? '', self::TRAFFIC, TRUE)) {
      return;
    }
    $fill = [];
    foreach ($context as $gap => $value) {
      if (is_string($gap) && preg_match('/^[@%:]\w/', $gap) && (is_int($value) || (is_string($value) && (ctype_digit($value) || in_array($gap, self::PLACES, TRUE))))) {
        $fill[$gap] = (string) $value;
      }
    }
    $line = sprintf('Atelier %s [%s] %s', $level === RfcLogLevel::WARNING ? 'warning' : 'error', $context['channel'] ?? '', strtr((string) $message, $fill));
    if (($context['exception'] ?? NULL) instanceof \Throwable) {
      $line .= self::kind($context['exception']);
    }
    $write(mb_strcut(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $line) ?? '', 0, self::LENGTH));
  }

  /**
   * The kind and place of an exception, and of what caused it.
   */
  private static function kind(\Throwable $e): string {
    $out = '';
    for ($depth = 0; $e !== NULL && $depth < 5; $e = $e->getPrevious(), $depth++) {
      $code = $e instanceof \PDOException || $e instanceof DatabaseExceptionWrapper ? ' ' . $e->getCode() : '';
      $out .= sprintf(' | %s%s at %s:%d', $e::class, $code, $e->getFile(), $e->getLine());
    }
    return $out;
  }

}
