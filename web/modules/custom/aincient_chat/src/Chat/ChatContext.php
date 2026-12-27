<?php

declare(strict_types=1);

namespace Drupal\aincient_chat\Chat;

use Drupal\Core\Language\LanguageManagerInterface;

/**
 * What the assistant is told about the console in one turn, as prompt variables.
 *
 * From the request's own fields (the drafts on the screen) and from the site.
 * Nothing here is stored: it belongs to this turn only.
 */
final class ChatContext {

  public function __construct(
    private readonly BrandTurnContext $brandTurnContext,
    private readonly LanguageManagerInterface $languageManager,
  ) {}

  /**
   * The `variables` input of a turn's workflow.
   *
   * @param array<string, mixed> $payload
   *   The decoded request.
   *
   * @return array<string, mixed>
   *   Never empty: the context policy is always there.
   */
  public function variables(array $payload): array {
    // Per-turn client context (transient): each studio seeds the workflow's
    // declared `variables` input, which its agent maps into a system-prompt
    // PromptTemplate node. The page studio sends `page_context` (the unsaved
    // page-schema draft → live_page_state + translation_directive); the brand
    // console sends `brand_context` (the unsaved token overrides + staged fonts
    // → live_preview_state); the Globals studio sends `chrome_context` (the
    // unsaved identity + header/footer layout → live_chrome_state). A turn comes
    // from one studio, so at most one is
    // present. It rides turn state only — never the persisted conversation
    // buffer, and never an ambient side channel.
    $variables = $this->pageVariables($payload['page_context'] ?? NULL)
      ?? $this->brandVariables($payload['brand_context'] ?? NULL)
      ?? $this->chromeVariables($payload['chrome_context'] ?? NULL)
      // The Media studio sends `media_context` — the `media:<id>` token of the
      // image currently open — so the image agent can EDIT "this" image
      // (image→image) without the user pasting a token.
      ?? $this->mediaVariables($payload['media_context'] ?? NULL);
    // The page agent ALSO gets the site's already-known context — the brand
    // identity brief + the header/footer nav links — read server-side from the
    // persisted config (unlike the drafts above, these aren't a browser draft).
    // So content creators never restate the site name/voice or paste existing
    // links. The content studio flags its turns with `site_context`; it fires
    // even for a FRESH page (which sends no page_context above), which is
    // exactly when the brief matters most. Merged with `+` — the keys
    // (site_identity/site_nav) never collide with the draft vars, and a NULL
    // draft becomes just the site context.
    if (!empty($payload['site_context'])) {
      $variables = ($variables ?? []) + $this->siteContextVariables();
    }
    // Every agent, every turn, whether or not it has any live state: the rule
    // that live state outranks the conversation, and that the absence of an
    // earlier tool call proves nothing (DECISIONS 0379). Unconditional because
    // a turn with no draft still has a conversation to reason about — and
    // because the moment it becomes conditional, the one workflow that forgot
    // it is the one that reverts a user's edit.
    $variables = ($variables ?? []) + ['context_policy' => ContextPolicy::TEXT];
    $node = $payload['working_node'] ?? NULL;
    if (is_array($node) && !empty($node['nid'])) {
      // The open page's id also rides turn state, so the Checks agent can audit
      // "this page" without asking — the draft JSON carries no node id.
      $variables['working_node_id'] = (int) $node['nid'];
      // The shared draft this tab is in: the agent's edits are written there on
      // the server (0655). Whether this person may is asked when it writes.
      if (is_int($node['draft'] ?? NULL) && ($node['doc'] ?? NULL) !== 'block') {
        $variables += ['working_draft' => $node['draft'], 'working_langcode' => trim((string) ($node['langcode'] ?? ''))]
          // The version the page in this turn's prompt is.
          + (is_int($node['draft_version'] ?? NULL) ? ['working_draft_version' => $node['draft_version']] : []);
      }
      if (($node['draft_undecided'] ?? FALSE) === TRUE) {
        $variables['working_draft_undecided'] = TRUE;
      }
    }
    return $variables;
  }

