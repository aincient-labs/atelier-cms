<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_content\Plugin\AiCapability;

use Aincient\PageModel\RowIdentity;
use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Aincient\PageModel\Catalog\EffectiveCatalog;
use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\ComponentId;
use Drupal\aincient_audit\Check\InternalLinkCheck;
use Drupal\aincient_pages\LinkTarget;
use Drupal\aincient_pages\PageRef;
use Drupal\aincient_pages\PageContent;
use Drupal\aincient_pages\PageSchemaSummariser;
use Drupal\aincient_pages\PageStore;
use Drupal\aincient_pages\WorkingCopy\PageDraftLifecycle;
use Aincient\PageModel\SchemaLinter;
use Drupal\aincient_pages\Reference\ReferenceCatalog;
use Drupal\aincient_core\Attribute\Capability;
use Drupal\aincient_core\WorkingCopy\Access\DraftSender;
use Drupal\aincient_core\WorkingCopy\Engine\DraftAgent;
use Drupal\aincient_core\WorkingCopy\WorkingCopyRefusal;
use Drupal\aincient_core\WorkingCopy\WorkingCopyTarget;
use Drupal\aincient_core\Capability\CapabilityBase;
use Drupal\aincient_core\Capability\ExecutableCapabilityInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * AIncient capability: preview page edits in the user's LIVE page studio.
 *
 * The page agent's ONLY edit tool — and, like its brand sibling
 * {@see \Drupal\aincient_brand\Plugin\AiCapability\PreviewBrand}, it writes
 * NOTHING to the live site. A page can only be persisted through the studio's
 * Publish button (there is no "save page" tool); the agent's job is to drive the
 * studio's live preview by emitting incremental SECTION OPS against the page the
 * user is watching.
 *
 * It emits a generative-UI widget envelope (`{"__widget__": "page_preview",
 * "payload": {"ops": …}}`). The dispatcher harvests it out of the agent's tool
 * results; the `page_preview` widget applies the ops to the SAME unsaved-draft
 * store the studio's controls write (server-side via /atelier/page/apply, which
 * runs {@see \Drupal\aincient_pages\PageStore::applyOps}), so the preview
 * recomposes instantly and shows as an unsaved edit. The deliberate write stays
 * the studio's Publish (/atelier/page/save) — so the agent can iterate freely
 * ("add a stats band" → "make the hero split") without touching the live site.
 *
 * The current draft (with each section's index) is shown to the agent in the
 * system prompt as the LIVE PAGE STATE, so it can target ops precisely. Here we
 * STRUCTURALLY validate the ops (known op, known component) for fast agent
 * feedback and — when the workflow wires the draft into `page_state` — dry-run
 * them through PageStore::applyOps, the same authority the studio's apply runs,
 * so the result carries a `status` (applied / partially_applied / refused /
 * unverified), the refused ops with reasons, and `sections_now` (the order the
 * page actually has). The client still applies the ops to its own draft; the
 * dry-run only makes the model's tool result tell the truth (bug B3).
 *
 * @see \Drupal\aincient_pages\PageStore::applyOps()
 * @see \Drupal\aincient_studio_content\Controller\PageController
 */
#[Capability(
  id: 'aincient_studio_content:preview_page',
  function_name: 'aincient_preview_page',
  name: 'Preview page',
  description: 'Edit the page the user is composing in the LIVE page studio by emitting a list of section OPS. This recomposes the preview INSTANTLY and stages it as an unsaved draft — it does NOT publish (the user does that with the Publish button). Use it for every change so the user sees it happen. Ops (JSON array): set_meta {type?,title?,description?,canonical_url?,og_title?,og_description?,og_image?}; set_teaser {title?,description?,image?}; set_content {category?,lead?,author?,author_bio?,date?,cover?,body_md?}; add_section {component, props?, after?, replaces?}; update_section {id, props?, component?}; remove_section {id}; reorder {order:[…]}; switch_components {} (ONLY when an edit was refused because the page still uses an older version of a component, and ONLY after the user agreed: it switches every such section to the current one in place). To CONVERT a section to another component keep its id: update_section {id, component:"grid", props} or add_section {replaces:id,…} — never remove+add, that discards the section\'s translations. A page\'s TYPE (its page KIND — the site\'s kinds are listed in the system prompt as PAGE KINDS) is FIXED WHEN THE PAGE IS CREATED and cannot be changed afterwards — set_meta {type:…} is only accepted while the page has never been saved, and is REFUSED on an existing page. If the user asks to change an existing page\'s kind (e.g. turn a landing page into a blog post), do not try: tell them a new page of that kind has to be created instead. set_content writes a recipe-kind page, e.g. a blog post (ONLY on a page whose kind is a locked recipe — on a composition page it is refused, not silently ignored): the article body goes in body_md as MARKDOWN (## headings, **bold**, lists, > quotes, `code`, links — NOT HTML), cover is a media:<id> token, and lead/author/author_bio/date/category are plain text; a field set to empty string clears it. On a NEW, never-saved draft you may open with set_meta {type:…,title:…} (e.g. type:"blog") and then set_content. set_meta also sets the page\'s SEO/meta tags — description (~50–160 chars), canonical_url, and Open Graph og_title/og_description/og_image — as per-page overrides; pass an empty string to clear one back to the site default. og_image is an image: give it a media:<id> token (preferred, like the teaser image) or a full URL. set_teaser sets how the page shows up when REFERENCED as a card (in-site listings/teasers) — its teaser title, a short teaser description, and a teaser image given as a media:<id> token (NOT a URL); this is distinct from both the page body and the SEO/meta tags. Pass an empty string to clear a teaser field. set_teaser\'s fields ride FLAT on the op, e.g. {"op":"set_teaser","title":"…","description":"…"} — NEVER nest them under a "teaser" key, and NEVER put teaser fields on set_meta (they will be dropped). Target sections by their stable "id" from LIVE PAGE STATE (preferred — survives reordering); a numeric "index"/"after" still works as a fallback. The current draft — sections (with ids) and any "meta" overrides — is shown in the system prompt as LIVE PAGE STATE; component names + props are listed there too.',
  context_definitions: [
    'ops' => new ContextDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Section ops'),
      description: new TranslatableMarkup('An ARRAY of ops to apply to the current page draft (each op is an object), e.g. [{"op":"set_meta","title":"Lumen","description":"A calm place to write."},{"op":"set_teaser","title":"Lumen","description":"Write without friction."},{"op":"add_section","component":"hero","props":{"heading":"Hi","variant":"split"}},{"op":"update_section","id":"a1b2c3d4","props":{"tone":"brand"}},{"op":"update_section","id":"a1b2c3d4","component":"grid"}]. To CONVERT a section to another component, keep its id — update_section {id, component} (or add_section {replaces:id, component, props}), never remove_section + add_section, which discards that section\'s translations. Teaser fields are FLAT on set_teaser — do not nest them under "teaser" or place them on set_meta. Target a section by its "id" from the LIVE PAGE STATE in the system prompt (numeric "index" still works).'),
      required: TRUE,
      // Declare the element shape so the tool projects as a real JSON array of
      // objects (not a string the model must remember to JSON-encode). Every
      // schema-respecting provider then emits a native array; the AI data-type
      // layer still decodes a JSON-string fallback from a looser provider.
      constraints: [
        'SimpleToolItems' => [
          'type' => 'object',
          'description' => 'One section op — an object whose "op" key selects the action (set_meta, set_teaser, set_content, add_section, update_section, remove_section, reorder) and whose other keys carry that op\'s fields, e.g. {"op":"add_section","component":"hero","props":{"heading":"Hi"}}.',
        ],
      ],
    ),
    // GRAPH-supplied, never model-supplied: the workflow wires its system-prompt
    // `variables` bag (which carries `live_page_state` + `working_node_id`) into
    // this port, so FlowDrop injects it from run state and withholds it from the
    // model's tool schema (a connected input). With it, the tool dry-runs the ops
    // against the SAME draft the studio holds and reports what actually landed —
    // refused ops by name and the resulting section order — instead of a blanket
    // "previewing N edits" the model then reports as done (bug B3).
    'page_state' => new ContextDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Live page state'),
      description: new TranslatableMarkup('Wired from the workflow, not authored by the model.'),
      required: FALSE,
    ),
    // GRAPH-supplied too: the turn's chat message, wired from chat_input. A
    // site path the user typed themselves is kept even when no page answers it
    // yet (they may create it later); one the model made up is not written
    // (DECISIONS 0576).
    'user_message' => new ContextDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('User message'),
      description: new TranslatableMarkup('Wired from the workflow, not authored by the model.'),
      required: FALSE,
    ),
  ],
)]
final class PreviewPage extends CapabilityBase implements ExecutableCapabilityInterface {

