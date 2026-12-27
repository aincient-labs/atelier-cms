<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Hook;

use Drupal\aincient_pages\Exception\LanguageInUseException;
use Drupal\aincient_pages\WorkingCopy\LanguageRemoval;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\language\ConfigurableLanguageInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps a language on the site while unpublished page work waits in it (0638).
 */
final class LanguageRemovalHooks {

  use StringTranslationTrait;

  /**
   * How many pages the form names.
   */
  private const LISTED = 20;

  public function __construct(
    #[Autowire(service: 'aincient_pages.language_removal')]
    private readonly LanguageRemoval $removal,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The guarantee, for code and drush too. Not for a config import or an
   * uninstall, which must not stop halfway.
   */
  #[Hook('configurable_language_predelete')]
  public function predelete(ConfigurableLanguageInterface $language): void {
    if ($language->isSyncing() || $language->isUninstalling()) {
      return;
    }
    $nids = $this->removal->waiting($language->id());
    if ($nids !== []) {
      throw new LanguageInUseException((string) $language->label(), $nids);
    }
  }

  /**
   * The delete form says which pages, instead of offering a button that fails.
   */
  #[Hook('form_language_delete_form_alter')]
  public function deleteFormAlter(array &$form, FormStateInterface $form_state): void {
    $object = $form_state->getFormObject();
    $nids = $object instanceof EntityFormInterface ? $this->removal->waiting((string) $object->getEntity()->id()) : [];
    if ($nids === []) {
      return;
    }
    $items = [];
    foreach ($this->entityTypeManager->getStorage('node')->loadMultiple(array_slice($nids, 0, self::LISTED)) as $node) {
      $items[] = $node->access('view label') ? $node->toLink()->toRenderable() : $this->t('Page @id', ['@id' => $node->id()]);
    }
    if (count($nids) > self::LISTED) {
      $items[] = $this->t('… and @count more', ['@count' => count($nids) - self::LISTED]);
    }
    $form['aincient_drafts'] = [
      '#weight' => -10,
      'message' => ['#markup' => '<p>' . $this->t('%language cannot be removed yet: these pages have an unpublished draft in it, which would be lost. Publish or delete those drafts first.', ['%language' => $object->getEntity()->label()]) . '</p>'],
      'pages' => ['#theme' => 'item_list', '#items' => $items],
    ];
    $form['description']['#access'] = FALSE;
    $form['actions']['submit']['#access'] = FALSE;
  }

}
