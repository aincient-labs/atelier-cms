<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

/**
 * Derives a meta description from a page's own content.
 *
 * The page a visitor shares or a search engine lists needs a summary even
 * when nobody wrote one: the node default `description: '[node:summary]'`
 * reads the body field, which an aincient_page never has, so a page without
 * its own description rendered none. {@see PageMetatags} uses this as the
 * LAST resort — a description set on the page, or a site default that
 * resolves to text, always wins; nothing here is ever stored.
 *
 * Source order: a blog post's lead, else its Markdown body. A landing page
 * walks its sections from the opener down and takes the first summary-like
 * text — the opener's subheading, a slide's body, else the first text block.
 * The result is plain text (markup and Markdown stripped, entities decoded —
 * agent-written copy often carries `&amp;`) of at most {@see MAX} characters,
 * cut on a whole word.
 *
 * Pure: a schema in, a string out, no Drupal services.
 */
final class MetaDescriptionFallback {

  /**
   * Longest description returned, ellipsis included (search results show ~155–160).
   */
  public const MAX = 155;

  /**
   * A section's own summary props, most summary-like first. Headings and
   * eyebrows are titles, not summaries, so they never qualify.
   */
  private const SECTION_KEYS = ['subheading', 'lead', 'body', 'markdown', 'text', 'description'];

  /**
   * The summary field of a repeatable row (a slide, a feature, a card).
   */
  private const ROW_KEYS = ['body', 'subheading', 'description', 'text'];

  /**
   * The description for a merged page schema, or '' when it has no text.
   */
  public static function derive(array $schema): string {
    foreach (self::candidates($schema) as $raw) {
      $text = self::plain($raw);
      if ($text !== '') {
        return self::truncate($text);
      }
    }
    return '';
  }

  /**
   * Raw source strings in priority order.
   *
   * @return \Generator<string>
   */
  private static function candidates(array $schema): \Generator {
    // Blog (a locked recipe): flat typed fields, no sections.
    if (is_string($schema['lead'] ?? NULL)) {
      yield $schema['lead'];
    }
    if (is_string($schema['body_md'] ?? NULL)) {
      yield self::firstParagraph($schema['body_md']);
    }
    $sections = is_array($schema['sections'] ?? NULL) ? $schema['sections'] : [];
    foreach ($sections as $section) {
      $props = is_array($section['props'] ?? NULL) ? $section['props'] : [];
      foreach (self::SECTION_KEYS as $key) {
        if (is_string($props[$key] ?? NULL)) {
          yield $key === 'markdown' ? self::firstParagraph($props[$key]) : $props[$key];
        }
      }
      // A row list's FIRST row stands for the section: the opening slide of
      // a slides opener carries the page's subheading in its `body`.
      foreach ($props as $rows) {
        if (!is_array($rows) || !array_is_list($rows) || !is_array($rows[0] ?? NULL)) {
          continue;
        }
        foreach (self::ROW_KEYS as $key) {
          if (is_string($rows[0][$key] ?? NULL)) {
            yield $rows[0][$key];
          }
        }
      }
    }
  }

  /**
   * The first paragraph of Markdown that is prose, not a heading or a rule.
   */
  private static function firstParagraph(string $markdown): string {
    foreach (preg_split('/\R\s*\R/', trim($markdown)) ?: [] as $block) {
      $block = trim($block);
      if ($block === '' || preg_match('/^(#{1,6}\s|[-*_]{3,}$|```|<h[1-6])/', $block)) {
        continue;
      }
      return $block;
    }
    return '';
  }

  /**
   * Plain text: Markdown syntax and HTML tags removed, entities decoded,
   * whitespace collapsed.
   */
  public static function plain(string $text): string {
    // Markdown: images and links keep their text, emphasis/code lose their
    // markers, line-leading heading/quote/list markers go.
    $text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? $text;
    $text = preg_replace('/(\*\*|__)(.+?)\1/us', '$2', $text) ?? $text;
    $text = preg_replace('/\*(\S(?:.*?\S)?)\*/us', '$1', $text) ?? $text;
    $text = preg_replace('/`([^`]*)`/u', '$1', $text) ?? $text;
    $text = preg_replace('/^\s*(?:#{1,6}\s+|>\s?|[-*+]\s+|\d+\.\s+)/mu', '', $text) ?? $text;
    // HTML: a tag boundary is a word boundary (`<p>a</p><p>b</p>` → "a b").
    $text = strip_tags(preg_replace('/</', ' <', $text) ?? $text);
    // Entities: decode twice so an over-escaped `&amp;amp;` lands on `&` too.
    $text = html_entity_decode(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    // The tag-boundary space must not sit before punctuation.
    $text = preg_replace('/ ([.,;:!?])/u', '$1', $text) ?? $text;
    return trim($text);
  }

  /**
   * At most {@see MAX} characters, cut on a whole word with an ellipsis.
   */
  public static function truncate(string $text): string {
    if (mb_strlen($text) <= self::MAX) {
      return $text;
    }
    // Room for the ellipsis; back off to the last space so no word is split.
    $cut = mb_substr($text, 0, self::MAX - 1);
    $space = mb_strrpos($cut, ' ');
    if ($space !== FALSE && $space > 0) {
      $cut = mb_substr($cut, 0, $space);
    }
    return rtrim($cut, " \t,;:.-–—") . '…';
  }

}
