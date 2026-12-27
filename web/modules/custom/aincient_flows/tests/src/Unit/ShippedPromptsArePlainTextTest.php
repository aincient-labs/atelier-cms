<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_flows\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A shipped prompt reaches the model as it was written.
 *
 * Twig escapes for HTML by default: a page's quotes became `&quot;` in the
 * prompts of the page and image assistants (fixed 2026-12).
 *
 * @group aincient_flows
 */
final class ShippedPromptsArePlainTextTest extends TestCase {

  public function testNoPromptIsEscapedForHtml(): void {
    $seen = 0;
    foreach (glob(dirname(__DIR__, 7) . '/config/sync/flowdrop_workflow.flowdrop_workflow.*.yml') ?: [] as $file) {
      foreach (Yaml::parseFile($file)['nodes'] ?? [] as $node) {
        $template = $node['data']['config']['template'] ?? NULL;
        if (!is_string($template) || !str_contains($template, '{{')) {
          continue;
        }
        $seen++;
        // What is left outside the parts that are switched off; one without an
        // end reaches to the end.
        $rest = preg_replace('/\{%-?\s*autoescape false\s*-?%\}.*?(\{%-?\s*endautoescape\s*-?%\}|\z)/s', '', $template);
        preg_match_all('/\{\{(.*?)\}\}/s', (string) $rest, $printed);
        foreach ($printed[1] as $expression) {
          $this->assertMatchesRegularExpression('/\|\s*raw\s*-?$/', trim($expression), basename($file) . ", {$node['id']}: put it in {% autoescape false %}, or print it with |raw.");
        }
      }
    }
    $this->assertGreaterThan(8, $seen, 'The prompts of the assistants were found.');
  }

}
