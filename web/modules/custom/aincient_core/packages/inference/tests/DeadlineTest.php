<?php

declare(strict_types=1);

namespace Aincient\Inference\Tests;

use Aincient\Inference\Deadline;
use Aincient\Inference\Exception\AiProviderFailure;
use Aincient\Inference\ProviderCall;
use Aincient\Inference\TimedHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A call that hangs ends in time, once, and says so.
 */
final class DeadlineTest extends TestCase {

  public function testEachCallGetsTheSmallerLimit(): void {
    $seen = [];
    $deadline = new Deadline();
    $client = new TimedHttpClient(new MockHttpClient(static function (string $m, string $u, array $options) use (&$seen): MockResponse {
      $seen[] = [(int) ceil($options['timeout']), (int) ceil($options['max_duration'])];
      return new MockResponse('{}');
    }), $deadline);

    $client->request('GET', 'https://x.test');
    $deadline->within(30, static function () use ($client, $deadline): void {
      $client->request('GET', 'https://x.test');
      $client->request('GET', 'https://x.test', ['timeout' => 5, 'max_duration' => 7]);
      // A smaller one inside counts, a larger one does not.
      $deadline->within(3, static fn() => $client->request('GET', 'https://x.test'));
      $deadline->within(900, static fn() => $client->withOptions([])->request('GET', 'https://x.test'));
    });
    $this->assertSame([[TimedHttpClient::SILENCE, 0], [30, 30], [5, 7], [3, 3], [30, 30]], $seen);
    $this->assertNull($deadline->left());
  }

  /**
   * With a server that takes the request and never answers.
   */
  public function testAHangingProviderIsAskedOnce(): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $url = 'http://' . stream_socket_get_name($server, FALSE);
    $deadline = new Deadline();
    $client = new TimedHttpClient(new NativeHttpClient(), $deadline);
    $asked = 0;
    $began = microtime(TRUE);
    try {
      $deadline->within(1, function () use ($client, $url, $deadline, &$asked): void {
        (new ProviderCall(new NullLogger(), TRUE, NULL, $deadline))->run(static function () use ($client, $url, &$asked): string {
          $asked++;
          return $client->request('POST', $url)->getContent();
        }, 'acme', 'model', 'step');
      });
      $this->fail('It answered?');
    }
    catch (AiProviderFailure $e) {
      $this->assertSame('This answer took too long, so it was ended. Ask again, or ask for less at once.', $e->getMessage());
    }
    $this->assertSame(1, $asked);
    $this->assertLessThan(3, microtime(TRUE) - $began);
  }

  /**
   * No wait for a second try that has no time left.
   */
  public function testNoTryAfterTheDeadline(): void {
    $deadline = new Deadline();
    $asked = 0;
    $began = microtime(TRUE);
    try {
      $deadline->within(0.5, function () use ($deadline, &$asked): void {
        (new ProviderCall(new NullLogger(), TRUE, NULL, $deadline))->run(static function () use (&$asked): never {
          $asked++;
          throw new TransportException('Connection refused');
        }, 'acme', 'model', 'step');
      });
    }
    catch (AiProviderFailure $e) {
      $this->assertStringContainsString('could not be reached', $e->getMessage());
    }
    $this->assertSame(1, $asked);
    $this->assertLessThan(0.4, microtime(TRUE) - $began);
  }

}
