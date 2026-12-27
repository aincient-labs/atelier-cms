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
 *   a name stored as `unresolved:`). It does not render; the page keeps it
 *   until somebody removes or replaces it (0645).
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
        $count === 1
          ? sprintf('%s. It does not show on the page, but its content is kept. Put the component pack back to show it again, or replace or remove the section.', $names)
          : sprintf('%s. They do not show on the page, but their content is kept. Put the component pack back to show them again, or replace or remove the sections.', $names),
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
          sprintf('This page holds %s, but its kind now offers %s under that name. Sections on this page can\'t be added or changed until they are switched: ask the assistant to switch them, or swap every page at once in the Components studio.', $rows[0]['from'], $rows[0]['to']),
          'Sections',
          'structure',
        );
      }
    }

    // HIDDEN IMAGE (D-04, C-08): a Centered hero never shows an image, so one
    // stored on it (saved before the studio stopped offering it) is invisible.
    // The page is not changed for the owner; this says so, and the row jumps
    // to the section.
    foreach ($sections as $section) {
      if (!$this->isCenteredHeroWithImage($components, $section)) {
        continue;
      }
      $id = (string) ($section['id'] ?? '');
      $findings[] = $this->finding(
        'components.hidden_image.' . ($id !== '' ? $id : 'hero'),
        self::WARN,
        'This hero\'s image isn\'t shown',
        'This hero\'s image isn\'t shown. Use a Slides section to show it.',
        'Sections',
        'structure',
        $id === '' ? NULL : [
          'action' => 'none',
          'target' => ['locations' => [['section' => $id, 'prop' => 'image', 'href' => '']]],
          'aiFixable' => FALSE,
        ],
      );
    }

    if ($findings === []) {
      $findings[] = $this->finding('components.ok', self::PASS, 'Every section has its component', $sections === []
        ? 'This page has no sections yet.'
        : 'Every section uses a component this site has, and the one this page offers under its name.', 'Sections', 'structure');
    }
    return $findings;
  }

  /**
   * Whether a section is a Centered hero (an absent variant is Centered, the
   * SDC default) that stores an image it never renders.
   *
   * @param array<string, mixed> $section
   */
  private function isCenteredHeroWithImage(PageComponents $components, array $section): bool {
    if (ComponentId::short($components->forDiscovered((string) ($section['component'] ?? ''))) !== 'hero') {
      return FALSE;
    }
    $props = is_array($section['props'] ?? NULL) ? $section['props'] : [];
    $variant = is_string($props['variant'] ?? NULL) && $props['variant'] !== '' ? $props['variant'] : 'centered';
    $image = $props['image'] ?? NULL;
    return $variant === 'centered' && is_string($image) && trim($image) !== '';
  }

}
