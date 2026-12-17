<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

use Drupal\aincient_flows\Eval\Suite\AgentEvalSuites;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\user\Entity\User;

/**
 * Runs one agent-eval case as real console turns on one thread (the same
 * entry point the console uses: `aincient_chat.processor`) and grades the
 * OUTCOMES. Per turn: apply the case's studio edit to the draft, send the
 * draft as the studio would, collect the stream (RESULT / ERROR / widget
 * TOOL_CALL frames) and the tool calls from the job trail, fold the agent's
 * `page_preview` ops into the draft. After the last turn, optionally save the
 * draft as a page and run Checks on it. Everything seeded or created is
 * removed in `finally`; the thread is archived; the turn runs as uid 1.
 *
 * Cross-module services are resolved at run time (like the other evals).
 */
final class AgentEvalRunner {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly AgentEvalSeeder $seeder,
    private readonly AgentEvalTrail $trail,
  ) {}

  public function preflight(AgentEvalCase $case): ?string {
    foreach (['aincient_chat.processor', 'flowdrop_session.service', 'aincient_core.usage_query', 'aincient_pages.store'] as $sid) {
      if (!\Drupal::hasService($sid)) {
        return "Service $sid is missing.";
      }
    }
    if (!$this->entityTypeManager->getStorage('flowdrop_workflow')->load($case->workflow)) {
      return 'Workflow ' . $case->workflow . ' is not installed.';
    }
    // A switched-off studio refuses its own tools server-side, and a refused
    // call still counts for `tools`: the 2026-12-17 audit suite "passed" on
    // nothing but refusals. Refuse to run rather than grade that (0581).
    if (\Drupal::hasService('plugin.manager.aincient.studios') && \Drupal::hasService('aincient_chat.studio_switch')) {
      $studios = \Drupal::service('plugin.manager.aincient.studios');
      $switch = \Drupal::service('aincient_chat.studio_switch');
      foreach (array_keys($studios->getDefinitions()) as $id) {
        $studio = $studios->createInstance($id);
        if (in_array($case->workflow, $studio->flows(), TRUE) && !$switch->isEnabled($studio->id())) {
          return sprintf('The %s studio is switched off on this site, so its tools would all be refused. Switch it on first: drush atelier:studio-enable %s', $studio->label(), $studio->id());
        }
      }
    }
    $gateway = \Drupal::service('aincient_core.inference.gateway');
    if ($case->workflow !== 'aincient_onboarding' && !$gateway->canText('reasoning')) {
      return 'The reasoning role is unbound — connect a provider before running evals.';
    }
    return NULL;
  }

  /**
   * Run one case once.
   *
   * @return array<string, mixed>
   *   `{case, suite, thread_id, turns: [obs…], failures: [..], pass, cost_usd,
   *   seconds}`; each turn's obs is what AgentEvalAssertions reads.
   */
  public function run(AgentEvalCase $case): array {
    $uid1 = User::load(1) ?? throw new \RuntimeException('User 1 does not exist.');
    $this->accountSwitcher->switchTo($uid1);
    $started = microtime(TRUE);
    $since = min(time(), (int) \Drupal::time()->getRequestTime()) - 5;
    $usage = \Drupal::service('aincient_core.usage_query');
    // Usage rows carry REQUEST time, so a run's cost is a difference of totals.
    $spentBefore = $usage->totals($since)['spend'];
    $suite = AgentEvalSuites::for($case->suite);
    $ctx = new AgentEvalContext();
    $threadId = 'thr_eval_agents_' . $case->suite . '_' . preg_replace('/[^a-z0-9]/', '', strtolower($case->key())) . '_' . strtolower(preg_replace('/[^a-z0-9]/i', '', Crypt::randomBytesBase64(4)));
    $turns = [];
    $failures = [];
    try {
      $this->seeder->seed((array) ($case->fixture['seed'] ?? []), $ctx);
      $draft = $suite->initialDraft($case, $ctx);
      $suite->setUp($case, $ctx, $draft);

      $workflow = $this->entityTypeManager->getStorage('flowdrop_workflow')->load($case->workflow);
      $session = \Drupal::service('flowdrop_session.service')->createSession($workflow, 'console:' . $threadId);
      $sessionId = (int) $session->id();

      foreach ($case->turns as $i => $turn) {
        if (!empty($turn['studio_edit'])) {
          $edits = (array) AgentEvalAssertions::expand((array) $turn['studio_edit'], $ctx->tokens);
          $draft = AgentEvalPath::applyEdits($draft, $edits);
        }
        $baseline = $draft;
        $ask = (string) AgentEvalAssertions::expand((string) $turn['ask'], $ctx->tokens);
        $mediaMark = $this->seeder->maxMediaId();
        $pipelineMark = $this->trail->mark();
        $obs = $this->turn($case, $suite, $ctx, $ask, $threadId, $draft);

        // One apply per preview card, in order, as the studio does (it POSTs
        // each card's ops to /atelier/page/apply and serialises them).
        $rejected = [];
        foreach ($obs['batches'] as $batch) {
          $applied = $suite->advance($draft, $batch);
          $draft = $applied['schema'];
          $rejected = array_merge($rejected, $applied['rejected']);
        }
        $obs += [
          'rejected' => $rejected,
          'schema' => $draft,
          'baseline' => $baseline,
          'tokens' => $ctx->tokens,
          'ask' => $ask,
          'studio_edit' => $turn['studio_edit'] ?? NULL,
          'media_created' => $this->seeder->newMedia($mediaMark, $ctx),
        ];
        $obs['tools'] = $this->mergeTools($this->trail->toolCalls($sessionId, $pipelineMark), $obs['widgets']);
        $obs['known'] = $this->seeder->known(AgentEvalAssertions::tokensIn($draft));
        $turns[$i] = $obs;
      }

      if ($case->wantsChecks()) {
        $turns[count($turns) - 1]['checks'] = $this->runChecks($draft, $ctx);
      }
      if (\Drupal::hasService('aincient_chat.thread_store')) {
        \Drupal::service('aincient_chat.thread_store')->archive($threadId, 1, TRUE);
      }
      unset($session);
      $failures = self::grade($case, $turns);
    }
    catch (\Throwable $e) {
      $failures[] = 'ERROR ' . get_class($e) . ': ' . $e->getMessage();
    }
    finally {
      try {
        $suite->tearDown($ctx);
        $this->seeder->cleanUp($ctx);
      }
      finally {
        $this->accountSwitcher->switchBack();
      }
    }
    $spend = $usage->totals($since)['spend'];
    return [
      'case' => $case->key(),
      'suite' => $case->suite,
      'workflow' => $case->workflow,
      'thread_id' => $threadId,
      'turns' => $turns,
      'failures' => $failures,
      'pass' => $failures === [],
      'cost_usd' => $spend === NULL || $spentBefore === NULL ? NULL : round($spend - $spentBefore, 4),
      'seconds' => round(microtime(TRUE) - $started, 1),
    ];
  }

  /**
   * Run one turn and read the stream.
   *
   * @return array<string, mixed>
   */
  private function turn(AgentEvalCase $case, $suite, AgentEvalContext $ctx, string $ask, string $threadId, array $draft): array {
    $variables = $suite->variables($case, $ctx, $draft);
    if (class_exists('\Drupal\aincient_chat\Chat\ContextPolicy')) {
      $variables['context_policy'] = \Drupal\aincient_chat\Chat\ContextPolicy::TEXT;
    }
    $reply = '';
    $error = '';
    $ops = [];
    $batches = [];
    $widgets = [];
    // preview_page remembers its dry-runs per PHP process; the studio's every
    // turn is a new request, so a turn here must not inherit the last one's.
    if (class_exists('\Drupal\aincient_studio_content\Plugin\AiCapability\PreviewPage')) {
      \Drupal\aincient_studio_content\Plugin\AiCapability\PreviewPage::resetChain();
    }
    foreach (\Drupal::service('aincient_chat.processor')->processTurn($ask, $threadId, $suite->flowOverride($case), $case->workflow, ['variables' => $variables]) as $event) {
      $type = $event->type->name ?? (string) $event->type->value;
      if ($type === 'RESULT') {
        $reply .= (string) ($event->data['text'] ?? '');
      }
      elseif ($type === 'ERROR') {
        $error .= (string) ($event->data['message'] ?? '');
      }
      elseif ($type === 'TOOL_CALL' && is_string($event->data['name'] ?? NULL)) {
        $args = (array) ($event->data['arguments'] ?? []);
        $widgets[] = ['name' => $event->data['name'], 'args' => $args, 'result' => ''];
        if ($event->data['name'] === 'page_preview') {
          $batches[] = array_map(static fn($op): array => (array) $op, (array) ($args['ops'] ?? []));
          foreach ((array) ($args['ops'] ?? []) as $op) {
            $ops[] = (array) $op;
          }
        }
      }
    }
    return ['reply' => trim($reply), 'error' => trim($error), 'ops' => $ops, 'batches' => $batches, 'widgets' => $widgets];
  }

  /**
   * Trail calls first; a widget frame adds a name only when the trail missed it.
   *
   * @param list<array<string, mixed>> $calls
   * @param list<array<string, mixed>> $widgets
   *
   * @return list<array<string, mixed>>
   */
  private function mergeTools(array $calls, array $widgets): array {
    $names = array_column($calls, 'name');
    foreach ($widgets as $w) {
      // `page_preview` is the widget of the `preview_page` call, `studio_tour`
      // of `aincient_studio_tour`: the same call twice is one call.
      if (!in_array($w['name'], $names, TRUE) && !in_array(AgentEvalAssertions::norm($w['name']), array_map([AgentEvalAssertions::class, 'norm'], $names), TRUE)) {
        $calls[] = $w;
      }
    }
    return $calls;
  }

  /**
   * Save the built draft as a page and audit it, as Publish-time Checks do.
   *
   * @return array<string, mixed>|null
   *   `{summary, fail, not_pass, fail_detail?}`, or NULL when there is no page
   *   to audit.
   */
  private function runChecks(array $draft, AgentEvalContext $ctx): ?array {
    if (($draft['sections'] ?? []) === []) {
      return NULL;
    }
    $store = \Drupal::service('aincient_pages.store');
    if ($ctx->workingNid !== NULL) {
      $nid = $ctx->workingNid;
      $store->saveDraft($draft, (string) $nid);
    }
    else {
      $title = (string) ($draft['title'] ?? 'page');
      $draft['title'] = str_starts_with($title, 'Eval') ? $title : 'Eval ' . $title;
      $saved = $store->saveDraft($draft);
      $nid = (int) ($saved['node_id'] ?? 0);
      if ($nid !== 0) {
        $ctx->savedPages[] = $nid;
      }
    }
    $node = $nid ? $this->entityTypeManager->getStorage('node')->load($nid) : NULL;
    if ($node === NULL) {
      return NULL;
    }
    $report = \Drupal::service('aincient_audit.engine')->audit($node, 'draft');
    $fail = [];
    $notPass = [];
    $failDetail = [];
    foreach ($report['checks'] as $check) {
      foreach ($check['findings'] as $f) {
        if ($f['severity'] === 'pass') {
          continue;
        }
        $line = $check['key'] . ': ' . $f['title'];
        $notPass[] = $f['severity'] . ' ' . $line;
        if ($f['severity'] === 'fail') {
          $fail[] = $line;
          // What failed, not only its title: a flaky Checks failure is then
          // diagnosable from the saved dump.
          $failDetail[] = ['finding' => $line, 'detail' => (string) ($f['detail'] ?? ''), 'remediation' => $f['remediation'] ?? NULL];
        }
      }
    }
    return ['summary' => $report['summary'], 'fail' => $fail, 'not_pass' => $notPass] + ($failDetail === [] ? [] : ['fail_detail' => $failDetail]);
  }

  /**
   * What a run got wrong: each turn's own `expect:`, then the case's, graded on
   * the whole run (tools and media are the union over turns).
   *
   * @param list<array<string, mixed>> $turns
   *
   * @return list<string>
   */
  public static function grade(AgentEvalCase $case, array $turns): array {
    $failed = [];
    foreach ($case->turns as $i => $turn) {
      if (isset($turn['expect']) && isset($turns[$i])) {
        foreach (AgentEvalAssertions::failures((array) $turn['expect'], $turns[$i]) as $f) {
          $failed[] = 'turn ' . ($i + 1) . ': ' . $f;
        }
      }
    }
    if ($turns === []) {
      return array_merge($failed, ['no turn ran']);
    }
    $final = self::finalObservation($turns);
    foreach (AgentEvalAssertions::failures($case->expect, $final) as $f) {
      $failed[] = $f;
    }
    return $failed;
  }

  /**
   * The whole run as one observation: last turn's reply/schema/baseline,
   * every turn's tools, ops, rejected ops and created media.
   *
   * @param list<array<string, mixed>> $turns
   *
   * @return array<string, mixed>
   */
  public static function finalObservation(array $turns): array {
    $last = $turns[array_key_last($turns)];
    $final = $last;
    foreach (['tools', 'ops', 'rejected', 'media_created'] as $key) {
      $final[$key] = array_merge(...array_map(static fn($t) => (array) ($t[$key] ?? []), $turns));
    }
    $final['error'] = trim(implode(' ', array_filter(array_column($turns, 'error'))));
    $final['checks'] = $last['checks'] ?? NULL;
    return $final;
  }

}
