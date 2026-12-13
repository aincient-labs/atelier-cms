<?php

declare(strict_types=1);

namespace Drupal\aincient_audit\Check;

use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\aincient_pages\PageStore;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\node\NodeInterface;

/**
 * The heading-levels check (atelier-cms#51, first slice).
 *
 * Renders the page chrome-less — the same render the links check scans — and
 * reads its `<h1>`…`<h6>` in document order. Screen readers and search engines
 * read a page's outline from these levels, so three shapes are flagged:
 *
 * - no `<h1>`: the page has no main heading;
 * - more than one `<h1>`: two sections each claim to be the page's title;
 * - a skipped level going down (an `<h2>` followed by an `<h4>`): the outline
 *   has a hole. Going back up any number of levels is normal and not flagged.
 *
 * Advisory only, and with no remediation yet: which level a section renders is
 * the component's, and choosing it is the rest of #51 (a study).
 */
final class HeadingLevelsCheck implements CheckInterface {

  use FindingTrait;

  public function __construct(
    private readonly PageStore $store,
    private readonly ClassResolverInterface $classResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'headings';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Heading levels';
  }

  /**
   * {@inheritdoc}
   */
  public function evaluate(NodeInterface $node, array $params = []): array {
    $schema = $this->store->resolve($node);
    if (!is_array($schema) || $schema === []) {
      return [$this->finding('headings.render', self::WARN, 'No page content to scan', 'This page has no stored content, so there are no headings to check yet.', 'Headings', 'structure')];
    }
    // An empty page has nothing to outline yet; "no main heading" would be
    // true and useless there.
    if (($schema['sections'] ?? []) === []) {
      return [$this->finding('headings.empty', self::PASS, 'No sections yet', 'Add sections to this page and their headings are checked here.', 'Headings', 'structure')];
    }
    $spike = $this->classResolver->getInstanceFromDefinition(PageSpikeController::class);
    $html = (string) $spike->renderSchema($schema, $node->language()->getId())->getContent();
    return $this->findingsFor(self::headings($html));
  }

  /**
   * The findings for a page's headings, in order.
   *
   * @param list<array{level: int, text: string}> $headings
   *
   * @return list<array<string, mixed>>
   */
  public function findingsFor(array $headings): array {
    $findings = [];
    $h1 = array_values(array_filter($headings, static fn (array $h): bool => $h['level'] === 1));

    if ($h1 === []) {
      $findings[] = $this->finding('headings.no_h1', self::WARN, 'No main heading', 'Nothing on this page is marked as its main heading (H1). Screen readers and search engines use it to tell what the page is about — usually the hero\'s title.', 'Headings', 'structure');
    }
    elseif (count($h1) > 1) {
      $texts = implode('”, “', array_map(static fn (array $h): string => $h['text'], $h1));
      $findings[] = $this->finding('headings.many_h1', self::WARN, sprintf('%d main headings', count($h1)), sprintf('“%s” are all marked as the page\'s main heading (H1). A page reads best with one.', $texts), 'Headings', 'structure');
    }

    $seen = [];
    $previous = 0;
    foreach ($headings as $heading) {
      $level = $heading['level'];
      if ($previous > 0 && $level > $previous + 1) {
        $key = $previous . '-' . $level;
        if (!isset($seen[$key])) {
          $seen[$key] = TRUE;
          $findings[] = $this->finding(
            'headings.skip.' . $key,
            self::WARN,
            sprintf('Heading level skipped: H%d to H%d', $previous, $level),
            sprintf('“%s” is an H%d right after an H%d, so the outline jumps a level. Readers who move through a page by its headings may think something is missing.', $heading['text'], $level, $previous),
            $heading['text'],
            'structure',
          );
        }
      }
      $previous = $level;
    }

    if ($findings === []) {
      $findings[] = $this->finding('headings.ok', self::PASS, 'Headings are in order', $headings === []
        ? 'This page has no headings.'
        : sprintf('One main heading and %d more, with no levels skipped.', count($headings) - 1), 'Headings', 'structure');
    }
    return $findings;
  }

  /**
   * Every `<h1>`…`<h6>` in the HTML, in document order.
   *
   * @return list<array{level: int, text: string}>
   */
  public static function headings(string $html): array {
    if (trim($html) === '') {
      return [];
    }
    $doc = new \DOMDocument();
    $previous = libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $out = [];
    $xpath = new \DOMXPath($doc);
    foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') ?: [] as $node) {
      $text = trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
      if (mb_strlen($text) > 80) {
        $text = mb_substr($text, 0, 79) . '…';
      }
      $out[] = ['level' => (int) substr($node->nodeName, 1), 'text' => $text === '' ? '(empty heading)' : $text];
    }
    return $out;
  }

}