  /**
   * The brand console's per-turn template variables for the brand agent.
   *
   * Delegates to {@see BrandTurnContext} — the ONE renderer shared with the
   * live-turn eval (`drush aincient:brand-eval`), so what the eval sends the
   * agent is byte-for-byte what the studio sends.
   *
   * @param mixed $brandContext
   *   The decoded `brand_context` payload, or NULL.
   *
   * @return array<string, string>|null
   *   The template variables, or NULL when there's nothing to inject.
   */
  private function brandVariables(mixed $brandContext): ?array {
    return $this->brandTurnContext->variables($brandContext);
  }

  /**
   * Compact the page studio's unsaved page-schema draft for the agent.
   *
   * Carries `{schema: {…page-schema…}}` — the draft the user is currently
   * previewing in the studio. Unlike the brand draft, this rides as the raw
   * page-schema JSON: the Reason node shows it to the agent as the LIVE PAGE
   * STATE to build on, AND the `preview_page` tool decodes the same value to
   * apply the agent's ops against it (one value, two consumers). Returns NULL
   * when there's no draft (a fresh page → no injection).
   *
   * @param mixed $pageContext
   *   The decoded `page_context` payload, or NULL.
   *
   * @return string|null
   *   The page-schema JSON, or NULL when empty/malformed.
   */
  /**
   * Assemble the page studio's per-turn template variables for the page agent.
   *
   * Maps to the `variables` workflow input → the system-prompt PromptTemplate
   * node: `live_page_state` (the page-schema JSON the user is previewing) and,
   * when editing a translation, `translation_directive` (translate-into-this-
   * language guidance). NULL when there's no page draft (a fresh page / a
   * non-page turn → no injection).
   *
   * @param mixed $pageContext
   *   The decoded `page_context` payload, or NULL.
   *
   * @return array<string, string>|null
   *   The template variables, or NULL when there's nothing to inject.
   */
  private function pageVariables(mixed $pageContext): ?array {
    $state = $this->pageContext($pageContext);
    if ($state === NULL) {
      return NULL;
    }
    $vars = ['live_page_state' => $state];
    // Phase 5: the draft's kind rides along so the Prompt Template can emit
    // the per-kind palette (`component_catalog(page_kind)`) — a blog turn
    // stops paying for landing sections, a client kind ships its own menu.
    // The catalog side is never-fatal on an unknown id, so pass it verbatim.
    $kind = is_array($pageContext) ? ($pageContext['schema']['type'] ?? NULL) : NULL;
    if (is_string($kind) && $kind !== '') {
      $vars['page_kind'] = $kind;
    }
    $directive = $this->pageLangContext($pageContext);
    if ($directive !== NULL) {
      $vars['translation_directive'] = $directive;
    }
    return $vars;
  }

  private function pageContext(mixed $pageContext): ?string {
    if (!is_array($pageContext)) {
      return NULL;
    }
    $schema = $pageContext['schema'] ?? NULL;
    if (!is_array($schema) || $schema === []) {
      return NULL;
    }
    $json = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return is_string($json) ? $json : NULL;
  }

