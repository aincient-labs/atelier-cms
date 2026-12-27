<?php

declare(strict_types=1);

namespace Drupal\aincient_brand\WorkingCopy;

use Aincient\PageModel\DesignTokens;
use Drupal\aincient_core\WorkingCopy\WorkingCopyPatch;
use Drupal\aincient_core\WorkingCopy\WorkingCopyApplyResult;
use Drupal\aincient_core\WorkingCopy\WorkingCopyContentInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormat;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormats;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\ChromeRepository;
use Drupal\aincient_pages\SiteIdentity;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * What a brand draft holds and which changes it takes (0671).
 *
 * `{tokens: {<name>: <css>}, identity: {<field>: <text>}, layout: {header: {…},
 * footer: {…}}}`. Every key is always there: an empty token is the shipped
 * value, so two people never clash over a key that comes or goes.
 *
 * Ops: `{op: 'set_tokens', tokens: {…}}`, `{op: 'set_identity', fields: {…}}`
 * and `{op: 'set_layout', header?: {…}, footer?: {…}}`. The web fonts to load
 * are no part of it: they follow from the two font tokens, and a list of both
 * would make the heading font of one person clash with the body font of another.
 */
final class BrandDraftContent implements WorkingCopyContentInterface {

  public const FORMAT = 'brand/1';

  /**
   * The code of every refusal here; the fact `field` names what did not fit.
   */
  public const REFUSED = 'brand_value';

  /**
   * The identity fields and what the studio calls them.
   */
  public const IDENTITY = [
    'name' => 'Name',
    'tagline' => 'Tagline',
    'description' => 'Description',
    'tone' => 'Tone of voice',
    'imagery_style' => 'Imagery style',
    'imagery_avoid' => 'Imagery to avoid',
    'footer_note' => 'Footer note',
    'logo' => 'Logo',
    'logo_dark' => 'Logo for dark backgrounds',
    'favicon' => 'Favicon',
  ];

  public const IMAGES = ['logo', 'logo_dark', 'favicon'];

  /**
   * Texts merged by paragraph; the same list is in `brand-ops.ts`.
   */
  public const LONG = ['description', 'tone', 'imagery_style', 'imagery_avoid'];

  /**
   * The logo's place and size; the rest of the header and footer is Globals'.
   */
  public const LAYOUT = [
    'header' => ['logo_position' => 'Logo position', 'logo_size' => 'Logo size in the header', 'logo_variant' => 'Which logo the header shows'],
    'footer' => ['logo_size' => 'Logo size in the footer', 'logo_variant' => 'Which logo the footer shows'],
  ];

  public function __construct(
    private readonly DesignTokens $tokens,
    private readonly ?EntityTypeManagerInterface $entityTypeManager = NULL,
  ) {}

  public function formats(): WorkingCopyFormats {
    return new WorkingCopyFormats(BrandDraftLifecycle::KIND, [
      new WorkingCopyFormat(self::FORMAT, '0.45.0', 'Design tokens, identity, and the logo in the header and footer.'),
    ]);
  }

  /**
   * The document for what is stored in the three config objects. A stored value
   * the site does not use (it no longer fits its token) shows as not set.
   */
  public function document(array $brand, array $identity, array $chrome): array {
    $fields = array_intersect_key((array) ($identity['guidelines'] ?? []), array_flip(SiteIdentity::GUIDELINE_KEYS)) + array_diff_key($identity, ['guidelines' => 1]);
    return $this->whole(['tokens' => (array) ($brand['tokens'] ?? []), 'identity' => $fields, 'layout' => $chrome]);
  }

  public function apply(WorkingCopyTarget $target, array $document, array $ops, bool $machine = FALSE): WorkingCopyApplyResult {
    $refused = [];
    $exact = TRUE;
    foreach ($ops as $i => $op) {
      $next = $document;
      $why = match ($op['op'] ?? NULL) {
        'set_tokens' => $this->setTokens($next, $op['tokens'] ?? NULL, $exact),
        'set_identity' => $this->setIdentity($next, $op['fields'] ?? NULL),
        'set_layout' => $this->setLayout($next, array_diff_key($op, ['op' => 1])),
        default => self::refuse('op', sprintf('The brand knows no change "%s"; it takes set_tokens, set_identity and set_layout.', is_string($op['op'] ?? NULL) ? $op['op'] : '')),
      };
      if ($why !== NULL) {
        $refused[$i] = $why;
        continue;
      }
      $document = $next;
    }
    return new WorkingCopyApplyResult($document, $refused, $exact);
  }

