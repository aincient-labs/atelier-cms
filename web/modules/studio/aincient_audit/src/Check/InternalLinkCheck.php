<?php

declare(strict_types=1);

namespace Drupal\aincient_audit\Check;

use Aincient\PageModel\ComponentCatalog;
use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\aincient_pages\LinkTarget;
use Drupal\aincient_pages\PageStore;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\node\NodeInterface;

/**
 * The internal-link integrity check.
 *
 * The `links` default policy's logic (DECISIONS 0129). Renders the page
 * chrome-less, pulls every `<a href>` with DOMDocument, and resolves each
 * INTERNAL link against Drupal's router (no HTTP). External links are counted
 * but not fetched (per the no-slow-HTTP decision); fragments/mailto/tel are
 * ignored. A link is "broken" only when no route/alias matches it — access
 * restrictions don't count (we use the access-free validator), so a valid page
 * the operator can't view is not a false positive.
 */
final class InternalLinkCheck implements CheckInterface {

  use FindingTrait;

  public function __construct(
    private readonly PageStore $store,
    private readonly ClassResolverInterface $classResolver,
    private readonly LinkTarget $links,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'links';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Internal links';
  }

  /**
   * {@inheritdoc}
   */
  public function evaluate(NodeInterface $node, array $params = []): array {
    // v1 has no tunable knobs — a broken link is broken at any threshold.
    return $this->evaluateSchema($this->store->installed($this->store->resolve($node)), $node->language()->getId());
  }

  /**
   * The same check over a schema that is not (yet) a stored revision.
   *
   * The page agent's preview_page runs it on the dry-run draft so the agent
   * hears about a dangling `#anchor` or an unresolvable path in the same turn
   * it wrote one — the very findings Checks would report after the save.
   *
   * @param array<string, mixed> $schema
   *   A page schema ({@see PageStore::resolve} shape).
   * @param string|null $langcode
   *   The language to render in; NULL for the current one.
   *
   * @return list<array<string, mixed>>
   *   The findings, as {@see self::evaluate()} returns them.
   */
  public function evaluateSchema(array $schema, ?string $langcode = NULL): array {
    return array_merge($this->scanLinks($schema, $langcode), $this->unlinkedButtons($schema));
  }

  /**
   * A button with a label but no destination (DECISIONS 0576): the page agent
   * leaves an invented link empty and asks; until someone gives it a page, an
   * outside address or a section, this says so. A warning, not a failure: the
   * owner may still be filling it in.
   *
   * @return list<array<string, mixed>>
   */
  private function unlinkedButtons(array $schema): array {
    $locations = [];
    $labels = [];
    foreach ($schema['sections'] ?? [] as $section) {
      $id = (string) ($section['id'] ?? '');
      if (is_array($section['props'] ?? NULL)) {
        $this->walkUnlinked($section['props'], '', $id, $locations, $labels);
      }
    }
    if ($locations === []) {
      return [];
    }
    $unique = array_values(array_unique($labels));
    $one = count($unique) === 1;
    $named = implode(', ', array_map(static fn(string $l): string => '“' . $l . '”', array_slice($unique, 0, 3)));
    return [$this->finding(
      'links.no_destination',
      self::WARN,
      count($locations) === 1 ? 'Button without a destination' : 'Buttons without a destination',
      sprintf('%s %s nowhere to go yet. Give %s a page on this site, an outside web address, or a section on this page.', $named, $one ? 'has' : 'have', count($locations) === 1 ? 'it' : 'each'),
      'Links',
      'content',
      ['action' => 'edit_prop', 'target' => ['locations' => $locations, 'occurrences' => count($locations)], 'aiFixable' => FALSE],
    )];
  }

  /**
   * Recursive step of {@see self::unlinkedButtons}: a label from
   * ComponentCatalog::LINK_LABELS that is set while its link is empty.
   *
   * @param list<array{section: string, prop: string, href: string}> $locations
   * @param list<string> $labels
   */
  private function walkUnlinked(array $props, string $prefix, string $section, array &$locations, array &$labels): void {
    foreach (ComponentCatalog::LINK_LABELS as $urlKey => $labelKey) {
      $label = $props[$labelKey] ?? NULL;
      $url = $props[$urlKey] ?? NULL;
      if (is_string($label) && trim($label) !== '' && (!is_string($url) || trim($url) === '')) {
        $locations[] = ['section' => $section, 'prop' => $prefix === '' ? $urlKey : $prefix . '.' . $urlKey, 'href' => ''];
        $labels[] = trim($label);
      }
    }
    foreach ($props as $key => $value) {
      if (is_array($value)) {
        $this->walkUnlinked($value, $prefix === '' ? (string) $key : $prefix . '.' . $key, $section, $locations, $labels);
      }
    }
  }

