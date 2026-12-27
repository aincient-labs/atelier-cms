<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Drush\Commands;

use Drupal\aincient_core\WorkingCopy\SharedDraftsPreparation;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Makes the pages ready for shared drafts (docs/shared-drafts.md).
 *
 * `docker/converge.sh` calls it on every install and upgrade; a site run
 * without it does so after `drush updatedb`.
 */
final class SharedDraftsCommands extends DrushCommands {

  public function __construct(private readonly SharedDraftsPreparation $preparation) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('aincient_core.shared_drafts_preparation'));
  }

  /**
   * Make pages written by an older release ready for shared drafts.
   */
  #[CLI\Command(name: 'aincient:prepare-shared-drafts')]
  #[CLI\Usage(name: 'drush aincient:prepare-shared-drafts', description: 'Run it after the database updates. Running it again is safe.')]
  public function prepare(): int {
    $before = $this->preparation->done();
    try {
      $this->preparation->prepare();
    }
    catch (\Throwable $e) {
      $this->logger()->error('The pages could not be made ready for shared drafts: ' . $e->getMessage());
      // Which of the two decides what docker/converge.sh does.
      $this->io()->writeln($before ? 'Not ready; an earlier run was.' : 'Not ready.');
      return self::EXIT_FAILURE;
    }
    $this->io()->writeln('The pages are ready for shared drafts.');
    return self::EXIT_SUCCESS;
  }

}
