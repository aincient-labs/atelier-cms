<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Aincient\PageModel\ComponentId;
use Drupal\aincient_pages\PageContent;

/**
 * The two ways a page's document names its components: in full as it is
 * stored, and short as an editor works with it.
 */
final class PageDraftNames {

  public function __construct(private readonly PageContent $content) {}

  /**
   * The names an editor uses: a component by its short name where that means
   * it today, in full where it is the other one of a same-name pair (0539).
   */
  public function present(array $document): array {
    return self::mapComponents($document, $this->content->components((string) ($document['type'] ?? ''))->canonical(...));
  }

  /**
   * As drafts are stored, and pages too (0536): components by their full id.
   * A short name would mean another component, with other fields, once the
   * owner picks the other one of a pair, and the next edit would drop the
   * section's text.
   */
  public function stored(array $document): array {
    return self::mapComponents($document, $this->content->components((string) ($document['type'] ?? ''))->resolve(...));
  }

  private static function mapComponents(array $document, callable $map): array {
    foreach (is_array($document['sections'] ?? NULL) ? $document['sections'] : [] as $i => $section) {
      if (!is_array($section)) {
        continue;
      }
      if (is_string($section['component'] ?? NULL)) {
        $section['component'] = $map($section['component']);
      }
      if (is_array($section['props'] ?? NULL)) {
        // An accordion's panels hold components of their own.
        $section['props'] = ComponentId::mapContent(['slots' => [$section['props']]], $map)['slots'][0];
      }
      $document['sections'][$i] = $section;
    }
    return $document;
  }

}