  /**
   * The current user.
   */
  protected AccountInterface $currentUser;

  /**
   * The readable output (the widget envelope, or an error).
   */
  protected string $result = '';

  /**
   * The component catalog.
   *
   * This tool can't see WHICH page the ops will land on (the widget applies
   * them client-side against the studio draft), so the fast structural check
   * here accepts any component SOME kind allows — the union across kinds. The
   * authoritative per-kind clamp stays PageStore::applyOps(), which knows the
   * draft's type.
   */
  protected ComponentCatalogInterface $catalog;

  /**
   * The page store — its applyOps() is the dry-run authority.
   */
  protected PageStore $store;

  /**
   * The reference catalog: do an op's media / page tokens point at anything?
   */
  protected ReferenceCatalog $references;

  /**
   * Reads a page reference in any spelling (0563 m5).
   */
  protected PageRef $pageRef;

  /**
   * Mints the ids pinned on new sections.
   */
  protected UuidInterface $uuid;

  /**
   * The Checks studio's links check, or NULL while that studio is off.
   *
   * Optional on purpose: preview_page works without Checks; with it, the dry-run
   * draft is graded by the SAME check Checks runs after the save, so a link
   * this call wrote that Checks would fail comes back as a warning now.
   */
  protected ?InternalLinkCheck $linkCheck = NULL;

  /**
   * Does a link go somewhere on this site (0576).
   */
  protected LinkTarget $linkTarget;

  /**
   * Writes into a page's shared draft (0655).
   */
  protected DraftAgent $draftAgent;

  protected PageSchemaSummariser $summariser;

  /**
   * The link values already on the wired draft (the owner's), as a set.
   *
   * @var array<string, true>
   */
  private array $draftLinks = [];

  /**
   * Per-request dry-run results, keyed by the turn's injected page state.
   *
   * The injected state is the draft as the turn STARTED, but a second
   * preview_page call in the same turn lands on top of the first (the client
   * serialises the applies). So each dry-run remembers its result under the
   * turn's starting state, and the next call in the same request builds on it.
   *
   * @var array<string, array>
   */
  private static array $chained = [];