  /**
   * The rendered page's links: broken paths, dangling fragments, counts.
   *
   * @return list<array<string, mixed>>
   */
  private function scanLinks(array $schema, ?string $langcode): array {
    $findings = [];
    $html = $this->renderHtml($schema, $langcode);
    if ($html === NULL) {
      $findings[] = $this->finding('links.render', self::WARN, 'No page content to scan', 'This page has no stored schema, so there are no links to check yet.', 'Links', 'content');
      return $findings;
    }

    $hrefs = $this->extractHrefs($html);
    if ($hrefs === []) {
      $findings[] = $this->finding('links.none', self::PASS, 'No links to check', 'This page has no links in its content.', 'Links', 'content');
      return $findings;
    }

    // Every `id` attribute rendered on THIS page — section anchors (DECISIONS
    // 0413, PageSpikeController::anchorSection) and markdown heading slugs
    // (MarkdownRenderer) alike — is what a same-page `#x` fragment resolves
    // against.
    $ids = $this->extractIds($html);

    // One finding per broken PATH (or dangling fragment), however often the
    // page links to it: every href that reduced to the key, and how many
    // links it has (0453 S4 — one fix for every copy).
    $internalOk = 0;
    $external = 0;
    /** @var array<string, array{hrefs: array<string, true>, count: int}> $broken */
    $broken = [];
    /** @var array<string, array{hrefs: array<string, true>, count: int}> $fragments */
    $fragments = [];
    foreach ($hrefs as $href) {
      $kind = $this->links->classify($href);
      if ($kind === 'fragment') {
        $fragment = substr($href, 1);
        if (isset($ids[$fragment])) {
          $internalOk++;
        }
        else {
          $fragments[$fragment]['hrefs'][$href] = TRUE;
          $fragments[$fragment]['count'] = ($fragments[$fragment]['count'] ?? 0) + 1;
        }
        continue;
      }
      // A page token never reaches rendered HTML (it renders as its URL).
      if ($kind === 'skip' || $kind === 'token') {
        continue;
      }
      if ($kind === 'external') {
        $external++;
        continue;
      }
      $path = $this->links->internalPath($href);
      if ($path === NULL) {
        continue;
      }
      // Access-free: a route/alias exists, regardless of who may view it.
      // Note: a cross-page `/other#x` fragment is left unchecked here — we'd
      // need the OTHER page's rendered HTML to validate its ids, which this
      // check (single-page, no-HTTP) doesn't have.
      if (isset($broken[$path])) {
        $broken[$path]['hrefs'][$href] = TRUE;
        $broken[$path]['count']++;
      }
      elseif ($this->links->pathResolves($path)) {
        $internalOk++;
      }
      else {
        $broken[$path] = ['hrefs' => [$href => TRUE], 'count' => 1];
      }
    }

    foreach ($fragments as $fragment => $seen) {
      $href = (string) array_key_first($seen['hrefs']);
      $findings[] = $this->finding('links.fragment:' . $fragment, self::FAIL, 'Dangling in-page link', sprintf('“#%s” points at no section or heading on this page.', $fragment) . $this->timesSuffix($seen['count']), 'Links', 'content', $this->linkRemediation($href, $seen, $schema));
    }
    foreach ($broken as $path => $seen) {
      $href = (string) array_key_first($seen['hrefs']);
      // `content` dimension: the broken href lives in page sections. The
      // repair agent rewrites it at every `target.locations[]` entry in one
      // edit (no manual inline editor for links — AI-only).
      $findings[] = $this->finding('links.broken:' . $path, self::FAIL, 'Broken internal link', sprintf('“%s” does not resolve to a page on this site.', $href) . $this->timesSuffix($seen['count']), 'Links', 'content', $this->linkRemediation($href, $seen, $schema));
    }

    if ($broken === [] && $fragments === []) {
      $findings[] = $this->finding('links.internal_ok', self::PASS, 'Internal links resolve', sprintf('%d internal link%s checked — all valid.', $internalOk, $internalOk === 1 ? '' : 's'), 'Links', 'content');
    }
    if ($external > 0) {
      $findings[] = $this->finding('links.external', self::PASS, 'External links (not fetched)', sprintf('%d external link%s found — listed, not requested.', $external, $external === 1 ? '' : 's'), 'Links', 'content');
    }

    return $findings;
  }

  /**
   * Render the page's stored schema to chrome-less HTML (no persist), or NULL
   * when the page has no schema yet. Reuses the studio's render seam so the
   * markup matches a live page exactly — in the node's OWN language, so a
   * translation's overlay, heading slugs and language-prefixed hrefs are what
   * get checked (a German page is graded on its German links, not the source's).
   * The schema comes from THIS revision ({@see PageStore::resolve}), not the
   * published default: a draft audit must grade the draft's links (0450).
   *
   * @param array<string, mixed> $schema
   *   The revision's resolved schema ({@see PageStore::resolve}).
   * @param string|null $langcode
   *   The node's language (NULL: the current one).
   */
  private function renderHtml(array $schema, ?string $langcode): ?string {
    /** @var \Drupal\aincient_pages\Controller\PageSpikeController $spike */
    $spike = $this->classResolver->getInstanceFromDefinition(PageSpikeController::class);
    return (string) $spike->renderSchema($schema, $langcode)->getContent();
  }

