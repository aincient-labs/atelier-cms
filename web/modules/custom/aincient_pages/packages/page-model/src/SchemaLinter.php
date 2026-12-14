<?php

declare(strict_types=1);

namespace Aincient\PageModel;

use Aincient\PageModel\Catalog\EffectiveCatalog;

/**
 * Structural lint of an agent-emitted section against its component schema.
 *
 * The page agent's "ally" — the page analogue of the brand agent's contrast
 * warnings. The grammar validator ({@see \Drupal\aincient_pages\PageStore}) CLAMPS a schema so it
 * always renders; this layer is ADVISORY: it explains, in the agent's own
 * feedback channel, WHY a section won't look right — a prop it doesn't
 * recognise, a content array it left empty, or a row field that's misnamed —
 * so the model self-corrects instead of silently shipping an empty band.
 *
 * It reasons purely from the compiled {@see EffectiveCatalog} (the single source of the
 * prop vocabulary + the repeatable-row shapes), so the lint can never drift
 * from what the renderer actually consumes.
 *
 * Why this exists: an SDC tolerates unknown props (it just ignores them), so a
 * section whose data sits under the wrong key — e.g. `testimonials` instead of
 * `quotes` — renders a heading band with no cards and no error. The lint turns
 * that silent failure into a precise message the agent can act on.
 */
final class SchemaLinter {

  /**
   * Lint one section's props against its component schema.
   *
   * @param \Aincient\PageModel\Catalog\EffectiveCatalog $catalog
   *   The compiled palette of the page's kind (the defs to lint against).
   * @param string $component
   *   The placeable component name (section or layout container).
   * @param array $props
   *   The emitted props.
   * @param bool $full
   *   TRUE for a whole new section (add_section) — also flags content arrays
   *   left empty. FALSE for a partial edit (update_section), where an absent
   *   array may already exist on the draft, so "renders empty" is suppressed.
   *
   * @return array<int, string>
   *   Human/agent-readable advisory messages (empty when the section is clean).
   */
  public static function lint(EffectiveCatalog $catalog, string $component, array $props, bool $full = TRUE): array {
    $def = $catalog->placeable($component);
    if ($def === NULL) {
      // Unknown components are handled by the allow-list, not here.
      return [];
    }
    $specs = $def['props'];
    // Top-level sections also take the universal props (an `anchor`), which no
    // component declares; this linter only ever sees top-level ops.
    $allowed = array_merge(array_keys($specs), ComponentCatalog::UNIVERSAL_PROPS);

    // Declared array props → their expected row fields ([] for a scalar list).
    $arrayProps = [];
    foreach ($specs as $prop => $hint) {
      if (str_starts_with($hint, '[')) {
        $arrayProps[$prop] = self::rowFields($hint);
      }
    }

    $issues = [];
    // Array props an unknown prop's rows were redirected to — so we don't ALSO
    // nag that they're empty (the agent already knows where the data belongs).
    $redirected = [];

    // 1) Unknown top-level props — the SDC silently ignores them, so flag each
    //    and (when the value looks like misplaced rows) point at the right prop.
    foreach ($props as $key => $value) {
      if (in_array($key, $allowed, TRUE)) {
        continue;
      }
      $hint = '';
      if (is_array($value)) {
        foreach ($arrayProps as $arrayProp => $fields) {
          if (empty($props[$arrayProp])) {
            $hint = sprintf(' Did you mean "%s"? Move these rows there.', $arrayProp);
            $redirected[$arrayProp] = TRUE;
            break;
          }
        }
      }
      $issues[] = sprintf('"%s" has no prop "%s" — it is ignored.%s', $component, $key, $hint);
    }

    // 2) Content arrays: empty → renders blank (full sections only); present →
    //    validate each row's fields against the declared shape.
    foreach ($arrayProps as $prop => $fields) {
      $value = $props[$prop] ?? NULL;
      $present = is_array($value) && $value !== [];
      if (!$present) {
        if ($full && !isset($redirected[$prop])) {
          $issues[] = sprintf(
            '"%s" has no "%s" yet, so it renders empty — add %s:%s.',
            $component, $prop, $prop, $specs[$prop],
          );
        }
        continue;
      }
      if ($fields === []) {
        // A list of scalars (no row shape to check).
        continue;
      }
      // A row's `id` (0568) and the studio-only fields the draft carries
      // (slides: overlay, fit) are known, not misplaced data.
      $known = array_merge($fields, ['id'], array_map('strval', (array) ($def['rows'][$prop]['studio_fields'] ?? [])));
      $badFields = [];
      foreach ($value as $row) {
        if (!is_array($row)) {
          continue;
        }
        foreach (array_keys($row) as $field) {
          if (!in_array($field, $known, TRUE)) {
            $badFields[$field] = TRUE;
          }
        }
      }
      if ($badFields !== []) {
        $issues[] = sprintf(
          '"%s.%s" rows take {%s}; ignored unknown field(s): %s.',
          $component, $prop, implode(',', $fields), implode(', ', array_keys($badFields)),
        );
      }
    }

    return $issues;
  }

