<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Kernel;

use Aincient\Inference\AincientReasonResult;
use Drupal\aincient_chat\Chat\TurnRecords;
use Drupal\aincient_chat\Chat\TurnRequest;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Whole console turns: the shipped agent engine, with a scripted model.
 */
abstract class ConsoleTurnTestBase extends WorkflowExecutionTestBase {

  use AgentEngineFixtureTrait;
  use UserCreationTrait;

  protected const ANSWER = 'Here is the tour.';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'filter',
    'node',
    'key',
    'file',
    'workflows',
    'content_moderation',
    'language',
    'content_translation',
    'flowdrop_memory',
    // Shipped workflows carry flowdrop_playground third-party settings (FlowDrop 2.7).
    'flowdrop_playground',
    'aincient_core',
    'atelier', 'aincient_pages',
    'aincient_onboarding',
    'aincient_flows',
    'aincient_chat',
  ];

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('aincient_core.inference.reasoner')
      ->setClass(ScriptedReasoner::class)
      ->setArguments([]);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_memory_record');
    $this->installSchema('aincient_chat', [TurnRecords::TABLE]);
    $this->installConfig(['flowdrop_memory']);
    $this->setCurrentUser($this->createUser(['administer aincient pages']));
    ScriptedReasoner::$requests = [];
    ScriptedReasoner::$onRequest = NULL;
    ScriptedReasoner::$script = [
      new AincientReasonResult('Let me look.', [
        ['name' => 'capability_studio_tour', 'args' => ['rooms' => ['content']], 'tool_call_id' => 'call_1'],
      ]),
      new AincientReasonResult(self::ANSWER),
    ];
    $this->importEngine();
  }

  /**
   * A turn through the front door, as the console asks for it.
   *
   * @return list<array{type: string, data: array}>
   */
  protected function say(string $message, string $thread = 'thr_x', ?TurnRequest $request = NULL): array {
    return $this->plain($this->container->get('aincient_chat.processor')->processTurn($message, $thread, 'flowdrop', NULL, [], $request));
  }

  /**
   * An answer to a card.
   *
   * @return list<array{type: string, data: array}>
   */
  protected function answerCard(string $uuid, mixed $response, string $thread = 'thr_x', ?TurnRequest $request = NULL): array {
    return $this->plain($this->container->get('aincient_chat.processor')->resumeInterrupt($uuid, $response, $thread, $request));
  }

  protected function plain(iterable $events): array {
    return array_map(static fn($e): array => ['type' => $e->type->value, 'data' => $e->data], iterator_to_array($events, FALSE));
  }

  /**
   * What the console shows of a turn: its answers and errors.
   *
   * @return list<string>
   */
  protected function texts(array $events): array {
    return array_values(array_map(static fn(array $e): string => (string) ($e['data']['text'] ?? $e['data']['message'] ?? ''), array_filter($events, static fn(array $e): bool => in_array($e['type'], ['result', 'error'], TRUE))));
  }

  /**
   * The states a turn went through, as told.
   *
   * @return list<string>
   */
  protected function states(array $events): array {
    return array_values(array_map(static fn(array $e): string => $e['data']['state'], array_filter($events, static fn(array $e): bool => $e['type'] === 'turn')));
  }

}
