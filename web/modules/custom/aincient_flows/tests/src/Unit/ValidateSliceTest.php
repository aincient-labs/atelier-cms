<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Unit;

use Drupal\aincient_flows\Plugin\FlowDropNodeProcessor\ValidateSlice;
use Aincient\PageModel\DesignTokens;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests ValidateSlice as what it now is: a pure validator over decoded data.
 *
 * The node used to parse the model's raw response itself, with a fence-stripping
 * regex anchored at both ends of the string. A specialist that emitted fenced
 * JSON followed by a rationale — which they do about half the time — left the
 * closing fence mid-string, so the decode failed, the node passed the text
 * through as an "intentional no-op", the merge applied nothing, and the
 * orchestrator announced a brand change that never happened.
 *
 * Parsing now belongs to the graph (the engine's tolerant `json_to_data`), where
 * a failure is a recorded job with visible input and output rather than a NULL
 * returned inside PHP that leaves no trace. This node only validates.
 *
 * That it is a UNIT test is the point: with no formats to guess, the node needs
 * no container, no database, and no fixtures beyond the real token registry.
 *
 * @group aincient_flows
 */
#[Group('aincient_flows')]
final class ValidateSliceTest extends UnitTestCase {

  /**
   * The node, built with the real design-token registry off disk.
   */
  private function node(): ValidateSlice {
    // …/aincient_flows/tests/src/Unit → …/aincient_flows → …/custom.
    $pages = dirname(__DIR__, 4) . '/aincient_pages';

    return new ValidateSlice(
      [],
      'aincient_flows:brand_validate_slice',
      [],
      new DesignTokens($pages . '/design-tokens.yml', $pages . '/build/tw-palette.json'),
    );
  }

  /**
   * Runs the node over a decoded slice.
   *
   * @param array<string, mixed> $slice
   *   The slice as the tolerant JSON parser hands it over.
   *
   * @return array<string, mixed>
   *   The node's output.
   */
  private function validate(array $slice): array {
    return $this->node()->process(new ParameterBag(['slice' => $slice]));
  }

  /**
   * A valid token survives, and the output stays structured (never a string).
   */
  public function testValidTokensPassThroughAsData(): void {
    $out = $this->validate([
      'tokens_json' => ['brand_primary' => 'oklch(0.62 0.22 40)'],
    ]);

    $this->assertIsArray($out['slice']);
    $this->assertSame(
      ['brand_primary' => 'oklch(0.62 0.22 40)'],
      $out['slice']['tokens_json'],
    );
    $this->assertArrayNotHasKey('rejected', $out['slice']);
  }

  /**
   * No JSON in the answer at all: said as such, not an engine error (A2-03).
   *
   * An empty object stays what it is: the model chose to change nothing.
   */
  public function testAnUnreadableAnswerAsksForAnotherTry(): void {
    $slice = $this->node()->process(new ParameterBag(['slice' => NULL]))['slice'];
    // As a rejection: the brand assistant takes a result without one for done.
    $this->assertSame(['rejected'], array_keys($slice));
    $this->assertStringContainsString('NOTHING was changed', $slice['rejected'][0]['reason']);
    $this->assertStringContainsString('once more', $slice['rejected'][0]['reason']);
    $this->assertSame(['slice' => []], $this->validate([]));
    $type = \Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 7) . '/config/sync/flowdrop_node_type.flowdrop_node_type.aincient_flows_brand_validate_slice.yml');
    $this->assertFalse($type['parameters']['slice']['required'], 'The engine would stop the flow before the node can answer.');
  }

  /**
   * An invalid token is stripped AND reported — never silently dropped.
   *
   * The reason rides back to the orchestrator inside the slice, which is what
   * lets it tell the user the truth instead of claiming success.
   */
  public function testInvalidTokenIsStrippedAndReported(): void {
    $out = $this->validate([
      'tokens_json' => [
        'brand_primary' => 'oklch(0.62 0.22 40)',
        'radius_rounded' => '4px',
      ],
    ]);

    $this->assertSame(['brand_primary'], array_keys($out['slice']['tokens_json']));
    $this->assertCount(1, $out['slice']['rejected']);
    $this->assertSame('radius_rounded', $out['slice']['rejected'][0]['token']);
    $this->assertNotSame('', $out['slice']['rejected'][0]['reason']);
  }

  /**
   * A stringified tokens_json is repaired, not dropped.
   *
   * The tool-arg contract these keys are named after declares them as JSON
   * strings, so specialists nest them as strings often enough to matter.
   */
  public function testStringifiedTokensJsonIsRepaired(): void {
    $out = $this->validate([
      'tokens_json' => '{"brand_primary":"oklch(0.62 0.22 40)"}',
    ]);

    $this->assertSame(
      ['brand_primary' => 'oklch(0.62 0.22 40)'],
      $out['slice']['tokens_json'],
    );
  }

  /**
   * An empty slice is a deliberate no-op and stays one.
   */
  public function testEmptySliceStaysANoop(): void {
    $this->assertSame(['slice' => []], $this->validate([]));
  }

  /**
   * Given a non-slice, the node invents nothing, and does not call it done.
   */
  public function testNonSliceDataIsRejected(): void {
    foreach ([['rationale' => 'I made the palette warmer.'], ['button_radius' => '4px']] as $data) {
      $this->assertSame(['rejected'], array_keys($this->validate($data)['slice']));
    }
  }

}