  /**
   * The version of a shared draft this turn's agent knows by now, keyed by the
   * draft and the version the turn began with.
   *
   * @var array<string, int>
   */
  private static array $known = [];

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->currentUser = $container->get('current_user');
    $instance->catalog = $container->get('aincient_pages.catalog');
    $instance->store = $container->get('aincient_pages.store');
    $instance->references = $container->get('aincient_pages.reference_catalog');
    $instance->pageRef = $container->get('aincient_pages.page_ref');
    $instance->uuid = $container->get('uuid');
    $instance->linkTarget = $container->get('aincient_pages.link_target');
    $instance->draftAgent = $container->get('aincient_core.drafts.agent');
    $instance->summariser = $container->get('aincient_pages.schema_summariser');
    if ($container->has('aincient_audit.check.internal_links')) {
      $instance->linkCheck = $container->get('aincient_audit.check.internal_links');
    }
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function execute(): void {
    if (!self::mayUseStudio($this->currentUser, 'content', 'checks')) {
      $this->result = 'Error: you do not have permission to edit pages.';
      return;
    }

    // `ops` is an array param: a schema-respecting provider sends a native list,
    // and the AI data-type layer decodes a JSON-string fallback (a looser
    // provider, or a string port) into the same array before it reaches us.
    // Accept either shape.
    $decoded = $this->getContextValue('ops');
    if (is_string($decoded)) {
      $trimmed = trim($decoded);
      $decoded = $trimmed === '' ? NULL : json_decode($trimmed, TRUE);
    }
    if (!is_array($decoded) || $decoded === []) {
      $this->result = 'Error: provide a non-empty array of {op: …} objects.';
      return;
    }

    $valid = [];
    $rejected = [];
    $deadLinks = [];
    // Links already on the draft are the owner's: an edit that sends one back
    // keeps it, dead or not (Checks reports it to them).
    $shared = $this->sharedDraft();
    if ($shared instanceof WorkingCopyRefusal) {
      $this->result = self::stopped($shared, $decoded);
      return;
    }
    $wired = $shared ?? $this->wiredDraft();
    $this->draftLinks = self::linkValues($wired['base'] ?? []);
    foreach ($decoded as $op) {
      // Repair a stringified `props` object BEFORE validating or linting: the
      // repaired op is what travels in the payload and comes back to
      // PageStore::applyOps, and the linter below only sees an array props.
      if (is_array($op)) {
        $op = PageStore::normalizeOpShape($op);
        // A page link in any spelling lands as its entity:node:<id> token, so it
        // follows the page when its address changes (0563 m5).
        if (is_array($op['props'] ?? NULL)) {
          $op['props'] = SchemaLinter::normalizeLinks($op['props'], $this->pageToken(...));
          // A site path no page answers, which the user never typed, is not
          // written: the link is left empty and the agent is told to ask
          // (0576). Whatever the model samples, an invented address never lands.
          $op['props'] = $this->dropDeadLinks($op['props'], (string) ($op['component'] ?? $op['id'] ?? 'section'), $deadLinks);
        }
      }
      $reason = $this->structuralError($op);
      if ($reason === NULL) {
        $valid[] = $op;
      }
      else {
        $rejected[] = $reason;
      }
    }

    if ($valid === []) {
      $this->result = 'Error: no usable ops. ' . implode(' ', $rejected)
        . ' Valid ops: set_meta, set_teaser, set_content, add_section, update_section, remove_section, reorder, switch_components. Components: '
        . implode(', ', $this->placeableUnion()) . '.';
      return;
    }

    // Structural lint (advisory): the ops still apply, but flag sections whose
    // props won't render as intended — an unknown prop, an empty content array,
    // a misnamed row field — so the agent self-corrects on the next call. We can
    // only lint add_section here (it carries component + props); update_section
    // targets a draft section this tool can't see, so PageStore clamps that.
    $warnings = [];
    $notices = [];
    foreach ($valid as $op) {
      // add_section always names its component; update_section does so only when
      // it is CONVERTING the section — in both cases the props are lintable here.
      if (in_array($op['op'] ?? '', ['add_section', 'update_section'], TRUE)
        && is_string($op['component'] ?? NULL) && is_array($op['props'] ?? NULL)) {
        // A conversion is a PARTIAL edit: props the op omits may already sit on
        // the draft section, so the "renders empty" nag is suppressed for it.
        $full = ($op['op'] ?? '') === 'add_section';
        $warnings = array_merge($warnings, SchemaLinter::lint($this->catalogHolding((string) $op['component']), (string) $op['component'], $op['props'], $full));
      }
      // Image and link props: a raw URL or a dangling token renders nothing, a
      // draft target hides the link until published (0563 m4).
      if (in_array($op['op'] ?? '', ['add_section', 'update_section'], TRUE) && is_array($op['props'] ?? NULL)) {
        $name = (string) ($op['component'] ?? $op['id'] ?? 'section');
        $refs = SchemaLinter::lintReferences($name, $op['props'], $this->describeOrSkip(...));
        $warnings = array_merge($warnings, $refs['warnings']);
        $notices = array_merge($notices, $refs['notices']);
      }
    }

    // Pin an id on every new section BEFORE the dry run, so the dry run and
    // the studio's apply (which receives these same ops in the payload) store
    // the section under the same id. Without it each applyOps minted its own
    // random id: the agent was told one in sections_now, the page got another,
    // and a second call's update_section {id} was refused ("no section with
    // id …").
    $valid = $this->pinNewSectionIds($valid, $wired['base'] ?? []);

    // On a page with a shared draft they are written there now, and this is what
    // became of them (0655). Otherwise:
    // Dry-run the usable ops against the live draft (when the workflow wires
    // it) through the SAME PageStore::applyOps the studio's apply endpoint runs,
    // so the result says what actually landed. Without the wire the outcome is
    // honestly "unverified" rather than a claimed success.
    $outcome = $shared === NULL ? $this->dryRun($valid, $wired) : $this->write($valid, $shared);
    // The links Checks would fail on the page as it now stands — only those this
    // call wrote, so an owner's existing link is never the agent's to "fix".
    if ($outcome !== NULL) {
      $warnings = array_merge($warnings, $this->linkWarnings($outcome['schema'], $valid));
    }
    $refused = array_merge(
      array_map(static fn(string $reason): array => ['op' => 'invalid', 'reason' => $reason], $rejected),
      $outcome['refused'] ?? [],
    );
    $sent = count($valid) + count($rejected);
    $pending = $outcome['pending'] ?? 0;
    $appliedCount = $outcome === NULL ? count($valid) : count($valid) - count($outcome['refused']) - $pending;
    $status = $pending > 0 ? 'pending' : self::status($outcome === NULL, $appliedCount, count($refused));

    $this->result = (string) json_encode(array_filter([
      '__widget__' => 'page_preview',
      'payload' => [
        // Written already: a browser that applied them would do it twice.
        'ops' => $shared === NULL ? $valid : [],
        'rejected' => $rejected,
        'warnings' => $warnings,
        'notices' => $notices,
      ] + ($outcome['card'] ?? []),
      'summary' => self::summary($status, $sent, $appliedCount, $refused, $warnings, $outcome['sections'] ?? NULL, $notices),
      // The model-facing verdict: what landed, what was refused and why, and —
      // when the draft was visible — the page as it now stands.
      'status' => $status,
      'applied' => $appliedCount,
      'refused_count' => count($refused),
      'refused' => $refused,
      'sections_now' => $outcome['sections'] ?? NULL,
      // The page in the prompt is older than this.
      'changed_by_others' => ($outcome['others'] ?? []) ?: NULL,
      'links_left_empty' => $deadLinks === [] ? NULL : $deadLinks,
      'note' => self::note($status, $deadLinks, ($outcome['others'] ?? []) !== []),
    ], static fn($v): bool => $v !== NULL));
  }

