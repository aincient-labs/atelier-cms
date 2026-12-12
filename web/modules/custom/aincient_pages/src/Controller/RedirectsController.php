<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Controller;

use Drupal\aincient_pages\Redirects;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Redirects view's endpoints (Navigation & Pages; DECISIONS 0556, D-09).
 *
 * A redirect is a live, one-row write the owner makes on purpose (like a menu
 * link), so it saves at once instead of riding the studio's Publish.
 */
final class RedirectsController implements ContainerInjectionInterface {

  public function __construct(private readonly Redirects $redirects) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('aincient_pages.redirects'));
  }

  /** GET /atelier/redirects/list?q=&offset= */
  public function list(Request $request): JsonResponse {
    if (!$this->redirects->available()) {
      return new JsonResponse(['error' => 'Redirects are not available on this site.'], 409);
    }
    return new JsonResponse($this->redirects->list(
      (string) $request->query->get('q', ''),
      (int) $request->query->get('offset', 0),
      (int) $request->query->get('limit', 50),
    ));
  }

  /** POST /atelier/redirects {from, to|page, status} */
  public function add(Request $request): JsonResponse {
    return $this->write(fn(array $data) => $this->redirects->save($data), $request, 201);
  }

  /** POST /atelier/redirects/{id} {from, to|page, status} */
  public function update(int $id, Request $request): JsonResponse {
    return $this->write(fn(array $data) => $this->redirects->save($data, $id), $request);
  }

  /** DELETE /atelier/redirects/{id} */
  public function delete(int $id): JsonResponse {
    return $this->redirects->delete($id)
      ? new JsonResponse(['deleted' => $id])
      : new JsonResponse(['error' => 'That redirect no longer exists.'], 404);
  }

  /** POST /atelier/redirects/import {csv} */
  public function import(Request $request): JsonResponse {
    return $this->write(fn(array $data) => $this->redirects->import((string) ($data['csv'] ?? '')), $request);
  }

  /** GET /atelier/redirects/missing */
  public function missing(): JsonResponse {
    return new JsonResponse(['items' => $this->redirects->missing()]);
  }

  /** POST /atelier/redirects/missing {path, page} maps; {path, dismiss: true} forgets. */
  public function resolveMissing(Request $request): JsonResponse {
    return $this->write(function (array $data) {
      $path = (string) ($data['path'] ?? '');
      if (!empty($data['dismiss'])) {
        $this->redirects->resolveMissing($path);
        return ['dismissed' => $path];
      }
      return $this->redirects->mapMissing($path, (int) ($data['page'] ?? 0));
    }, $request);
  }

  private function write(callable $do, Request $request, int $status = 200): JsonResponse {
    if (!$this->redirects->available()) {
      return new JsonResponse(['error' => 'Redirects are not available on this site.'], 409);
    }
    $data = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($data)) {
      return new JsonResponse(['error' => 'Expected a JSON object.'], 400);
    }
    try {
      return new JsonResponse($do($data), $status);
    }
    catch (\InvalidArgumentException $e) {
      return new JsonResponse(['error' => $e->getMessage()], 422);
    }
  }

}
