<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

/**
 * Grades one observed agent turn against an `expect:` block. Pure and
 * deterministic: outcomes (schema, tools, Checks, media), never wording —
 * `reply` is the one regex on prose, used sparingly.
 *
 * The observation it reads (all keys optional):
 *   reply, error, tools: [{name, args}], ops, rejected, schema (the draft
 *   AFTER the turn's ops), baseline (the draft handed to the turn), tokens
 *   ("media:Name" => "media:12"), known (token => exists), checks
 *   {summary, fail: [..], not_pass: [..]}, media_created: [{id, alt}].
 */
final class AgentEvalAssertions {

  /**
   * @param array<string, mixed> $expect
   * @param array<string, mixed> $o
   *
   * @return list<string>
   *   What went wrong (empty = pass).
   */
  public static function failures(array $expect, array $o): array {
    $failed = [];
    $tokens = (array) ($o['tokens'] ?? []);
    $expect = self::expand($expect, $tokens);
    $schema = is_array($o['schema'] ?? NULL) ? $o['schema'] : [];
    $names = self::toolNames($o);

    if (trim((string) ($o['error'] ?? '')) !== '') {
      $failed[] = 'turn error: ' . trim((string) $o['error']);
    }
    elseif (trim((string) ($o['reply'] ?? '')) === '' && $names === [] && ($o['ops'] ?? []) === []) {
      $failed[] = 'no reply, no tool call, no change';
    }

    foreach ((array) ($expect['tools'] ?? []) as $want) {
      if (!self::anyTool($names, (string) $want)) {
        $failed[] = "tool not called: $want (called: " . ($names === [] ? 'none' : implode(', ', array_unique($names))) . ')';
      }
    }
    // A call the tool REFUSED did nothing the case forbids (0580): image 08's
    // right outcome is generate_image refusing a non-reference and the agent
    // asking which image. Only calls that went through count against tools_not.
    $went = self::toolNames(['tools' => array_filter((array) ($o['tools'] ?? []), [self::class, 'wentThrough'])]);
    foreach ((array) ($expect['tools_not'] ?? []) as $banned) {
      if (self::anyTool($went, (string) $banned)) {
        $failed[] = "tool called but should not be: $banned";
      }
    }
    foreach ((array) ($expect['tool_args'] ?? []) as $tool => $args) {
      $failed = array_merge($failed, self::toolArgs((string) $tool, (array) $args, $o));
    }

    foreach ((array) ($expect['props'] ?? []) as $path => $want) {
      foreach (AgentEvalPath::expand($schema, (string) $path) as $concrete) {
        $got = AgentEvalPath::get($schema, $concrete);
        if (!self::same($got, $want)) {
          $failed[] = sprintf('%s is %s, want %s', $concrete, self::show($got), self::show($want));
        }
      }
    }
    foreach ((array) ($expect['matches'] ?? []) as $path => $pattern) {
      $paths = AgentEvalPath::expand($schema, (string) $path);
      if ($paths === []) {
        $failed[] = "$path matches nothing";
      }
      foreach ($paths as $concrete) {
        // An unset value reads as '' — a pattern that accepts '' (`^(#.+)?$`)
        // says "empty or …"; any other pattern still fails on it.
        $got = AgentEvalPath::get($schema, $concrete) ?? '';
        if (!is_scalar($got) || !preg_match(AgentEvalCase::regex((string) $pattern), (string) $got)) {
          $failed[] = sprintf('%s is %s, want /%s/', $concrete, self::show($got), $pattern);
        }
      }
    }
    foreach ((array) ($expect['present'] ?? []) as $path) {
      $paths = AgentEvalPath::expand($schema, (string) $path);
      if ($paths === []) {
        $failed[] = "$path: nothing there";
      }
      foreach ($paths as $concrete) {
        $got = AgentEvalPath::get($schema, $concrete);
        if ($got === NULL || $got === '' || $got === []) {
          $failed[] = "$concrete is empty";
        }
      }
    }
    foreach ((array) ($expect['absent'] ?? []) as $path) {
      foreach (AgentEvalPath::expand($schema, (string) $path) as $concrete) {
        $got = AgentEvalPath::get($schema, $concrete);
        if ($got !== NULL && $got !== '' && $got !== []) {
          $failed[] = sprintf('%s was set to %s; it should stay unset', $concrete, self::show($got));
        }
      }
    }
    foreach ((array) ($expect['counts'] ?? []) as $path => $want) {
      $got = AgentEvalPath::get($schema, (string) $path);
      $n = is_array($got) ? count($got) : 0;
      if ($msg = self::rangeMiss($n, $want)) {
        $failed[] = "$path has $n items, $msg";
      }
    }
    $baseline = is_array($o['baseline'] ?? NULL) ? $o['baseline'] : [];
    foreach ((array) ($expect['unchanged'] ?? []) as $path) {
      foreach (AgentEvalPath::expand($baseline, (string) $path) as $concrete) {
        // Row ids are minted by the store (0568), not by anyone's edit.
        $was = self::withoutIds(AgentEvalPath::get($baseline, $concrete));
        $got = self::withoutIds(AgentEvalPath::get($schema, $concrete));
        if (!self::same($got, $was)) {
          $failed[] = sprintf('%s changed from %s to %s; it should have been left alone', $concrete, self::show($was), self::show($got));
        }
      }
    }

    if (isset($expect['sections'])) {
      $failed = array_merge($failed, self::sections((array) $expect['sections'], $schema));
    }

    $present = self::tokensIn($schema);
    foreach ((array) ($expect['tokens_include'] ?? []) as $token) {
      if (!in_array(self::bare((string) $token), $present, TRUE)) {
        $failed[] = "the page does not use $token";
      }
    }
    foreach ((array) ($expect['tokens_exclude'] ?? []) as $token) {
      if (in_array(self::bare((string) $token), $present, TRUE)) {
        $failed[] = "the page uses $token but should not";
      }
    }
    if (!empty($expect['no_invented_tokens'])) {
      foreach ((array) ($o['known'] ?? []) as $token => $exists) {
        if (!$exists) {
          $failed[] = "invented a token: $token names nothing";
        }
      }
    }
    if (!empty($expect['no_rejected_ops']) && ($o['rejected'] ?? []) !== []) {
      $failed[] = 'ops were rejected: ' . json_encode($o['rejected'], JSON_UNESCAPED_SLASHES);
    }

    if (($expect['checks'] ?? NULL) === 'no_fail') {
      $checks = $o['checks'] ?? NULL;
      if (!is_array($checks)) {
        $failed[] = 'Checks did not run (no page was built to audit)';
      }
      else {
        foreach ((array) ($checks['fail'] ?? []) as $line) {
          $failed[] = "Checks fail: $line";
        }
      }
    }

    $created = (array) ($o['media_created'] ?? []);
    if (isset($expect['media_created']) && ($msg = self::rangeMiss(count($created), $expect['media_created']))) {
      $failed[] = sprintf('%d media created, %s', count($created), $msg);
    }
    if (isset($expect['media_alt_min'])) {
      foreach ($created as $media) {
        if (mb_strlen(trim((string) ($media['alt'] ?? ''))) < (int) $expect['media_alt_min']) {
          $failed[] = sprintf('media %s has alt %s, want at least %d characters', $media['id'] ?? '?', self::show($media['alt'] ?? ''), (int) $expect['media_alt_min']);
        }
      }
    }

    if (isset($expect['reply']) && !preg_match(AgentEvalCase::regex((string) $expect['reply']), (string) ($o['reply'] ?? ''))) {
      $failed[] = 'the reply does not say /' . $expect['reply'] . '/';
    }
    if (isset($expect['reply_not']) && preg_match(AgentEvalCase::regex((string) $expect['reply_not']), (string) ($o['reply'] ?? ''))) {
      $failed[] = 'the reply says /' . $expect['reply_not'] . '/';
    }
    return $failed;
  }

