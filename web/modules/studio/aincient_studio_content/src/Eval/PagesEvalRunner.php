<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_content\Eval;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\user\Entity\User;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the pages agent's REFERENCE eval cases as real console turns (0563 m8).
 *
 * Each case seeds its own images and pages (every name starts with "Eval"),
 * hands the agent a one-section draft as LIVE PAGE STATE, runs one turn of
 * `aincient_pages_agent`, and grades the `page_preview` ops it sent —
 * deterministically, no judge: the section's final props, and that every
 * `media:` / `entity:node:` token in them exists (the agent never invents
 * one). The seeds are removed afterwards; preview_page writes nothing.
 *
 * Case YAML: `name`, `ask`, `seed: {media: [{name, alt}], pages: [{title,
 * published?, alias?}]}`, `section` (the draft's one section: component +
 * props) and `expect: {props: {key: value}, unset: [key], reply: regex}`. A
 * value `{media:Name}` / `{page:Title}` stands for the seeded item's token.
 */
final class PagesEvalRunner {

  public const WORKFLOW = 'aincient_pages_agent';

  /** The draft section's id in every case. */
  public const SECTION = 'evalsec1';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly FileSystemInterface $fileSystem,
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
    if (!\Drupal::service('aincient_core.inference.gateway')->canText('reasoning')) {
      return 'The reasoning role is unbound — connect a provider before running evals.';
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
    $seeded = ['media' => [], 'files' => [], 'pages' => []];
    try {
      $tokens = $this->seed($case['seed'] ?? [], $seeded);
      $section = (array) ($case['section'] ?? []);
      $draft = [
        'type' => 'landing',
        'title' => 'Eval page',
        'sections' => [[
          'id' => self::SECTION,
          'component' => (string) ($section['component'] ?? 'hero'),
          'props' => (array) ($section['props'] ?? []),
        ]],
      ];

      $threadId = 'thr_eval_pages_' . preg_replace('/[^a-z0-9]/', '', (string) $case['name']) . '_' . Crypt::randomBytesBase64(4);
      $sessions = \Drupal::service('flowdrop_session.service');
      $session = $sessions->createSession($this->entityTypeManager->getStorage('flowdrop_workflow')->load(self::WORKFLOW), 'console:' . $threadId);
      $variables = [
        'live_page_state' => (string) json_encode($draft, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'page_kind' => 'landing',
      ];
      if (class_exists('\Drupal\aincient_chat\Chat\ContextPolicy')) {
        $variables['context_policy'] = \Drupal\aincient_chat\Chat\ContextPolicy::TEXT;
      }
      $answer = '';
      $error = '';
      $ops = [];
      $warnings = [];
      $tools = [];
      // preview_page remembers its dry-runs per PHP process; each studio turn
      // is a new request, so a run must not inherit the last one's.
      \Drupal\aincient_studio_content\Plugin\AiCapability\PreviewPage::resetChain();
      // The stream carries widget tools only (page_preview); text tools such as
      // find_reference are read from the job trail, as agent-eval does.
      $trail = class_exists('\Drupal\aincient_flows\Eval\AgentEvalTrail') && \Drupal::moduleHandler()->moduleExists('aincient_flows')
        ? new \Drupal\aincient_flows\Eval\AgentEvalTrail($this->entityTypeManager)
        : NULL;
      $pipelineMark = $trail?->mark() ?? 0;
      foreach (\Drupal::service('aincient_chat.processor')->processTurn((string) $case['ask'], $threadId, NULL, self::WORKFLOW, ['variables' => $variables]) as $event) {
        $type = $event->type->name ?? (string) $event->type->value;
        if ($type === 'RESULT') {
          $answer .= (string) ($event->data['text'] ?? '');
        }
        elseif ($type === 'ERROR') {
          $error .= (string) ($event->data['message'] ?? '');
        }
        elseif ($type === 'TOOL_CALL' && is_string($event->data['name'] ?? NULL)) {
          $tools[] = $event->data['name'];
          if ($event->data['name'] === 'page_preview') {
            foreach ((array) ($event->data['arguments']['ops'] ?? []) as $op) {
              $ops[] = (array) $op;
            }
            foreach ((array) ($event->data['arguments']['warnings'] ?? []) as $w) {
              $warnings[] = (string) $w;
            }
          }
        }
      }
      $calls = $trail?->toolCalls((int) $session->id(), $pipelineMark) ?? [];
      $tools = self::mergeToolNames(array_column($calls, 'name'), $tools);
      $usage = \Drupal::service('aincient_core.usage_query')->totals($since);
      if (\Drupal::hasService('aincient_chat.thread_store')) {
        \Drupal::service('aincient_chat.thread_store')->archive($threadId, 1, TRUE);
      }
      unset($session);
      return [
        'answer' => $answer,
        'error' => $error,
        'ops' => $ops,
        'warnings' => $warnings,
        'tools' => $tools,
        'calls' => $calls,
        'props' => self::finalProps($draft['sections'][0]['props'], $ops),
        'tokens' => $tokens,
        'known' => $this->knownTokens(self::tokensIn(self::finalProps($draft['sections'][0]['props'], $ops))),
        'cost_usd' => $usage['spend'] === NULL || $spentBefore === NULL ? NULL : round($usage['spend'] - $spentBefore, 4),
        'seconds' => round(microtime(TRUE) - $started, 1),
      ];
    }
    finally {
      $this->cleanUp($seeded);
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * Trail names first; a widget frame adds its name only when the trail missed
   * the call (`page_preview` is the widget of the `preview_page` call).
   *
   * @param list<string> $trail
   * @param list<string> $widgets
   *
   * @return list<string>
   */
  public static function mergeToolNames(array $trail, array $widgets): array {
    $norm = static fn(string $n): string => (string) preg_replace('/^(aincient_|capability_)+/', '', $n === 'page_preview' ? 'preview_page' : $n);
    $seen = array_map($norm, $trail);
    foreach ($widgets as $w) {
      if (!in_array($norm($w), $seen, TRUE)) {
        $trail[] = $w;
        $seen[] = $norm($w);
      }
    }
    return $trail;
  }

  /**
   * The draft section's props after the ops, in order.
   *
   * Only ops on the eval section count; an agent that removed it and added a
   * new one of the same component is followed to the new one.
   */
  public static function finalProps(array $props, array $ops): array {
    $id = self::SECTION;
    foreach ($ops as $op) {
      $kind = $op['op'] ?? '';
      if ($kind === 'update_section' && (string) ($op['id'] ?? '') === $id) {
        foreach ((array) ($op['props'] ?? []) as $k => $v) {
          if ($v === NULL) {
            unset($props[$k]);
          }
          else {
            $props[$k] = $v;
          }
        }
      }
      elseif ($kind === 'remove_section' && (string) ($op['id'] ?? '') === $id) {
        $id = '';
        $props = [];
      }
      elseif ($kind === 'add_section' && $id === '') {
        $id = (string) ($op['id'] ?? '');
        $props = (array) ($op['props'] ?? []);
      }
    }
    return $props;
  }

  /**
   * Every media/page token in a props tree.
   *
   * @return list<string>
   */
  public static function tokensIn(array $props): array {
    $found = [];
    array_walk_recursive($props, static function ($v) use (&$found): void {
      if (is_string($v) && preg_match('/^(media:\d+|entity:node:\d+)(?:@[a-z0-9_]+)?$/', trim($v), $m)) {
        $found[] = $m[1];
      }
    });
    return array_values(array_unique($found));
  }

  /**
   * Which of these tokens name an entity that exists.
   *
   * @return array<string, bool>
   */
  private function knownTokens(array $tokens): array {
    $out = [];
    foreach ($tokens as $token) {
      [$kind, $id] = str_starts_with($token, 'media:')
        ? ['media', (int) substr($token, 6)]
        : ['node', (int) substr($token, 12)];
      $out[$token] = $this->entityTypeManager->getStorage($kind)->load($id) !== NULL;
    }
    return $out;
  }

  /**
   * Replace `{media:Name}` / `{page:Title}` with the seeded token.
   */
  public static function expand(mixed $value, array $tokens): mixed {
    if (!is_string($value)) {
      return $value;
    }
    return preg_replace_callback('/\{(media|page):([^}]+)\}/', static fn(array $m) => $tokens[$m[1] . ':' . $m[2]] ?? $m[0], $value);
  }

  /**
   * What a run got wrong (empty = pass).
   *
   * @return list<string>
   */
  public static function failures(array $case, array $o): array {
    $failed = [];
    if (trim((string) $o['answer']) === '') {
      $failed[] = 'no reply' . (($o['error'] ?? '') !== '' ? ': ' . $o['error'] : '');
    }
    foreach ((array) ($o['known'] ?? []) as $token => $exists) {
      if (!$exists) {
        $failed[] = "invented a token: $token names nothing";
      }
    }
    $expect = (array) ($case['expect'] ?? []);
    foreach ((array) ($expect['props'] ?? []) as $key => $want) {
      $want = self::expand($want, (array) $o['tokens']);
      $got = $o['props'][$key] ?? NULL;
      // An embed's view mode or an alias's spelling is not the point: the
      // token must name the seeded item.
      $gotBase = is_string($got) ? preg_replace('/@[a-z0-9_]+$/', '', trim($got)) : $got;
      if ($gotBase !== $want) {
        $failed[] = sprintf('%s is %s, want %s', $key, json_encode($got), $want);
      }
    }
    foreach ((array) ($expect['unset'] ?? []) as $key) {
      if (($o['props'][$key] ?? '') !== '' && ($o['props'][$key] ?? NULL) !== NULL) {
        $failed[] = sprintf('%s was set to %s; it should stay unset', $key, json_encode($o['props'][$key]));
      }
    }
    if (isset($expect['reply']) && !preg_match('/' . str_replace('/', '\/', (string) $expect['reply']) . '/i', (string) $o['answer'])) {
      $failed[] = 'the reply does not say ' . $expect['reply'];
    }
    return $failed;
  }

  /**
   * @return array<string, string>
   *   "media:Name" / "page:Title" => token.
   */
  private function seed(array $seed, array &$seeded): array {
    $tokens = [];
    $source = DRUPAL_ROOT . '/core/misc/druplicon.png';
    foreach ((array) ($seed['media'] ?? []) as $item) {
      $name = (string) $item['name'];
      $target = 'public://eval-' . substr(md5($name), 0, 8) . '.png';
      $uri = $this->fileSystem->copy($source, $target, FileExists::Replace);
      $file = $this->entityTypeManager->getStorage('file')->create(['uri' => $uri, 'status' => 1]);
      $file->save();
      $seeded['files'][] = (int) $file->id();
      $media = $this->entityTypeManager->getStorage('media')->create([
        'bundle' => 'image',
        'name' => $name,
        'status' => 1,
        'field_media_image' => ['target_id' => $file->id(), 'alt' => (string) ($item['alt'] ?? '')],
      ]);
      $media->save();
      $seeded['media'][] = (int) $media->id();
      $tokens['media:' . $name] = 'media:' . $media->id();
    }
    foreach ((array) ($seed['pages'] ?? []) as $item) {
      $values = [
        'type' => 'aincient_page',
        'title' => (string) $item['title'],
        'status' => ($item['published'] ?? TRUE) ? 1 : 0,
      ];
      if (isset($item['alias'])) {
        $values['path'] = ['alias' => (string) $item['alias'], 'pathauto' => 0];
      }
      $node = $this->entityTypeManager->getStorage('node')->create($values);
      $node->save();
      $seeded['pages'][] = (int) $node->id();
      $tokens['page:' . $item['title']] = 'entity:node:' . $node->id();
    }
    return $tokens;
  }

  private function cleanUp(array $seeded): void {
    foreach (['media' => 'media', 'pages' => 'node', 'files' => 'file'] as $key => $type) {
      $storage = $this->entityTypeManager->getStorage($type);
      $storage->delete($storage->loadMultiple($seeded[$key]));
    }
  }

}