  /**
   * " Linked N times." for a target the page links to more than once.
   */
  private function timesSuffix(int $count): string {
    return $count > 1 ? sprintf(' Linked %d times.', $count) : '';
  }

  /**
   * The remediation for a broken link or dangling fragment: the href, every
   * place in the schema that writes it, and how many links the page has to it.
   *
   * @param array{hrefs: array<string, true>, count: int} $seen
   * @param array<string, mixed> $schema
   *
   * @return array<string, mixed>
   */
  private function linkRemediation(string $href, array $seen, array $schema): array {
    return [
      'action' => 'edit_prop',
      'target' => [
        'href' => $href,
        'locations' => $this->locate($schema, array_keys($seen['hrefs'])),
        'occurrences' => $seen['count'],
      ],
      'aiFixable' => TRUE,
    ];
  }

  /**
   * Where the schema writes any of `$hrefs`: one `{section, prop, href}` per
   * section prop that carries it — as the whole value, a Markdown link target
   * or an HTML `href` — walking nested props (`prop` is a dotted path, e.g.
   * `items.2.url`). A rendered href the schema doesn't spell the same way (a
   * language prefix the renderer added) has no location; the finding still
   * stands on the rendered page.
   *
   * @param array<string, mixed> $schema
   * @param list<string> $hrefs
   *
   * @return list<array{section: string, prop: string, href: string}>
   */
  private function locate(array $schema, array $hrefs): array {
    $out = [];
    foreach ($schema['sections'] ?? [] as $section) {
      $id = (string) ($section['id'] ?? '');
      if ($id === '' || !is_array($section['props'] ?? NULL)) {
        continue;
      }
      $this->walkProps($section['props'], '', $id, $hrefs, $out);
    }
    return $out;
  }

  /**
   * Recursive step of {@see self::locate}.
   *
   * @param array<array-key, mixed> $props
   * @param list<string> $hrefs
   * @param list<array{section: string, prop: string, href: string}> $out
   */
  private function walkProps(array $props, string $prefix, string $section, array $hrefs, array &$out): void {
    foreach ($props as $key => $value) {
      $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
      if (is_array($value)) {
        $this->walkProps($value, $path, $section, $hrefs, $out);
        continue;
      }
      if (!is_string($value) || $value === '') {
        continue;
      }
      foreach ($hrefs as $href) {
        if ($value === $href || str_contains($value, '](' . $href) || str_contains($value, 'href="' . $href . '"')) {
          $out[] = ['section' => $section, 'prop' => $path, 'href' => $href];
          break;
        }
      }
    }
  }

  /**
   * Pull every non-empty `<a href>` out of an HTML document.
   *
   * @return list<string>
   */
  private function extractHrefs(string $html): array {
    if (trim($html) === '') {
      return [];
    }
    $dom = new \DOMDocument();
    $previous = libxml_use_internal_errors(TRUE);
    // The encoding hint keeps DOMDocument from mangling UTF-8 (it assumes
    // Latin-1 otherwise).
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $hrefs = [];
    foreach ($dom->getElementsByTagName('a') as $anchor) {
      // The language switcher (`hreflang` links) points at "this page in
      // another language", built from the CURRENT REQUEST's route — the audit
      // runs outside the page's own route (the report endpoint, a chat turn,
      // drush), so those hrefs name that request (`/de/atelier/chat`), not the
      // page. They aren't page content and no page edit could fix them.
      if ($anchor->hasAttribute('hreflang')) {
        continue;
      }
      $href = trim((string) $anchor->getAttribute('href'));
      if ($href !== '') {
        $hrefs[] = $href;
      }
    }
    return $hrefs;
  }

  /**
   * Every `id` attribute present anywhere in the rendered HTML, as a lookup
   * set (`//*[@id]`) — section-anchor wrappers and markdown heading slugs
   * alike.
   *
   * @return array<string, true>
   */
  private function extractIds(string $html): array {
    if (trim($html) === '') {
      return [];
    }
    $dom = new \DOMDocument();
    $previous = libxml_use_internal_errors(TRUE);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $ids = [];
    $xpath = new \DOMXPath($dom);
    foreach ($xpath->query('//*[@id]') as $node) {
      $id = trim($node->getAttribute('id'));
      if ($id !== '') {
        $ids[$id] = TRUE;
      }
    }
    return $ids;
  }

}