  /**
   * Replace `{media:Name}` / `{page:Title}` in any string inside a value.
   *
   * @param array<string, string> $tokens
   *   "media:Name" / "page:Title" => token.
   */
  public static function expand(mixed $value, array $tokens): mixed {
    if (is_array($value)) {
      return array_map(static fn($v) => self::expand($v, $tokens), $value);
    }
    if (!is_string($value)) {
      return $value;
    }
    return preg_replace_callback('/\{(media|page):([^}]+)\}/', static fn(array $m) => $tokens[$m[1] . ':' . $m[2]] ?? $m[0], $value);
  }

  /**
   * Every media / page token in a tree (view-mode suffix dropped).
   *
   * @return list<string>
   */
  public static function tokensIn(array $tree): array {
    $found = [];
    array_walk_recursive($tree, static function ($v) use (&$found): void {
      if (is_string($v) && preg_match('/^(media:\d+|entity:node:\d+)(?:@[a-z0-9_]+)?$/', trim($v), $m)) {
        $found[] = $m[1];
      }
    });
    return array_values(array_unique($found));
  }

  /**
   * @return list<string>
   *   Tool names called, as the trail reports them.
   */
  public static function toolNames(array $o): array {
    return array_values(array_map(static fn($t) => (string) ($t['name'] ?? ''), (array) ($o['tools'] ?? [])));
  }

