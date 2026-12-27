<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_content\Controller;

use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_pages\GoingLive;
use Drupal\aincient_pages\NodeModeration;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * POST /atelier/{page,block}/going-live — the list a person sees before a page
 * or block goes live or to review (0653, 0654).
 */
final class GoingLiveController implements ContainerInjectionInterface {

  public function __construct(
    private readonly GoingLive $goingLive,
    private readonly NodeModeration $moderation,
    private readonly AccountInterface $currentUser,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('aincient_pages.going_live'),
      $container->get('aincient_pages.moderation'),
      $container->get('current_user'),
    );
  }

  /**
   * Body: {node_id?, langcode?, schema?, saved?}; without `node_id` it was never
   * saved, and `schema` is all there is. `schema` is what the editor is
   * about to save, where that is not in a shared draft; `saved`: only the saved
   * version goes on.
   */
  public function changes(Request $request, string $bundle): JsonResponse {
    $data = json_decode($request->getContent(), TRUE);
    $id = is_array($data) && is_scalar($data['node_id'] ?? NULL) ? (string) $data['node_id'] : '';
    if (is_array($data) && !isset($data['node_id']) && is_array($data['schema'] ?? NULL)) {
      return new JsonResponse($this->goingLive->ofNew($data['schema']));
    }
    if (!ctype_digit($id)) {
      return new JsonResponse(['error' => 'Expected { "node_id": … }.'], 400);
    }
    $langcode = is_string($data['langcode'] ?? NULL) && $data['langcode'] !== '' ? $data['langcode'] : NULL;
    $head = $this->moderation->loadLatestRevision($id, $bundle, $langcode, $bundle === 'block' ? 'media' : 'node');
    if ($head === NULL || !$head->access('view')) {
      return new JsonResponse(['error' => 'It does not exist, or you don’t have access to it.'], 404);
    }
    $found = $this->goingLive->of($id, $bundle, $langcode, $this->currentUser, is_array($data['schema'] ?? NULL) ? $data['schema'] : NULL, ($data['saved'] ?? FALSE) === TRUE);
    if ($found instanceof WorkingCopyRefusal) {
      return new JsonResponse(['error' => $found->reason, 'code' => $found->code, 'facts' => $found->facts], 409);
    }
    return $found === NULL ? new JsonResponse(['error' => 'It does not exist, or you don’t have access to it.'], 404) : new JsonResponse($found);
  }

}
