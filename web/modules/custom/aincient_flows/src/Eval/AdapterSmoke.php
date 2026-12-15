<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

use Aincient\Inference\ImageGenerationAdapterInterface;
use Aincient\Inference\ModelRoles;
use Aincient\Inference\PlatformRegistryInterface;
use Aincient\Inference\ResultUnpacker;
use Aincient\Inference\ToolSchema;
use Aincient\Inference\UsageSinkInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

/**
 * One cheap, deterministic probe per connected adapter: a plain chat call, a
 * tool call (the call must come back parsed), a streamed call (>= 2 chunks),
 * and for Nano Banana one small image. Straight through the adapter's
 * platform (what a symfony/ai bump changes), no workflow, no prompt. A
 * provider without a key is reported SKIP, never an error.
 */
final class AdapterSmoke {

  public function __construct(
    private readonly PlatformRegistryInterface $registry,
    private readonly ToolSchema $tools,
    private readonly ResultUnpacker $unpacker,
    private readonly UsageSinkInterface $usage,
  ) {}

  /**
   * @return list<array{provider: string, model: string, chat: string, tool: string, stream: string, image: string, cost: float|null}>
   */
  public function run(string $only = ''): array {
    $out = [];
    $query = \Drupal::service('aincient_core.usage_query');
    $since = min(time(), (int) \Drupal::time()->getRequestTime()) - 5;
    foreach ($this->registry->adapters() as $id => $adapter) {
      if ($only !== '' && $only !== $id) {
        continue;
      }
      $row = ['provider' => $id, 'model' => '', 'chat' => 'SKIP (no key)', 'tool' => 'SKIP (no key)', 'stream' => 'SKIP (no key)', 'image' => '-', 'cost' => NULL];
      if (!$this->registry->isConnected($id)) {
        if ($adapter instanceof ImageGenerationAdapterInterface && !$adapter->servesChat()) {
          $row['image'] = 'SKIP (no key)';
        }
        $out[] = $row;
        continue;
      }
      $before = $query->totals($since)['spend'];
      if ($adapter->servesChat()) {
        $model = $this->pickModel($id);
        $row['model'] = $model;
        if ($model === '') {
          $row['chat'] = $row['tool'] = $row['stream'] = 'FAIL (no chat model listed)';
        }
        else {
          $platform = $this->registry->platform($id);
          $row['chat'] = $this->probe(fn() => $this->chat($id, $platform, $model));
          $row['tool'] = $this->probe(fn() => $this->toolCall($id, $platform, $model));
          $row['stream'] = $this->probe(fn() => $this->stream($id, $platform, $model));
        }
      }
      else {
        $row['chat'] = $row['tool'] = $row['stream'] = '-';
      }
      if ($id === 'nanobanana' && $adapter instanceof ImageGenerationAdapterInterface) {
        $models = $this->registry->imageModels($id);
        $imageModel = (string) (array_key_first($models) ?? '');
        $row['model'] = $row['model'] !== '' ? $row['model'] : $imageModel;
        $row['image'] = $imageModel === '' ? 'FAIL (no image model listed)' : $this->probe(fn() => $this->image($id, $imageModel));
      }
      $after = $query->totals($since)['spend'];
      $row['cost'] = $before === NULL || $after === NULL ? NULL : round($after - $before, 4);
      $out[] = $row;
    }
    return $out;
  }

  /**
   * "ok" or "FAIL: why"; a thrown failure is the finding, not a crash.
   */
  private function probe(callable $call): string {
    try {
      return $call();
    }
    catch (\Throwable $e) {
      return 'FAIL: ' . mb_substr(get_class($e) . ' ' . $e->getMessage(), 0, 120);
    }
  }

  private function options(string $id, array $options = []): array {
    return $this->registry->adapter($id)->translateOptions(['max_tokens' => 400] + $options);
  }

  private function chat(string $id, $platform, string $model): string {
    $result = $platform->invoke($model, new MessageBag(Message::ofUser('Reply with the single word: pong')), $this->options($id))->getResult();
    $this->usage->record($id, $model, $result, UsageSinkInterface::TAG_SIMPLE_CHAT);
    $text = $this->unpacker->text($result);
    return preg_match('/pong/i', $text) ? 'ok' : 'FAIL: unexpected reply ' . json_encode(mb_substr($text, 0, 60));
  }

  private function toolCall(string $id, $platform, string $model): string {
    $tools = $this->tools->toTools([[
      'name' => 'get_weather',
      'description' => 'Get the current weather for a city.',
      'input_schema' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string', 'description' => 'City name']], 'required' => ['city']],
    ]]);
    $bag = new MessageBag(Message::ofUser('What is the weather in Paris right now? Use the get_weather tool.'));
    $result = $platform->invoke($model, $bag, $this->options($id, ['tools' => $tools]))->getResult();
    $this->usage->record($id, $model, $result, UsageSinkInterface::TAG_AGENT_TURN);
    [, $calls] = $this->unpacker->textAndToolCalls($result);
    if ($calls === []) {
      return 'FAIL: no tool call came back';
    }
    $call = $calls[0];
    $args = is_array($call['args'] ?? NULL) ? $call['args'] : [];
    if (($call['name'] ?? '') !== 'get_weather' || !preg_match('/paris/i', (string) ($args['city'] ?? ''))) {
      return 'FAIL: parsed ' . json_encode($call);
    }
    return 'ok';
  }

  private function stream(string $id, $platform, string $model): string {
    $deferred = $platform->invoke($model, new MessageBag(Message::ofUser('Count from one to ten in words, separated by commas.')), $this->options($id, ['stream' => TRUE]));
    $chunks = 0;
    $text = '';
    // 0.12 yields delta OBJECTS (TextDelta, ThinkingDelta, ToolCallStart…);
    // asTextStream() keeps the text ones, whatever a later version adds.
    foreach ($deferred->asTextStream() as $delta) {
      if ($delta->getText() !== '') {
        $chunks++;
        $text .= $delta->getText();
      }
    }
    return $chunks >= 2 && preg_match('/one/i', $text) ? "ok ($chunks chunks)" : "FAIL: $chunks chunk(s)";
  }

  private function image(string $id, string $model): string {
    $platform = $this->registry->platform($id);
    $result = $platform->invoke($model, new MessageBag(Message::ofUser('A plain flat orange square on a white background, minimal.')))->getResult();
    $this->usage->record($id, $model, $result, 'aincient_adapter_smoke', UsageSinkInterface::OPERATION_TEXT_TO_IMAGE);
    $bytes = $this->unpacker->firstBinary($result);
    return $bytes !== NULL && strlen($bytes) > 500 ? 'ok (' . strlen($bytes) . ' bytes)' : 'FAIL: no image bytes';
  }

  /**
   * A cheap chat model: the provider's `fast` tier hint, else `task`.
   */
  private function pickModel(string $id): string {
    $models = array_keys($this->registry->chatModels($id));
    if ($models === []) {
      return '';
    }
    $hints = ModelRoles::tierHints()[$id] ?? [];
    foreach ([ModelRoles::FAST, ModelRoles::TASK] as $role) {
      foreach ((array) ($hints[$role] ?? []) as $needle) {
        foreach ($models as $model) {
          if (stripos((string) $model, (string) $needle) !== FALSE) {
            return (string) $model;
          }
        }
      }
    }
    return (string) $models[0];
  }

}
