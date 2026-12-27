<?php

declare(strict_types=1);

namespace Aincient\PageModel;

/**
 * How a prop looks in the generated component form: its label, its help line
 * and the text control (DECISIONS 0667).
 *
 * For PEOPLE only. {@see ComponentCatalog::PROP_VOCAB} is the assistant's
 * wording and never reaches the form; the prop names, the stored pages and the
 * assistant's vocabulary do not change with a label here.
 *
 * One entry per prop word, because a word means the same on every component. A
 * row field may differ from its word: `<rows prop>.<field>` wins over `<field>`.
 */
final class FieldTable {

  /**
   * One line of writing (spell check on).
   */
  public const LINE = 'line';

  /**
   * One line that is not language: a slug, a count, a price, a symbol.
   */
  public const RAW = 'raw';

  /**
   * Writing that can wrap: a box that grows. Its template MUST print the value
   * with `inline_md`, which shows a new line as a line break.
   */
  public const MULTILINE = 'multiline';

  /**
   * A whole number between the entry's `min` and `max`.
   */
  public const NUMBER = 'number';

  /**
   * Markdown source with headings and lists.
   */
  public const MARKDOWN = 'markdown';

  /**
   * One symbol, picked from a grid or typed.
   */
  public const ICON = 'icon';

  private const TONES = ['default' => 'Plain', 'muted' => 'Soft', 'brand' => 'Brand colour', 'inverted' => 'Contrast'];

  /**
   * {word | rows.field: {label, control?, help?, add?}}. No control = `line`
   * (ignored by pickers, menus and checkboxes); `add` = a rows prop's button;
   * `options` = a menu's choices by value (none = the value itself); `default` =
   * what an unset prop comes out as when the SDC declares no default.
   */
  public const FIELDS = [
    // Text.
    'eyebrow' => ['label' => 'Small line above the heading'],
    'heading' => ['label' => 'Heading'],
    'subheading' => ['label' => 'Sub-heading', 'control' => self::MULTILINE],
    'title' => ['label' => 'Title'],
    'body' => ['label' => 'Text', 'control' => self::MULTILINE],
    'markdown' => ['label' => 'Text', 'control' => self::MARKDOWN, 'help' => 'Markdown: ## for a heading, - for a list, **bold**, [link](/page).'],
    'caption' => ['label' => 'Caption', 'control' => self::MULTILINE],
    'label' => ['label' => 'Label'],
    'placeholder' => ['label' => 'Hint inside the email box'],
    // Buttons and links.
    'cta_label' => ['label' => 'Button text'],
    'cta_url' => ['label' => 'Button link'],
    'secondary_label' => ['label' => 'Second button text'],
    'secondary_url' => ['label' => 'Second button link'],
    'url' => ['label' => 'Link'],
    // Pictures and references.
    'image' => ['label' => 'Image'],
    'avatar' => ['label' => 'Photo'],
    'entity' => ['label' => 'Page or article to show'],
    'ref' => ['label' => 'Reusable block'],
    // Looks and behaviour.
    'variant' => ['label' => 'Layout'],
    'tone' => ['label' => 'Background', 'options' => self::TONES],
    'card_tone' => ['label' => 'Card background', 'options' => self::TONES],
    'columns' => ['label' => 'Columns'],
    'fit' => ['label' => 'Image fit', 'options' => ['crop' => 'Crop to fill', 'whole' => 'Show whole'], 'default' => 'crop'],
    'size' => ['label' => 'Logo size', 'default' => 'medium'],
    'height' => ['label' => 'Height', 'options' => ['full' => 'Full screen']],
    'exclusive' => ['label' => 'Open one panel at a time'],
    'lightbox' => ['label' => 'Open images full size on click'],
    'autoplay' => ['label' => 'Move to the next slide by itself'],
    'overlay' => ['label' => 'Darken the picture behind the text'],
    'anchor' => ['label' => 'Link name for this section', 'control' => self::RAW, 'help' => 'Lets a link jump here: "pricing" is reached as #pricing.'],
    // Listings.
    'mode' => ['label' => 'Show as', 'options' => ['strip' => 'A few posts', 'index' => 'The full list']],
    'source' => ['label' => 'What to list', 'default' => 'blog'],
    'sort' => ['label' => 'Order', 'options' => ['newest' => 'Newest first', 'oldest' => 'Oldest first'], 'default' => 'newest'],
    'limit' => ['label' => 'Number of posts', 'control' => self::NUMBER, 'min' => 1, 'max' => ComponentCatalog::COLLECTION_MAX, 'help' => 'Up to 48. Empty shows 3.'],
    'per_page' => ['label' => 'Posts before "Load more"', 'control' => self::NUMBER, 'min' => 1, 'max' => ComponentCatalog::COLLECTION_MAX, 'help' => 'Up to 48. Empty shows 12.'],
    // Rows.
    'features' => ['label' => 'Features', 'add' => 'Add feature'],
    'items' => ['label' => 'Numbers', 'add' => 'Add number'],
    'logos' => ['label' => 'Logos', 'add' => 'Add logo'],
    'images' => ['label' => 'Images', 'add' => 'Add image'],
    'quotes' => ['label' => 'Quotes', 'add' => 'Add quote'],
    'members' => ['label' => 'People', 'add' => 'Add person'],
    'tiers' => ['label' => 'Plans', 'add' => 'Add plan'],
    'questions' => ['label' => 'Questions', 'add' => 'Add question'],
    'cards' => ['label' => 'Cards', 'add' => 'Add card'],
    'slides' => ['label' => 'Slides', 'add' => 'Add slide'],
    'panels' => ['label' => 'Panels', 'add' => 'Add panel'],
    // Row fields.
    // Another component's `icon` may be a name: it asks for the grid itself.
    'icon' => ['label' => 'Icon', 'control' => self::RAW, 'help' => 'One symbol or emoji.'],
    'features.icon' => ['label' => 'Icon', 'control' => self::ICON],
    // No help line: it would repeat in every row.
    'features.body' => ['label' => 'Text', 'control' => self::MULTILINE],
    'cards.body' => ['label' => 'Text', 'control' => self::MULTILINE],
    'slides.body' => ['label' => 'Text', 'control' => self::MULTILINE],
    'name' => ['label' => 'Name'],
    'logos.name' => ['label' => 'Name', 'help' => 'Also read out as the image description.'],
    'value' => ['label' => 'Number', 'control' => self::RAW],
    'items.label' => ['label' => 'What it counts'],
    'quote' => ['label' => 'Quote', 'control' => self::MULTILINE],
    'author' => ['label' => 'Name'],
    'role' => ['label' => 'Role'],
    'bio' => ['label' => 'About', 'control' => self::MULTILINE],
    'question' => ['label' => 'Question'],
    'answer' => ['label' => 'Answer', 'control' => self::MULTILINE],
    'price' => ['label' => 'Price', 'control' => self::RAW],
    'period' => ['label' => 'Billing period'],
    'description' => ['label' => 'Description', 'control' => self::MULTILINE],
    'tiers.features' => ['label' => "What's included", 'help' => 'One per line.'],
    'featured' => ['label' => 'Highlight this plan'],
  ];

