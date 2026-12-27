<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\aincient_pages\Theme\ComponentLibraryTrial;
use Drupal\aincient_pages\Theme\TolerantComponentManager;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * One faulty component of a pack must not take down the site.
 */
final class AincientPagesServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('plugin.manager.sdc')) {
      $container->getDefinition('plugin.manager.sdc')
        ->setClass(TolerantComponentManager::class)
        ->addMethodCall('setLogger', [new Reference('logger.channel.aincient_pages')])
        ->addMethodCall('setLibraryTrial', [new Definition(ComponentLibraryTrial::class, [
          new Reference('stream_wrapper_manager'),
          new Reference('library.libraries_directory_file_finder'),
        ])]);
    }
  }

}
