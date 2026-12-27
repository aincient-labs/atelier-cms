<?php

declare(strict_types=1);

namespace Drupal\aincient_drafts_test;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * TEST ONLY: logs a request in as the user named by `X-Drafts-Test-Uid`,
 * the way a token or OAuth provider would (no session).
 */
final class TestTokenAuth implements AuthenticationProviderInterface {

  public const HEADER = 'X-Drafts-Test-Uid';

  public function __construct(private readonly EntityTypeManagerInterface $entityTypeManager) {}

  public function applies(Request $request): bool {
    return $request->headers->has(self::HEADER);
  }

  public function authenticate(Request $request) {
    return $this->entityTypeManager->getStorage('user')->load((int) $request->headers->get(self::HEADER));
  }

}
