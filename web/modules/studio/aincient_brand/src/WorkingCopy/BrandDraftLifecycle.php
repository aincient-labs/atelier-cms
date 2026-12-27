<?php

declare(strict_types=1);

namespace Drupal\aincient_brand\WorkingCopy;

use Drupal\aincient_core\WorkingCopy\WorkingCopyBase;
use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRecordResult;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\BrandRepository;
use Drupal\aincient_pages\BrandRevisioner;
use Drupal\aincient_pages\ChromeRepository;
use Drupal\aincient_pages\LockedConfig;
use Drupal\aincient_pages\SiteIdentity;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Database\Connection;

/**
 * Where the one brand draft starts from and where it goes (0671).
 *
 * The brand is config, with no "saved but not live": a Record is the Publish.
 * So machines never record it, whatever their account is granted (0589).
 */
final class BrandDraftLifecycle implements WorkingCopyLifecycleInterface {

  public const KIND = 'brand';

  /**
   * A site has one brand, without languages.
   */
  public const NAME = 'site';

  /**
   * The refusal of a machine's Record.
   */
  public const PEOPLE_PUBLISH = 'people_publish';

  private const CONFIG = [BrandRepository::CONFIG, SiteIdentity::CONFIG, ChromeRepository::CONFIG];

  public function __construct(
    private readonly BrandDraftContent $content,
    private readonly StorageInterface $stored,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LockedConfig $locked,
    private readonly Connection $database,
    private readonly BrandRepository $brand,
    private readonly SiteIdentity $identity,
    private readonly ChromeRepository $chrome,
    private readonly BrandRevisioner $history,
  ) {}

  public function canonical(WorkingCopyTarget $target): ?WorkingCopyTarget {
    return $target->kind === self::KIND && $target->name === self::NAME && $target->variant === '' ? new WorkingCopyTarget(self::KIND, self::NAME) : NULL;
  }

  /**
   * Read past Drupal's config cache: that one may still hold a Publish that was
   * taken back in this transaction.
   */
  public function loadBase(WorkingCopyTarget $target): WorkingCopyBase {
    $document = $this->content->document(...array_map(fn(string $name): array => $this->stored->read($name) ?: [], self::CONFIG));
    $blank = array_fill_keys(array_map(static fn(string $name): string => "tokens/$name", array_keys($document['tokens'])), '');
    return new WorkingCopyBase($document, self::print($document), blank: $blank);
  }

  public function fingerprint(WorkingCopyTarget $target): string {
    return $this->loadBase($target)->fingerprint;
  }

  /**
   * Of the document alone, so the stage, the menus' layout and the site's
   * addresses, kept in the same config, are no change of the brand. Without
   * empty tokens: an update that brings a new one is none either.
   */
  private static function print(array $document): string {
    $document['tokens'] = array_filter($document['tokens'], static fn(string $value): bool => $value !== '');
    return hash('sha256', (string) json_encode($document));
  }

  public function gone(WorkingCopyTarget $target, string $baseFingerprint = ''): bool {
    return FALSE;
  }

  public function paused(WorkingCopyTarget $target): bool {
    return FALSE;
  }

  public function accessWhilePaused(WorkingCopyTarget $target): ?WorkingCopyTarget {
    return $this->canonical($target);
  }

  public function written(WorkingCopyTarget $target): bool {
    return TRUE;
  }

  public function versions(WorkingCopyTarget $target): array {
    // The newest entry is the brand as it is live.
    return array_map(fn($entry): array => [
      'id' => (int) $entry->id(),
      'saved' => (int) $entry->get('created')->value,
      'uid' => (int) $entry->getOwnerId(),
      'state' => ($this->history->read((int) $entry->id())['identity'] ?? NULL) === NULL ? 'Design only' : '',
      'what' => (string) $entry->get('summary')->value,
    ], array_slice($this->history->recent(), 1));
  }

