<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_components\Controller;

use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Drupal\aincient_pages\Catalog\KindCheck;
use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\ComponentId;
use Drupal\aincient_pages\Entity\PageKindInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Components studio's per-kind scope (DECISIONS 0455, P1b).
 *
 * One "Applies to" entry per kind from the registry — no kind is named here.
 * A kind narrows the site's palette further: an allow/deny choice for
 * components ("New components from packs: allowed automatically / off until I
 * allow them"), per-component variants + tones, a required opener and
 * per-component limits. Recipe kinds (blog) have a fixed layout and refuse
 * edits. Kinds are site-owned config, config_ignore-fenced, so a save survives
 * the import every appliance upgrade runs.
 *
 * `check` is the dry run: KindCheck over UNSAVED changes (a kind draft or a
 * site-constraint draft), so the studio lists affected pages BEFORE Publish.
 */
final class KindController implements ContainerInjectionInterface {

  public function __construct(
    private readonly ComponentCatalogInterface $catalog,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly KindCheck $kindCheck,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('aincient_pages.catalog'),
      $container->get('entity_type.manager'),
      $container->get('config.factory'),
      $container->get('aincient_pages.kind_check'),
    );
  }

  /**
   * The "Applies to" menu: every kind (pages + fragments) with its regime and
   * how many pages it has.
   *
   * @return list<array{id: string, label: string, mode: string, fragment: bool, count: int}>
   */
  public function scopes(): array {
    $counts = $this->kindCounts();
    $out = [];
    foreach ($this->catalog->kinds(TRUE) as $id => $kind) {
      $out[] = [
        'id' => (string) $id,
        'label' => (string) $kind['label'],
        'mode' => (string) $kind['mode'],
        'fragment' => !empty($kind['fragment']),
        'count' => $counts[$id] ?? 0,
      ];
    }
    return $out;
  }

  /**
   * GET /atelier/constraint/kind/{kind} — one kind's stored settings + its
   * compiled palette.
   */
  public function state(string $kind): JsonResponse {
    if (!isset($this->catalog->kinds(TRUE)[$kind])) {
      return new JsonResponse(['error' => sprintf('No page kind "%s".', $kind)], 404);
    }
    return new JsonResponse($this->kindState($kind));
  }

  /**
   * POST /atelier/constraint/kind/{kind}/save.
   *
   * Body: `{ include_new?: bool, components?: {name: {variants?, tones?}},
   * removed?: string[], opener?: string, limits?: {name: int} }` — each
   * provided key replaces the stored one. A recipe kind refuses (422).
   */
  public function save(string $kind, Request $request): JsonResponse {
    $data = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($data)) {
      return new JsonResponse(['error' => 'Body must be a JSON object.'], 400);
    }
    if (!isset($this->catalog->kinds(TRUE)[$kind])) {
      return new JsonResponse(['error' => sprintf('No page kind "%s".', $kind)], 404);
    }
    $values = $this->cleanKindValues($data);
    if (is_string($values)) {
      return new JsonResponse(['error' => $values], 422);
    }
    $picks = $this->cleanPairPicks($data['pair_picks'] ?? NULL);
    if (is_string($picks)) {
      return new JsonResponse(['error' => $picks], 422);
    }
    $entity = $this->kindEntity($kind);
    if (!$entity->isComposition()) {
      return new JsonResponse(['error' => 'This kind has a fixed layout — there is nothing to place.'], 422);
    }
    // Stored ids are full (DECISIONS 0536); the studio speaks short names.
    // A short name keeps the provider the kind already stores for it (0539).
    $current = array_merge(array_map('strval', array_keys($entity->components())), array_map('strval', array_keys($entity->limits())), $entity->removed(), [(string) $entity->opener()]);
    // A pair pick (release B) goes last, so every short name of that pair in
    // this save (components, limits, removed, opener) takes the picked member.
    $providers = ComponentId::providersPreferring(ComponentId::providers($this->catalog->discovered()), array_merge($current, array_values($picks)));
    $written = [];
    $stored = $this->withPairNamings(ComponentId::qualifyKind($values, $providers), $entity, $picks, $written);
    foreach ($stored as $key => $value) {
      $entity->set($key, $value);
    }
    $entity->save();
    $this->catalog->reset();
    // A pick for a component the kind does not offer writes nothing: it is
    // not reported as applied.
    return new JsonResponse(['applied' => array_keys($values + ($written === [] ? [] : ['pair_picks' => TRUE]))] + $this->kindState($kind));
  }

  /**
   * POST /atelier/constraint/check — the dry run over unsaved changes.
   *
   * Body: `{ scope: 'site' | <kind id>, draft: {...} }` — for `site` the draft
   * is a full site-constraint payload (every kind is checked under it); for a
   * kind it is that kind's values (only that kind is checked). Returns the
   * affected pages and blocks, one row per impact.
   */
  public function check(Request $request): JsonResponse {
    $data = json_decode((string) $request->getContent(), TRUE);
    $scope = is_string($data['scope'] ?? NULL) ? $data['scope'] : '';
    $draft = is_array($data['draft'] ?? NULL) ? $data['draft'] : [];
    if ($scope === 'site') {
      $constraint = [];
      foreach (['components', 'tones'] as $key) {
        $constraint[$key] = array_values(array_map('strval', is_array($draft[$key] ?? NULL) ? $draft[$key] : []));
      }
      foreach (['variants', 'component_tones'] as $key) {
        $constraint[$key] = is_array($draft[$key] ?? NULL) ? $draft[$key] : [];
      }
      // The staged pair choice reaches the dry run too; without one the saved
      // choice stands (the compiler ignores a `pairs` key it was not given).
      $constraint['pairs'] = is_array($draft['pairs'] ?? NULL)
        ? $draft['pairs']
        : ($this->configFactory->get('aincient_pages.site_constraint')->get('pairs') ?? []);
      $report = $this->kindCheck->run(fn(string $k) => $this->catalog->compileDraft($k, [], $constraint));
    }
    elseif (isset($this->catalog->kinds(TRUE)[$scope])) {
      $values = $this->cleanKindValues($draft);
      if (is_string($values)) {
        return new JsonResponse(['error' => $values], 422);
      }
      $picks = $this->cleanPairPicks($draft['pair_picks'] ?? NULL);
      if (is_string($picks)) {
        return new JsonResponse(['error' => $picks], 422);
      }
      $values = $this->withPairNamings($values, $this->kindEntity($scope), $picks);
      $report = $this->kindCheck->run(fn(string $k) => $k === $scope ? $this->catalog->compileDraft($k, $values) : $this->catalog->for($k), [$scope]);
    }
    else {
      return new JsonResponse(['error' => 'Pass scope: "site" or a page kind id.'], 400);
    }
    $rows = array_values(array_filter($report['rows'], static fn(array $r): bool => $r['nid'] !== '-'));
    return new JsonResponse([
      'scope' => $scope,
      'impacts' => count($rows),
      'rows' => $rows,
    ]);
  }

  /**
   * One kind's state for the rail — and for the agent's context node.
   */
  public function kindState(string $kind): array {
    $entity = $this->kindEntity($kind);
    $effective = $this->catalog->for($kind);
    $site = $this->configFactory->get('aincient_pages.site_constraint');
    return [
      'kind' => [
        'id' => $kind,
        'label' => (string) $entity->label(),
        'mode' => $entity->mode(),
        'fragment' => $entity->isFragment(),
        'include_new' => $entity->includesNew(),
        // The studio picker speaks short names until release B adds the pair
        // choice (0539); the save qualifies them again.
        'components' => (object) ComponentId::shortenKind(['components' => $entity->components()])['components'],
        'removed' => array_values(array_map(ComponentId::short(...), $entity->removed())),
        'opener' => $entity->opener() === NULL ? '' : ComponentId::short($entity->opener()),
        'limits' => (object) ComponentId::shortenKind(['limits' => $entity->limits()])['limits'],
      ],
      'effective' => [
        'placeable' => $effective->placeableNames(),
        'variants' => (object) $effective->variants(),
        'tones' => (object) array_combine($effective->placeableNames(), array_map(static fn(string $n) => $effective->tonesFor($n), $effective->placeableNames())),
        'opener' => $effective->opener(),
        'limits' => (object) $effective->limits(),
        'warnings' => $effective->warnings(),
      ],
      // What the site layer has already turned off — locked in a kind scope.
      'site_off' => [
        'components' => ComponentId::shortenConstraint(['components' => $site->get('components') ?? []])['components'],
        'tones' => $site->get('tones') ?? [],
      ],
      'scopes' => $this->scopes(),
    ];
  }

  /**
   * Validate the kind's pair picks: `{short name: full id of one pair member}`.
   *
   * @return array<string, string>|string
   *   A string is the 422 reason.
   */
  private function cleanPairPicks(mixed $raw): array|string {
    if ($raw === NULL || $raw === []) {
      return [];
    }
    if (!is_array($raw)) {
      return 'pair_picks must be an object of short name => component id.';
    }
    $pairs = ConstraintController::pairIds($this->catalog->discovered());
    $picks = [];
    foreach ($raw as $name => $id) {
      $name = (string) $name;
      if (!isset($pairs[$name])) {
        return sprintf('"%s" is not a same-name pair on this site.', $name);
      }
      if (!is_string($id) || !in_array($id, $pairs[$name], TRUE)) {
        return sprintf('The pick for "%s" must be %s.', $name, implode(' or ', $pairs[$name]));
      }
      $picks[$name] = $id;
    }
    return $picks;
  }

  /**
   * Name the picked member of each same-name pair in the kind's component list.
   *
   * A pick replaces the pair's entry (keeping its narrowing) with the full id of
   * the picked member; the compiler's per-kind choice reads exactly that. A kind
   * that does not offer the component keeps not offering it — a pick never turns
   * one on. Without a pick, an automatic kind (whose component list the studio
   * sends empty) keeps the pair naming it already has.
   *
   * @param array<string, mixed> $values
   *   Kind values, short or full ids.
   * @param array<string, string> $picks
   * @param list<string> $written
   *   Set to the pair names whose pick was written.
   *
   * @return array<string, mixed>
   */
  private function withPairNamings(array $values, PageKindInterface $entity, array $picks, array &$written = []): array {
    $written = [];
    $pairs = ConstraintController::pairIds($this->catalog->discovered());
    if ($pairs === []) {
      return $values;
    }
    $includeNew = array_key_exists('include_new', $values) ? (bool) $values['include_new'] : $entity->includesNew();
    $hasComponents = array_key_exists('components', $values);
    $components = $hasComponents ? $values['components'] : $entity->components();
    $removed = array_map(ComponentId::short(...), array_key_exists('removed', $values) ? $values['removed'] : $entity->removed());
    $changed = FALSE;
    foreach ($pairs as $name => $ids) {
      $listed = array_values(array_filter(array_keys($components), static fn(mixed $key): bool => ComponentId::short((string) $key) === $name));
      if (isset($picks[$name])) {
        $offered = $includeNew ? !in_array($name, $removed, TRUE) : $listed !== [];
        if (!$offered) {
          continue;
        }
        $narrow = $listed === [] ? [] : $components[$listed[0]];
        foreach ($listed as $key) {
          unset($components[$key]);
        }
        $components[$picks[$name]] = $narrow;
        $written[] = $name;
        $changed = TRUE;
      }
      elseif ($includeNew && $hasComponents && $listed === []) {
        foreach ($entity->components() as $key => $narrow) {
          if (in_array((string) $key, $ids, TRUE)) {
            $components[(string) $key] = $narrow;
            $changed = TRUE;
          }
        }
      }
    }
    if ($changed) {
      $values['components'] = $components;
    }
    return $values;
  }

  /**
   * Validate + normalise posted kind values; a string is the 422 reason.
   *
   * @return array<string, mixed>|string
   */
  private function cleanKindValues(array $data): array|string {
    $values = [];
    $known = $this->catalog->discovered()->placeableNames();
    if (array_key_exists('include_new', $data)) {
      $values['include_new'] = (bool) $data['include_new'];
    }
    if (is_array($data['components'] ?? NULL)) {
      $components = [];
      $discovered = $this->catalog->discovered();
      foreach ($data['components'] as $name => $narrow) {
        if (!is_string($name) || $name === '') {
          continue;
        }
        $entry = [];
        foreach (['variants' => $discovered->variantsFor($name) ?? [], 'tones' => ComponentCatalog::TONES] as $key => $vocab) {
          $list = is_array($narrow[$key] ?? NULL) ? array_values(array_intersect($vocab, array_map('strval', $narrow[$key]))) : [];
          if (is_array($narrow[$key] ?? NULL) && $narrow[$key] !== [] && $list === []) {
            return sprintf('At least one %s of "%s" must remain available.', rtrim($key, 's'), $name);
          }
          if ($list !== []) {
            $entry[$key] = $list;
          }
        }
        $components[$name] = $entry;
      }
      $values['components'] = $components;
    }
    if (is_array($data['removed'] ?? NULL)) {
      $values['removed'] = array_values(array_unique(array_map('strval', $data['removed'])));
    }
    if (array_key_exists('opener', $data)) {
      $opener = is_string($data['opener']) ? trim($data['opener']) : '';
      if ($opener !== '' && !in_array($opener, $known, TRUE)) {
        return sprintf('Unknown opener "%s".', $opener);
      }
      $values['opener'] = $opener;
    }
    if (is_array($data['limits'] ?? NULL)) {
      $limits = [];
      foreach ($data['limits'] as $name => $max) {
        if (is_string($name) && in_array($name, $known, TRUE) && is_numeric($max) && (int) $max > 0) {
          $limits[$name] = (int) $max;
        }
      }
      $values['limits'] = $limits;
    }
    return $values;
  }

  /**
   * The stored kind entity, or a new one from the built-in floor (a site that
   * never stored its built-in kinds still gets them on first save).
   */
  private function kindEntity(string $kind): PageKindInterface {
    $storage = $this->entityTypeManager->getStorage('page_kind');
    $entity = $storage->load($kind);
    if ($entity instanceof PageKindInterface) {
      return $entity;
    }
    $listed = $this->catalog->kinds(TRUE)[$kind];
    /** @var \Drupal\aincient_pages\Entity\PageKindInterface $entity */
    $entity = $storage->create([
      'id' => $kind,
      'label' => $listed['label'],
      'mode' => $listed['mode'],
      'fragment' => !empty($listed['fragment']),
      'collection_source' => $kind === 'blog',
      'components' => [],
      'limits' => [],
      'opener' => '',
    ]);
    return $entity;
  }

  /**
   * Pages per kind (the derived field_page_type), blocks under `block`.
   *
   * @return array<string, int>
   */
  private function kindCounts(): array {
    $counts = [];
    try {
      $result = $this->entityTypeManager->getStorage('node')->getAggregateQuery()
        ->accessCheck(FALSE)
        ->condition('type', 'aincient_page')
        ->groupBy('field_page_type')
        ->aggregate('nid', 'COUNT')
        ->execute();
      foreach ($result as $row) {
        $counts[(string) ($row['field_page_type'] ?? '')] = (int) $row['nid_count'];
      }
    }
    catch (\Throwable) {
      // No field_page_type (a bare test site) — counts stay empty.
    }
    if ($this->entityTypeManager->hasDefinition('media')) {
      try {
        $counts['block'] = (int) $this->entityTypeManager->getStorage('media')->getQuery()
          ->accessCheck(FALSE)->condition('bundle', 'block')->count()->execute();
      }
      catch (\Throwable) {
      }
    }
    return $counts;
  }

}
