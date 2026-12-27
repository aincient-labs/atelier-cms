<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\CacheableRouteProviderInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Remembers which page answers `/` per front page.
 *
 * Core remembers the page a path was matched to until the router is rebuilt, and
 * a new front page does rebuild it (SiteIdentity::updateSite(), 0232). A visit
 * to `/` that is under way at that moment stores the old page after the rebuild,
 * and every visitor was then redirected to the old page's address until the next
 * rebuild. With the front page in the key, what it stored is never read again.
 */
final class FrontPageRouteCacheSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly RouteProviderInterface $routes,
    private readonly ConfigFactoryInterface $config,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Before the router matches the request (32), after the language is known.
    return [KernelEvents::REQUEST => ['onRequest', 40]];
  }

  /**
   * Puts the front page of now into the key.
   */
  public function onRequest(RequestEvent $event): void {
    if ($this->routes instanceof CacheableRouteProviderInterface) {
      $this->routes->addExtraCacheKeyPart('front_page', (string) $this->config->get('system.site')->get('page.front'));
    }
  }

}