  /**
   * The translation directive for the page agent, when the studio is editing a
   * non-source language.
   *
   * The page-schema in `page_draft` resolves to the SOURCE copy as a per-slot
   * fallback for untranslated text, so the agent sees what to translate FROM.
   * This tells it what to translate INTO (the active langcode) and that a
   * symmetric translation's layout is inherited + locked — so it only rewrites
   * the words, never the structure. Returns NULL for the source/default
   * language (no `langcode`) — a monolingual edit needs no directive.
   *
   * @param mixed $pageContext
   *   The decoded `page_context` payload, or NULL.
   *
   * @return string|null
   *   The directive, or NULL when editing the source language.
   */
  private function pageLangContext(mixed $pageContext): ?string {
    if (!is_array($pageContext)) {
      return NULL;
    }
    $langcode = trim((string) ($pageContext['langcode'] ?? ''));
    if ($langcode === '') {
      return NULL;
    }
    $manager = $this->languageManager;
    $target = $manager->getLanguage($langcode);
    if (!$target) {
      return NULL;
    }
    $source = $manager->getDefaultLanguage();
    $mode = trim((string) ($pageContext['mode'] ?? '')) ?: 'symmetric';

    $directive = sprintf(
      "TRANSLATING — the studio is editing the %s (%s) TRANSLATION of this page (layout mode: %s). "
      . "The copy in LIVE PAGE STATE is shown in the source language (%s) as a fallback: translate that "
      . "text INTO %s with update_section ops (and set_meta for the page title), one op per section, "
      . "reusing each section's `id`. Keep every non-text prop verbatim — media:/entity:/block: tokens, "
      . "image/avatar/cover props, and variant/tone/columns.",
      $target->getName(),
      $langcode,
      $mode,
      $source->getName(),
      $target->getName(),
    );
    if ($mode !== 'asymmetric') {
      $directive .= " The layout is INHERITED and LOCKED in symmetric mode: never add, remove, or reorder "
        . "sections — only translate the words. (If the user wants a different layout for this language, "
        . "tell them to click \"Make layout independent\" first.)";
    }
    return $directive;
  }

  /**
   * Assemble the Globals studio's per-turn template variable for the chrome agent.
   *
   * Maps to the `variables` workflow input → the system-prompt PromptTemplate
   * node's `live_chrome_state` Twig var: the unsaved identity + header/footer
   * layout the user is currently previewing. NULL when there's no draft (a
   * non-chrome turn → no injection).
   *
   * @param mixed $chromeContext
   *   The decoded `chrome_context` payload, or NULL.
   *
   * @return array<string, string>|null
   *   The template variables, or NULL when there's nothing to inject.
   */
  private function chromeVariables(mixed $chromeContext): ?array {
    $state = $this->chromeContext($chromeContext);
    return $state === NULL ? NULL : ['live_chrome_state' => $state];
  }

  /**
   * Seed `current_image` from the Media studio's open item token.
   *
   * The image agent's system prompt exposes this as the CURRENT IMAGE token so an
   * "edit this" turn can pass it to generate_image as `source` (image→image). Only
   * a well-formed `media:<id>` token passes through — anything else is dropped, so
   * a malformed value never lands in the prompt.
   *
   * @param mixed $mediaContext
   *   The `media_context` payload — expected to be a `media:<id>` token string.
   *
   * @return array{current_image: string}|null
   *   The variable, or NULL when there's no usable token.
   */
  private function mediaVariables(mixed $mediaContext): ?array {
    if (!is_string($mediaContext)) {
      return NULL;
    }
    $token = trim($mediaContext);
    return preg_match('/^media:\d+$/', $token) === 1 ? ['current_image' => $token] : NULL;
  }

