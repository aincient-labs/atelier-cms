<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\EventSubscriber;

use Drupal\aincient_pages\Redirects;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Logs a GET the live site answered with "not found" (DECISIONS 0556, m3-2).
 *
 * Only real visits: GET of the main request, not the export's own renders
 * (the static exporter's 404 probe runs as a sub-request).
 */
final class MissingAddressSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly Redirects $redirects,
    private readonly LanguageManagerInterface $languageManager,
  ) {}

  public static function getSubscribedEvents(): array {
    // Before the exception renderers turn it into the 404 page.
    return [KernelEvents::EXCEPTION => ['onException', 100]];
  }

  public function onException(ExceptionEvent $event): void {
    if (!$event->isMainRequest() || !$event->getThrowable() instanceof NotFoundHttpException) {
      return;
    }
    $request = $event->getRequest();
    if ($request->getMethod() !== 'GET' || PHP_SAPI === 'cli' || !$this->redirects->available()) {
      return;
    }
    try {
      $this->redirects->logMissing(
        rawurldecode($request->getPathInfo()),
        $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId(),
      );
    }
    catch (\Throwable) {
      // The log must never turn a 404 into a 500 (e.g. before the update ran).
    }
  }

}
