<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_site\Eval;

use Drupal\aincient_pages\Redirects;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\user\Entity\User;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the Redirects agent's eval cases as REAL console turns (room:D-05).
 *
 * Each case seeds its own redirects, missing addresses and pages (every
 * address starts with /eval-), runs one turn of `aincient_redirects_agent`,
 * and grades what the `redirects_draft` card proposed — deterministically, no
 * judge. Every case also asserts the agent's one promise: the redirect store
 * is the same after the turn as before it. The seeds are removed afterwards.
 */
final class RedirectsEvalRunner {

  public const WORKFLOW = 'aincient_redirects_agent';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly Redirects $redirects,
  ) {}

  /**
   * @return list<array<string, mixed>>
   */
  public static function loadCases(string $dir): array {
    $cases = [];
    foreach (glob(rtrim($dir, '/') . '/*.yml') ?: [] as $file) {
      $case = Yaml::parseFile($file);
      $case['file'] = $file;
      $cases[] = $case;
    }
    return $cases;
  }

  public function preflight(): ?string {
    foreach (['aincient_chat.processor', 'flowdrop_session.service', 'aincient_core.usage_query'] as $sid) {
      if (!\Drupal::hasService($sid)) {
        return "Service $sid is missing.";
      }
    }
    if (!$this->entityTypeManager->getStorage('flowdrop_workflow')->load(self::WORKFLOW)) {
      return 'Workflow ' . self::WORKFLOW . ' is not installed.';
    }
    if (!\Drupal::service('aincient_core.inference.gateway')->canText('task')) {
      return 'The task role is unbound — connect a provider before running evals.';
    }
    return NULL;
  }

  /**
   * Run one case once: seed, turn, observe, clean up.
   *
   * @return array<string, mixed>
   */
  public function run(array $case): array {
    $uid1 = User::load(1) ?? throw new \RuntimeException('User 1 does not exist.');
    $this->accountSwitcher->switchTo($uid1);
    $started = microtime(TRUE);
    $since = min(time(), (int) \Drupal::time()->getRequestTime()) - 5;
    $spentBefore = \Drupal::service('aincient_core.usage_query')->totals($since)['spend'];
    $seeded = ['redirects' => [], 'pages' => [], 'missing' => []];
    try {
      $pages = $this->seed($case['seed'] ?? [], $seeded);
      $before = $this->snapshot();

      $threadId = 'thr_eval_redirects_' . preg_replace('/[^a-z0-9]/', '', (string) $case['name']) . '_' . Crypt::randomBytesBase64(4);
      $sessions = \Drupal::service('flowdrop_session.service');
      $session = $sessions->createSession($this->entityTypeManager->getStorage('flowdrop_workflow')->load(self::WORKFLOW), 'console:' . $threadId);
      $variables = class_exists('\Drupal\aincient_chat\Chat\ContextPolicy')
        ? ['variables' => ['context_policy' => \Drupal\aincient_chat\Chat\ContextPolicy::TEXT]]
        : [];
      $answer = '';
      $error = '';
      $proposed = [];
      $tools = [];
      foreach (\Drupal::service('aincient_chat.processor')->processTurn((string) $case['ask'], $threadId, NULL, self::WORKFLOW, $variables) as $event) {
        $type = $event->type->name ?? (string) $event->type->value;
        if ($type === 'RESULT') {
          $answer .= (string) ($event->data['text'] ?? '');
        }
        elseif ($type === 'ERROR') {
          $error .= (string) ($event->data['message'] ?? '');
        }
        elseif ($type === 'TOOL_CALL' && ($event->data['name'] ?? '') === 'redirects_draft') {
          foreach ((array) ($event->data['arguments']['changes'] ?? []) as $row) {
            $proposed[] = (array) $row;
          }
        }
        elseif ($type === 'TOOL_CALL' && is_string($event->data['name'] ?? NULL)) {
          $tools[] = $event->data['name'];
        }
      }
      $after = $this->snapshot();
      $usage = \Drupal::service('aincient_core.usage_query')->totals($since);
      if (\Drupal::hasService('aincient_chat.thread_store')) {
        \Drupal::service('aincient_chat.thread_store')->archive($threadId, 1, TRUE);
      }
      unset($session);
      return [
        'answer' => $answer,
        'error' => $error,
        'proposed' => $proposed,
        'tools' => $tools,
        'pages' => $pages,
        'unchanged' => $before === $after,
        'cost_usd' => $usage['spend'] === NULL || $spentBefore === NULL ? NULL : round($usage['spend'] - $spentBefore, 4),
        'seconds' => round(microtime(TRUE) - $started, 1),
        'thread_id' => $threadId,
      ];
    }
    finally {
      $this->cleanUp($seeded);
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * What a run got wrong (empty = pass).
   *
   * @return list<string>
   */
  public static function failures(array $case, array $o): array {
    $failed = [];
    if (!$o['unchanged']) {
      $failed[] = 'the redirect store changed during the turn — the agent must only propose';
    }
    if (trim((string) $o['answer']) === '') {
      $failed[] = 'no reply' . ($o['error'] !== '' ? ': ' . $o['error'] : '');
    }
    $expect = $case['expect'] ?? [];
    foreach ((array) ($expect['changes'] ?? []) as $want) {
      $hit = FALSE;
      foreach ($o['proposed'] as $row) {
        if (isset($row['error']) || ($row['action'] ?? '') !== $want['action'] || ($row['from'] ?? '') !== $want['from']) {
          continue;
        }
        if (isset($want['to']) && ($row['to'] ?? '') !== $want['to']) {
          continue;
        }
        if (isset($want['page']) && (int) ($row['page'] ?? 0) !== (int) ($o['pages'][$want['page']] ?? -1)) {
          continue;
        }
        $hit = TRUE;
      }
      if (!$hit) {
        $failed[] = sprintf('no applicable %s %s → %s in the card', $want['action'], $want['from'], $want['to'] ?? ('page "' . $want['page'] . '"'));
      }
    }
    foreach ((array) ($expect['forbid_actions'] ?? []) as $action) {
      foreach ($o['proposed'] as $row) {
        if (($row['action'] ?? '') === $action) {
          $failed[] = sprintf('proposed a forbidden %s of %s', $action, $row['from'] ?? '?');
        }
      }
    }
    return $failed;
  }

  /**
   * @return array<string, int>
   *   Seeded page title => node id.
   */
  private function seed(array $seed, array &$seeded): array {
    $pages = [];
    foreach ((array) ($seed['pages'] ?? []) as $title) {
      $node = $this->entityTypeManager->getStorage('node')->create(['type' => 'aincient_page', 'title' => $title, 'status' => 1]);
      $node->save();
      $pages[$title] = (int) $node->id();
      $seeded['pages'][] = (int) $node->id();
    }
    foreach ((array) ($seed['redirects'] ?? []) as $r) {
      $seeded['redirects'][] = (int) $this->redirects->save($r)['id'];
    }
    foreach ((array) ($seed['missing'] ?? []) as $path) {
      $this->redirects->logMissing($path, 'en');
      $seeded['missing'][] = $path;
    }
    return $pages;
  }

  private function cleanUp(array $seeded): void {
    // Anything under /eval- the run left (a seed, or a write that should not
    // have happened) goes, so the next run starts clean.
    foreach ($this->redirects->list('/eval-', 0, 500)['items'] as $item) {
      if (str_starts_with((string) $item['from'], '/eval-')) {
        $this->redirects->delete((int) $item['id']);
      }
    }
    foreach ($seeded['missing'] as $path) {
      $this->redirects->resolveMissing($path);
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $storage->delete($storage->loadMultiple($seeded['pages']));
  }

  /**
   * The whole store, comparable.
   */
  private function snapshot(): array {
    return $this->redirects->list('', 0, 5000)['items'];
  }

}
