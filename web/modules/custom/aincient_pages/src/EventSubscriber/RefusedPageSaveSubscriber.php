<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\EventSubscriber;

use Drupal\aincient_pages\Exception\PageSaveRefusedException;
use Drupal\aincient_pages\Exception\RevisionConflictException;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A page save refused inside a Drupal form (a bulk action, a delete form) is
 * a message on that same page, not a server error (F41).
 *
 * The node form says it before saving; the studio and the drafts endpoints
 * answer in JSON and catch the refusal themselves.
 */
final class RefusedPageSaveSubscriber implements EventSubscriberInterface {

  use StringTranslationTrait;

  public function __construct(private readonly MessengerInterface $messenger) {}

  public static function getSubscribedEvents(): array {
    // Before core logs an uncaught exception (50) and renders the error page.
    return [KernelEvents::EXCEPTION => ['onException', 60]];
  }

  public function onException(ExceptionEvent $event): void {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || !$request->isMethod('POST') || $request->getContentTypeFormat() !== 'form' || $request->isXmlHttpRequest()) {
      return;
    }
    for ($e = $event->getThrowable(); $e !== NULL; $e = $e->getPrevious()) {
      if ($e instanceof RevisionConflictException || $e instanceof PageSaveRefusedException) {
        break;
      }
    }
    if ($e === NULL) {
      return;
    }
    // Pages handled before this one in the same action are saved already.
    $reason = $e instanceof PageSaveRefusedException
      ? $e->getMessage()
      : $this->t('It has a newer draft or was saved by someone else in the meantime. Open the page and make the change there.');
    $this->messenger->addError($e->page === NULL
      ? $this->t('A page was not changed, and the action stopped there. @reason', ['@reason' => $reason])
      : $this->t('"@page" was not changed, and the action stopped there. @reason', ['@page' => $e->page, '@reason' => $reason]));
    $event->setResponse(new RedirectResponse($request->getUri(), Response::HTTP_SEE_OTHER));
  }

}
