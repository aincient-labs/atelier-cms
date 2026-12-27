<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_components\Controller;

use Drupal\aincient_pages\ComponentSwap;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Swap-all for a same-name pair (D-07, plan B S3) — the Components studio seam.
 *
 * Same gate as the constraint save (`use aincient studio components`); the
 * POST routes carry core's X-CSRF-Token check (CsrfHeaderRouteSubscriber).
 * Every page is still checked for update access, its shared draft and its
 * fingerprint before it is switched.
 *
 * GET  /atelier/constraint/swap/{name}/usage
 *   200 `{name, pair: [id, id], members: {<id>: {pages, to_switch}},
 *   to_switch, kinds: {<kind>: <id offered>|null}}`
 *   — `pages`: pages whose editable head holds that member (top-level or
 *   accordion child); `to_switch`: of those, pages whose kind now offers the
 *   other member (what apply would touch).
 *
 * GET  /atelier/constraint/swap/{name}/preview?limit=50&offset=0
 * POST /atelier/constraint/swap/{name}/preview  body `{limit?, offset?}`
 *   200 `{name, total, offset, limit, pages: [{nid, title, kind, langcodes,
 *   vid, pending_draft, sections: [{id, from, to}], dropped: {<langcode>:
 *   {<slot id>: [prop, …]}}, blockers: [{code, message, …}], notes: [{code,
 *   message, …}], can_apply}]}` — limit ≤ 50. Blocker codes: `locked`
 *   (+holder, langcode), `no_access`, `required`, `accordion`,
 *   `nothing_to_switch`. Note codes: `pending_draft`, `translations_left`
 *   (+langcodes).
 *
 * POST /atelier/constraint/swap/{name}/apply  body `{pages: {<nid>: <vid>}}`
 *   — the vids from the preview (≤ 50 pages per call; the client loops).
 *   200 `{done: [{nid, vid, state, sections, pending_draft, translations,
 *   left}], skipped: [{nid, reason, message}], failed: [{nid, error}]}`.
 *   Skip reasons: `changed` (since preview), `gone`, and the blocker codes.
 *
 * Errors: 422 `{error}` for a name that is no same-name pair or a bad body.
 */
final class SwapController implements ContainerInjectionInterface {

  public function __construct(
    private readonly ComponentSwap $swap,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('aincient_pages.component_swap'));
  }

  public function usage(string $name): JsonResponse {
    if ($this->swap->pair($name) === []) {
      return $this->notAPair($name);
    }
    return new JsonResponse($this->swap->usage($name));
  }

  public function preview(string $name, Request $request): JsonResponse {
    if ($this->swap->pair($name) === []) {
      return $this->notAPair($name);
    }
    $params = $request->query->all();
    if ($request->getMethod() === 'POST') {
      $body = json_decode((string) $request->getContent(), TRUE);
      if ($request->getContent() !== '' && !is_array($body)) {
        return new JsonResponse(['error' => 'Body must be a JSON object.'], 422);
      }
      $params = is_array($body) ? $body : [];
    }
    $limit = isset($params['limit']) ? (int) $params['limit'] : NULL;
    $offset = (int) ($params['offset'] ?? 0);
    return new JsonResponse($this->swap->preview($name, $limit, $offset));
  }

  public function apply(string $name, Request $request): JsonResponse {
    if ($this->swap->pair($name) === []) {
      return $this->notAPair($name);
    }
    $body = json_decode((string) $request->getContent(), TRUE);
    $pages = is_array($body) ? ($body['pages'] ?? NULL) : NULL;
    if (!is_array($pages) || $pages === []) {
      return new JsonResponse(['error' => 'pages must be an object of page id => the revision id from the preview.'], 422);
    }
    foreach ($pages as $nid => $vid) {
      if (!ctype_digit((string) $nid) || !is_numeric($vid) || (int) $vid < 1) {
        return new JsonResponse(['error' => 'pages must be an object of page id => the revision id from the preview.'], 422);
      }
    }
    if (count($pages) > ComponentSwap::BATCH) {
      return new JsonResponse(['error' => sprintf('At most %d pages per call.', ComponentSwap::BATCH)], 422);
    }
    return new JsonResponse($this->swap->apply($name, $pages));
  }

  private function notAPair(string $name): JsonResponse {
    return new JsonResponse(['error' => sprintf('"%s" is not a same-name pair on this site.', $name)], 422);
  }

}
