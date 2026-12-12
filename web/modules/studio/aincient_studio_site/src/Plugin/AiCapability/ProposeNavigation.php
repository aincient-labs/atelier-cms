<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_site\Plugin\AiCapability;

use Drupal\aincient_core\Attribute\Capability;
use Drupal\aincient_core\Capability\CapabilityBase;
use Drupal\aincient_core\Capability\ExecutableCapabilityInterface;
use Drupal\aincient_studio_site\Navigation\NavigationProposer;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Navigation agent's menu and special-page tool: it PROPOSES (0563 m6).
 *
 * Emits a `navigation_draft` widget envelope: every proposed menu link and
 * special-page change, checked without writing. The chat card lists them and
 * the owner's Apply puts them into the room's draft; the room's Publish makes
 * them live. Taint-safe: no write, no outward action
 * (CapabilityRosterTaintGuardTest).
 *
 * @see \Drupal\aincient_studio_site\Navigation\NavigationProposer
 */
#[Capability(
  id: 'aincient_studio_site:propose_navigation',
  function_name: 'aincient_propose_navigation',
  name: 'Propose navigation',
  description: 'Propose header/footer menu links and special pages (front page, not-found page, access-denied page) as a card the owner reviews; their Apply puts the changes into the room\'s draft and their Publish makes them live. changes_json is an array of changes: {"action":"add_link","menu":"main","title":"About","page":"entity:node:12"} (or "url":"https://…" / "/contact"; optional "under":"<parent link text>", "after":"<sibling link text>"); {"action":"rename_link","menu":"footer","link":"<current text>","title":"<new text>"}; {"action":"remove_link","menu":"main","link":"<text>"}; {"action":"set_special","role":"front","page":"entity:node:12"} (role front, page_404 or page_403; "page":"" clears it). menu is main (header) or footer. Pages come from the site structure in LIVE CHROME STATE. At most 30 changes per call.',
  context_definitions: [
    'changes_json' => new ContextDefinition(data_type: 'string', label: new TranslatableMarkup('Changes'), description: new TranslatableMarkup('A JSON array of changes, e.g. [{"action":"add_link","menu":"main","title":"Team","page":"entity:node:9","after":"About"},{"action":"set_special","role":"page_404","page":"entity:node:30"}]. Existing links are named by their text.'), required: TRUE),
  ],
)]
final class ProposeNavigation extends CapabilityBase implements ExecutableCapabilityInterface {

  protected NavigationProposer $proposer;
  protected AccountInterface $currentUser;
  protected string $result = '';

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->proposer = $container->get('aincient_studio_site.navigation_proposer');
    $instance->currentUser = $container->get('current_user');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function execute(): void {
    // The room's own gate (the same as preview_chrome and the chrome save).
    if (!$this->currentUser->hasPermission('administer aincient pages')) {
      $this->result = 'Error: you do not have permission to change the site navigation.';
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
