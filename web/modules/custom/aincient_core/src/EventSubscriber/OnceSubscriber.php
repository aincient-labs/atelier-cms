<?php

declare(strict_types=1);

namespace Drupal\aincient_core\EventSubscriber;

use Drupal\aincient_core\Once\Once;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs the controllers of routes with the option `_aincient_once` as work that
 * is done once ({@see Once}), under the number in the header. Access was
 * checked before. All such a controller writes is kept together, or not at all;
 * what it writes outside of the database it cleans up itself when it fails.
 */
final class OnceSubscriber implements EventSubscriberInterface {

  public const HEADER = 'X-Atelier-Once';

  public function __construct(
    private readonly Once $once,
    private readonly AccountInterface $account,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // The last one: whatever others wrap around the controller is inside.
    return [KernelEvents::CONTROLLER_ARGUMENTS => ['onController', -1000]];
  }

  public function onController(ControllerArgumentsEvent $event): void {
    $request = $event->getRequest();
    if (!RouteMatch::createFromRequest($request)->getRouteObject()?->getOption('_aincient_once')) {
      return;
    }
    $number = $request->headers->get(self::HEADER);
    if ($number !== NULL && !Uuid::isValid($number)) {
      $event->setController(static fn (): Response => new JsonResponse(['error' => 'The number is not one.'], 400));
      $event->setArguments([]);
      return;
    }
    $controller = $event->getController();
    $arguments = $event->getArguments();
    $event->setController(fn (): Response => $this->once->run((int) $this->account->id(), $number, self::fingerprint($request), static fn (): Response => $controller(...$arguments)));
    $event->setArguments([]);
  }

  /**
   * What is asked for: the address, the words and the files.
   */
  private static function fingerprint(Request $request): string {
    $parts = [$request->getRequestUri(), $request->getContent(), serialize($request->request->all())];
    foreach ($request->files->all() as $name => $file) {
      $parts[] = $name . ':' . ($file instanceof UploadedFile && $file->isValid() ? hash_file('sha256', $file->getPathname()) : '');
    }
    return hash('sha256', implode("\n", $parts));
  }

}