  private function setTokens(array &$document, mixed $tokens, bool &$exact): ?WorkingCopyRefusal {
    if (!is_array($tokens) || $tokens === []) {
      return self::refuse('tokens', 'set_tokens needs tokens: an object of token names and CSS values.');
    }
    foreach ($tokens as $name => $value) {
      $name = (string) $name;
      if (!is_string($value)) {
        return self::refuse($name, sprintf('The value of %s must be a text.', $name));
      }
      $def = $this->tokens->get($name);
      $why = trim($value) === '' && $def !== NULL && empty($def['derived']) ? NULL : $this->tokens->rejectionReason($name, $value);
      if ($why !== NULL) {
        return self::refuse($name, $why);
      }
      $kept = trim($value) === '' ? '' : $this->tokens->normalize($name, $value);
      $exact = $exact && $kept === $value;
      $document['tokens'][$name] = $kept;
    }
    return NULL;
  }

  private function setIdentity(array &$document, mixed $fields): ?WorkingCopyRefusal {
    if (!is_array($fields) || $fields === []) {
      return self::refuse('fields', 'set_identity needs fields: an object of field names and texts.');
    }
    foreach ($fields as $name => $value) {
      if (!isset(self::IDENTITY[$name])) {
        return self::refuse((string) $name, sprintf('The brand has no field "%s".', $name));
      }
      if (!is_string($value) || (in_array($name, self::IMAGES, TRUE) && !self::isImage($value))) {
        return self::refuse($name, in_array($name, self::IMAGES, TRUE) ? sprintf('The %s must be an image from the Library (media:<id>), or empty.', $name) : sprintf('The value of %s must be a text.', $name));
      }
      $document['identity'][$name] = $value;
    }
    return NULL;
  }

  private function setLayout(array &$document, array $sections): ?WorkingCopyRefusal {
    if ($sections === []) {
      return self::refuse('layout', 'set_layout needs header or footer.');
    }
    foreach ($sections as $section => $settings) {
      if (!isset(self::LAYOUT[$section]) || !is_array($settings) || $settings === []) {
        return self::refuse((string) $section, sprintf('The brand has no layout "%s"; it has header and footer.', $section));
      }
      foreach ($settings as $key => $value) {
        $allowed = isset(self::LAYOUT[$section][$key]) ? ChromeRepository::REGISTRY[$section][$key]['enum'] : [];
        if (!in_array($value, $allowed, TRUE)) {
          return self::refuse("$section.$key", $allowed === [] ? sprintf('%s.%s is not part of the brand.', $section, $key) : sprintf('%s.%s must be one of: %s.', $section, $key, implode(', ', $allowed)));
        }
        $document['layout'][$section][$key] = $value;
      }
    }
    return NULL;
  }

  /**
   * The ops name what they change already.
   */
  public function named(array $ops, array $typed, array $was, array $now): array {
    return $ops;
  }

  /**
   * With the tokens the document came with, no others: a draft from before an
   * update has that day's, and a merge with one more or less would be refused.
   */
  public function validate(WorkingCopyTarget $target, array $document, ?array $like = NULL): array {
    $whole = $this->whole($document);
    $tokens = (array) ($document['tokens'] ?? []);
    return ['tokens' => array_intersect_key($whole['tokens'] + $tokens, $tokens)] + $whole;
  }

  /**
   * Every key there is, in one order, with a value that fits or none.
   */
  public function whole(array $document): array {
    $out = ['tokens' => [], 'identity' => [], 'layout' => []];
    foreach ($this->tokens->all() as $name => $def) {
      if (empty($def['derived'])) {
        $value = $document['tokens'][$name] ?? '';
        $out['tokens'][$name] = is_string($value) && $this->tokens->validate($name, $value) ? $value : '';
      }
    }
    foreach (array_keys(self::IDENTITY) as $name) {
      $value = $document['identity'][$name] ?? '';
      $out['identity'][$name] = is_string($value) && (!in_array($name, self::IMAGES, TRUE) || self::isImage($value)) ? $value : '';
    }
    foreach (self::LAYOUT as $section => $settings) {
      foreach (array_keys($settings) as $key) {
        ['enum' => $allowed, 'default' => $default] = ChromeRepository::REGISTRY[$section][$key];
        $value = $document['layout'][$section][$key] ?? NULL;
        $out['layout'][$section][$key] = in_array($value, $allowed, TRUE) ? $value : $default;
      }
    }
    return $out;
  }

  public function describe(array $before, array $after): array {
    $said = [];
    foreach (self::changed($before, $after) as [$part, $key, $value]) {
      $said[] = ['label' => $this->label($part, $key), 'text' => $this->text($part, $key, $value)];
    }
    return $said;
  }

