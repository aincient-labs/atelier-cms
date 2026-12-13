<?php

declare(strict_types=1);

namespace Aincient\Inference\Tests;

use Aincient\Inference\Adapter\OpenAiCompatibleAdapter;
use Aincient\Inference\Adapter\OpenAiCompatibleProxyAdapter;
use Aincient\Inference\Adapter\Proxy\ImageAwareCompletionsResultConverter;
use Aincient\Inference\Adapter\Proxy\ImageModalitiesModelClient;
use Aincient\Inference\ImageGenerationAdapterInterface;
use Aincient\Inference\ChatMessageMapper;
use Aincient\Inference\ResultUnpacker;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Bridge\Generic\Completions\ResultConverter as CompletionsResultConverter;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A LiteLLM / OpenRouter endpoint can draw when it fronts an image model (#12).
 *
 * Holds three things down: only the endpoint-typed row is image-capable by type
 * (presets stay text-only); the image pool is the live catalogue's chat-served
 * image ids; and an image reply's `message.images` data URI reaches
 * ResultUnpacker::firstBinary() — the step the generic bridge silently dropped.
 */
#[CoversClass(OpenAiCompatibleProxyAdapter::class)]
#[CoversClass(ImageModalitiesModelClient::class)]
#[CoversClass(ImageAwareCompletionsResultConverter::class)]
#[Group('aincient')]
final class OpenAiCompatibleProxyAdapterTest extends TestCase {

  private const PNG = "\x89PNG\r\n\x1a\nfake";

  private function proxy(array $ids): OpenAiCompatibleProxyAdapter {
    $client = $this->createMock(ClientInterface::class);
    $client->method('request')->willReturn(new Response(200, [], json_encode([
      'data' => array_map(static fn (string $id) => ['id' => $id, 'object' => 'model'], $ids),
    ])));
    return new OpenAiCompatibleProxyAdapter(
      $this->createMock(HttpClientInterface::class),
      $client,
      $this->createMock(LoggerInterface::class),
    );
  }

  public function testOnlyTheEndpointRowIsImageCapable(): void {
    $this->assertInstanceOf(ImageGenerationAdapterInterface::class, $this->proxy([]));
    $this->assertFalse($this->proxy([])->supportsImageEditing());
    $this->assertNotInstanceOf(ImageGenerationAdapterInterface::class, new OpenAiCompatibleAdapter(
      $this->createMock(HttpClientInterface::class),
      $this->createMock(ClientInterface::class),
      $this->createMock(LoggerInterface::class),
      'deepseek', 'DeepSeek', '', 'https://api.deepseek.com/v1',
    ));
  }

  public function testImagePoolIsTheCatalogueChatServedImageModels(): void {
    $adapter = $this->proxy([
      'gemini/gemini-2.5-flash-image',
      'google/gemini-3-pro-image-preview',
      'gemini/*',
      'dall-e-3',
      'gpt-image-1',
      'imagen-4.0-generate-001',
      'gpt-5',
    ]);
    $this->assertSame([
      'gemini/gemini-2.5-flash-image' => 'gemini/gemini-2.5-flash-image',
      'google/gemini-3-pro-image-preview' => 'google/gemini-3-pro-image-preview',
    ], $adapter->listImageModels('sk-test', 'https://proxy.example'));
    // The chat pool is unchanged: image ids stay out of it.
    $this->assertSame(['gpt-5' => 'gpt-5'], $adapter->listChatModels('sk-test', 'https://proxy.example'));
  }

  public function testNoCredentialNoImageModels(): void {
    $this->assertSame([], $this->proxy(['gemini/gemini-2.5-flash-image'])->listImageModels('', 'https://proxy.example'));
  }

  public function testImageModelsAskForAnImageAndChatModelsAreUntouched(): void {
    $seen = [];
    $inner = $this->createMock(ModelClientInterface::class);
    $inner->method('request')->willReturnCallback(function (Model $m, $payload, array $options) use (&$seen): RawResultInterface {
      $seen[$m->getName()] = $options;
      return $this->createMock(RawResultInterface::class);
    });
    $client = new ImageModalitiesModelClient($inner);
    $client->request(new CompletionsModel('gemini/gemini-2.5-flash-image'), ['messages' => []], []);
    $client->request(new CompletionsModel('gpt-5'), ['messages' => []], ['temperature' => 0.2]);

    $this->assertSame(['modalities' => ['image', 'text']], $seen['gemini/gemini-2.5-flash-image']);
    $this->assertSame(['temperature' => 0.2], $seen['gpt-5']);
  }

  private function raw(array $body, int $status = 200): RawHttpResult {
    $http = new MockHttpClient(new MockResponse(json_encode($body), ['http_code' => $status]));
    return new RawHttpResult($http->request('POST', 'https://proxy.example/v1/chat/completions'));
  }

  private function reply(?string $content, array $images): array {
    return ['choices' => [[
      'index' => 0,
      'finish_reason' => 'stop',
      'message' => ['role' => 'assistant', 'content' => $content, 'images' => $images],
    ]]];
  }

  private function dataUri(string $bytes, string $mime = 'image/png'): array {
    return ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . base64_encode($bytes)]];
  }

  public function testAnImageAloneIsABinaryResult(): void {
    $result = (new ImageAwareCompletionsResultConverter(new CompletionsResultConverter()))
      ->convert($this->raw($this->reply(NULL, [$this->dataUri(self::PNG)])));
    $this->assertInstanceOf(BinaryResult::class, $result);
    $this->assertSame(self::PNG, (new ResultUnpacker(new ChatMessageMapper()))->firstBinary($result));
  }

  public function testTextAndImageIsMultiPartAndTheUnpackerFindsTheBytes(): void {
    $result = (new ImageAwareCompletionsResultConverter(new CompletionsResultConverter()))
      ->convert($this->raw($this->reply('Here is your lighthouse.', [$this->dataUri(self::PNG, 'image/jpeg')])));
    $this->assertInstanceOf(MultiPartResult::class, $result);
    $this->assertSame(self::PNG, (new ResultUnpacker(new ChatMessageMapper()))->firstBinary($result));
  }

  public function testPlainTextIsTheBridgesOwnResult(): void {
    $result = (new ImageAwareCompletionsResultConverter(new CompletionsResultConverter()))
      ->convert($this->raw($this->reply('Just words.', [])));
    $this->assertInstanceOf(TextResult::class, $result);
    $this->assertSame('Just words.', $result->getContent());
  }

  public function testARemoteImageUrlIsNeverFetched(): void {
    $result = (new ImageAwareCompletionsResultConverter(new CompletionsResultConverter()))
      ->convert($this->raw($this->reply('See link.', [['type' => 'image_url', 'image_url' => ['url' => 'http://169.254.169.254/latest']]])));
    $this->assertInstanceOf(TextResult::class, $result);
    $this->assertNull((new ResultUnpacker(new ChatMessageMapper()))->firstBinary($result));
  }

}
