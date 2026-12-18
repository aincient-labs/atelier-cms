<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_site\Controller;

use Drupal\aincient_export\SnapshotStore;
use Drupal\aincient_pages\AnalyticsSettings;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Settings studio's Analytics section (DECISIONS 0550).
 *
 * GET returns the owner's bring-your-own analytics settings; POST validates
 * and saves them. Owner-only: the Settings studio's permission AND the
 * restricted `administer site analytics`, plus the session CSRF header token
 * on the write. There is no assistant capability for this (0368): only this
 * form writes the setting.
 *
 * A frozen site keeps serving the snapshot it was frozen with, so a save while
 * a snapshot is served says so: the tag reaches visitors with the next freeze.
 */
final class AnalyticsController extends ControllerBase {

  public function __construct(
    private readonly AnalyticsSettings $analytics,
    private readonly SnapshotStore $snapshots,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('aincient_pages.analytics'),
      $container->get('aincient_export.snapshot_store'),
    );
  }

  /**
   * GET: {settings, providers, waivable, frozen}.
   */
  public function get(): JsonResponse {
    return self::noStore(new JsonResponse($this->payload()));
  }

  /**
   * POST {settings}: validate, then save; 422 with per-field errors.
   */
  public function save(Request $request): JsonResponse {
    $body = json_decode((string) $request->getContent(), TRUE);
    $input = is_array($body) && is_array($body['settings'] ?? NULL) ? $body['settings'] : NULL;
    if ($input === NULL) {
      return self::noStore(new JsonResponse(['ok' => FALSE, 'error' => 'Send the settings to save.'] + $this->payload(), 400));
    }
    $result = AnalyticsSettings::validate($input);
    if ($result['errors'] !== []) {
      return self::noStore(new JsonResponse([
        'ok' => FALSE,
        'error' => 'Some fields need fixing.',
        'errors' => $result['errors'],
      ] + $this->payload(), 422));
    }
    $this->analytics->save($result['settings']);
    return self::noStore(new JsonResponse(['ok' => TRUE] + $this->payload()));
  }

  /**
   * @return array<string, mixed>
   */
  private function payload(): array {
    return [
      'settings' => $this->analytics->get(),
      'providers' => AnalyticsSettings::PROVIDERS,
      'waivable' => AnalyticsSettings::WAIVABLE,
      'plausible_default_script' => AnalyticsSettings::PLAUSIBLE_DEFAULT_SCRIPT,
      'max_attributes' => AnalyticsSettings::CUSTOM_MAX_ATTRIBUTES,
      'frozen' => $this->snapshots->isFrozen(),
    ];
  }

  private static function noStore(JsonResponse $response): JsonResponse {
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

}
