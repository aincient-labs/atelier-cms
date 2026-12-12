<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_site\Plugin\AiCapability;

use Drupal\aincient_core\Attribute\Capability;
use Drupal\aincient_core\Capability\CapabilityBase;
use Drupal\aincient_core\Capability\ExecutableCapabilityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Redirects agent finds a page to send an old address to (room:D-05).
 *
 * Read-only: up to 20 pages whose title or address contains the search text,
 * with the id propose_redirects takes as a page target (a page target follows
 * the page when it moves). Only pages the user may view are listed.
 */
#[Capability(
  id: 'aincient_studio_site:find_pages',
  function_name: 'aincient_find_pages',
  name: 'Find pages',
  description: 'Find pages of this site by title or address (up to 20), with each page\'s id and current address — the id is what propose_redirects takes as "page". Read-only.',
  context_definitions: [
    'search' => new ContextDefinition(data_type: 'string', label: new TranslatableMarkup('Search'), description: new TranslatableMarkup('Part of the page title or address, e.g. "Über uns" or "/team". Omit to list the newest pages.'), required: FALSE),
  ],
)]
final class FindPages extends CapabilityBase implements ExecutableCapabilityInterface {

  protected EntityTypeManagerInterface $entityTypeManager;
  protected AccountInterface $currentUser;
  protected string $result = '';

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->currentUser = $container->get('current_user');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function execute(): void {
    if (!$this->currentUser->hasPermission('use aincient studio redirects')) {
      $this->result = 'Error: you do not have permission to use the Redirects room.';
      return;
    }
    $search = trim((string) $this->getContextValue('search'));
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()->accessCheck(TRUE)->sort('changed', 'DESC')->range(0, 200);
    $nodes = $storage->loadMultiple($query->execute());

    $lines = [];
    foreach ($nodes as $node) {
      $address = $node->toUrl()->toString();
      if ($search !== '' && mb_stripos((string) $node->label(), $search) === FALSE && mb_stripos(rawurldecode($address), $search) === FALSE) {
        continue;
      }
      $lines[] = sprintf('- page %d: "%s" at %s%s', $node->id(), $node->label(), rawurldecode($address), $node->isPublished() ? '' : ' (draft)');
      if (count($lines) === 20) {
        break;
      }
    }
    if ($lines === []) {
      $this->result = $search === '' ? 'The site has no pages yet.' : sprintf('No page matches "%s". Try a shorter part of the title.', $search);
      return;
    }
    array_unshift($lines, $search === '' ? 'Newest pages:' : sprintf('Pages matching "%s":', $search));
    $this->result = implode("\n", $lines);
  }

  /**
   * {@inheritdoc}
   */
  public function getReadableOutput(): string {
    return $this->result;
  }

}
