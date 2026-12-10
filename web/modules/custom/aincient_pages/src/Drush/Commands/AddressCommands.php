<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\aincient_pages\SiteStructure;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The one-time Update addresses action from the command line (DECISIONS 0556, D-06).
 *
 * The console's Structure view offers the same action; both list every address
 * that would move before anything changes, and each move leaves a 301.
 */
final class AddressCommands extends DrushCommands {

  public function __construct(private readonly SiteStructure $structure) {
    parent::__construct();
  }

  public static function create(ContainerInterface $container): self {
    return new self($container->get('aincient_pages.site_structure'));
  }

  /**
   * Nest page addresses under the site structure (lists the moves first).
   */
  #[CLI\Command(name: 'atelier:update-addresses')]
  #[CLI\Option(name: 'apply', description: 'Move the addresses. Without it, only list what would move.')]
  #[CLI\FieldLabels(labels: ['page' => 'Page', 'langcode' => 'Language', 'title' => 'Title', 'from' => 'From', 'to' => 'To'])]
  #[CLI\DefaultTableFields(fields: ['title', 'langcode', 'from', 'to'])]
  #[CLI\Usage(name: 'drush atelier:update-addresses', description: 'List every address the update would change.')]
  #[CLI\Usage(name: 'drush atelier:update-addresses --apply', description: 'Move them; each old address redirects (301).')]
  public function updateAddresses(array $options = ['apply' => FALSE]): RowsOfFields {
    if (!$this->structure->available()) {
      $this->logger()->warning('This site has no site structure yet. Run drush updatedb first.');
      return new RowsOfFields([]);
    }
    if (!$options['apply']) {
      $rows = $this->structure->previewNested();
      $this->logger()->notice($this->structure->nested()
        ? 'Addresses already follow the site structure.'
        : sprintf('%d addresses would move. Run again with --apply to move them.', count($rows)));
      return new RowsOfFields($rows);
    }
    $rows = $this->structure->applyNested();
    $this->logger()->success(sprintf('Moved %d addresses; each old address redirects to the new one.', count($rows)));
    return new RowsOfFields($rows);
  }

}