  /**
   * The model-facing instruction for this result, or NULL.
   *
   * @param list<array{href: string, at: string}> $deadLinks
   */
  public static function note(string $status, array $deadLinks, bool $others = FALSE): ?string {
    $lines = [];
    if ($others) {
      $lines[] = 'Somebody else changed the page since you were shown it: changed_by_others has those fields as they read NOW. Keep their words in whatever you write next.';
    }
    if ($status === 'pending') {
      $lines[] = 'The edits that are not under refused are stored and will go in by themselves. Do NOT send them again; tell the user they appear in a moment.';
    }
    if (in_array($status, ['refused', 'partially_applied'], TRUE)) {
      $lines[] = 'Tell the user which change was refused and why, and what the page looks like now (sections_now). Do not report a refused change as done.';
    }
    if ($deadLinks !== []) {
      $hrefs = implode(', ', array_unique(array_map(static fn(array $d): string => '"' . $d['href'] . '"', $deadLinks)));
      $lines[] = sprintf('No page on this site answers %s, so that link was left empty (links_left_empty). Do not write another made-up address.', $hrefs);
      $suggested = array_filter($deadLinks, static fn(array $d): bool => !empty($d['pages_that_may_fit']));
      $lines[] = $suggested !== []
        ? 'links_left_empty lists pages_that_may_fit: if one is clearly the page the button is for, link its token in another preview_page call and tell the user which page you linked; if none fits or it is unclear, ask.'
        : 'If the user named the page, find it with find_reference and link its token.';
      $lines[] = 'Otherwise tell the user the button has no destination yet and ask where it should go: a page on this site, an outside web address, or a section on this page.';
    }
    return $lines === [] ? NULL : implode(' ', $lines);
  }

  /**
   * Empty every link prop that holds a dead site path the user did not type.
   *
   * @param array $props
   *   An op's props (already page-token-normalized).
   * @param string $where
   *   The section's component or id, for the report.
   * @param list<array{href: string, at: string}> $dead
   *   Collects what was left empty.
   */
  private function dropDeadLinks(array $props, string $where, array &$dead, string $prefix = ''): array {
    foreach ($props as $key => $value) {
      $at = $prefix === '' ? (string) $key : $prefix . '.' . $key;
      if (is_array($value)) {
        $props[$key] = $this->dropDeadLinks($value, $where, $dead, $at);
        continue;
      }
      if (!is_string($key) || !is_string($value) || !ComponentCatalog::isLinkProp($key)) {
        continue;
      }
      if ($this->linkTarget->isDeadInternal($value) && !$this->userTyped($value) && !isset($this->draftLinks[trim($value)])) {
        $dead[] = array_filter([
          'href' => trim($value),
          'at' => $where . '.' . $at,
          'pages_that_may_fit' => $this->pagesLike(trim($value)),
        ]);
        $props[$key] = '';
      }
    }
    return $props;
  }

  /**
   * Pages whose title or address carries the words of a dead path ("/buy-
   * tickets" → "buy", "tickets"), at most three — offered, never linked: which
   * one the button means is the user's call.
   *
   * @return list<array{token: string, title: string, address: string}>
   */
  private function pagesLike(string $href): array {
    $path = (string) $this->linkTarget->internalPath($href);
    $words = array_filter(
      preg_split('~[/\s_.-]+~', strtolower($path)) ?: [],
      static fn(string $w): bool => mb_strlen($w) >= 3,
    );
    $found = [];
    foreach (array_slice(array_unique($words), 0, 4) as $word) {
      try {
        $hits = $this->references->search(['node'], $word, 3);
      }
      catch (\Throwable) {
        $hits = [];
      }
      foreach ($hits as $hit) {
        $token = (string) ($hit['token'] ?? '');
        if ($token !== '' && !isset($found[$token])) {
          $found[$token] = ['token' => $token, 'title' => (string) ($hit['label'] ?? ''), 'address' => (string) ($hit['meta']['address'] ?? '')];
        }
      }
    }
    return array_slice(array_values($found), 0, 3);
  }

  /**
   * Every link-prop value in a schema, as a set.
   *
   * @return array<string, true>
   */
  public static function linkValues(array $tree): array {
    $out = [];
    array_walk_recursive($tree, static function ($value, $key) use (&$out): void {
      if (is_string($key) && is_string($value) && trim($value) !== '' && ComponentCatalog::isLinkProp($key)) {
        $out[trim($value)] = TRUE;
      }
    });
    return $out;
  }

  /**
   * TRUE when the turn's own message contains this link's path.
   */
  private function userTyped(string $href): bool {
    if (!isset($this->context['user_message'])) {
      return FALSE;
    }
    $message = $this->getContextValue('user_message');
    if (!is_string($message) || trim($message) === '') {
      return FALSE;
    }
    $path = $this->linkTarget->internalPath($href);
    return self::mentions($message, trim($href)) || ($path !== NULL && self::mentions($message, $path));
  }

  /**
   * TRUE when $text holds $path as a whole path (not as the start of a longer
   * one: "/tickets" is not in "/tickets-2026").
   */
  public static function mentions(string $text, string $path): bool {
    if ($path === '' || $path === '/') {
      return FALSE;
    }
    return (bool) preg_match('~(?<![\w/.-])' . preg_quote($path, '~') . '(?![\w/-])~iu', $text);
  }

  /**
   * A link value as a page token, or NULL when it names no page.
   */
  private function pageToken(string $value): ?string {
    $nid = $this->pageRef->nid($value);
    return $nid !== NULL ? PageRef::token($nid) : NULL;
  }

