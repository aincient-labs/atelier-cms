<?php

declare(strict_types=1);

namespace Drupal\aincient_brand;

use Aincient\PageModel\ColorContrast;
use Drupal\aincient_brand\WorkingCopy\BrandDraftContent;
use Drupal\aincient_brand\WorkingCopy\BrandDraftLifecycle;
use Drupal\aincient_core\WorkingCopy\Access\DraftPeople;
use Drupal\aincient_core\WorkingCopy\Engine\DraftProcessor;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\Core\Session\AccountInterface;

/**
 * What a Publish of the brand draft would change on the site, and who changed
 * it (0653, 0671): asked before every Publish.
 */
final class BrandGoingLive {

  public function __construct(
    private readonly BrandDraftContent $content,
    private readonly BrandDraftLifecycle $lifecycle,
    private readonly DraftStore $drafts,
    private readonly DraftProcessor $processor,
    private readonly DraftPeople $people,
    private readonly ColorContrast $contrast,
  ) {}

  /**
   * @return array{first: bool, changes: list<array{label: string, text: string, gone: string, by: list<string>}>, others: list<string>, advice: list<string>, shown: array}|\Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal
   *   `advice`: colours that go together badly once all of it is live, whoever
   *   chose which. `shown`: what the list is about, for the Publish that follows.
   */
  public function of(AccountInterface $account): array|WorkingCopyRefusal {
    $target = new WorkingCopyTarget(BrandDraftLifecycle::KIND, BrandDraftLifecycle::NAME);
    $draft = $this->drafts->activeDraft($target);
    if ($draft === NULL) {
      return ['first' => FALSE, 'changes' => [], 'others' => [], 'advice' => [], 'shown' => (object) []];
    }
    $plan = $this->processor->plan($target, $draft);
    if ($plan instanceof WorkingCopyRefusal) {
      return $plan;
    }
    [$live, $next] = [$plan['page']->document, $plan['document']];

    $by = $all = [];
    foreach ($this->drafts->unrecordedEdits($draft) as ['who' => $who, 'changes' => $ops]) {
      $name = $this->people->nameFor($who, (int) $account->id());
      $all[$name] = TRUE;
      foreach (BrandDraftContent::fields($ops) as $field) {
        $by[$field][$name] = TRUE;
      }
    }
    $changes = $named = [];
    foreach (BrandDraftContent::changed($live, $next) as [$part, $key, $value, $was]) {
      $names = $by["$part.$key"] ?? [];
      $named += $names;
      $changes[] = ['label' => $this->content->label($part, $key)] + $this->content->change($part, $key, $was, $value) + ['by' => array_map('strval', array_keys($names))];
    }
    return [
      'first' => FALSE,
      'changes' => $changes,
      'others' => array_map('strval', array_keys(array_diff_key($all, $named))),
      'advice' => $this->advice($live['tokens'], $next['tokens']),
      'shown' => ['draft' => (int) $draft['id'], 'version' => (int) $draft['version'], 'page' => $plan['page']->fingerprint],
    ];
  }

  /**
   * Colours that become hard to read with this Publish; what is hard to read on
   * the site already is not its doing.
   *
   * @return list<string>
   */
  private function advice(array $live, array $next): array {
    [$live, $next] = [array_filter($live, 'strlen'), array_filter($next, 'strlen')];
    $pairs = fn(array $tokens): array => [
      ...array_map(static fn(array $r): array => [$r['on'], $r['surface'], $r['ratio']], $this->contrast->failures($tokens)),
      ...array_map(static fn(array $r): array => [$r['text'], $r['surface'], $r['ratio']], $this->contrast->legibilityFailures($tokens)),
    ];
    $before = $pairs($live);
    return array_values(array_map(
      fn(array $pair): string => sprintf('“%s” is hard to read on “%s”: contrast %s, and %s is needed.', $this->content->label('tokens', $pair[0]), $this->content->label('tokens', $pair[1]), $pair[2], ColorContrast::AA_NORMAL),
      array_filter($pairs($next), static fn(array $pair): bool => !in_array($pair, $before, TRUE)),
    ));
  }

}
