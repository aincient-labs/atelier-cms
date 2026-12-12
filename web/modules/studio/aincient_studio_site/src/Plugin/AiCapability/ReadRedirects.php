<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_site\Plugin\AiCapability;

use Drupal\aincient_core\Attribute\Capability;
use Drupal\aincient_core\Capability\CapabilityBase;
use Drupal\aincient_core\Capability\ExecutableCapabilityInterface;
use Drupal\aincient_pages\Redirects;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Redirects agent reads the site's redirects (DECISIONS 0560, room:D-05).
 *
 * Read-only: one page of the redirect list, optionally filtered by a search
 * over old and new addresses. The ids it shows are what propose_redirects
 * names when it edits or deletes one.
 */
#[Capability(
  id: 'aincient_studio_site:read_redirects',
  function_name: 'aincient_read_redirects',
  name: 'Read redirects',
  description: 'List the site\'s redirects (old address → where it goes, with its id and status), 50 at a time, newest first. Optional search filters old and new addresses; offset pages through the rest. Read-only.',
  context_definitions: [
    'search' => new ContextDefinition(data_type: 'string', label: new TranslatableMarkup('Search'), description: new TranslatableMarkup('Only redirects whose old or new address contains this text, e.g. "/blog/2024". Omit for all.'), required: FALSE),
    'offset' => new ContextDefinition(data_type: 'integer', label: new TranslatableMarkup('Offset'), description: new TranslatableMarkup('Skip this many (for the next 50). Omit to start at the newest.'), required: FALSE),
  ],
)]
final class ReadRedirects extends CapabilityBase implements ExecutableCapabilityInterface {

  protected Redirects $redirects;
  protected AccountInterface $currentUser;
  protected string $result = '';

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->redirects = $container->get('aincient_pages.redirects');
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
    $offset = max(0, (int) $this->getContextValue('offset'));
    $page = $this->redirects->list($search, $offset, 50);
    if ($page['total'] === 0) {
      $this->result = $search === '' ? 'The site has no redirects.' : sprintf('No redirect matches "%s".', $search);
      return;
    }
    $lines = [sprintf('%d redirect%s%s; showing %d–%d:', $page['total'], $page['total'] === 1 ? '' : 's', $search === '' ? '' : sprintf(' matching "%s"', $search), $offset + 1, $offset + count($page['items']))];
    foreach ($page['items'] as $item) {
      $target = $item['page'] ? sprintf('entity:node:%d "%s" (%s)', $item['page'], $item['page_title'] ?? '?', $item['to']) : $item['to'];
      $lines[] = sprintf('- id %d: %s → %s [%d]', $item['id'], $item['from'], $target, $item['status']);
    }
    $this->result = implode("\n", $lines);
  }

  /**
   * {@inheritdoc}
   */
  public function getReadableOutput(): string {
    return $this->result;
  }

}
