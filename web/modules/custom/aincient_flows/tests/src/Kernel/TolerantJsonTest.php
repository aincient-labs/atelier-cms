<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Kernel;

use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A model that writes a sentence around its JSON is still understood (A2-03).
 *
 * "Make the corners of buttons slightly rounder" failed every time: the answer
 * was right, with one sentence before it and no code fence.
 *
 * @group aincient_flows
 */
#[RunTestsInSeparateProcesses]
final class TolerantJsonTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'flowdrop_ui_components', 'flowdrop', 'flowdrop_node_category', 'flowdrop_node_type',
    'flowdrop_node_processor', 'flowdrop_workflow', 'flowdrop_orchestration', 'flowdrop_runtime', 'flowdrop_pipeline',
    'flowdrop_job', 'flowdrop_session', 'flowdrop_interrupt', 'flowdrop_memory', 'key', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_flows',
  ];

  private function decode(string $json, string $mode = 'tolerant'): array {
    return $this->container->get('flowdrop.node_processor_plugin_manager')
      ->createInstance('flowdrop_node_processor:json_to_data')
      ->process(new ParameterBag(['json' => $json, 'parse_mode' => $mode]));
  }

  public static function answers(): array {
    $slice = ['tokens_json' => ['button_radius' => '4px']];
    return [
      'a sentence before' => ["One rung up from 2px keeps it subtle.\n\n{\"tokens_json\":{\"button_radius\":\"4px\"}}", $slice, 'prose'],
      'a sentence after' => ['{"tokens_json":{"button_radius":"4px"}} That is one step.', $slice, 'prose'],
      'a token name in braces first' => ['I moved {button_radius}: {"tokens_json":{"button_radius":"4px"}}', $slice, 'prose'],
      'an empty object first' => ['Not {} but {"tokens_json":{"button_radius":"4px"}}', $slice, 'prose'],
      'a brace inside a string' => ['So: {"a":"x } \" { y","b":1} done', ['a' => 'x } " { y', 'b' => 1], 'prose'],
      'a fence, as before' => ["Here:\n```json\n{\"b\":1}\n```\nwith {\"c\":2}", ['b' => 1], 'code_fence'],
      'plain, as before' => ['{"b":1}', ['b' => 1], 'direct'],
      'no change wanted' => ['Nothing to do here: {}', [], 'prose'],
      'nothing in it' => ['I would rather not.', NULL, NULL],
      'was and now' => ['It was {"tokens_json":{"button_radius":"var(--radius-md)"}}, now {"tokens_json":{"button_radius":"4px"}}.', $slice, 'prose'],
      'one object for each kind' => ['First {"presets_json":{"roundness":"soft"}} and then {"tokens_json":{"button_radius":"4px"}}', ['presets_json' => ['roundness' => 'soft']] + $slice, 'prose'],
      'two objects of one kind' => ['Buttons: {"tokens_json":{"button_radius":"4px"}} Cards: {"tokens_json":{"card_radius":"8px"}}', ['tokens_json' => ['button_radius' => '4px', 'card_radius' => '8px']], 'prose'],
      'a list is replaced' => ['First {"fonts":["A","B"]}, better {"fonts":["C"]}', ['fonts' => ['C']], 'prose'],
      // A part of something broken is not the answer.
      'a comma too many' => ['Here: {"tokens_json":{"button_radius":"4px"},"presets_json":{"roundness":"soft"},}', NULL, NULL],
      'a key without quotes' => ['Here: {tokens_json: {"button_radius":"4px"}}', NULL, NULL],
      'cut off in the second part' => ['Here: {"tokens_json":{"button_radius":"4px"},"presets_json":{"round', NULL, NULL],
      'the second object cut off' => ['Here: {"tokens_json":{"button_radius":"4px"}} and {"presets_json":{"round', NULL, NULL],
      'cut off' => ['Here: {"tokens_json":{"button_radius":"4p', NULL, NULL],
    ];
  }

  #[DataProvider('answers')]
  public function testTolerant(string $answer, ?array $data, ?string $source): void {
    $this->assertSame(['data' => $data, 'success' => $data !== NULL, 'parse_source' => $source], $this->decode($answer));
  }

  public function testStrictStaysStrict(): void {
    $this->expectException(\RuntimeException::class);
    $this->decode('Here: {"b":1}', 'strict');
  }

}
