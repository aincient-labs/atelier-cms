<?php

declare(strict_types=1);

namespace Drupal\aincient_brand;

use Aincient\PageModel\DesignTokens;
use Drupal\aincient_brand\WorkingCopy\BrandDraftContent;
use Drupal\aincient_brand\WorkingCopy\BrandDraftLifecycle;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftAgent;
use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_pages\BrandDraftWriterInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * The brand assistant's edits, written on the server (0655, 0671).
 */
final class BrandDraftWriter implements BrandDraftWriterInterface {

  public function __construct(
    private readonly DraftAgent $agent,
    private readonly DraftStore $drafts,
    private readonly BrandDraftContent $content,
    private readonly BrandDraftLifecycle $lifecycle,
    private readonly DesignTokens $tokens,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function write(int $draft, ?int $seen, array $changes): array {
    $target = new WorkingCopyTarget(BrandDraftLifecycle::KIND, BrandDraftLifecycle::NAME);
    $names = [];
    foreach ($this->tokens->all() as $name => $def) {
      $names[$def['css_var']] = $name;
    }
    [$values, $kept] = $changes['reset'] ? $this->back($target, $draft) : [[], []];
    foreach ($changes['tokens'] as $cssVar => $value) {
      if (isset($names[$cssVar])) {
        $values[$names[$cssVar]] = $value;
      }
    }
    // One op per value: a refused one does not take the others along. The web
    // fonts follow from the font tokens.
    $ops = [];
    foreach ($values as $name => $value) {
      $ops[] = ['op' => 'set_tokens', 'tokens' => [$name => $value]];
    }
    $label = fn(array $op): string => $this->content->label('tokens', (string) key($op['tokens']));
    $done = $this->agent->edit(new DraftSender($this->currentUser), 'chat', $target, $draft, $ops, $seen);
    $refused = array_map(static fn(array $r): array => ['label' => $label($r['op'])] + $r['refusal']->toArray(), $done['refused']);
    $lines = [];
    if ($done['stopped'] !== NULL) {
      $lines[] = ($done['pending'] ? '' : 'NOTHING of it is in the draft: ') . $done['stopped']->reason;
    }
    elseif ($refused !== []) {
      $lines[] = 'Not in the draft: ' . implode(' ', array_map(static fn(array $r): string => $r['label'] . ' (' . $r['reason'] . ')', $refused));
    }
    if ($kept !== []) {
      $lines[] = 'Left as they are, because other people changed them: ' . implode(', ', $kept) . '. Only the user can discard those, with the Discard button.';
    }
    return [
      'version' => $done['version'],
      'written' => [
        'draft' => $draft,
        'changes' => array_map($label, $done['written']),
        'kept' => $kept,
        'refused' => $refused,
        'stopped' => $done['stopped']?->toArray(),
      ],
      'said' => implode(' ', $lines),
    ];
  }

  /**
   * The saved values of what this person and their assistant changed; what
   * somebody else changed too is not theirs to take back.
   *
   * @return array{array<string, string>, list<string>}
   *   Token => saved value, and the labels of what stays.
   */
  private function back(WorkingCopyTarget $target, int $draft): array {
    $row = $this->drafts->draft($draft);
    $now = $row === NULL ? NULL : $this->drafts->document($draft, (int) $row['version']);
    if ($now === NULL) {
      return [[], []];
    }
    $others = [];
    foreach ($this->drafts->unrecordedEdits($row) as ['who' => $who, 'changes' => $ops]) {
      if ($who['sender'] !== (int) $this->currentUser->id()) {
        $others += array_fill_keys(BrandDraftContent::fields($ops), TRUE);
      }
    }
    $values = $kept = [];
    foreach (BrandDraftContent::changed($this->lifecycle->loadBase($target)->document, $now) as [$part, $name, , $was]) {
      if ($part !== 'tokens') {
        continue;
      }
      if (isset($others["$part.$name"])) {
        $kept[] = $this->content->label($part, $name);
      }
      else {
        $values[$name] = $was;
      }
    }
    return [$values, $kept];
  }

}
