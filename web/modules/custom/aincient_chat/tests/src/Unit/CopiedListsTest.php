<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_chat\Unit;

use Drupal\aincient_brand\WorkingCopy\BrandDraftContent;
use Drupal\aincient_core\Context\ContextStore;
use Drupal\aincient_core\ModelRecommendations;
use Drupal\aincient_pages\BrandRepository;
use Drupal\aincient_pages\PageContent;
use Drupal\aincient_pages\SiteIdentity;
use Drupal\aincient_pages\WorkingCopy\PageDraftContent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The lists the browser has a copy of are the server's.
 *
 * A field that only one side knows is never sent, or is refused, and nothing
 * says why. A rule (more than a list) is held together by a file of examples
 * that both sides read instead (docs/one-home.md).
 *
 * @group aincient
 */
final class CopiedListsTest extends TestCase {

  private const MODULES = __DIR__ . '/../../../../..';
  private const CHAT = self::MODULES . '/custom/aincient_chat/chat-ui/src/';
  private const BRAND = self::MODULES . '/studio/aincient_brand/ui/';

  /**
   * @return array<string, array{string, string, list<string>}>
   *   File, the start of the TypeScript list, the server's list.
   */
  public static function lists(): array {
    return [
      'post fields' => [self::CHAT . 'page-ops.ts', 'BLOG_FIELDS: (keyof PageBlog)[] = [', PageContent::BLOG_CONTENT_KEYS],
      'search fields' => [self::CHAT . 'page-ops.ts', 'const META = [', PageContent::META_KEYS],
      'teaser fields' => [self::CHAT . 'page-ops.ts', 'const TEASER = [', PageContent::TEASER_KEYS],
      'long brand texts' => [self::CHAT . 'brand-ops.ts', 'const LONG = [', BrandDraftContent::LONG],
      'site settings' => [self::CHAT . 'chrome-shared.ts', 'SITE_KEYS = [', SiteIdentity::SITE_KEYS],
      'brand steps' => [self::BRAND . 'brand-studio.tsx', 'const STAGE_ORDER = [', BrandRepository::STAGES],
    ];
  }

  #[DataProvider('lists')]
  public function testTheListIsTheServers(string $file, string $start, array $server): void {
    $this->assertSame($server, self::strings($file, $start, ']'));
  }

  /**
   * Keyed lists: the names, in the server's order.
   */
  public function testTheKeysAreTheServers(): void {
    $rank = (new \ReflectionClassConstant(ModelRecommendations::class, 'RANK'))->getValue();
    preg_match_all('/"?([\w-]+)"?: (\d)/', self::block(self::CHAT . 'model-picker.tsx', 'const RANK: Record<string, number> = {', '}'), $found);
    $this->assertSame($rank, array_map(intval(...), array_combine($found[1], $found[2])));

    preg_match_all('/(\w+): "/', self::block(self::BRAND . 'brand-status-proposal.tsx', 'const STAGE_LABEL: Record<string, string> = {', '}'), $found);
    $this->assertSame(BrandRepository::STAGES, $found[1]);
  }

  /**
   * Long texts merge by paragraph: the same paths on both sides.
   */
  public function testTheSameTextsAreLong(): void {
    $ts = self::block(self::CHAT . 'page-ops.ts', 'isLongText: (path) => ', ",\n");
    $this->assertSame('path === "body_md" || /^sections\/[^/]+\/props\//.test(path)', $ts);
    $page = (new \ReflectionClass(PageDraftContent::class))->newInstanceWithoutConstructor();
    foreach (['body_md' => TRUE, 'sections/a/props/text' => TRUE, 'sections/a/component' => FALSE, 'title' => FALSE, 'meta/description' => FALSE] as $path => $long) {
      $this->assertSame($long, $page->isLongText($path), $path);
    }
  }

  /**
   * What the browser offers when the page does not say it: the server's own.
   */
  public function testTheFilesOfferedAreTheServers(): void {
    $offered = self::block(self::CHAT . 'uploads.ts', 'types: kind === "document" ? ', ', max');
    [$documents, $pictures] = array_map(static function (string $list): array {
      preg_match_all('/"(\w+)"/', $list, $found);
      return $found[1];
    }, explode(' : ', $offered));
    $this->assertSame(explode(' ', ContextStore::ALLOWED_DOC_EXTENSIONS), $documents);
    $this->assertSame(explode(' ', ContextStore::ALLOWED_EXTENSIONS), $pictures);
  }

  /**
   * A file of examples that one side stopped reading holds nothing together.
   */
  public function testBothSidesReadTheSharedExamples(): void {
    $read = static fn(string $dir, string $end): string => implode('', array_map(file_get_contents(...), array_keys(iterator_to_array(new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir)), '/' . $end . '$/')))));
    $php = $read(self::MODULES . '/custom/aincient_pages/tests/src/Unit', 'Test\.php');
    $ts = $read(self::CHAT, '\.test\.ts') . $read(self::BRAND, '\.test\.ts');
    $files = glob(self::MODULES . '/custom/aincient_pages/tests/fixtures/*-examples.json');
    $this->assertNotEmpty($files);
    foreach ($files as $file) {
      $this->assertStringContainsString(basename($file, '.json'), $php, 'PHP');
      $this->assertStringContainsString(basename($file), $ts, 'TypeScript');
    }
  }

  /**
   * @return list<string>
   */
  private static function strings(string $file, string $start, string $end): array {
    preg_match_all('/"([^"]*)"/', self::block($file, $start, $end), $found);
    return $found[1];
  }

  private static function block(string $file, string $start, string $end): string {
    $code = file_get_contents($file);
    $at = strpos($code, $start);
    self::assertNotFalse($at, "$start is not in $file any more: point this test at its new place.");
    $from = $at + strlen($start);
    return substr($code, $from, strpos($code, $end, $from) - $from);
  }

}