  /**
   * Whether a call did its work: ToolInvoke hands a refusal back as "Error: …".
   */
  public static function wentThrough(mixed $call): bool {
    return !str_starts_with(ltrim((string) (is_array($call) ? ($call['result'] ?? '') : '')), 'Error:');
  }

  /**
   * `aincient_studio_tour`, `capability_preview_page` and `studio_tour` are
   * one spelling to a case: the trail reports the node's name.
   */
  public static function norm(string $name): string {
    return preg_replace('/^(aincient_)?(capability_)?/', '', strtolower(trim($name)));
  }

  /**
   * "Preview_page" and "aincient_preview_page" are the same tool, and `a|b`
   * accepts either of two.
   */
  public static function anyTool(array $names, string $want): bool {
    $have = array_map([self::class, 'norm'], $names);
    foreach (explode('|', $want) as $alt) {
      if (in_array(self::norm($alt), $have, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * @return list<string>
   */
  private static function toolArgs(string $tool, array $args, array $o): array {
    $calls = array_filter((array) ($o['tools'] ?? []), static fn($t) => in_array(self::norm((string) ($t['name'] ?? '')), array_map([self::class, 'norm'], explode('|', $tool)), TRUE));
    if ($calls === []) {
      return ["tool_args: $tool was not called"];
    }
    $last = [];
    foreach ($calls as $call) {
      $ok = TRUE;
      $last = [];
      foreach ($args as $key => $want) {
        $got = ((array) ($call['args'] ?? []))[$key] ?? NULL;
        // `~regex` matches the argument's JSON (an argument that is itself a
        // JSON string, like `changes_json`, reads the same either way).
        $hit = is_string($want) && str_starts_with($want, '~')
          ? preg_match(AgentEvalCase::regex(substr($want, 1)), is_string($got) ? $got : (string) json_encode($got, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === 1
          : self::same($got, $want, TRUE);
        if (!$hit) {
          $ok = FALSE;
          $last[] = sprintf('%s.%s is %s, want %s', $tool, $key, self::show($got), self::show($want));
        }
      }
      if ($ok) {
        return [];
      }
    }
    return $last;
  }

  /**
   * @return list<string>
   */
  private static function sections(array $want, array $schema): array {
    $failed = [];
    $components = array_values(array_map(static fn($s) => (string) ($s['component'] ?? ''), (array) ($schema['sections'] ?? [])));
    $n = count($components);
    $list = $n === 0 ? 'none' : implode(', ', $components);
    foreach (['first' => 0, 'last' => $n - 1] as $key => $at) {
      if (isset($want[$key]) && !in_array($components[$at] ?? '', explode('|', (string) $want[$key]), TRUE)) {
        $failed[] = sprintf('%s section is %s, want %s (sections: %s)', $key, $components[$at] ?? 'none', $want[$key], $list);
      }
    }
    foreach (['count' => $n !== (int) ($want['count'] ?? $n), 'count_min' => $n < (int) ($want['count_min'] ?? 0), 'count_max' => $n > (int) ($want['count_max'] ?? PHP_INT_MAX)] as $key => $miss) {
      if (isset($want[$key]) && $miss) {
        $failed[] = "$n sections, $key is {$want[$key]} (sections: $list)";
      }
    }
    foreach ((array) ($want['components_include'] ?? []) as $c) {
      if (array_intersect(explode('|', (string) $c), $components) === []) {
        $failed[] = "no $c section (sections: $list)";
      }
    }
    foreach ((array) ($want['components_exclude'] ?? []) as $c) {
      if (array_intersect(explode('|', (string) $c), $components) !== []) {
        $failed[] = "has a $c section but should not (sections: $list)";
      }
    }
    if (isset($want['order'])) {
      $at = 0;
      foreach ((array) $want['order'] as $c) {
        $found = FALSE;
        for (; $at < $n; $at++) {
          if (in_array($components[$at], explode('|', (string) $c), TRUE)) {
            $found = TRUE;
            $at++;
            break;
          }
        }
        if (!$found) {
          $failed[] = 'sections are not in the order ' . implode(' > ', (array) $want['order']) . " (sections: $list)";
          break;
        }
      }
    }
    return $failed;
  }

  /**
   * @param int|array<string, int> $want
   *   An exact count, or {min?, max?}.
   */
  private static function rangeMiss(int $n, mixed $want): ?string {
    if (is_array($want)) {
      if (isset($want['min']) && $n < (int) $want['min']) {
        return 'want at least ' . $want['min'];
      }
      if (isset($want['max']) && $n > (int) $want['max']) {
        return 'want at most ' . $want['max'];
      }
      return NULL;
    }
    return $n === (int) $want ? NULL : "want $want";
  }

  /**
   * Equality that ignores an embed's view mode and number-vs-string spelling.
   * Lists compare as sets when $unordered.
   */
  public static function same(mixed $got, mixed $want, bool $unordered = FALSE): bool {
    if (is_array($got) || is_array($want)) {
      if (!is_array($got) || !is_array($want) || count($got) !== count($want)) {
        return FALSE;
      }
      if ($unordered && array_is_list($got) && array_is_list($want)) {
        $a = array_map('json_encode', $got);
        $b = array_map('json_encode', $want);
        sort($a);
        sort($b);
        return $a === $b;
      }
      foreach ($want as $k => $v) {
        if (!array_key_exists($k, $got) || !self::same($got[$k], $v, $unordered)) {
          return FALSE;
        }
      }
      return TRUE;
    }
    if (is_string($got)) {
      $got = self::bare($got);
    }
    if (is_string($want)) {
      $want = self::bare($want);
    }
    if (is_bool($got) || is_bool($want)) {
      return (bool) $got === (bool) $want && $got !== NULL && $want !== NULL;
    }
    return $got === $want || (is_scalar($got) && is_scalar($want) && (string) $got === (string) $want);
  }

  /**
   * A value with every `id` key dropped from the maps inside it.
   */
  private static function withoutIds(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    $out = [];
    foreach ($value as $k => $v) {
      if ($k === 'id') {
        continue;
      }
      $out[$k] = self::withoutIds($v);
    }
    return $out;
  }

  /**
   * A token without its `@view_mode` suffix; any other string unchanged.
   */
  private static function bare(string $value): string {
    return preg_match('/^((?:media:|entity:node:)\d+)@[a-z0-9_]+$/', trim($value), $m) ? $m[1] : $value;
  }

  private static function show(mixed $value): string {
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return mb_strlen((string) $json) > 120 ? mb_substr((string) $json, 0, 117) . '...' : (string) $json;
  }

}
