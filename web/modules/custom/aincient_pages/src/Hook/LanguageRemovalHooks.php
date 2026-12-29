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
 * Keeps a language on the site while unpublished work in pages or blocks waits in it (0638).
 */
final class LanguageRemovalHooks {

  use StringTranslationTrait;

  /**
   * How many pages, and how many blocks, the form names.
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
    $blocks = $this->removal->waitingBlocks($language->id());
    if ($nids !== [] || $blocks !== []) {
      throw new LanguageInUseException((string) $language->label(), $nids, $blocks);
    }
  }

  /**
   * The delete form says which pages and blocks, instead of offering a button that fails.
   */
  #[Hook('form_language_delete_form_alter')]
  public function deleteFormAlter(array &$form, FormStateInterface $form_state): void {
    $object = $form_state->getFormObject();
    if (!$object instanceof EntityFormInterface) {
      return;
    }
    $langcode = (string) $object->getEntity()->id();
    $waiting = [];
    foreach (['node' => $this->removal->waiting($langcode), 'media' => $this->removal->waitingBlocks($langcode)] as $type => $ids) {
      if ($ids === []) {
        continue;
      }
      $page = $type === 'node';
      $items = [];
      foreach ($this->entityTypeManager->getStorage($type)->loadMultiple(array_slice($ids, 0, self::LISTED)) as $entity) {
        $label = $entity->access('view label');
        $items[] = match (TRUE) {
          $page => $label ? $entity->toLink()->toRenderable() : $this->t('Page @id', ['@id' => $entity->id()]),
          // A block has no page of its own to link to.
          default => $label ? $this->t('Block “@name”', ['@name' => $entity->label()]) : $this->t('Block @id', ['@id' => $entity->id()]),
        };
      }
      if (count($ids) > self::LISTED) {
        $items[] = $this->t('… and @count more', ['@count' => count($ids) - self::LISTED]);
      }
      $waiting[$page ? 'pages' : 'blocks'] = ['#theme' => 'item_list', '#items' => $items];
    }
    if ($waiting === []) {
      return;
    }
    $form['aincient_drafts'] = [
      '#weight' => -10,
      'message' => ['#markup' => '<p>' . $this->t('%language cannot be removed yet: these have an unpublished draft in it, which would be lost. Publish or delete those drafts first.', ['%language' => $object->getEntity()->label()]) . '</p>'],
    ] + $waiting;
    $form['description']['#access'] = FALSE;
    $form['actions']['submit']['#access'] = FALSE;
  }

}
