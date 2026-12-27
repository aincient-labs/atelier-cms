<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The drafts engine works for any kind of document (0644, 0648): nothing in it
 * names a node, a language or the pages module. What only a page knows belongs
 * to its kind.
 *
 * @group aincient_core
 */
final class DraftEngineKnowsNoPageTest extends TestCase {

  public function testTheEngineNamesNoNodeAndNoLanguage(): void {
    $dir = dirname(__DIR__, 3) . '/src/WorkingCopy';
    $files = array_merge(glob($dir . '/Engine/*.php'), glob($dir . '/Access/*.php'));
    $this->assertGreaterThan(15, count($files));
    $found = [];
    foreach ($files as $file) {
      foreach (file($file) as $i => $line) {
        if (preg_match('/\b(node|nid|vid)s?\b|node_?id|Drupal\\\\node|NodeInterface|lang(code|uage)|translat|aincient_pages/i', $line)) {
          $found[] = basename($file) . ':' . ($i + 1) . ' ' . trim($line);
        }
      }
    }
    $this->assertSame([], $found);
  }

  /**
   * Nor do its sentences say what kind of document it is (h-4a2): only the
   * kind, and the console, know the word people use.
   */
  public function testItsSentencesNameNoPage(): void {
    $dir = dirname(__DIR__, 3) . '/src';
    $found = [];
    foreach ([...glob($dir . '/WorkingCopy/*.php'), ...glob($dir . '/WorkingCopy/{Engine,Access}/*.php', GLOB_BRACE), $dir . '/Controller/DraftsController.php'] as $file) {
      foreach (token_get_all(file_get_contents($file)) as $token) {
        if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE) && preg_match('/\bpages?\b.* | .*\bpages?\b/i', $token[1])) {
          $found[] = basename($file) . ':' . $token[2] . ' ' . $token[1];
        }
      }
    }
    $this->assertSame([], $found);
  }

}
