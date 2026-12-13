<?php

declare(strict_types=1);

namespace Aincient\Inference\Adapter\Proxy;

use Aincient\Inference\Adapter\OpenAiCompatibleProxyAdapter;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\RawResultInterface;

/**
 * Asks a chat-completions proxy for an image when the model is an image model.
 *
 * LiteLLM and OpenRouter return a picture from a chat-completions call only when
 * the request names the output it wants: `modalities: ["image", "text"]`. Every
 * other model's request is passed through untouched, so a chat turn on the same
 * connection is byte-identical to the generic bridge's (atelier-cms#12).
 */
final class ImageModalitiesModelClient implements ModelClientInterface {

  public function __construct(
    private readonly ModelClientInterface $inner,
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
  public function request(Model $model, array|string $payload, array $options = []): RawResultInterface {
    if (OpenAiCompatibleProxyAdapter::isChatImageModel($model->getName()) && !isset($options['modalities'])) {
      $options['modalities'] = ['image', 'text'];
    }
    return $this->inner->request($model, $payload, $options);
  }

}
