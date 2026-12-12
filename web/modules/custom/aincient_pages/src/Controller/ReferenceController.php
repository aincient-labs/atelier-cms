<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Controller;

use Drupal\aincient_pages\Reference\ReferenceCatalog;
use Drupal\aincient_pages\SiteStructure;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The unified JSON API behind the page studio's reference picker + preview.
 *
 * Collapses the three former picker endpoints (media list, embed find, block
 * list) into one SEARCH and one DESCRIBE over {@see ReferenceCatalog}, so every
 * referenceable type — media, nodes, blocks (Users/Brand later) — is browsed,
 * previewed and written back through one code path and one descriptor shape. The
 * studio's `<ReferenceField>` and the agent's find tool both read from here.
 * Gated like the other console endpoints (`administer aincient pages`).
 */
final class ReferenceController implements ContainerInjectionInterface {

  public function __construct(
    private readonly ReferenceCatalog $catalog,
    private readonly ?SiteStructure $structure = NULL,
    private readonly ?EntityTypeManagerInterface $entityTypeManager = NULL,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('aincient_pages.reference_catalog'),
      $container->has('aincient_pages.site_structure') ? $container->get('aincient_pages.site_structure') : NULL,
      $container->get('entity_type.manager'),
    );
  }

  /**
   * GET /atelier/reference/pages — the page index every page picker reads (0563 m7).
   *
   * Every page once, in site-structure order (0556): `{ pages: [ { page, token,
   * title, address, published, parents: [title…] } ] }`. Drafts included (they
   * are link targets with a warning, 0563). Fetched once per console session and
   * filtered in the browser, so a picker opens without a round trip.
   */
  public function pages(): JsonResponse {
    $langcode = \Drupal::languageManager()->getDefaultLanguage()->getId();
    $pages = [];
    $seen = [];
    if ($this->structure?->available()) {
      $walk = function (array $level, array $parents) use (&$walk, &$pages, &$seen): void {
        foreach ($level as $item) {
          $nid = (int) $item['page'];
          $seen[$nid] = TRUE;
          $pages[] = [
            'page' => $nid,
            'token' => 'entity:node:' . $nid,
            'title' => (string) $item['title'],
            'address' => (string) $item['address'],
            'published' => (bool) $item['published'],
            'parents' => $parents,
          ];
          $walk($item['children'], [...$parents, (string) $item['title']]);
        }
      };
      $walk($this->structure->view($langcode)['tree'], []);
    }
    // Pages the structure does not hold (no structure menu yet, or a page
    // created outside it) still belong in the index, after the placed ones.
    if ($this->entityTypeManager !== NULL) {
      $storage = $this->entityTypeManager->getStorage('node');
      $nids = $storage->getQuery()->accessCheck(TRUE)
        ->condition('type', SiteStructure::BUNDLE)
        ->sort('title')
        ->execute();
      $missing = array_diff(array_map('intval', $nids), array_keys($seen));
      $aliases = \Drupal::hasService('path_alias.repository') ? \Drupal::service('path_alias.repository') : NULL;
      foreach ($storage->loadMultiple($missing) as $node) {
        $nid = (int) $node->id();
        $node = $node->hasTranslation($langcode) ? $node->getTranslation($langcode) : $node;
        $alias = $aliases?->lookupBySystemPath('/node/' . $nid, $langcode)['alias'] ?? NULL;
        $pages[] = [
          'page' => $nid,
          'token' => 'entity:node:' . $nid,
          'title' => (string) $node->label(),
          'address' => is_string($alias) ? $alias : '/node/' . $nid,
          'published' => method_exists($node, 'isPublished') ? $node->isPublished() : TRUE,
          'parents' => [],
        ];
      }
    }
    return new JsonResponse(['pages' => $pages]);
  }

  /**
   * GET /atelier/reference/search — pickable references across types.
   *
   * `?types=media,node,block` (CSV; default all) and `?q=<text>`. Returns
   * `{ items: [ descriptor ] }` — see {@see \Drupal\aincient_pages\Reference\ReferenceDescriptor}.
   */
  public function search(Request $request): JsonResponse {
    $typesParam = (string) ($request->query->get('types') ?? '');
    $types = $typesParam !== ''
      ? array_values(array_filter(array_map('trim', explode(',', $typesParam))))
      : [];
    $q = $request->query->get('q');
    // `limit` rows per type (the picker asks for one more than it shows, to
    // know whether to offer "Show more"); 50 when absent, never above 200.
    $limit = max(1, min(200, (int) ($request->query->get('limit') ?? 50)));
    $items = $this->catalog->search($types, is_string($q) ? $q : NULL, $limit);
    return new JsonResponse(['items' => $items]);
  }

  /**
   * GET /atelier/reference/resolve — one stored token → a descriptor (preview).
   *
   * `?token=<token>`. Returns `{ item: descriptor|null }` (null for a malformed,
   * unknown-type or dangling reference, so the field can show a "missing" state).
   */
  public function resolve(Request $request): JsonResponse {
    $token = (string) ($request->query->get('token') ?? '');
    return new JsonResponse(['item' => $token !== '' ? $this->catalog->describe($token) : NULL]);
  }

}
