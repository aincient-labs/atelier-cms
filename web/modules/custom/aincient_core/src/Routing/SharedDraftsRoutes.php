<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Routing;

use Drupal\aincient_core\Controller\DraftsController;
use Drupal\aincient_core\Form\SharedDraftsForm;
use Symfony\Component\Routing\Route;

/**
 * The shared drafts endpoints (docs/shared-drafts.md).
 *
 * Signed in by any login method the site enables (0627), so no `_auth`
 * option: every global provider applies (core refuses non-global ones such
 * as basic_auth on a route without `_auth`). Per page edit access is the front
 * door's, as the request's account; before that, the account must be
 * able to draft some kind of target ({@see DraftsController::access()}). Writes get the `X-CSRF-Token` header
 * requirement from {@see CsrfHeaderRouteSubscriber} like every Atelier write.
 * Never cached: `no_cache`, and the controller answers `no-store`.
 */
final class SharedDraftsRoutes {

  /**
   * @return array<string, \Symfony\Component\Routing\Route>
   */
  public function routes(): array {
    $routes = [];
    foreach ([
      'channel' => ['/atelier/drafts/channel', 'channel', 'POST'],
      'open' => ['/atelier/drafts/open', 'open', 'POST'],
      'look' => ['/atelier/drafts/look', 'look', 'POST'],
      'progress' => ['/atelier/drafts/progress', 'progress', 'POST'],
      'locked' => ['/atelier/drafts/locked', 'locked', 'POST'],
      'versions' => ['/atelier/drafts/versions', 'versions', 'POST'],
      'translate' => ['/atelier/drafts/translate', 'translate', 'POST'],
      'push' => ['/atelier/drafts/push', 'push', 'POST'],
      'status' => ['/atelier/drafts/status', 'status', 'GET'],
      'pen' => ['/atelier/drafts/pen', 'pen', 'POST'],
    ] as $name => [$path, $method, $verb]) {
      $routes['aincient_core.drafts.' . $name] = new Route(
        $path,
        ['_controller' => DraftsController::class . '::' . $method],
        ['_user_is_logged_in' => 'TRUE', '_custom_access' => DraftsController::class . '::access'],
        ['no_cache' => TRUE, '_disable_route_normalizer' => TRUE],
        '',
        [],
        [$verb],
      );
    }
    // The policy form, next to the other Atelier settings (models, rates,
    // mail).
    $routes['aincient_core.shared_drafts_settings'] = new Route(
      '/admin/config/aincient/drafts',
      ['_form' => SharedDraftsForm::class, '_title' => 'Shared drafts'],
      ['_permission' => 'administer site configuration'],
    );
    return $routes;
  }

}
