<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_chat\Unit;

use Drupal\aincient_chat\Chat\BrandTurnContext;
use Drupal\aincient_chat\Chat\ChatContext;
use Drupal\aincient_chat\Chat\ContextPolicy;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Language\Language;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Tests\UnitTestCase;

/**
 * The exact words the assistant gets about the page, the brand and the menu.
 *
 * @group aincient_chat
 */
final class ChatContextTest extends UnitTestCase {

  /**
   * The variables of one request, without the policy that is always there.
   */
  private function variables(array $payload): array {
    \Drupal::setContainer(new ContainerBuilder());
    $languages = $this->createMock(LanguageManagerInterface::class);
    $languages->method('getDefaultLanguage')->willReturn(new Language(['id' => 'en', 'name' => 'English']));
    $languages->method('getLanguage')->willReturnCallback(static fn(string $id): ?Language => $id === 'de' ? new Language(['id' => 'de', 'name' => 'German']) : NULL);
    $variables = (new ChatContext(new BrandTurnContext(NULL, NULL), $languages))->variables($payload);
    $this->assertSame(ContextPolicy::TEXT, $variables['context_policy']);
    unset($variables['context_policy']);
    return $variables;
  }

  /**
   * A page, its kind, its node and the shared draft it is in.
   */
  public function testPage(): void {
    $schema = ['type' => 'landing', 'title' => 'Café', 'sections' => [['id' => 'a', 'component' => 'hero', 'props' => ['heading' => 'Hi/there']]]];
    $this->assertSame([
      'live_page_state' => '{"type":"landing","title":"Café","sections":[{"id":"a","component":"hero","props":{"heading":"Hi/there"}}]}',
      'page_kind' => 'landing',
      'working_node_id' => 5,
      'working_draft' => 3,
      'working_langcode' => 'en',
      'working_draft_version' => 9,
    ], $this->variables(['page_context' => ['schema' => $schema], 'working_node' => ['nid' => '5', 'langcode' => ' en ', 'draft' => 3, 'draft_version' => 9]]));
    // A block's draft is not handed on, an open choice is.
    $this->assertSame(['working_node_id' => 7, 'working_draft_undecided' => TRUE], $this->variables(['working_node' => ['nid' => 7, 'doc' => 'block', 'draft' => 3, 'draft_undecided' => TRUE]]));
  }

  /**
   * A translation says into which language, and whether the layout is locked.
   */
  public function testTranslation(): void {
    $page = static fn(string $mode, string $langcode = 'de'): array => ['page_context' => ['schema' => ['type' => 'blog', 'title' => 'x'], 'langcode' => $langcode, 'mode' => $mode]];
    $locked = $this->variables($page('symmetric'))['translation_directive'];
    $this->assertStringStartsWith('TRANSLATING — the studio is editing the German (de) TRANSLATION of this page (layout mode: symmetric). The copy in LIVE PAGE STATE is shown in the source language (English) as a fallback', $locked);
    $this->assertStringContainsString('INHERITED and LOCKED in symmetric mode', $locked);
    $this->assertStringNotContainsString('LOCKED', $this->variables($page('asymmetric'))['translation_directive']);
    $this->assertArrayNotHasKey('translation_directive', $this->variables($page('symmetric', 'xx')));
  }

  /**
   * The brand draft, the menus and the open picture.
   */
  public function testBrandMenuAndPicture(): void {
    $this->assertSame("- --primary = #112233\n- web fonts loaded: Inter", $this->variables(['brand_context' => ['overrides' => ['--primary' => '#112233'], 'fonts' => ['Inter']]])['live_preview_state']);
    $preset = fn(mixed $preset): string => $this->variables(['brand_context' => ['overrides' => ['--primary' => '#112233'], 'preset' => $preset]])['live_preview_state'];
    $this->assertStringStartsWith('- starting preset: the user picked "Editorial"', $preset(['label' => 'Editorial', 'changed' => 0]));
    $this->assertStringNotContainsString('changed since', $preset(['label' => 'Editorial', 'changed' => 0]));
    $this->assertStringContainsString('2 of its values were changed since', $preset(['label' => 'Editorial', 'changed' => 2]));
    $this->assertStringEndsWith("\n- --primary = #112233", $preset(['label' => 'Editorial', 'changed' => 0]));
    foreach (['x', [], ['label' => ''], ['label' => ['x']], ['label' => "a\nb"]] as $bad) {
      $this->assertSame('- --primary = #112233', $preset($bad));
    }
    $state = $this->variables(['chrome_context' => [
      'identity' => ['guidelines' => ['name' => 'A', 'tone' => 'calm'], 'footer_note' => 'n'],
      'menus' => ['main' => [['title' => 'Home', 'url' => '/', 'enabled' => TRUE]], 'footer' => []],
    ]])['live_chrome_state'];
    $this->assertStringStartsWith("- identity.name = A\n- identity.tone = calm\n- identity.footer_note = n\n", $state);
    $this->assertStringContainsString('- menu.main (header):', $state);
    $this->assertSame(['current_image' => 'media:12'], $this->variables(['media_context' => ' media:12 ']));
    $this->assertSame([], $this->variables(['media_context' => 'x', 'page_context' => 'x', 'brand_context' => 3, 'chrome_context' => [], 'working_node' => 'x']));
  }

}
