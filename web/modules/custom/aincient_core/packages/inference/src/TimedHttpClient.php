<?php

declare(strict_types=1);

namespace Aincient\Inference;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Every model call ends: after its own limit, or when the turn's time is over.
 *
 * The one place all providers go through, so none can forget it.
 */
final class TimedHttpClient implements HttpClientInterface {

  /**
   * Seconds without a sign of life. A model that thinks sends nothing until it
   * is done, so PHP's default of 60 is too short.
   */
  public const SILENCE = 180;

  public function __construct(
    private HttpClientInterface $client,
    private readonly Deadline $deadline,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function request(string $method, string $url, array $options = []): ResponseInterface {
    $options['timeout'] ??= self::SILENCE;
    $left = $this->deadline->left();
    if ($left !== NULL) {
      // 0 would mean "no limit".
      $left = max(0.001, $left);
      $own = (float) ($options['max_duration'] ?? 0);
      $options['max_duration'] = $own > 0 ? min($own, $left) : $left;
      $options['timeout'] = min((float) $options['timeout'], $left);
    }
    return $this->client->request($method, $url, $options);
  }

  /**
   * {@inheritdoc}
   */
  public function stream(ResponseInterface|iterable $responses, ?float $timeout = NULL): ResponseStreamInterface {
    return $this->client->stream($responses, $timeout);
  }

  /**
   * {@inheritdoc}
   */
  public function withOptions(array $options): static {
    $clone = clone $this;
    $clone->client = $this->client->withOptions($options);
    return $clone;
  }

}