  /**
   * Lint the image and link props of one section, rows included (0563 m4).
   *
   * Images are `media:<id>` tokens; a raw URL or a made-up value renders no
   * picture. A link target is an `entity:node:<id>` token, a site path, a
   * fragment or an absolute URL; anything else is dropped at render. With
   * $describe (token → descriptor with a `status`, or NULL when the token
   * points at nothing), a dangling token and a draft link target are named
   * too: the renderer drops the first silently and hides the second from
   * visitors until the page is published.
   *
   * @param string $component
   *   The section's component, for the message.
   * @param array $props
   *   The emitted props.
   * @param callable(string): ?array|null $describe
   *   Resolves a token, or NULL to skip the existence checks.
   *
   * @return array{warnings: list<string>, notices: list<string>}
   *   Warnings: fix and re-send. Notices: valid, but tell the user (a draft
   *   link target, DECISIONS 0563).
   */
  public static function lintReferences(string $component, array $props, ?callable $describe = NULL): array {
    $issues = [];
    $notices = [];
    $walk = static function (array $values, string $path) use (&$walk, &$issues, &$notices, $component, $describe): void {
      foreach ($values as $key => $value) {
        $where = $path === '' ? (string) $key : $path . (is_int($key) ? '[' . $key . ']' : '.' . $key);
        if (is_array($value)) {
          $walk($value, $where);
          continue;
        }
        if (!is_string($key) || !is_string($value) || trim($value) === '') {
          continue;
        }
        $v = trim($value);
        if (ComponentCatalog::isImageProp($key)) {
          if (!preg_match('/^media:\d+$/', $v)) {
            $issues[] = preg_match('#^(https?:)?//|^/#', $v)
              ? sprintf('"%s.%s" is a raw image URL (%s) — images must be media:<id> tokens. Find one with find_reference (types "image"), or ask the user to upload it.', $component, $where, $v)
              : sprintf('"%s.%s" = "%s" is not a media:<id> token, so no image renders. Find one with find_reference (types "image").', $component, $where, $v);
          }
          elseif ($describe !== NULL && $describe($v) === NULL) {
            $issues[] = sprintf('"%s.%s" = %s points at no image (deleted or never existed), so nothing renders. Find a real one with find_reference — do not invent ids.', $component, $where, $v);
          }
          continue;
        }
        if (ComponentCatalog::isLinkProp($key)) {
          if (preg_match('/^entity:node:\d+$/', $v)) {
            $target = $describe !== NULL ? $describe($v) : [];
            if ($target === NULL) {
              $issues[] = sprintf('"%s.%s" = %s points at no page, so the link is dropped. Find the page with find_reference (types "page").', $component, $where, $v);
            }
            elseif (($target['status'] ?? NULL) === 'unpublished') {
              $notices[] = sprintf('"%s.%s" links to the draft page "%s" (%s): the link stays hidden from visitors until that page is published. Tell the user.', $component, $where, $target['label'] ?? '', $v);
            }
            continue;
          }
          if (!preg_match('#^(/|\#|[a-z][a-z0-9+.-]*:)#i', $v)) {
            $issues[] = sprintf('"%s.%s" = "%s" is not a link target — use an entity:node:<id> token (find_reference), a site path like /pricing, or a full https:// URL.', $component, $where, $v);
          }
        }
      }
    };
    $walk($props, '');
    return ['warnings' => $issues, 'notices' => $notices];
  }

  /**
   * Rewrite page links to the `entity:node:<id>` token (0563 m5).
   *
   * A link prop may name a page as `/node/12`, `entity:node/12`, a bare id or
   * its address `/about`; stored as the token, the link follows the page when
   * its address changes and the draft/dangling checks can see it. $toToken maps
   * one value to a token, or NULL to leave the value alone (external URLs,
   * fragments, paths that are no page). Rows are walked like
   * {@see self::lintReferences()}.
   *
   * @param array $props
   *   The emitted props.
   * @param callable(string): ?string $toToken
   *   Value → `entity:node:<id>`, or NULL.
   *
   * @return array
   *   The props, page links as tokens.
   */
  public static function normalizeLinks(array $props, callable $toToken): array {
    foreach ($props as $key => $value) {
      if (is_array($value)) {
        $props[$key] = self::normalizeLinks($value, $toToken);
        continue;
      }
      if (!is_string($key) || !is_string($value) || !ComponentCatalog::isLinkProp($key)) {
        continue;
      }
      $v = trim($value);
      if ($v === '' || preg_match('/^entity:node:\d+$/', $v) || preg_match('#^(\#|(https?|mailto|tel):)#i', $v)) {
        continue;
      }
      $token = $toToken($v);
      if (is_string($token) && preg_match('/^entity:node:\d+$/', $token)) {
        $props[$key] = $token;
      }
    }
    return $props;
  }

  /**
   * Parse the declared row fields out of a repeatable hint, e.g.
   * `[{quote,author,role,avatar}]` → `['quote','author','role','avatar']`.
   * Returns [] for a hint with no `{…}` (a list of scalars).
   */
  private static function rowFields(string $hint): array {
    $open = strpos($hint, '{');
    if ($open === FALSE) {
      return [];
    }
    // The first row object's own fields: drop anything nested inside it
    // (`panels`: `[{label,open,blocks:[{component,props}]}]` → label, open,
    // blocks).
    $depth = 0;
    $inner = '';
    for ($i = $open + 1, $n = strlen($hint); $i < $n; $i++) {
      $c = $hint[$i];
      if ($depth === 0 && $c === '}') {
        break;
      }
      if ($c === '[' || $c === '{') {
        $depth++;
      }
      elseif ($c === ']' || $c === '}') {
        $depth--;
      }
      elseif ($depth === 0) {
        $inner .= $c;
      }
    }
    $fields = array_map(static fn(string $f): string => trim(explode(':', $f)[0]), explode(',', $inner));
    return array_values(array_filter($fields, static fn($s) => $s !== ''));
  }

}