  /**
   * Compact the Globals studio's live chrome draft into readable lines.
   *
   * Carries `{chrome: {header, footer}, identity: {guidelines, footer_note},
   * menus: {main, footer}}` — the draft the user is previewing. Rendered as
   * readable lines (not raw JSON) so the model parses it easily; menus are
   * read-only here (the agent can't edit them) but shown so it knows the nav.
   * Returns NULL when there's nothing to send.
   *
   * @param mixed $chromeContext
   *   The decoded `chrome_context` payload, or NULL.
   *
   * @return string|null
   *   The compacted context, or NULL when empty/malformed.
   */
  private function chromeContext(mixed $chromeContext): ?string {
    if (!is_array($chromeContext)) {
      return NULL;
    }
    $lines = [];

    $identity = $chromeContext['identity'] ?? NULL;
    if (is_array($identity)) {
      $guidelines = is_array($identity['guidelines'] ?? NULL) ? $identity['guidelines'] : [];
      foreach (['name', 'tagline', 'description', 'tone', 'imagery_style', 'imagery_avoid'] as $key) {
        $v = trim((string) ($guidelines[$key] ?? ''));
        if ($v !== '') {
          $lines[] = '- identity.' . $key . ' = ' . $v;
        }
      }
      $note = trim((string) ($identity['footer_note'] ?? ''));
      if ($note !== '') {
        $lines[] = '- identity.footer_note = ' . $note;
      }
    }

    $chrome = $chromeContext['chrome'] ?? NULL;
    if (is_array($chrome)) {
      foreach (['header', 'footer'] as $section) {
        $settings = is_array($chrome[$section] ?? NULL) ? $chrome[$section] : [];
        foreach ($settings as $key => $value) {
          $rendered = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
          $lines[] = '- layout.' . $section . '.' . (string) $key . ' = ' . $rendered;
        }
      }
    }

    // Menus and special pages, each link with its target, so propose_navigation
    // can name links by their text and pages by token (0563 m6).
    $pageRef = \Drupal::hasService('aincient_pages.page_ref') ? \Drupal::service('aincient_pages.page_ref') : NULL;
    $target = static function (string $url) use ($pageRef): string {
      $nid = $pageRef !== NULL && preg_match('/^(entity:node[:\/]\d+|\/\S*)$/', $url) ? $pageRef->nid($url) : NULL;
      return $nid !== NULL ? $pageRef->describe($nid) : $url;
    };
    $menus = $chromeContext['menus'] ?? NULL;
    if (is_array($menus)) {
      $walkLinks = static function (array $links, int $depth) use (&$walkLinks, &$lines, $target): void {
        foreach (array_slice($links, 0, 60) as $link) {
          $title = is_array($link) ? trim(str_replace(["\n", '"'], [' ', "'"], (string) ($link['title'] ?? ''))) : '';
          if ($title === '') {
            continue;
          }
          $url = trim((string) ($link['url'] ?? ''));
          $lines[] = str_repeat('  ', $depth + 1) . '- "' . $title . '"' . ($url !== '' ? ' → ' . $target($url) : '')
            . (($link['enabled'] ?? TRUE) === FALSE ? ' (hidden)' : '');
          if ($depth < 2 && is_array($link['children'] ?? NULL)) {
            $walkLinks($link['children'], $depth + 1);
          }
        }
      };
      foreach (['main' => 'header', 'footer' => 'footer'] as $menu => $label) {
        $links = is_array($menus[$menu] ?? NULL) ? $menus[$menu] : [];
        $lines[] = '- menu.' . $menu . ' (' . $label . ')' . ($links === [] ? ': empty' : ':');
        $walkLinks($links, 0);
      }
    }
    $site = $chromeContext['identity']['site'] ?? NULL;
    if (is_array($site)) {
      foreach (['front' => 'front page', 'page_404' => 'not-found page', 'page_403' => 'access-denied page'] as $key => $label) {
        $value = trim((string) ($site[$key] ?? ''));
        $lines[] = '- special.' . $key . ' (' . $label . ') = ' . ($value === '' ? '(not set)' : $target($value));
      }
    }

    // The site structure draft (DECISIONS 0556): one indented line per page,
    // so the agent can name page ids in structure_json placements.
    $tree = $chromeContext['structure']['tree'] ?? NULL;
    if (is_array($tree) && $tree !== [] && \Drupal::entityTypeManager()->hasDefinition('node')) {
      $flat = [];
      $walk = static function (array $level, int $depth) use (&$walk, &$flat): void {
        foreach ($level as $item) {
          if (is_array($item) && isset($item['page']) && count($flat) < 300) {
            $flat[] = [(int) $item['page'], $depth, is_array($item['segments'] ?? NULL) ? $item['segments'] : []];
            $walk(is_array($item['children'] ?? NULL) ? $item['children'] : [], $depth + 1);
          }
        }
      };
      $walk($tree, 0);
      $nodes = \Drupal::entityTypeManager()->getStorage('node')->loadMultiple(array_column($flat, 0));
      $lines[] = '- structure (page, title, typed segment; indent = child of the line above):';
      foreach ($flat as [$page, $depth, $segments]) {
        $title = isset($nodes[$page]) ? (string) $nodes[$page]->label() : '(missing page)';
        $typed = array_filter(array_map('strval', $segments), static fn(string $v): bool => $v !== '');
        $lines[] = str_repeat('  ', $depth + 1) . '- entity:node:' . $page . ' "' . str_replace(["\n", '"'], [' ', "'"], $title) . '"'
          . ($typed ? ' segment=' . implode(',', array_map(static fn($l, $v) => $l . ':' . $v, array_keys($typed), $typed)) : '');
      }
    }

    return $lines === [] ? NULL : implode("\n", $lines);
  }

