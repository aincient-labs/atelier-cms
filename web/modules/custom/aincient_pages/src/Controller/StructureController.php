<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Controller;

use Drupal\aincient_pages\ConsoleDeepLink;
use Drupal\aincient_pages\PageStore;
use Drupal\aincient_pages\SiteStructure;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Structure view's endpoints (Navigation & Pages; DECISIONS 0556, C-10).
 *
 * The structure itself rides the chrome manifest and save (one studio draft,
 * one Publish); these are the two questions the view asks before it writes:
 * which addresses will a draft move (D-03), and the one-time Update addresses
 * action (D-06), listed first and applied on request.
 */
final class StructureController implements ContainerInjectionInterface {

  public function __construct(
    private readonly SiteStructure $structure,
    private readonly LanguageManagerInterface $languageManager,
    private readonly PageStore $pages,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('aincient_pages.site_structure'),
      $container->get('language_manager'),
      $container->get('aincient_pages.store'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * POST /atelier/structure/preview — the addresses a draft tree would move.
   *
   * Body: `{tree: [{page, segments?, children?}]}`. Answers `{moves, error}`;
   * `error` names a refused segment (the save would refuse it too).
   */
  public function preview(Request $request): JsonResponse {
    $tree = $this->tree($request);
    if ($tree === NULL) {
      return new JsonResponse(['error' => 'Expected {tree: [...]}.'], 400);
    }
    return new JsonResponse([
      'moves' => $this->structure->preview($tree),
      'error' => $this->structure->firstSegmentError($tree),
    ]);
  }

  /**
   * GET|POST /atelier/structure/update-addresses — the one-time action.
   *
   * GET lists every address that would move; POST moves them (each old
   * address redirects) and answers the same list plus the new structure.
   */
  public function updateAddresses(Request $request): JsonResponse {
    if (!$this->structure->available()) {
      return new JsonResponse(['error' => 'This site has no site structure yet.'], 409);
    }
    if ($request->isMethod('POST')) {
      $moved = $this->structure->applyNested();
      return new JsonResponse([
        'moves' => $moved,
        'structure' => $this->structure->view($this->langcode()),
      ]);
    }
    return new JsonResponse([
      'nested' => $this->structure->nested(),
      'moves' => $this->structure->nested() ? [] : $this->structure->previewNested(),
    ]);
  }

  /**
   * POST /atelier/structure/add-page — "Add page here".
   *
   * Body: `{title, parent}` (parent 0 = top level). Creates an empty draft
   * page through the page store and places it last under the parent; answers
   * the new item for the view's draft and the studio link to fill it in.
   */
  public function addPage(Request $request): JsonResponse {
    $data = json_decode((string) $request->getContent(), TRUE);
    $title = trim((string) ($data['title'] ?? ''));
    $parent = (int) ($data['parent'] ?? 0);
    if ($title === '' || mb_strlen($title) > 255) {
      return new JsonResponse(['error' => 'Give the page a title (at most 255 characters).'], 400);
    }
    if (!$this->entityTypeManager->getAccessControlHandler('node')->createAccess('aincient_page')) {
      return new JsonResponse(['error' => 'You don’t have permission to create pages.'], 403);
    }
    $state = $this->pages->saveDraft(['type' => 'landing', 'title' => $title, 'sections' => []]);
    $node = $state ? $this->entityTypeManager->getStorage('node')->load((int) ($state['node_id'] ?? 0)) : NULL;
    if (!$node instanceof ContentEntityInterface) {
      return new JsonResponse(['error' => 'The page could not be created.'], 500);
    }
    // The page goes with it: the route keeps all of this, or nothing.
    if (!$this->structure->placeUnder($node, $parent)) {
      return new JsonResponse(['error' => 'The page it should go under is no longer in Navigation. No page was added.'], 409);
    }
    $edit = ConsoleDeepLink::editUrl($node);
    return new JsonResponse([
      'page' => (int) $node->id(),
      'parent' => $parent,
      'edit_url' => $edit?->toString(),
      'structure' => $this->structure->view($this->langcode()),
    ]);
  }

  private function langcode(): string {
    return $this->languageManager->getDefaultLanguage()->getId();
  }

  /**
   * @return list<mixed>|null
   */
  private function tree(Request $request): ?array {
    $data = json_decode((string) $request->getContent(), TRUE);
    return is_array($data) && is_array($data['tree'] ?? NULL) ? $data['tree'] : NULL;
  }

}