  /**
   * An entry from before 0.45.0 holds the design alone: the rest stays.
   */
  public function version(WorkingCopyTarget $target, int $id, array $current): ?array {
    $found = $this->history->read($id);
    if ($found === NULL) {
      return NULL;
    }
    $document = $this->content->document($found['design'], $found['identity'] ?? [], $found['layout'] ?? []);
    return [
      'tokens' => $document['tokens'],
      'identity' => $found['identity'] === NULL ? $current['identity'] : $document['identity'],
      'layout' => $found['layout'] === NULL ? $current['layout'] : $document['layout'],
    ];
  }

  public function explain(string $state): string {
    return 'The brand cannot be edited right now.';
  }

  /**
   * There is always a brand.
   */
  public function create(WorkingCopyTarget $target, array $context = []): WorkingCopyRecordResult {
    return WorkingCopyRecordResult::recorded($this->loadBase($target));
  }

  /**
   * Put the draft live. Only what it changed is written: a stored value the
   * document does not show stays.
   */
  public function record(WorkingCopyTarget $target, array $document, string $baseFingerprint, array $context = []): WorkingCopyRecordResult {
    if (!empty($context['machine'])) {
      return WorkingCopyRecordResult::refused(new WorkingCopyRefusal(self::PEOPLE_PUBLISH, 'Only a person can publish the brand. Your changes are in the draft; ask somebody to look at them and publish.'));
    }
    // For the brand this is Publish, so somebody has looked at the list.
    if (empty($context['shown'])) {
      return WorkingCopyRecordResult::refused(new WorkingCopyRefusal(WorkingCopyRefusal::NOT_AS_SHOWN, 'Look at the list of what goes live first, then publish.'));
    }
    // A save elsewhere waits until this one is through.
    $this->locked->lock(self::CONFIG);
    $base = $this->loadBase($target);
    if ($base->fingerprint !== $baseFingerprint) {
      return WorkingCopyRecordResult::refused(new WorkingCopyRefusal(WorkingCopyRefusal::SAVED_MEANWHILE, 'The brand was saved elsewhere meanwhile. Publish again.'));
    }
    $changes = ['tokens' => [], 'identity' => [], 'header' => [], 'footer' => []];
    $fits = $this->content->whole($document);
    foreach (BrandDraftContent::changed($base->document, $document) as [$part, $key, $value]) {
      if ($part === 'tokens' && !isset($fits['tokens'][$key])) {
        // An update of Atelier took this token away.
        continue;
      }
      $kept = $part === 'tokens' || $part === 'identity' ? ($fits[$part][$key] ?? NULL) : ($fits['layout'][$part][$key] ?? NULL);
      if ($kept !== $value) {
        return WorkingCopyRecordResult::refused(new WorkingCopyRefusal(BrandDraftContent::REFUSED, sprintf('%s does not fit any more: "%s". Change it, then publish again.', $this->content->label($part, $key), $value), ['field' => $key]));
      }
      $changes[$part][$key] = $value;
    }
    if (array_filter($changes) === []) {
      return WorkingCopyRecordResult::recorded($base);
    }
    if ($this->database->inTransaction()) {
      $this->database->transactionManager()->addPostTransactionCallback(fn() => $this->forget());
    }
    $also = [
      ...array_map(static fn(string $field): string => strtolower(BrandDraftContent::IDENTITY[$field]), array_keys($changes['identity'])),
      ...($changes['header'] + $changes['footer'] === [] ? [] : ['logo layout']),
    ];
    $this->history->publishing($context['took_part'] ?? [], implode(', ', $also), function () use ($changes): void {
      $this->brand->replace($changes['tokens']);
      $this->identity->replace($changes['identity']);
      $this->chrome->update(array_filter(['header' => $changes['header'], 'footer' => $changes['footer']]));
    });
    return WorkingCopyRecordResult::recorded($this->loadBase($target));
  }

  /**
   * Drop what this request and the config cache hold of the brand. Neither
   * knows when a transaction is rolled back, and they would go on showing the
   * brand that was never published.
   */
  private function forget(): void {
    $this->locked->forget(self::CONFIG);
    // Shows the site's name from the identity.
    $this->configFactory->reset('system.site');
  }

}
