<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_site\Plugin\AiCapability;

use Drupal\aincient_core\Attribute\Capability;
use Drupal\aincient_core\Capability\CapabilityBase;
use Drupal\aincient_core\Capability\ExecutableCapabilityInterface;
use Drupal\aincient_studio_site\Redirects\RedirectsProposer;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Redirects agent's one change tool: it PROPOSES, never writes (room:D-05).
 *
 * Emits a `redirects_draft` widget envelope: every proposed add, edit and
 * delete, checked against the store's rules without writing. The chat card
 * lists them in full and the owner's Apply saves them through the Redirects
 * room's own routes; until then nothing changes. Taint-safe: no write, no
 * outward action (CapabilityRosterTaintGuardTest).
 *
 * @see \Drupal\aincient_studio_site\Redirects\RedirectsProposer
 */
#[Capability(
  id: 'aincient_studio_site:propose_redirects',
  function_name: 'aincient_propose_redirects',
  name: 'Propose redirects',
  description: 'Propose redirect changes as a draft card the owner reviews and applies — nothing changes before they press Apply. changes_json is an array of changes: {"action":"add","from":"/old","to":"/new"} or {"action":"add","from":"/old","page":"entity:node:12"} (a page from find_reference: follows the page when it moves); {"action":"edit","id":5,"to":"/other"} (send only what changes); {"action":"delete","id":5}. status is 301 (moved for good, the default) or 302 (for now). At most 50 changes per call.',
  context_definitions: [
    'changes_json' => new ContextDefinition(data_type: 'string', label: new TranslatableMarkup('Changes'), description: new TranslatableMarkup('A JSON array of changes, e.g. [{"action":"add","from":"/blog/2024/launch","to":"/news"},{"action":"delete","id":7}]. Old addresses start with /; a target is an address, a full URL, or "page": "entity:node:<id>".'), required: TRUE),
  ],
)]
final class ProposeRedirects extends CapabilityBase implements ExecutableCapabilityInterface {

  protected RedirectsProposer $proposer;
  protected AccountInterface $currentUser;
  protected string $result = '';

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->proposer = $container->get('aincient_studio_site.redirects_proposer');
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
    $envelope = $this->proposer->propose((string) $this->getContextValue('changes_json'));
    $this->result = isset($envelope['error']) ? (string) $envelope['error'] : (string) json_encode($envelope);
  }

  /**
   * {@inheritdoc}
   */
  public function getReadableOutput(): string {
    return $this->result;
  }

}