  /**
   * A token's descriptor for the reference lint; [] (no verdict) when the
   * type cannot be looked up here, so an advisory check never breaks a preview.
   */
  private function describeOrSkip(string $token): ?array {
    try {
      return $this->references->describe($token);
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * The overall verdict for one call.
   *
   * @return string
   *   `applied` (every op landed), `partially_applied` (some refused),
   *   `refused` (nothing landed), or `unverified` (no live draft was wired, so
   *   only the structural check ran — nothing is confirmed).
   */
  public static function status(bool $unverified, int $applied, int $refused): string {
    if ($applied === 0 && $refused > 0) {
      return 'refused';
    }
    if ($unverified) {
      return 'unverified';
    }
    return $refused > 0 ? 'partially_applied' : 'applied';
  }

  /**
   * The one-line summary — the card's caption and the model's plain reading.
   *
   * A refusal LEADS the sentence and names the page as it now stands, because
   * a summary that opened with "Previewing N edits" is what the agent echoed
   * back as done while the studio had refused the move (bug B3).
   *
   * @param array<int, array{op: string, reason: string}> $refused
   * @param string[] $warnings
   * @param array<int, array{id: string, component: string, label?: string}>|null $sections
   * @param string[] $notices
   *   Valid but worth telling the user (a link to a draft page).
   */
  public static function summary(string $status, int $sent, int $applied, array $refused, array $warnings, ?array $sections, array $notices = []): string {
    $reasons = implode(' ', array_map(static fn(array $r): string => rtrim($r['op'] . ': ' . $r['reason'], '.') . '.', $refused));
    $summary = match ($status) {
      'pending' => 'STORED, not on the page yet: the site was busy. They go in by themselves; do not send them again.' . ($refused === [] ? '' : ' ' . count($refused) . ' REFUSED: ' . $reasons),
      'refused' => ($sent === 1 ? 'REFUSED — the page edit was not applied' : sprintf('REFUSED — none of the %d page edits were applied', $sent)) . ', so the page did NOT change: ' . $reasons,
      'partially_applied' => sprintf('PARTIALLY applied — %d of %d page edits applied; %d REFUSED (those changed nothing): %s', $applied, $sent, count($refused), $reasons),
      'unverified' => sprintf('Sent %d page %s to the live preview (not verified against the draft)%s', $applied, $applied === 1 ? 'edit' : 'edits', $refused !== [] ? '; ' . count($refused) . ' REFUSED: ' . $reasons : '.'),
      default => sprintf('Applied %d page %s to the live preview — Publish to save the page.', $applied, $applied === 1 ? 'edit' : 'edits'),
    };
    if ($sections !== NULL) {
      $summary .= ' Sections now, in order: ' . ($sections === []
        ? '(none)'
        : implode(', ', array_map(static fn(array $s): string => $s['component'] . ' [' . $s['id'] . ']', $sections))) . '.';
    }
    if ($warnings !== []) {
      $summary .= ' ⚠ Fix and re-send: ' . implode(' ', $warnings);
    }
    if ($notices !== []) {
      $summary .= ' Note: ' . implode(' ', $notices);
    }
    return $summary;
  }

  /**
   * Give each new section (add_section without `replaces`) its slot id now.
   *
   * The id travels on the op, so every applyOps that replays it — this call's
   * dry run and the studio's /atelier/page/apply — keeps it (PageStore keeps a
   * valid, unused op id). The model's own add_section never carries an id (the
   * op grammar refuses one), so this only ever fills the gap.
   *
   * @param array $ops
   *   The structurally valid ops.
   * @param array $base
   *   The draft the ops land on (the chained one when wired), to avoid its ids.
   */
  private function pinNewSectionIds(array $ops, array $base): array {
    $taken = [];
    foreach ($base['sections'] ?? [] as $section) {
      if (is_array($section) && is_string($section['id'] ?? NULL)) {
        $taken[$section['id']] = TRUE;
      }
    }
    foreach ($ops as $i => $op) {
      if (($op['op'] ?? '') !== 'add_section' || isset($op['id'])
        || (($op['replaces'] ?? NULL) !== NULL && $op['replaces'] !== '')) {
        continue;
      }
      do {
        $id = substr(str_replace('-', '', $this->uuid->generate()), 0, 8);
      } while (isset($taken[$id]));
      $taken[$id] = TRUE;
      $ops[$i]['id'] = $id;
    }
    return $ops;
  }

  /**
   * The wired live draft this call's ops land on, or NULL when none is wired.
   *
   * @return array{key: string, base: array, locked: bool}|null
   *   `base` is the draft after this turn's earlier calls (the chain), keyed
   *   by the turn's starting state.
   */
  private function wiredDraft(): ?array {
    // Only a value the graph actually supplied counts: an unset optional map
    // context can read back as an empty map, which would masquerade as "a
    // fresh, empty draft" and dry-run against the wrong page.
    if (!isset($this->context['page_state'])) {
      return NULL;
    }
    $state = $this->getContextValue('page_state');
    if (is_string($state)) {
      $state = json_decode($state, TRUE);
    }
    if (!is_array($state)) {
      return NULL;
    }
    // The bag carries the draft as a JSON string under `live_page_state`; a
    // fresh page sends none, which is the studio's empty draft too.
    $schema = $state['live_page_state'] ?? [];
    if (is_string($schema)) {
      $schema = json_decode($schema, TRUE);
    }
    $schema = is_array($schema) ? $schema : [];
    // A saved page's type is locked at birth (DECISIONS 0378) — the same signal
    // the studio's apply endpoint reads (its node id).
    $locked = !empty($state['working_node_id']);

    $key = md5((string) json_encode([$schema, $locked]));
    return ['key' => $key, 'base' => self::$chained[$key] ?? $schema, 'locked' => $locked];
  }

  /**
   * The shared draft the person's tab is in, with the page as it is in there
   * now; why it cannot be written; or NULL when the page has none (never saved,
   * or a block), and the browser applies the edits.
   *
   * @return array{key: string, base: array, locked: bool, target: WorkingCopyTarget, draft: int, turn: string, seen: int}|WorkingCopyRefusal|null
   */
  private function sharedDraft(): array|WorkingCopyRefusal|null {
    $state = isset($this->context['page_state']) ? $this->getContextValue('page_state') : NULL;
    $state = is_string($state) ? json_decode($state, TRUE) : $state;
    $draft = is_array($state) ? (int) ($state['working_draft'] ?? 0) : 0;
    if (is_array($state) && !empty($state['working_draft_undecided'])) {
      return new WorkingCopyRefusal(WorkingCopyRefusal::WATCHING, 'Somebody else’s work is in this page’s draft. The user has to choose first what to do with it.');
    }
    if ($draft < 1) {
      return NULL;
    }
    $target = new WorkingCopyTarget('page', (string) ($state['working_node_id'] ?? ''), (string) ($state['working_langcode'] ?? ''));
    $now = $this->draftAgent->read(new DraftSender($this->currentUser), $target, $draft);
    if ($now instanceof WorkingCopyRefusal) {
      return $now;
    }
    $shown = is_numeric($state['working_draft_version'] ?? NULL) ? (int) $state['working_draft_version'] : $now['version'];
    $turn = "$draft:$shown";
    return ['key' => '', 'base' => $now['document'], 'locked' => TRUE, 'target' => $target, 'draft' => $draft, 'turn' => $turn, 'seen' => self::$known[$turn] ?? $shown];
  }

  /**
   * Write the ops into the shared draft, as the chat's agent of this person.
   *
   * @return array{refused: array<int, array{op: string, reason: string}>, sections: array, schema: array, others: list<array{field: string, now: string, removed?: string}>, pending: int, card: array}
   *   As {@see dryRun()}, for what happened; `others`: what the agent was not
   *   shown yet; `pending`: how many are stored and not in yet; `card`: what the browser shows.
   */
  private function write(array $ops, array $shared): array {
    $done = $this->draftAgent->edit(new DraftSender($this->currentUser), 'chat', $shared['target'], $shared['draft'], $ops, $shared['seen']);
    $schema = $done['after'] ?? $shared['base'];
    $others = $done['expected'] === NULL ? [] : $this->summariser->changes(self::sameRows($done['expected'], $schema), $schema);
    // It is told, so from now on it writes on this one.
    self::$known[$shared['turn']] = $done['version'] ?? $shared['seen'];
    $refused = [];
    foreach ($done['refused'] as ['op' => $op, 'refusal' => $why]) {
      $refused[] = ['op' => (string) ($op['op'] ?? ''), 'code' => $why->code, 'reason' => $why->reason, 'facts' => $why->facts];
    }
    return [
      'refused' => array_values(array_map(static fn(array $r): array => ['op' => $r['op'], 'reason' => $r['reason']], array_filter($refused, static fn(array $r): bool => $r['code'] !== WorkingCopyRefusal::WAITING))),
      'sections' => self::sectionList($schema['sections'] ?? []),
      'schema' => $schema,
      'others' => array_map(static fn(array $c): array => ['field' => $c['label'], 'now' => $c['text']] + ($c['gone'] === '' ? [] : ['removed' => $c['gone']]), $others),
      'pending' => $done['pending'] ? count(array_keys(array_column($refused, 'code'), WorkingCopyRefusal::WAITING, TRUE)) : 0,
      'card' => [
        'written' => [
          'draft' => $shared['draft'],
          'changes' => self::written($done['written'], $this->summariser->changes($done['before'] ?? $schema, $schema), array_column($done['before']['sections'] ?? [], 'id')),
          'refused' => $refused,
          'stopped' => $done['stopped']?->toArray(),
        ],
      ],
    ];
  }

  /**
   * What was expected, its new rows under the ids they were stored with: a row
   * gets a random one each time it is made.
   */
  private static function sameRows(array $expected, array $stored): array {
    $there = array_column($stored['sections'] ?? [], 'props', 'id');
    foreach ($expected['sections'] ?? [] as $i => $section) {
      foreach ($section['props'] ?? [] as $prop => $rows) {
        $now = $there[$section['id'] ?? ''][$prop] ?? NULL;
        if (!RowIdentity::isRowList($rows) || !RowIdentity::isRowList($now)) {
          continue;
        }
        // Only what neither side knows by its id, and only with the same words:
        // any other pair is a row somebody took out and one they put in (two
        // rows compare without their ids only inside a list).
        $left = array_filter($now, static fn(array $row): bool => !in_array($row['id'] ?? NULL, array_column($rows, 'id'), TRUE));
        foreach ($rows as $at => $row) {
          if (in_array($row['id'] ?? NULL, array_column($now, 'id'), TRUE)) {
            continue;
          }
          foreach ($left as $k => $candidate) {
            if (RowIdentity::same([$row], [$candidate])) {
              $expected['sections'][$i]['props'][$prop][$at] = $candidate;
              unset($left[$k]);
              break;
            }
          }
        }
      }
    }
    return $expected;
  }

  /**
   * The changes these ops made, of all there are: somebody else may have written
   * in the same moment. A new section is one change, not one per field.
   *
   * @param list<string> $had
   *   The sections there were before.
   *
   * @return list<array{path: string, label: string}>
   */
  private static function written(array $ops, array $changes, array $had): array {
    $own = PageDraftLifecycle::paths($ops);
    $moved = in_array('reorder', array_column($ops, 'op'), TRUE);
    $out = [];
    foreach ($changes as $change) {
      foreach ($change['paths'] as $path) {
        [$top, $id] = explode('.', $path) + [1 => NULL];
        if ($top === 'sections' && ($id === NULL ? !$moved : !in_array($id, $had, TRUE) && $path !== "sections.$id")) {
          continue;
        }
        foreach ($own as $mine) {
          if ($mine === $path || str_starts_with($mine, $path . '.') || str_starts_with($path, $mine . '.')) {
            $out[$path] = ['path' => $path, 'label' => $top === 'sections' && $id !== NULL && !in_array($id, $had, TRUE) ? $change['label'] . ' (new)' : $change['label']];
          }
        }
      }
    }
    return array_values($out);
  }

  /**
   * The result when nothing can be written on this page now.
   */
  private static function stopped(WorkingCopyRefusal $why, array $ops): string {
    $refused = array_map(static fn(mixed $op): array => ['op' => is_array($op) ? (string) ($op['op'] ?? '') : '', 'reason' => $why->reason], array_values($ops));
    return (string) json_encode([
      '__widget__' => 'page_preview',
      'payload' => ['ops' => [], 'rejected' => [], 'warnings' => [], 'notices' => [], 'written' => ['draft' => 0, 'changes' => [], 'refused' => [], 'stopped' => $why->toArray()]],
      'summary' => self::summary('refused', count($refused), 0, $refused, [], NULL),
      'status' => 'refused',
      'applied' => 0,
      'refused_count' => count($refused),
      'refused' => $refused,
      'note' => 'Nothing can be written on this page right now. Tell the user why, and do not try again in this turn.',
    ]);
  }

  /**
   * Dry-run the ops against the wired live draft.
   *
   * @param array $ops
   *   The structurally valid ops.
   * @param array{key: string, base: array, locked: bool}|null $wired
   *   The wired draft ({@see self::wiredDraft()}).
   *
   * @return array{refused: array<int, array{op: string, reason: string}>, sections: array, schema: array}|null
   *   What PageStore refused and the resulting section order, or NULL when no
   *   page state was wired (nothing to verify against).
   */
  private function dryRun(array $ops, ?array $wired): ?array {
    if ($wired === NULL) {
      return NULL;
    }
    $result = $this->store->applyOps($wired['base'], $ops, $wired['locked']);
    self::$chained[$wired['key']] = $result['schema'];

    return [
      // The agent reads these: only op + reason. Structured detail (`code`,
      // `pairs`) is for the owner-facing card, fed by the apply endpoint.
      'refused' => array_map(
        static fn(array $r): array => array_diff_key($r, ['code' => 1, 'pairs' => 1]),
        array_values($result['rejected']),
      ),
      'sections' => self::sectionList($result['schema']['sections'] ?? []),
      // The draft as it now stands — for the links check, never sent out.
      'schema' => $result['schema'],
    ];
  }

  /**
   * Warnings for the links this call wrote that the Checks links check fails.
   *
   * A same-page `#x` no section anchor or heading carries, and a site path no
   * route or alias resolves — the two findings Checks reports as "Dangling
   * in-page link" and "Broken internal link". Advisory only: the op still
   * applies and the link is kept as written (the owner may create the page
   * later). The page renders only when this call wrote such a link.
   *
   * @param array $schema
   *   The dry-run draft.
   * @param array $ops
   *   The ops this call sent.
   *
   * @return list<string>
   */
  private function linkWarnings(array $schema, array $ops): array {
    if ($this->linkCheck === NULL) {
      return [];
    }
    $written = self::writtenLinks($ops);
    if ($written['fragments'] === []) {
      return [];
    }
    try {
      $findings = $this->linkCheck->evaluateSchema($schema);
    }
    catch (\Throwable) {
      // Advisory: a render failure never breaks a preview.
      return [];
    }

    $components = [];
    $anchors = [];
    foreach ($schema['sections'] ?? [] as $section) {
      if (!is_array($section)) {
        continue;
      }
      $components[(string) ($section['id'] ?? '')] = ComponentId::short((string) ($section['component'] ?? ''));
      $anchor = $section['props']['anchor'] ?? NULL;
      if (is_string($anchor) && $anchor !== '') {
        $anchors[] = '#' . $anchor;
      }
    }

    $warnings = [];
    foreach ($findings as $finding) {
      if (($finding['severity'] ?? '') !== 'fail') {
        continue;
      }
      $id = (string) ($finding['id'] ?? '');
      $target = $finding['remediation']['target'] ?? [];
      $where = self::where($target['locations'] ?? [], $components);
      if (str_starts_with($id, 'links.fragment:')) {
        $fragment = substr($id, strlen('links.fragment:'));
        if (!isset($written['fragments'][$fragment])) {
          continue;
        }
        $warnings[] = sprintf(
          'Link "#%s"%s jumps to nothing: no section anchor or heading on the page is "%s" (%s). Set it on the section the link should land on — update_section {id, props:{anchor:"%s"}} — or change the link.',
          $fragment, $where, $fragment,
          $anchors === [] ? 'the page has no section anchors yet' : 'section anchors now: ' . implode(', ', $anchors),
          $fragment,
        );
      }
      // A path no page answers ("Broken internal link") is not warned here:
      // dropDeadLinks() already left an invented one empty (0576), and one the
      // user typed is theirs to keep — Checks reports it until the page exists.
    }
    return $warnings;
  }

  /**
   * " (hero [a1b2].cta_url)" — where the schema writes a link, or ''.
   *
   * @param array $locations
   *   The finding's `{section, prop, href}` locations.
   * @param array<string, string> $components
   *   Section id → short component name.
   */
  private static function where(array $locations, array $components): string {
    $at = [];
    foreach (array_slice($locations, 0, 3) as $location) {
      $section = (string) ($location['section'] ?? '');
      $at[] = ($components[$section] ?? 'section') . ' [' . $section . '].' . (string) ($location['prop'] ?? '');
    }
    return $at === [] ? '' : ' (' . implode(', ', $at) . ')';
  }

  /**
   * The same-page fragments and site paths the ops write.
   *
   * Link props by value, and Markdown / HTML link targets inside any text
   * (a markdown section, a blog body). Page tokens, external URLs, mailto: and
   * the like are not collected: the reference lint covers tokens, and Checks
   * does not fetch the outside web.
   *
   * @return array{fragments: array<string, true>, paths: array<string, true>}
   */
  public static function writtenLinks(array $ops): array {
    $out = ['fragments' => [], 'paths' => []];
    $add = static function (string $href) use (&$out): void {
      $href = trim($href);
      if (strlen($href) > 1 && $href[0] === '#') {
        $out['fragments'][substr($href, 1)] = TRUE;
      }
      elseif (str_starts_with($href, '/') && !str_starts_with($href, '//')) {
        $path = parse_url($href, PHP_URL_PATH);
        if (is_string($path) && $path !== '') {
          $out['paths'][$path] = TRUE;
        }
      }
    };
    $walk = static function (array $values) use (&$walk, $add): void {
      foreach ($values as $key => $value) {
        if (is_array($value)) {
          $walk($value);
          continue;
        }
        if (!is_string($value) || $key === 'op') {
          continue;
        }
        if (is_string($key) && ComponentCatalog::isLinkProp($key)) {
          $add($value);
          continue;
        }
        if (preg_match_all('/\]\(\s*<?([^)\s>]+)|href="([^"]+)"/', $value, $m)) {
          foreach (array_merge($m[1], $m[2]) as $href) {
            if ($href !== '') {
              $add($href);
            }
          }
        }
      }
    };
    $walk($ops);
    return $out;
  }

  /**
   * A compact, ordered view of the sections: id, component, and a label.
   *
   * @return array<int, array{id: string, component: string, label?: string}>
   */
  public static function sectionList(mixed $sections): array {
    $list = [];
    foreach (is_array($sections) ? $sections : [] as $section) {
      if (!is_array($section)) {
        continue;
      }
      $row = [
        'id' => (string) ($section['id'] ?? ''),
        // The agent speaks short names (0539): a section switched this batch
        // carries its full id until the save, and reads as its short name.
        'component' => ComponentId::short((string) ($section['component'] ?? '')),
      ];
      $props = is_array($section['props'] ?? NULL) ? $section['props'] : [];
      foreach (['heading', 'title', 'eyebrow'] as $key) {
        if (is_string($props[$key] ?? NULL) && trim($props[$key]) !== '') {
          $row['label'] = mb_strimwidth(trim($props[$key]), 0, 60, '…');
          break;
        }
      }
      $list[] = $row;
    }
    return $list;
  }

  /**
   * Reset the per-request dry-run chain (tests).
   */
  public static function resetChain(): void {
    self::$chained = [];
  }

  /**
   * The per-op grammar: for each op, the keys it accepts alongside "op".
   *
   * This is the schema the {@see self::structuralError} validator enforces — a
   * discriminated union keyed on "op", with a closed key set per variant (the
   * equivalent of JSON Schema's `additionalProperties: false`). Keeping it
   * declarative makes the allowed shape self-documenting and lets the validator
   * name the exact offending key back to the agent so it self-corrects. Built at
   * runtime (not a const) so the metadata ops single-source their key lists from
   * {@see PageContent::META_KEYS} / {@see PageContent::TEASER_KEYS}.
   *
   * `fields` are the value-bearing keys that make the op DO something (a set_meta
   * / set_teaser with none of these is a no-op we reject rather than silently
   * drop — the class of bug where the agent nested teaser fields on set_meta and
   * got a false "done"). `optional` are accepted-but-not-effective extras.
   *
   * @return array<string, array{fields: string[], optional: string[]}>
   */
  private static function opSpecs(): array {
    return [
      'set_meta' => ['fields' => array_merge(['type', 'title'], PageContent::META_KEYS), 'optional' => []],
      'set_teaser' => ['fields' => PageContent::TEASER_KEYS, 'optional' => []],
      'set_content' => ['fields' => PageContent::BLOG_CONTENT_KEYS, 'optional' => []],
      'add_section' => ['fields' => ['component'], 'optional' => ['props', 'after', 'replaces']],
      'update_section' => ['fields' => ['id', 'index'], 'optional' => ['props', 'component']],
      'remove_section' => ['fields' => ['id', 'index'], 'optional' => []],
      'reorder' => ['fields' => ['order'], 'optional' => []],
      // 0539: converts every section that still uses the older one of a
      // same-name pair. Takes no fields; only after the owner agreed.
      'switch_components' => ['fields' => [], 'optional' => []],
    ];
  }

  /**
   * Structurally validate one op against {@see self::opSpecs}; returns an error
   * string (agent-facing — it names the fix), or NULL if usable.
   *
   * Light validation for fast agent feedback — the authoritative clamp (index
   * bounds, enum coercion, prop merge) is {@see PageStore::applyOps}. This layer
   * exists to turn a MIS-SHAPED op into a visible rejection instead of a silent
   * no-op: an unknown key (e.g. a teaser field nested on set_meta), a missing
   * required field, or an op that carries nothing actionable.
   */
  private function structuralError(mixed $op): ?string {
    if (!is_array($op)) {
      return 'an op must be an object.';
    }
    $type = (string) ($op['op'] ?? '');
    $specs = self::opSpecs();
    $spec = $specs[$type] ?? NULL;
    if ($spec === NULL) {
      return sprintf('unknown op "%s". Valid ops: %s.', $type === '' ? '(missing)' : $type, implode(', ', array_keys($specs)));
    }

    // Closed key set (additionalProperties: false): reject any key that is not
    // "op", a field, or an accepted optional — with a targeted hint when the
    // stray key belongs to a sibling op (the set_meta ⇄ set_teaser confusion).
    $allowed = array_merge(['op'], $spec['fields'], $spec['optional']);
    foreach (array_keys($op) as $key) {
      if (in_array($key, $allowed, TRUE)) {
        continue;
      }
      if ($type === 'set_meta' && ($key === 'teaser' || in_array($key, PageContent::TEASER_KEYS, TRUE))) {
        return sprintf('set_meta does not accept "%s" — teaser fields go on a separate set_teaser op (flat: {"op":"set_teaser","title":…}).', $key);
      }
      return sprintf('%s does not accept "%s" (allowed: %s).', $type, $key, implode(', ', $allowed));
    }

    // `props` must be an object. normalizeOpShape() has already decoded a
    // stringified one by the time we get here, so anything still not an array
    // is unusable — and used to be swapped for `[]`, adding a blank section
    // while the agent reported the content it believed it had sent.
    if (array_key_exists('props', $op) && $op['props'] !== NULL && !is_array($op['props'])) {
      return sprintf('%s "props" must be an object of prop values, got %s — send props as JSON, not as a string.', $type, get_debug_type($op['props']));
    }

    // Per-op requirements.
    switch ($type) {
      case 'add_section':
        $component = (string) ($op['component'] ?? '');
        if (!in_array($component, $this->placeableUnion(), TRUE)) {
          return sprintf('add_section needs a known component (got "%s").', $component);
        }
        break;

      case 'update_section':
      case 'remove_section':
        if (!((isset($op['id']) && is_string($op['id']) && $op['id'] !== '')
          || (isset($op['index']) && is_numeric($op['index'])))) {
          return sprintf('%s needs a section "id" (or numeric "index").', $type);
        }
        // An optional `component` CONVERTS the section in place (keeping its id,
        // and with it the slot's translations) — so it must name a real one.
        if ($type === 'update_section' && array_key_exists('component', $op)
          && !in_array((string) ($op['component'] ?? ''), $this->placeableUnion(), TRUE)) {
          return sprintf('update_section "component" must be a known component (got "%s").', (string) ($op['component'] ?? ''));
        }
        break;

      case 'reorder':
        if (!(isset($op['order']) && is_array($op['order']))) {
          return 'reorder needs an "order" array.';
        }
        break;
    }

    // Effectiveness: a set_meta / set_teaser must carry at least one field, else
    // it is a no-op that would report a false success. (The other ops already
    // require a field above, so this only bites the fieldless metadata ops.)
    if (in_array($type, ['set_meta', 'set_teaser', 'set_content'], TRUE)
      && !array_intersect($spec['fields'], array_keys($op))) {
      return sprintf('%s needs at least one field to set (%s).', $type, implode(', ', $spec['fields']));
    }

    return NULL;
  }

  /**
   * Every component SOME kind allows — the fast-feedback allow-list (Phase 5).
   *
   * Kind-blind by design: this tool can't see the target page, and rejecting a
   * component another kind allows would be a false negative. PageStore is the
   * per-kind authority when the ops apply.
   *
   * @return string[]
   */
  private function placeableUnion(): array {
    $names = [];
    foreach (array_keys($this->catalog->kinds()) as $kind) {
      foreach ($this->catalog->for($kind)->placeableNames() as $name) {
        $names[$name] = TRUE;
      }
    }
    return array_keys($names);
  }

  /**
   * The first kind-catalog holding $component (landing when none) — gives the
   * advisory linter a def for components that a narrowed landing palette or a
   * client kind carries.
   */
  private function catalogHolding(string $component): EffectiveCatalog {
    foreach (array_keys($this->catalog->kinds()) as $kind) {
      $catalog = $this->catalog->for($kind);
      if (in_array($component, $catalog->placeableNames(), TRUE)) {
        return $catalog;
      }
    }
    return $this->catalog->for('landing');
  }

  /**
   * {@inheritdoc}
   */
  public function getReadableOutput(): string {
    return $this->result;
  }

}