  /**
   * What differs, value by value.
   *
   * @return list<array{0: string, 1: string, 2: string, 3: string}>
   *   The part (`tokens`, `identity`, `header`, `footer`), the key, the value
   *   and what it was.
   */
  public static function changed(array $before, array $after): array {
    $out = [];
    foreach (['tokens' => ['tokens'], 'identity' => ['identity'], 'header' => ['layout', 'header'], 'footer' => ['layout', 'footer']] as $part => $at) {
      $was = array_reduce($at, static fn(array $in, string $key): array => (array) ($in[$key] ?? []), $before);
      foreach (array_reduce($at, static fn(array $in, string $key): array => (array) ($in[$key] ?? []), $after) as $key => $value) {
        if ((string) $value !== (string) ($was[$key] ?? '')) {
          $out[] = [$part, (string) $key, (string) $value, (string) ($was[$key] ?? '')];
        }
      }
    }
    return $out;
  }

  /**
   * What the studio calls a value.
   */
  public function label(string $part, string $key): string {
    return match ($part) {
      'tokens' => (string) ($this->tokens->get($key)['label'] ?? $key),
      'identity' => self::IDENTITY[$key] ?? $key,
      default => self::LAYOUT[$part][$key] ?? $key,
    };
  }

  /**
   * A value as people read it: "Blue 600" for `var(--color-blue-600)`, the name
   * of the setting it follows, the name of an image.
   */
  public function text(string $part, string $key, string $value): string {
    if ($part === 'identity') {
      if ($value === '' || !in_array($key, self::IMAGES, TRUE)) {
        return $value;
      }
      $media = $this->entityTypeManager?->hasDefinition('media') ? $this->entityTypeManager->getStorage('media')->load(substr($value, 6)) : NULL;
      return $media === NULL ? 'An image that was deleted' : (string) $media->label();
    }
    if ($part !== 'tokens') {
      return ucfirst(str_replace('_', ' ', $value));
    }
    if ($value === '') {
      return 'The shipped value';
    }
    $def = $this->tokens->get($key) ?? [];
    $at = array_search($value, $def['enum'] ?? [], TRUE);
    if ($at !== FALSE) {
      return (string) ($def['enum_labels'][$at] ?? $value);
    }
    if (preg_match('/^var\(\s*--([a-z0-9-]+)\s*\)$/i', $value, $ref)) {
      if (preg_match('/^color-(.+)$/', $ref[1], $colour)) {
        return ucfirst(str_replace('-', ' ', $colour[1]));
      }
      $name = array_search($ref[1], $this->tokens->knownVars(), TRUE);
      return $name === FALSE ? $value : sprintf('The same as “%s”', $this->label('tokens', (string) $name));
    }
    return $value;
  }

  /**
   * One line of the list before Publish: `text` is the new value and, where it
   * is short, the old one; `gone` a text that is not there any more.
   *
   * @return array{text: string, gone: string}
   */
  public function change(string $part, string $key, string $was, string $value): array {
    [$old, $new] = [$this->text($part, $key, $was), $this->text($part, $key, $value)];
    if ($part === 'identity' && !in_array($key, self::IMAGES, TRUE)) {
      return ['text' => $new, 'gone' => $new === '' ? $old : ''];
    }
    return match ('') {
      $new => ['text' => '', 'gone' => $old],
      $old => ['text' => $new, 'gone' => ''],
      default => ['text' => sprintf('%s (was: %s)', $new, $old), 'gone' => ''],
    };
  }

  /**
   * What a list of ops writes, as `part.key` ({@see self::changed()}).
   *
   * @return list<string>
   */
  public static function fields(array $ops): array {
    $out = [];
    foreach ($ops as $op) {
      foreach (['tokens' => $op['tokens'] ?? [], 'identity' => $op['fields'] ?? [], 'header' => $op['header'] ?? [], 'footer' => $op['footer'] ?? []] as $part => $values) {
        foreach (is_array($values) ? array_keys($values) : [] as $key) {
          $out[] = "$part.$key";
        }
      }
    }
    return $out;
  }

  public function isLongText(string $path): bool {
    return in_array($path, array_map(static fn(string $field): string => "identity/$field", self::LONG), TRUE);
  }

  public function writtenFor(string $path): ?string {
    return NULL;
  }

  public function fieldName(array $document, string $path): ?string {
    [$part, $key] = explode('/', $path . '/');
    return $key === '' ? NULL : $this->label($part, WorkingCopyPatch::key($key));
  }

  public function present(array $document): array {
    return $document;
  }

  private static function isImage(string $value): bool {
    return $value === '' || preg_match('/^media:\d+$/', $value) === 1;
  }

  private static function refuse(string $field, string $reason): WorkingCopyRefusal {
    return new WorkingCopyRefusal(self::REFUSED, $reason, ['field' => $field]);
  }

}
