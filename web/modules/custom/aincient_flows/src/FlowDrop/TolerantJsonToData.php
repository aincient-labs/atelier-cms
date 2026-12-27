<?php

declare(strict_types=1);

namespace Drupal\aincient_flows\FlowDrop;

use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\JsonToData;

/**
 * FlowDrop's "JSON to Data", tolerant of a sentence around the JSON (A2-03).
 *
 * The engine's tolerant mode reads pure JSON or a code fence. Models also write
 * a sentence and then the bare object; that answer is right and was thrown away.
 * Strict mode is the engine's own. Belongs upstream; drop this when it is there.
 */
final class TolerantJsonToData extends JsonToData {

  /**
   * Opening braces tried in one answer, so that a long one costs little.
   */
  private const MAX_TRIES = 50;

  public function process(ParameterBagInterface $params): array {
    $result = parent::process($params);
    $input = $params->get('json');
    if (($result['success'] ?? TRUE) || !is_string($input)) {
      return $result;
    }
    $data = self::objectIn($input);
    return $data === NULL ? $result : ['data' => $data, 'success' => TRUE, 'parse_source' => 'prose'];
  }

  /**
   * The JSON objects that stand in the text, or NULL when there are none.
   *
   * Several become one, the later winning: "it was {…}, now {…}", or one object
   * for each kind of value. Never a part of an object that is broken itself:
   * that would pass for an answer that changes something else, or nothing.
   */
  private static function objectIn(string $text): ?array {
    $found = NULL;
    $offset = 0;
    for ($try = 0; $try < self::MAX_TRIES && ($start = strpos($text, '{', $offset)) !== FALSE; $try++) {
      $candidate = self::balanced($text, $start);
      if ($candidate === NULL) {
        // Cut off: what came before may be half of the answer.
        return NULL;
      }
      $data = json_decode($candidate, TRUE);
      if (is_array($data)) {
        foreach ($data as $key => $value) {
          $before = $found[$key] ?? NULL;
          // Two lots of values of one kind belong together; a list is replaced.
          $both = is_array($before) && is_array($value) && !array_is_list($before) && !array_is_list($value);
          $found[$key] = $both ? array_replace($before, $value) : $value;
        }
        $found ??= [];
      }
      elseif (str_contains($candidate, ':')) {
        // Meant as JSON, and broken. "{button_radius}" in a sentence is not.
        return NULL;
      }
      $offset = $start + strlen($candidate);
    }
    return $found;
  }

  /**
   * From this brace to the one that closes it; NULL when none does.
   */
  private static function balanced(string $text, int $start): ?string {
    // Strings first, so that a brace inside one does not count.
    preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"|[{}]/s', $text, $tokens, PREG_OFFSET_CAPTURE, $start);
    $depth = 0;
    foreach ($tokens[0] as [$token, $at]) {
      $depth += $token === '{' ? 1 : ($token === '}' ? -1 : 0);
      if ($depth === 0) {
        return substr($text, $start, $at - $start + 1);
      }
    }
    return NULL;
  }

}
