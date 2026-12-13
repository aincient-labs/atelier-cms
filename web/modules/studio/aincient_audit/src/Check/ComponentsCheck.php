<?php

declare(strict_types=1);

namespace Drupal\aincient_audit\Check;

use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Aincient\PageModel\Catalog\EffectiveCatalog;
use Aincient\PageModel\Catalog\PageComponents;
use Aincient\PageModel\ComponentId;
use Drupal\aincient_pages\PageStore;
use Drupal\node\NodeInterface;

/**
 * The components check (pack extension surface, release B).
 *
 * Two kinds of section an owner cannot see from the page itself:
 *
 * - GONE: its component no longer exists on the site (a pack was removed, or
 *   a name stored as `unresolved:`). It does not render, and the next save of
 *   the page drops it — so this is the last place it is visible.
 * - TO SWITCH: it holds the older one of a same-name pair (0539). The page
 *   refuses section edits until the owner agrees to switch them.
 *
 * Read-only; advisory.
 */
final class ComponentsCheck implements CheckInterface {

  use FindingTrait;

  public function __construct(
    private readonly PageStore $store,
    private readonly ComponentCatalogInterface $catalog,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'components';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Components';
  }

  /**
   * {@inheritdoc}
   */
  public function evaluate(NodeInterface $node, array $params = []): array {
    $schema = $this->store->resolve($node);
    $sections = is_array($schema['sections'] ?? NULL) ? array_values(array_filter($schema['sections'], 'is_array')) : [];
    return $this->findingsFor($this->store->components((string) ($schema['type'] ?? '')), $this->catalog->discovered(), $sections);
  }

  /**
   * The findings for one page's sections.
   *
   * @param list<array<string, mixed>> $sections
   *
   * @return list<array<string, mixed>>
   */
  public function findingsFor(PageComponents $components, EffectiveCatalog $discovered, array $sections): array {
    $findings = [];

    // Gone = what the renderer skips: the name discovery gives the section's
    // component is not placeable (PageSpikeController::renderSchema).
    $gone = [];
    $goneIds = [];
    foreach ($sections as $section) {
      $ref = (string) ($section['component'] ?? '');
      if ($ref === '' || $discovered->isPlaceable($components->forDiscovered($ref))) {
        continue;
      }
      $name = ComponentId::short($ref);
      $gone[$name] = ($gone[$name] ?? 0) + 1;
      $goneIds[(string) ($section['id'] ?? '')] = TRUE;
    }
    if ($gone !== []) {
      $count = array_sum($gone);
      $names = implode(', ', array_map(static fn (string $n, int $c): string => $c > 1 ? "$n ($c)" : $n, array_keys($gone), $gone));
      $findings[] = $this->finding(
        'components.gone',
        self::WARN,
        $count === 1 ? '1 section uses a component this site no longer has' : sprintf('%d sections use components this site no longer has', $count),
        sprintf('%s. %s not show on the page, and the next edit to this page removes %s. If a component pack was removed, put it back first to keep %s.', $names, $count === 1 ? 'It does' : 'They do', $count === 1 ? 'it' : 'them', $count === 1 ? 'it' : 'them'),
        'Sections',
        'structure',
      );
    }

    $outdated = array_filter($components->outdated($sections), static fn (array $row): bool => !isset($goneIds[$row['id']]));
    if ($outdated !== []) {
      $byName = [];
      foreach ($outdated as $row) {
        $byName[$row['name']][] = $row;
      }
      foreach ($byName as $name => $rows) {
        $findings[] = $this->finding(
          'components.switch.' . $name,
          self::WARN,
          count($rows) === 1 ? sprintf('1 section uses the older %s', $name) : sprintf('%d sections use the older %s', count($rows), $name),
          sprintf('This page holds %s, but its kind now offers %s under that name. Sections on this page can\'t be added or changed until they are switched: ask the assistant to switch them.', $rows[0]['from'], $rows[0]['to']),
          'Sections',
          'structure',
        );
      }
    }

    if ($findings === []) {
      $findings[] = $this->finding('components.ok', self::PASS, 'Every section has its component', $sections === []
        ? 'This page has no sections yet.'
        : 'Every section uses a component this site has, and the one this page offers under its name.', 'Sections', 'structure');
    }
    return $findings;
  }

}
