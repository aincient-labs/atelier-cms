<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Unit;

use Drupal\aincient_pages\MetaDescriptionFallback;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the meta description derived from a page's own content.
 *
 * @group aincient
 */
final class MetaDescriptionFallbackTest extends TestCase {

  private static function landing(array ...$sections): array {
    return ['type' => 'landing', 'title' => 'T', 'sections' => $sections];
  }

  /**
   * The source a page's description comes from, in priority order.
   */
  #[DataProvider('sources')]
  public function testSource(array $schema, string $expected): void {
    $this->assertSame($expected, MetaDescriptionFallback::derive($schema));
  }

  public static function sources(): array {
    return [
      'hero subheading, not its heading' => [
        self::landing(
          ['component' => 'hero', 'props' => ['eyebrow' => 'Shop', 'heading' => 'Wild prints', 'subheading' => 'Archival nature prints.']],
          ['component' => 'content', 'props' => ['body' => 'Later text.']],
        ),
        'Archival nature prints.',
      ],
      'slides opener: the first slide body' => [
        self::landing(
          ['component' => 'slides', 'props' => ['slides' => [
            ['heading' => 'Waves', 'body' => 'Where the waves set the pace.'],
            ['heading' => 'Wind', 'body' => 'Second slide.'],
          ]]],
        ),
        'Where the waves set the pace.',
      ],
      'opener without text: the first text block below' => [
        self::landing(
          ['component' => 'gallery', 'props' => ['heading' => 'Pictures', 'images' => [['image' => 'media:1']]]],
          ['component' => 'markdown', 'props' => ['markdown' => "## Our story\n\nWe bake **slow** bread. [Visit](/visit)."]],
        ),
        'We bake slow bread. Visit.',
      ],
      'blog lead' => [
        ['type' => 'blog', 'title' => 'T', 'lead' => 'A short lead.', 'body_md' => 'Body.'],
        'A short lead.',
      ],
      'blog body when there is no lead' => [
        ['type' => 'blog', 'title' => 'T', 'body_md' => "# Title\n\nFirst *real* paragraph.\n\nSecond."],
        'First real paragraph.',
      ],
      'no text at all' => [
        self::landing(['component' => 'gallery', 'props' => ['heading' => 'Only a heading']]),
        '',
      ],
      'empty schema' => [[], ''],
    ];
  }

  /**
   * Agent copy is HTML-escaped and may carry markup: the result is plain text.
   */
  public function testPlainTextAndEntities(): void {
    $schema = self::landing(['component' => 'hero', 'props' => [
      'subheading' => "<p>Bread &amp; coffee,</p>\n<p>baked   daily &#8212; since 1998&amp;amp;on</p>",
    ]]);
    $this->assertSame('Bread & coffee, baked daily — since 1998&on', MetaDescriptionFallback::derive($schema));
  }

  /**
   * Long copy is cut on a whole word, ellipsis included in the limit.
   */
  public function testTruncatesOnAWholeWord(): void {
    $text = str_repeat('lorem ipsum ', 30);
    $out = MetaDescriptionFallback::derive(self::landing(['component' => 'hero', 'props' => ['subheading' => $text]]));
    $this->assertLessThanOrEqual(MetaDescriptionFallback::MAX, mb_strlen($out));
    $this->assertStringEndsWith('…', $out);
    $words = explode(' ', mb_substr($out, 0, -1));
    $this->assertSame([], array_diff($words, ['lorem', 'ipsum']), 'no word was split');
  }

  /**
   * Text at the limit is returned whole.
   */
  public function testShortTextIsUntouched(): void {
    $text = str_repeat('a', MetaDescriptionFallback::MAX);
    $this->assertSame($text, MetaDescriptionFallback::truncate($text));
  }

}