  /**
   * Choices of the built-in components' own layouts, by component. A pack may
   * use the same word for another layout, so these are never shared.
   */
  public const VARIANTS = [
    'hero' => ['centered' => 'Text only', 'split' => 'Text and image'],
    'content' => ['image-right' => 'Image on the right', 'image-left' => 'Image on the left', 'text-only' => 'Text only'],
    'divider' => ['line' => 'Line', 'space' => 'Empty space', 'label' => 'Line with a label'],
    'gallery' => ['grid' => 'Grid', 'carousel' => 'One at a time'],
  ];

  /**
   * What a component may say about its own field.
   */
  public const OWN_KEYS = ['label', 'help', 'control', 'options'];

  /**
   * The text controls a component may ask for.
   */
  public const CONTROLS = [self::LINE, self::RAW, self::MULTILINE, self::NUMBER, self::MARKDOWN, self::ICON];

  /**
   * The form entry of a prop, or of a field inside the rows prop $rows.
   *
   * The component's own words win, then its SDC schema (`title`, the type, the
   * choices), then this table. A word nobody describes gets its name as the
   * label and one line.
   *
   * @param string $name
   *   The prop or row field.
   * @param string|null $rows
   *   The rows prop it is a field of.
   * @param array $own
   *   The component's `fields` entry for it.
   * @param array $schema
   *   Its {@see PropSchema::describe()} entry.
   *
   * @return array{label: string, control: string, help?: string, add?: string, options?: array<string, string>, default?: string, min?: int|float, max?: int|float, decimal?: true}
   */
  public static function field(string $name, ?string $rows = NULL, array $own = [], array $schema = []): array {
    $entry = ($rows !== NULL ? self::FIELDS["$rows.$name"] ?? NULL : NULL)
      ?? self::FIELDS[$name]
      ?? ['label' => ucfirst(str_replace('_', ' ', $name))];
    $type = $schema['type'] ?? '';
    // The component's type wins over the word: another component's `limit` may
    // be a sentence.
    if ($type === 'string' && ($entry['control'] ?? '') === self::NUMBER) {
      unset($entry['control'], $entry['min'], $entry['max'], $entry['help']);
    }
    elseif ($type === 'integer' || $type === 'number') {
      $entry = ['control' => self::NUMBER]
        + array_intersect_key($schema, ['min' => 1, 'max' => 1])
        + ($type === 'number' ? ['decimal' => TRUE] : [])
        + array_diff_key($entry, ['min' => 1, 'max' => 1]);
    }
    if (isset($schema['title'])) {
      $entry['label'] = $schema['title'];
    }
    if (isset($schema['options'])) {
      $entry['options'] = $schema['options'];
    }
    foreach (self::own($own) as $key => $value) {
      $entry[$key] = $value;
    }
    return $entry + ['control' => self::LINE];
  }

  /**
   * The usable part of a component's `fields` entry.
   */
  private static function own(array $own): array {
    $clean = [];
    foreach (['label', 'help'] as $key) {
      if (is_string($own[$key] ?? NULL) && trim($own[$key]) !== '') {
        $clean[$key] = trim($own[$key]);
      }
    }
    if (in_array($own['control'] ?? NULL, self::CONTROLS, TRUE)) {
      $clean['control'] = $own['control'];
    }
    if (is_array($own['options'] ?? NULL)) {
      $clean['options'] = array_map('strval', array_filter($own['options'], 'is_scalar'));
    }
    return $clean;
  }

  /**
   * Whether somebody gave this field a label (else the form shows its name).
   */
  public static function isLabelled(string $name, ?string $rows, array $own, array $schema): bool {
    return isset(self::own($own)['label']) || isset($schema['title']) || isset(self::FIELDS[$name]) || ($rows !== NULL && isset(self::FIELDS["$rows.$name"]));
  }

}
