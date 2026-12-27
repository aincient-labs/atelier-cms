<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Kernel;

use Aincient\Inference\ModelRoles;
use Drupal\aincient_chat\Chat\WorkflowCatalog;
use Drupal\aincient_inference_test\ScriptedAdapter;
use Drupal\Tests\aincient_core\Traits\ScriptedInferenceTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A whole turn hands its tools' results to the docs check (0686).
 *
 * @group aincient_flows
 */
#[RunTestsInSeparateProcesses]
final class DocsCheckTurnTest extends ConsoleTurnTestBase {

  use ScriptedInferenceTrait;

  protected static $modules = ['aincient_inference_test'];

  public function testTheCheckGetsWhatTheTurnsToolsReturned(): void {
    $this->parent(WorkflowCatalog::FALLBACK_WORKFLOW);
    $this->connectScriptedProvider();
    $this->bindScriptedRole(ModelRoles::REASONING);
    $this->scriptInferenceText('{"unsupported": [], "revised": ""}');
    $this->installSchema('aincient_core', ['aincient_search_chunk', 'aincient_ai_usage']);
    // General, as the console asks for it: no lane of its own.
    $events = $this->plain($this->container->get('aincient_chat.processor')->processTurn('Show me around', 'thr_x', 'operator', WorkflowCatalog::FALLBACK_WORKFLOW));
    $this->assertStringContainsString(self::ANSWER, implode("\n", $this->texts($events)));
    $sent = (string) (\Drupal::state()->get(ScriptedAdapter::LAST_CALL_KEY)['text'] ?? '');
    [, $results] = explode('=== TOOL RESULTS OF THIS TURN ===', $sent . '=== TOOL RESULTS OF THIS TURN ===');
    $this->assertStringContainsString('studio_tour', strstr($results, '=== REPLY TO CHECK ===', TRUE) ?: '');
  }

}
