<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Access;

use Drupal\Core\Authentication\AuthenticationCollectorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Whether a login is a person's or a machine's (0630).
 */
final class DraftLogin {

  /**
   * The login method people use: the session cookie.
   */
  private const PERSON_PROVIDER = 'cookie';

  public function __construct(
    private readonly AuthenticationCollectorInterface $authentication,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * Whether a request, or the one it is part of, logged in as a browser
   * session: the first provider that applies, as core's AuthenticationManager
   * picks it, is the cookie provider. NULL when no provider applies (no
   * credential: an account PHP set, e.g. from drush or a queue).
   */
  public function isPerson(?Request $request = NULL): ?bool {
    foreach ([$request ?? $this->requestStack->getCurrentRequest(), $this->requestStack->getMainRequest()] as $asked) {
      foreach ($asked === NULL ? [] : $this->authentication->getSortedProviders() as $id => $provider) {
        if ($provider->applies($asked)) {
          return $id === self::PERSON_PROVIDER;
        }
      }
    }
    return NULL;
  }

}
