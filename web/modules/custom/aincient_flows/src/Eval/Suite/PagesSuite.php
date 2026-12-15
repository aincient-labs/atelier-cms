<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval\Suite;

use Drupal\aincient_flows\Eval\AgentEvalAssertions;
use Drupal\aincient_flows\Eval\AgentEvalCase;
use Drupal\aincient_flows\Eval\AgentEvalContext;

/**
 * The Pages studio: the unsaved draft rides as `live_page_state` (+ its
 * kind), and `site_context` adds the brand brief and the nav links. The
 * studio applies the agent's `page_preview` ops with PageStore::applyOps, so
 * the eval does too — that, not a copy of it, is the authority.
 */
class PagesSuite extends BaseSuite {

  public function initialDraft(AgentEvalCase $case, AgentEvalContext $ctx): array {
    $draft = parent::initialDraft($case, $ctx);
    return $draft + ['type' => 'landing', 'title' => 'Untitled page', 'sections' => []];
  }

  public function variables(AgentEvalCase $case, AgentEvalContext $ctx, array $draft): array {
    $vars = [
      'live_page_state' => (string) json_encode($draft, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      'page_kind' => (string) ($draft['type'] ?? 'landing'),
    ];
    foreach (['identity' => 'site_identity', 'nav' => 'site_nav'] as $key => $var) {
      $text = trim((string) AgentEvalAssertions::expand((string) ($case->fixture['site'][$key] ?? ''), $ctx->tokens));
      if ($text !== '') {
        $vars[$var] = $text;
      }
    }
    if ($ctx->workingNid !== NULL) {
      $vars['working_node_id'] = $ctx->workingNid;
    }
    return $vars;
  }

  public function advance(array $draft, array $ops): array {
    if ($ops === []) {
      return ['schema' => $draft, 'rejected' => []];
    }
    return \Drupal::service('aincient_pages.store')->applyOps($draft, $ops);
  }

}
