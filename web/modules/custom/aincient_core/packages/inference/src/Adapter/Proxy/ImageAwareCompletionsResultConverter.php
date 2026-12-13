<?php

declare(strict_types=1);

namespace Aincient\Inference\Adapter\Proxy;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

/**
 * Reads the image a chat-completions proxy returns next to the text.
 *
 * LiteLLM and OpenRouter put a generated picture in
 * `choices[0].message.images[].image_url.url` as a `data:` URI; the generic
 * bridge reads only `content` and `tool_calls`, so the picture was dropped and
 * an image turn read as "no image data". When images are present this returns
 * the same shape the Gemini bridge does — a {@see BinaryResult}, inside a
 * {@see MultiPartResult} when the model also wrote text — which is what
 * {@see \Aincient\Inference\ResultUnpacker::firstBinary()} walks. Every other
 * response (errors, streams, tool calls, plain text) goes to the inner converter
 * unchanged (atelier-cms#12).
 */
final class ImageAwareCompletionsResultConverter implements ResultConverterInterface {

  public function __construct(
    private readonly ResultConverterInterface $inner,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function supports(Model $model): bool {
    return $this->inner->supports($model);
  }

  /**
   * {@inheritdoc}
   */
  public function convert(RawResultInterface $result, array $options = []): ResultInterface {
    if (($options['stream'] ?? FALSE) || !$this->isOk($result)) {
      return $this->inner->convert($result, $options);
    }

    $message = $result->getData()['choices'][0]['message'] ?? NULL;
    $images = is_array($message) && is_array($message['images'] ?? NULL) ? $message['images'] : [];

    $parts = [];
    $text = is_array($message) && is_string($message['content'] ?? NULL) ? trim($message['content']) : '';
    if ($text !== '') {
      $parts[] = new TextResult($text);
    }
    foreach ($images as $image) {
      $binary = is_array($image) ? self::fromDataUri((string) ($image['image_url']['url'] ?? '')) : NULL;
      if ($binary !== NULL) {
        $parts[] = $binary;
      }
    }

    $hasImage = array_filter($parts, static fn ($p) => $p instanceof BinaryResult) !== [];
    if (!$hasImage) {
      return $this->inner->convert($result, $options);
    }
    return count($parts) === 1 ? $parts[0] : new MultiPartResult($parts);
  }

  /**
   * {@inheritdoc}
   */
  public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface {
    return $this->inner->getTokenUsageExtractor();
  }

  /**
   * A 2xx response — anything else is the inner converter's to turn into an error.
   */
  private function isOk(RawResultInterface $result): bool {
    $object = $result->getObject();
    if (!method_exists($object, 'getStatusCode')) {
      return FALSE;
    }
    $code = (int) $object->getStatusCode();
    return $code >= 200 && $code < 300;
  }

  /**
   * The bytes of a base64 `data:` URI, or NULL for anything else.
   *
   * A remote URL is deliberately NOT fetched: the converter runs inside the
   * request, and following a URL the model chose is an SSRF surface for no gain
   * (neither proxy we target returns one).
   */
  private static function fromDataUri(string $uri): ?BinaryResult {
    if (!preg_match('#^data:([\w.+/-]+);base64,(.+)$#s', $uri, $m)) {
      return NULL;
    }
    $bytes = base64_decode($m[2], TRUE);
    return $bytes === FALSE || $bytes === '' ? NULL : new BinaryResult($bytes, $m[1]);
  }

}
