<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Controller;

use Drupal\aincient_core\Once\Once;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /atelier/once/{number}: what became of one's own number.
 */
final class OnceController extends ControllerBase {

  public function __construct(
    #[Autowire(service: 'aincient_core.once')]
    private readonly Once $once,
    #[Autowire(service: 'current_user')]
    private readonly AccountInterface $account,
  ) {}

  public function ask(string $number): Response {
    $response = $this->once->ask((int) $this->account->id(), $number);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

}
