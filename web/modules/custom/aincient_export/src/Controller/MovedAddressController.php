<?php

declare(strict_types=1);

namespace Drupal\aincient_export\Controller;

use Drupal\aincient_export\RedirectFiles;
use Drupal\aincient_export\SnapshotStore;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /atelier/moved-address — the frozen site's answer for an old address
 * (DECISIONS 0556, plan m3-3).
 *
 * A frozen site is served by the edge from the snapshot alone. An old
 * address is not in it, so the edge would answer the snapshot's 404. The
 * snapshot marks every old address it knows (`.atelier-moved/<old>/`); for
 * one of those, and only those, the edge asks here, passing the address in
 * `X-Atelier-Old-Address`. This answers from the SERVED snapshot's own map, so
 * the redirect is the one the snapshot was frozen with, and it can only ever
 * answer a redirect or a 404: never a page, never anything live.
 */
final class MovedAddressController implements ContainerInjectionInterface {

  public function __construct(private readonly SnapshotStore $snapshots) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('aincient_export.snapshot_store'));
  }

  public function answer(Request $request): Response {
    $current = $this->snapshots->current();
    $raw = (string) ($request->headers->get('X-Atelier-Old-Address') ?? $request->query->get('path', ''));
    $path = rawurldecode((string) parse_url('http://x/' . ltrim($raw, '/'), PHP_URL_PATH));
    $path = $path === '/' ? '/' : rtrim($path, '/');
    if ($current === SnapshotStore::LIVE || $path === '') {
      return $this->notFound();
    }
    $file = $this->snapshots->frozenDir() . '/' . $current . '/' . RedirectFiles::MAP;
    $map = is_file($file) ? json_decode((string) file_get_contents($file), TRUE) : NULL;
    $hit = is_array($map) ? ($map[$path] ?? NULL) : NULL;
    if (!is_array($hit) || !is_string($hit['to'] ?? NULL) || $hit['to'] === '') {
      return $this->notFound();
    }
    $status = (int) ($hit['status'] ?? 301);
    $response = new TrustedRedirectResponse($hit['to'], in_array($status, [301, 302, 303, 307, 308], TRUE) ? $status : 301);
    $response->headers->set('Cache-Control', 'public, max-age=300');
    $response->headers->set('X-Atelier-Served', 'frozen-redirect');
    return $response;
  }

  private function notFound(): Response {
    return new Response('', 404, ['Cache-Control' => 'no-store']);
  }

}
