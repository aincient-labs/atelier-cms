<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\aincient_core\Logger\ContainerLog;
use Drupal\aincient_core\Logger\QuietExceptionLogging;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Logger\LoggerChannelFactory;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Utility\Error;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * What reaches the container's log (0668): warnings and errors, no page text.
 *
 * @group aincient_core
 */
final class ContainerLogTest extends UnitTestCase {

  /**
   * @var list<string>
   */
  private array $lines = [];

  public function testAnErrorHasItsKindAndPlaceAndNoValues(): void {
    $e = new DatabaseExceptionWrapper('INSERT ... [Our secret salary list]', 0, new \PDOException('DETAIL: (Our secret salary list)'));
    $this->log()->error('Shared drafts: batch @op on @document threw: @message', ['channel' => 'aincient_core', '@op' => '17', '@document' => 'page 5', '@message' => $e->getMessage(), 'exception' => $e]);
    $this->assertCount(1, $this->lines);
    $this->assertStringStartsWith('Atelier error [aincient_core] Shared drafts: batch 17 on @document threw: @message | ' . DatabaseExceptionWrapper::class, $this->lines[0]);
    $this->assertStringContainsString(basename(__FILE__) . ':', $this->lines[0]);
    $this->assertStringContainsString('PDOException', $this->lines[0], 'What caused it.');
    $this->assertStringNotContainsString('secret', $this->lines[0]);
  }

  public function testOnlyWarningsAndErrorsOnOneLineEach(): void {
    $log = $this->log();
    $log->notice('Saved.');
    $log->info('Seen.');
    // Every robot trying addresses writes one of these.
    foreach (['page not found', 'access denied', 'client error'] as $channel) {
      $log->warning('@uri', ['channel' => $channel, '@uri' => '/wp-login.php']);
    }
    $this->assertSame([], $this->lines);
    $log->warning("Two\nlines " . str_repeat('ä', 2000), ['channel' => 'x']);
    $log->log(RfcLogLevel::EMERGENCY, 'Down');
    $this->assertStringStartsWith('Atelier warning [x] Two lines ', $this->lines[0]);
    $this->assertLessThanOrEqual(1000, strlen($this->lines[0]));
    $this->assertTrue(mb_check_encoding($this->lines[0], 'UTF-8'));
    $this->assertSame('Atelier error [] Down', $this->lines[1]);
  }

  /**
   * An uncaught exception: one line, from us; core's own had the message.
   */
  public function testAnUncaughtExceptionIsLoggedOnceWithoutItsMessage(): void {
    $factory = new LoggerChannelFactory($this->createMock('Symfony\Component\HttpFoundation\RequestStack'), $this->createMock('Drupal\Core\Session\AccountInterface'));
    $factory->addLogger($this->log());
    $file = tempnam(sys_get_temp_dir(), 'log');
    $before = ini_set('error_log', $file);
    try {
      (new QuietExceptionLogging($factory))->onError(new ExceptionEvent($this->createMock(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('Our secret')));
    }
    finally {
      ini_set('error_log', (string) $before);
      $core = file_get_contents($file);
      unlink($file);
    }
    $this->assertSame('', $core);
    $this->assertCount(1, $this->lines);
    $this->assertStringContainsString('[php] RuntimeException: @message in ', $this->lines[0]);
    $this->assertStringNotContainsString('secret', $this->lines[0]);
    $this->assertStringContainsString('@message', Error::DEFAULT_ERROR_MESSAGE);
  }

  private function log(): ContainerLog {
    return new ContainerLog(function (string $line): void {
      $this->lines[] = $line;
    });
  }

}
