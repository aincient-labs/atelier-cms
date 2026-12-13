<?php

declare(strict_types=1);

namespace Aincient\Inference\Adapter;

use Aincient\Inference\Adapter\Proxy\ImageAwareCompletionsResultConverter;
use Aincient\Inference\Adapter\Proxy\ImageModalitiesModelClient;
use Aincient\Inference\Exception\ProviderConfigurationException;
use Aincient\Inference\ImageGenerationAdapterInterface;
use Symfony\AI\Platform\Bridge\Generic\Completions\ModelClient as CompletionsModelClient;
use Symfony\AI\Platform\Bridge\Generic\Completions\ResultConverter as CompletionsResultConverter;
use Symfony\AI\Platform\Bridge\Generic\Embeddings\ModelClient as EmbeddingsModelClient;
use Symfony\AI\Platform\Bridge\Generic\Embeddings\ResultConverter as EmbeddingsResultConverter;
use Symfony\AI\Platform\Bridge\Generic\FallbackModelCatalog;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\Component\HttpClient\EventSourceHttpClient;

/**
 * The generic "any OpenAI-compatible endpoint" row, which may front an image model.
 *
 * WHY A SUBCLASS AND NOT A FLAG. Image capability is a TYPE
 * ({@see ImageGenerationAdapterInterface}): the gateway and the inventory ask
 * `instanceof`, never "is the list empty". A single-vendor preset (DeepSeek,
 * Kimi, GLM, Qwen) cannot draw, and must keep answering "no" by type. A proxy
 * (LiteLLM, OpenRouter, a self-hosted gateway) can draw exactly when it fronts
 * an image model — which only its live `/models` can tell. So only the
 * endpoint-typed row is this class; for it the type means "may be able to draw,
 * ask the catalogue", and an empty image list means it fronts none
 * (atelier-cms#12).
 *
 * THE WIRE SHAPE. LiteLLM and OpenRouter both serve image models through chat
 * completions: the request carries `modalities: ["image", "text"]` and the
 * reply's message carries `images: [{type: image_url, image_url: {url: data:…}}]`
 * next to the usual `content`. The generic bridge neither asks nor reads that,
 * so this class wires its own request client and result converter around the
 * bridge's ({@see ImageModalitiesModelClient},
 * {@see ImageAwareCompletionsResultConverter}); a chat turn is byte-identical
 * to the parent's.
 *
 * EDITING stays off: whether a proxied image model accepts a source image is
 * unknown up front, and the studio's advice for "can't edit" (describe it, I'll
 * draw a fresh one) is the honest default.
 */
final class OpenAiCompatibleProxyAdapter extends OpenAiCompatibleAdapter implements ImageGenerationAdapterInterface {

  /**
   * Id fragments of image models that are NOT served through chat completions.
   *
   * OpenAI's `dall-e-*` / `gpt-image-*` and Google's `imagen-*` answer only on an
   * images endpoint; offered here they would fail at draw time.
   */
  private const NOT_VIA_CHAT = ['dall-e', 'gpt-image', 'imagen'];

  /**
   * {@inheritdoc}
   */
  public function supportsImageEditing(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function listImageModels(string $credential, string $endpoint = ''): array {
    $models = [];
    foreach ($this->catalogue($credential, $endpoint) as $id) {
      if (self::isChatImageModel($id)) {
        $models[$id] = $id;
      }
    }
    ksort($models);
    return $models;
  }

  /**
   * Whether an id names an image model a chat-completions proxy can draw with.
   */
  public static function isChatImageModel(string $modelId): bool {
    $id = strtolower($modelId);
    if (!str_contains($id, 'image')) {
      return FALSE;
    }
    foreach (self::NOT_VIA_CHAT as $marker) {
      if (str_contains($id, $marker)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function createPlatform(string $credential, string $endpoint = ''): PlatformInterface {
    // The parent's validation and messages, unchanged.
    parent::createPlatform($credential, $endpoint);

    $base = $this->apiBase($endpoint);
    $credential = trim($credential);
    $http = $this->httpClient instanceof EventSourceHttpClient ? $this->httpClient : new EventSourceHttpClient($this->httpClient);
    if ($base === '') {
      throw new ProviderConfigurationException('An OpenAI-compatible provider needs a base URL.');
    }

    $provider = new Provider(
      $this->id(),
      [
        new ImageModalitiesModelClient(new CompletionsModelClient($http, $base, $credential, '/chat/completions')),
        new EmbeddingsModelClient($http, $base, $credential, '/embeddings'),
      ],
      [
        new ImageAwareCompletionsResultConverter(new CompletionsResultConverter()),
        new EmbeddingsResultConverter(),
      ],
      new FallbackModelCatalog(),
    );
    return new Platform([$provider]);
  }

}
