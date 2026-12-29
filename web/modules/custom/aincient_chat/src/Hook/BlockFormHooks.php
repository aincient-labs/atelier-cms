<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Hook;

use Drupal\Core\Form\EnforcedResponseException;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Url;
use Drupal\media\MediaForm;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A reusable block is written in Atelier only.
 *
 * Drupal's own forms for it (edit, and add or edit a translation) save past the
 * rule that one save goes at a time (0676), so whoever opens one lands on the
 * block in Atelier. Core also leads there after a translation was deleted.
 */
final class BlockFormHooks {

  public function __construct(private readonly RequestStack $requests) {}

  #[Hook('form_media_form_alter')]
  public function toAtelier(array &$form, FormStateInterface $form_state): void {
    $object = $form_state->getFormObject();
    if (!$object instanceof MediaForm || $object->getEntity()->bundle() !== 'block') {
      return;
    }
    $block = $object->getEntity();
    $room = ['studio' => 'content', 'doc_type' => 'block', 'nid' => $block->id()];
    $url = match (TRUE) {
      $block->isNew() => Url::fromRoute('aincient_chat.console'),
      $block->isDefaultTranslation() => Url::fromRoute('aincient_chat.console_doc', $room),
      default => Url::fromRoute('aincient_chat.console_doc_translation', $room + ['langcode' => $block->language()->getId()]),
    };
    // Drupal's lists add one, and it would win over this address.
    $this->requests->getCurrentRequest()?->query->remove('destination');
    throw new EnforcedResponseException(new RedirectResponse($url->toString(), 303));
  }

}
