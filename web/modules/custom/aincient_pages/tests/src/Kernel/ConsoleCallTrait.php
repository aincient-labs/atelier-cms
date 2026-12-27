<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\EventSubscriber\OnceSubscriber;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * One request of the console, through the real HTTP kernel.
 */
trait ConsoleCallTrait {

  /**
   * @return array{0: int, 1: array}
   *   The status, and the JSON.
   */
  private function console(AccountInterface $account, string $path, ?array $body, ?string $number = NULL, array $files = []): array {
    $request = Request::create($path, $body === NULL ? 'GET' : 'POST', $files === [] ? [] : $body, [], $files, [], $files === [] && $body !== NULL ? json_encode($body, JSON_THROW_ON_ERROR) : NULL);
    $session = $this->container->get('session');
    $request->setSession($session);
    $session->set('uid', (int) $account->id());
    $this->setCurrentUser($account);
    $request->cookies->set($this->container->get('session_configuration')->getOptions($request)['name'], $session->getId() ?: 'test-session');
    if ($body !== NULL) {
      $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY));
    }
    $request->headers->set('Content-Type', $files === [] ? 'application/json' : 'multipart/form-data');
    if ($number !== NULL) {
      $request->headers->set(OnceSubscriber::HEADER, $number);
    }
    $response = $this->container->get('http_kernel')->handle($request, HttpKernelInterface::MAIN_REQUEST, FALSE);
    return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), TRUE)];
  }

}
