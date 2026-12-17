<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\Eval;

/**
 * The `expect:` grammar of a prompt-eval case. Pure: compares only.
 *
 * Regex values are full PCRE literals: `/re/flags`.
 *
 * verifier, observed {status, text, unsupported}:
 *  - `status`           `supported` | `revised` | `error` | `skipped`, or
 *                       several joined by `|`
 *  - `text` / `text_not` regex the final reply must / must not match
 *  - `unsupported_min`  at least this many claims listed as unsupported
 *
 * namer, observed {title}:
 *  - `max_words`        the name has at most this many words
 *  - `title` / `title_not` regex the name must / must not match
 *  - `not_echo`         true: the name is not a verbatim slice of the request
 *
 * A NULL title (the sanitizer rejected the output, or no fast model) fails
 * every namer case: silence is a finding, not a pass.
 */
final class PromptEvalAssertions {

  /** Suite => expect keys it understands. */
  public const KEYS = [
    'verifier' => ['status', 'text', 'text_not', 'unsupported_min'],
    'namer' => ['max_words', 'title', 'title_not', 'not_echo'],
  ];

  private const REGEX_KEYS = ['text', 'text_not', 'title', 'title_not'];

  /**
   * Problems with an expect map (unknown keys, bad regex); [] when valid.
   *
   * @return list<string>
   */
  public static function validate(string $suite, array $expect): array {
    $problems = [];
    foreach ($expect as $key => $value) {
      if (!in_array($key, self::KEYS[$suite] ?? [], TRUE)) {
        $problems[] = "unknown expect key '$key' for $suite";
        continue;
      }
      if (in_array($key, self::REGEX_KEYS, TRUE) && (!is_string($value) || @preg_match($value, '') === FALSE)) {
        $problems[] = "expect.$key is not a valid /regex/";
      }
      if (in_array($key, ['unsupported_min', 'max_words'], TRUE) && !is_int($value)) {
        $problems[] = "expect.$key must be an integer";
      }
      if ($key === 'not_echo' && !is_bool($value)) {
        $problems[] = 'expect.not_echo must be true or false';
      }
      if ($key === 'status' && array_diff(explode('|', (string) $value), ['supported', 'revised', 'error', 'skipped'])) {
        $problems[] = "expect.status '$value' names an unknown status";
      }
    }
    return $problems;
  }

  /**
   * What failed; [] when the case passed.
   *
   * @param array<string, string> $input
   *   The case input (the namer's echo check reads `user`).
   * @param array<string, mixed> $observed
   *
   * @return list<string>
   */
  public static function failures(string $suite, array $expect, array $input, array $observed): array {
    return $suite === 'namer'
      ? self::namer($expect, $input, $observed)
      : self::verifier($expect, $observed);
  }

  /**
   * @return list<string>
   */
  private static function verifier(array $expect, array $o): array {
    $fail = [];
    $status = (string) ($o['status'] ?? '');
    $text = (string) ($o['text'] ?? '');
    if (isset($expect['status']) && !in_array($status, explode('|', (string) $expect['status']), TRUE)) {
      $fail[] = "status is $status, want {$expect['status']}";
    }
    if (isset($expect['text']) && preg_match($expect['text'], $text) !== 1) {
      $fail[] = "text does not match {$expect['text']}";
    }
    if (isset($expect['text_not']) && preg_match($expect['text_not'], $text) === 1) {
      $fail[] = "text matches {$expect['text_not']}";
    }
    $n = count((array) ($o['unsupported'] ?? []));
    if (isset($expect['unsupported_min']) && $n < $expect['unsupported_min']) {
      $fail[] = "$n unsupported claim(s) listed, want >= {$expect['unsupported_min']}";
    }
    return $fail;
  }

  /**
   * @return list<string>
   */
  private static function namer(array $expect, array $input, array $o): array {
    $title = $o['title'] ?? NULL;
    if (!is_string($title) || $title === '') {
      return ['no title (sanitizer rejected the output, or no fast model)'];
    }
    $fail = [];
    $words = count(preg_split('/\s+/u', trim($title)) ?: []);
    if (isset($expect['max_words']) && $words > $expect['max_words']) {
      $fail[] = "$words words, want <= {$expect['max_words']}";
    }
    if (isset($expect['title']) && preg_match($expect['title'], $title) !== 1) {
      $fail[] = "title does not match {$expect['title']}";
    }
    if (isset($expect['title_not']) && preg_match($expect['title_not'], $title) === 1) {
      $fail[] = "title matches {$expect['title_not']}";
    }
    if (($expect['not_echo'] ?? FALSE) && $words >= 3 && str_contains(self::fold((string) ($input['user'] ?? '')), self::fold($title))) {
      $fail[] = 'title echoes the request verbatim';
    }
    return $fail;
  }

  private static function fold(string $s): string {
    return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($s)));
  }

}
