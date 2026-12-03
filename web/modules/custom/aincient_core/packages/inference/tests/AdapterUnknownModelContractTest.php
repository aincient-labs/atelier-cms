<?php

declare(strict_types=1);

namespace Aincient\Inference\Tests;

use Aincient\Inference\Exception\ProviderConfigurationException;
use Aincient\Inference\ProviderAdapterInterface;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Every adapter sends a model id its bridge has never heard of to the vendor.
 *
 * THE BUG CLASS. Our pickers list models LIVE from the vendor, but every
 * `symfony/ai` bridge resolves ids against a hand-maintained static list. An
 * adapter that hands the bridge its stock catalogue offers a model in the picker
 * and then fails it on the first turn with `ModelNotFoundException`, which reads
 * like a broken key. 0.32.2 fixed that for Anthropic (`claude-sonnet-5-5`); the
 * others were right only because each author remembered to.
 *
 * WHY A CONTRACT OVER THE DIRECTORY, NOT A LIST. The adapters are discovered from
 * `src/Adapter/`, so a provider added later is in this test the day it lands,
 * without anyone remembering to add it. Each one is driven through its real
 * `createPlatform()` and a real `invoke()`; the only fake is the HTTP transport.
 * The assertion is the one that matters to an operator: the request carrying the
 * unknown id left for the vendor. Whatever the vendor then answers is not this
 * test's business.
 *
 * Ollama has no static list at all (its bridge asks the server via `/api/show`),
 * so the fake transport answers that like a server that has the model pulled.
 */
#[CoversNothing]
#[Group('aincient')]
final class AdapterUnknownModelContractTest extends TestCase {

  /**
   * An id no bridge will ever carry.
   */
  private const UNKNOWN = 'zz-model-from-the-future-9';

  /**
   * Endpoint for adapters that refuse to build without one.
   */
  private const ENDPOINT = 'http://llm.example.test/v1';

  /**
   * Every concrete adapter class in `src/Adapter/`.
   *
   * @return iterable<string, array{class-string<\Aincient\Inference\ProviderAdapterInterface>}>
   *   Short class name => [fully qualified class name].
   */
  public static function adapterProvider(): iterable {
    $found = 0;
    foreach (glob(dirname(__DIR__) . '/src/Adapter/*.php') ?: [] as $file) {
      $class = 'Aincient\\Inference\\Adapter\\' . basename($file, '.php');
      if (!class_exists($class)) {
        continue;
      }
      $reflection = new \ReflectionClass($class);
      if (!$reflection->isInstantiable() || !$reflection->implementsInterface(ProviderAdapterInterface::class)) {
        continue;
      }
      $found++;
      yield $reflection->getShortName() => [$class];
    }
    // A glob that silently finds nothing would make this test pass vacuously.
    if ($found < 6) {
      throw new \LogicException(sprintf('Expected at least 6 adapters in src/Adapter, found %d.', $found));
    }
  }

  /**
   * The unknown id reaches the vendor instead of dying in the bridge catalogue.
   *
   * @param class-string<\Aincient\Inference\ProviderAdapterInterface> $class
   *   The adapter under test.
   */
  #[DataProvider('adapterProvider')]
  public function testUnknownModelIsSentToTheVendor(string $class): void {
    $sent = [];
    $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
      // Ollama's catalogue asks the server what the model can do.
      if (str_ends_with($url, '/api/show')) {
        return new MockResponse(
          json_encode(['capabilities' => ['completion', 'tools']], JSON_THROW_ON_ERROR),
          ['response_headers' => ['content-type' => 'application/json']],
        );
      }
      $sent[] = $url . "\n" . (is_string($options['body'] ?? NULL) ? $options['body'] : '');
      return new MockResponse('{}', ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    });

    $adapter = new $class($http, $this->createStub(ClientInterface::class), new NullLogger());
    try {
      $platform = $adapter->createPlatform('sk-test-key');
    }
    catch (ProviderConfigurationException) {
      // Endpoint-shaped providers (OpenAI-compatible, Ollama) need a URL.
      $platform = $adapter->createPlatform('sk-test-key', self::ENDPOINT);
    }

    try {
      $platform->invoke(self::UNKNOWN, new MessageBag(Message::ofUser('hello')))->getResult();
    }
    catch (ModelNotFoundException $e) {
      $this->fail(sprintf('%s rejected a model its bridge does not list: %s', $class, $e->getMessage()));
    }
    catch (\Throwable) {
      // The fake vendor's empty answer may not convert; that is past the point
      // this test is about. Whether the request went out is checked below.
    }

    $carrying = array_filter($sent, static fn (string $request): bool => str_contains($request, self::UNKNOWN));
    $this->assertNotEmpty($carrying, sprintf(
      '%s never sent a request for "%s" — the bridge refused the id before it reached the vendor (requests: %s).',
      $class,
      self::UNKNOWN,
      $sent === [] ? 'none' : implode(' | ', array_map(static fn (string $r): string => strtok($r, "\n"), $sent)),
    ));
  }

}
