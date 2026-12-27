<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Form;

use Drupal\aincient_chat\Chat\RunRecords;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * How long the records of finished assistant runs are kept (0683).
 *
 * Owner config: config_ignore keeps `aincient_chat.run_records` through updates.
 */
final class RunRecordsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $configFactory,
    TypedConfigManagerInterface $typedConfigManager,
    private readonly RunRecords $records,
    private readonly DateFormatterInterface $dates,
  ) {
    parent::__construct($configFactory, $typedConfigManager);
  }

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('aincient_chat.run_records'),
      $container->get('date.formatter'),
    );
  }

  protected function getEditableConfigNames(): array {
    return [RunRecords::CONFIG];
  }

  public function getFormId(): string {
    return 'aincient_chat_run_records';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $size = $this->records->size();
    $form['about'] = [
      '#type' => 'item',
      '#markup' => $this->t('For every answer of an assistant the site records each step: what went to the model, what came back, and which tools ran. You need these records to see later how an answer came about. They also hold what people wrote, and they are part of every backup.'),
    ];
    $form['size'] = [
      '#type' => 'item',
      '#title' => $this->t('On record now'),
      '#markup' => $size['since'] === NULL
        ? $this->t('Nothing yet.')
        : $this->formatPlural($size['runs'], '1 run since @since, @size.', '@count runs since @since, @size.', [
          '@since' => $this->dates->format($size['since'], 'custom', 'Y-m-d'),
          '@size' => ByteSizeMarkup::create($size['bytes']),
        ]),
    ];
    $form['limited'] = [
      '#type' => 'radios',
      '#title' => $this->t('Keep records of finished runs'),
      '#options' => [
        0 => $this->t('For ever'),
        1 => $this->t('For a number of days'),
      ],
      '#default_value' => (int) ($this->records->keepDays() !== NULL),
      '#description' => $this->t('Conversations stay in both cases, with their cards and answers. Rules that apply to you, such as the EU AI Act, may ask for a minimum time.'),
    ];
    $form['days'] = [
      '#type' => 'number',
      '#title' => $this->t('Days'),
      '#min' => 1,
      '#max' => RunRecords::MOST_DAYS,
      '#default_value' => $this->config(RunRecords::CONFIG)->get('days') ?? RunRecords::DEFAULT_DAYS,
      '#description' => $this->t('Older records are deleted in the background and cannot be brought back; a run that still waits for an answer, a set time or another system stays. The space is used again for new ones; the number above does not shrink at once.'),
      '#states' => [
        'visible' => [':input[name="limited"]' => ['value' => '1']],
        'required' => [':input[name="limited"]' => ['value' => '1']],
      ],
    ];
    return parent::buildForm($form, $form_state);
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ((int) $form_state->getValue('limited') === 1 && (int) $form_state->getValue('days') < 1) {
      $form_state->setErrorByName('days', $this->t('Enter the number of days.'));
    }
    parent::validateForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config(RunRecords::CONFIG);
    $limited = (int) $form_state->getValue('limited') === 1;
    $days = (int) $form_state->getValue('days') ?: ($config->get('days') ?? RunRecords::DEFAULT_DAYS);
    $config->set('limited', $limited)->set('days', $days)->save();
    parent::submitForm($form, $form_state);
    $old = $limited ? $this->records->olderThan($days) : 0;
    if ($old > 0) {
      $this->messenger()->addWarning($this->formatPlural($old, '1 run is older than that. Its records are deleted in the background from now on, unless it still waits for something.', '@count runs are older than that. Their records are deleted in the background from now on, except those that still wait for something.'));
    }
  }

}
