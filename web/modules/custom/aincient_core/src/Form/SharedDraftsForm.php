<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Form;

use Drupal\aincient_core\WorkingCopy\Engine\DraftPolicy;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The shared drafts policy (docs/shared-drafts.md, 0624, 0627, 0631):
 * cleanup of locked and idle drafts, and the front door's limits.
 *
 * Owner config: `aincient_core.shared_drafts` is fenced from converge's
 * config import by config_ignore, so what the owner sets here survives an
 * upgrade. Every value
 * reads back through {@see DraftPolicy}, which keeps limits under the
 * engine's ceilings.
 */
final class SharedDraftsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $configFactory,
    TypedConfigManagerInterface $typedConfigManager,
    private readonly DraftPolicy $policy,
  ) {
    parent::__construct($configFactory, $typedConfigManager);
  }

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('aincient_core.drafts.policy'),
    );
  }

  protected function getEditableConfigNames(): array {
    return [DraftPolicy::CONFIG];
  }

  public function getFormId(): string {
    return 'aincient_core_shared_drafts';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $policy = $this->policy;
    $retention = $policy->retentionDays();

    $form['cleanup'] = [
      '#type' => 'details',
      '#title' => $this->t('Cleanup'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#description' => $this->t('A draft locked by Start new is read-only and never comes back. Recorded work lives in the page revisions, so cleanup only removes drafts nobody can continue.'),
    ];
    $form['cleanup']['delete_locked'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Delete locked drafts after a while'),
      '#default_value' => $retention !== NULL,
    ];
    $form['cleanup']['retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Keep locked drafts for (days)'),
      '#min' => 1,
      '#max' => DraftPolicy::CEILING_DAYS,
      '#default_value' => $retention ?? $this->config(DraftPolicy::CONFIG)->get('cleanup.retention_days') ?? DraftPolicy::DEFAULT_RETENTION_DAYS,
      '#states' => ['visible' => [':input[name="cleanup[delete_locked]"]' => ['checked' => TRUE]]],
    ];
    $form['cleanup']['keep_latest_locked'] = [
      '#type' => 'checkbox',
      '#title' => $this->t("Keep each page's latest locked draft"),
      '#description' => $this->t('So work set aside by Start new can still be read. Only while the page (or translation) exists.'),
      '#default_value' => $policy->keepLatestLocked(),
    ];
    $form['cleanup']['keep_idle_active'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Keep idle drafts'),
      '#description' => $this->t('When off, a draft nobody changed for a while and with nothing unrecorded ends. A draft whose language is off never ends this way.'),
      '#default_value' => $policy->keepIdleActive(),
    ];
    $form['cleanup']['idle_days'] = [
      '#type' => 'number',
      '#title' => $this->t('End idle drafts after (days)'),
      '#min' => 1,
      '#max' => DraftPolicy::CEILING_DAYS,
      '#default_value' => $policy->idleDays(),
      '#states' => ['visible' => [':input[name="cleanup[keep_idle_active]"]' => ['checked' => FALSE]]],
    ];

    $form['limits'] = [
      '#type' => 'details',
      '#title' => $this->t('Limits'),
      '#open' => FALSE,
      '#tree' => TRUE,
      '#description' => $this->t('What one editor or agent may send. Values above the built-in ceiling are lowered to it.'),
    ];
    foreach ([
      'changes' => [$this->t('Most changes in one batch'), $policy->maxChanges(), DraftPolicy::CEILING_CHANGES],
      'change_bytes' => [$this->t('Most bytes one change may take'), $policy->maxChangeBytes(), DraftPolicy::CEILING_CHANGE_BYTES],
      'per_minute' => [$this->t('Most batches one channel may send a minute'), $policy->perMinute(), DraftPolicy::CEILING_PER_MINUTE],
      'channels_per_hour' => [$this->t('Most channels one account may open an hour'), $policy->channelsPerHour(), DraftPolicy::CEILING_CHANNELS_PER_HOUR],
    ] as $key => [$title, $value, $ceiling]) {
      $form['limits'][$key] = [
        '#type' => 'number',
        '#title' => $title,
        '#min' => 1,
        '#max' => $ceiling,
        '#default_value' => $value,
      ];
    }
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $cleanup = $form_state->getValue('cleanup');
    $limits = $form_state->getValue('limits');
    $this->config(DraftPolicy::CONFIG)
      ->set('cleanup', [
        'delete_locked' => (bool) $cleanup['delete_locked'],
        'retention_days' => (int) $cleanup['retention_days'],
        'keep_latest_locked' => (bool) $cleanup['keep_latest_locked'],
        'keep_idle_active' => (bool) $cleanup['keep_idle_active'],
        'idle_days' => (int) $cleanup['idle_days'],
      ])
      ->set('limits', array_map('intval', array_intersect_key($limits, array_flip(['changes', 'change_bytes', 'per_minute', 'channels_per_hour']))))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