  /**
   * The site's persisted, already-known context for the page agent.
   *
   * Two template variables read straight from config (NOT a browser draft, so
   * they need no frontend round-trip): `site_identity` (the brand brief —
   * name/tagline/about/voice) and `site_nav` (the header + footer link
   * inventory). Injecting these means a content creator never re-states the
   * site name/voice or pastes links the site already has. Resolved LAZILY by
   * service id — aincient_chat does NOT depend on aincient_pages (same posture
   * as {@see \Drupal\aincient_chat\EventSubscriber\BrandSliceStreamSubscriber}),
   * so the feature simply no-ops if the pages module isn't installed. Only
   * non-empty vars are returned, so an unconfigured site injects nothing.
   *
   * @return array<string, string>
   *   The template variables (possibly empty).
   */
  private function siteContextVariables(): array {
    $vars = [];

    if (\Drupal::hasService('aincient_pages.site_identity')) {
      $brief = trim((string) \Drupal::service('aincient_pages.site_identity')->promptBrief());
      // Fold the Foundations VISUAL brief (lead palette, corner language, border
      // weight) into the same block, so the SITE BRAND section's "match its
      // palette" promise is real — the image agent gets concrete colours + shape,
      // and the page agent a fuller picture. Read lazily by service id (same
      // posture as the identity brief); no-ops if the pages module is absent.
      if (\Drupal::hasService('aincient_pages.brand')) {
        $visual = trim((string) \Drupal::service('aincient_pages.brand')->visualBrief());
        if ($visual !== '') {
          $brief = $brief === '' ? $visual : $brief . "\n" . $visual;
        }
      }
      if ($brief !== '') {
        $vars['site_identity'] = $brief;
      }
    }

    if (\Drupal::hasService('aincient_pages.chrome')) {
      $chrome = \Drupal::service('aincient_pages.chrome');
      $lines = [];
      foreach (['main' => 'Header', 'footer' => 'Footer'] as $menu => $label) {
        $links = $this->renderNavLinks($chrome->nav($menu));
        if ($links !== []) {
          $lines[] = $label . ' nav:';
          $lines = array_merge($lines, $links);
        }
      }
      if ($lines !== []) {
        $vars['site_nav'] = implode("\n", $lines);
      }
    }

    return $vars;
  }

  /**
   * Flatten a {@see \Drupal\aincient_pages\SiteChrome::nav()} tree into readable
   * `- Label → /url (entity:node:N)` lines, indented by nesting depth.
   *
   * @param array<mixed> $links
   *   The nested [{label, url, below}] link tree.
   * @param int $depth
   *   The current nesting depth (drives indentation).
   *
   * @return string[]
   *   One line per link, deepest last.
   */
  private function renderNavLinks(array $links, int $depth = 0): array {
    $out = [];
    foreach ($links as $link) {
      if (!is_array($link)) {
        continue;
      }
      $label = trim((string) ($link['label'] ?? ''));
      if ($label === '') {
        continue;
      }
      $url = trim((string) ($link['url'] ?? ''));
      // A page link also carries its token, the form a link prop stores (0563 m5).
      $page = '';
      if (str_starts_with($url, '/') && \Drupal::hasService('aincient_pages.page_ref')) {
        $nid = \Drupal::service('aincient_pages.page_ref')->nid(parse_url($url, PHP_URL_PATH) ?: $url);
        $page = $nid !== NULL ? ' (entity:node:' . $nid . ')' : '';
      }
      $out[] = str_repeat('  ', $depth + 1) . '- ' . $label . ($url !== '' ? ' → ' . $url . $page : '');
      $below = is_array($link['below'] ?? NULL) ? $link['below'] : [];
      if ($below !== []) {
        $out = array_merge($out, $this->renderNavLinks($below, $depth + 1));
      }
    }
    return $out;
  }

}
