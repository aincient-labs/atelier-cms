<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Controller;

use Drupal\aincient_core\Asset\AssetVersion;
use Drupal\aincient_pages\BlockStore;
use Drupal\aincient_pages\AnalyticsSettings;
use Drupal\aincient_pages\BrandRepository;
use Drupal\aincient_pages\CollectionInventory;
use Drupal\aincient_pages\CollectionResolver;
use Aincient\PageModel\Catalog\ComponentCatalogInterface;
use Aincient\PageModel\Catalog\PageComponents;
use Aincient\PageModel\ComponentCatalog;
use Aincient\PageModel\LinkAddress;
use Aincient\PageModel\PropSchema;
use Drupal\aincient_pages\ConsentSettings;
use Drupal\aincient_pages\EntityEmbedResolver;
use Drupal\aincient_pages\MarkdownRenderer;
use Drupal\aincient_pages\PageMetatags;
use Drupal\aincient_pages\PageContent;
use Drupal\aincient_pages\PageStore;
use Drupal\aincient_pages\SiteIdentity;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Url;
use Drupal\aincient_pages\SiteChrome;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\Controller\NodeViewController;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders an agent page-schema into a composed page (SPIKE).
 *
 * This is the moat: a page-schema (JSON) → SDC render pipeline, with two
 * regimes the agent must respect:
 *
 *  - BLOG    a LOCKED recipe. The agent supplies content only; layout is fixed
 *            (header → prose → byline). Consistency by construction.
 *  - LANDING a composition GRAMMAR. The agent arranges a list of section
 *            components, each constrained to enumerated variants/tones (see the
 *            .component.yml schemas). Expressive but never ugly.
 *
 * The page-schema is exactly what the LLM will emit; here we hand-author briefs
 * (briefs/*.json) to prove the rendering + guardrails without LLM variance.
 */
final class PageSpikeController implements ContainerInjectionInterface {

  public function __construct(
    private readonly RendererInterface $renderer,
    private readonly ModuleExtensionList $moduleList,
    private readonly BrandRepository $brand,
    private readonly SiteChrome $chrome,
    private readonly ClassResolverInterface $classResolver,
    private readonly PageStore $store,
    private readonly EntityEmbedResolver $embed,
    private readonly BlockStore $blocks,
    private readonly MarkdownRenderer $markdown,
    private readonly ConsentSettings $consent,
    private readonly SiteIdentity $identity,
    private readonly CollectionResolver $collections,
    private readonly CollectionInventory $collectionInventory,
    private readonly PageMetatags $metatags,
    private readonly ComponentCatalogInterface $catalog,
    private readonly LanguageManagerInterface $languageManager,
    private readonly AnalyticsSettings $analytics,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('renderer'),
      $container->get('extension.list.module'),
      $container->get('aincient_pages.brand'),
      $container->get('aincient_pages.chrome'),
      $container->get('class_resolver'),
      $container->get('aincient_pages.store'),
      $container->get('aincient_pages.embed_resolver'),
      $container->get('aincient_pages.block_store'),
      $container->get('aincient_pages.markdown'),
      $container->get('aincient_pages.consent'),
      $container->get('aincient_pages.site_identity'),
      $container->get('aincient_pages.collection_resolver'),
      $container->get('aincient_pages.collection_inventory'),
      $container->get('aincient_pages.metatags'),
      $container->get('aincient_pages.catalog'),
      $container->get('language_manager'),
      $container->get('aincient_pages.analytics'),
    );
  }

  /**
   * Render an in-memory page-schema to a chrome-less response, WITHOUT persisting.
   *
   * The page studio's live-preview seam: the studio POSTs its working draft and
   * gets back the same chrome-less HTML a saved page would render, so the iframe
   * shows exactly what Publish will produce. The caller (PageController) clamps
   * the schema through PageStore first; this just composes + renders it.
   *
   * $langcode is the language the draft is being edited in (the studio's open
   * translation, or the Checks report's translation): embeds, global blocks and
   * raw internal hrefs render in it, so preview and Checks match the published
   * translation. NULL = the current content language (an unborn draft).
   */
  public function renderSchema(array $schema, ?string $langcode = NULL): Response {
    return $this->respond($schema, NULL, $langcode);
  }

  /**
   * Render a bare list of sections — no header, footer or page record — in the
   * real shell: module CSS, pack stylesheets and the PUBLISHED brand tokens.
   *
   * The Components studio's preview seam ({@see \Drupal\aincient_pages\Catalog\ExampleRenderer},
   * DECISIONS 0455): each section carries its own id, stamped as `data-ain-sec`
   * so a click in the canvas can select that component. Sections render through
   * the same pipeline as a page (image tokens, markdown, collections), against
   * the DISCOVERED palette — the studio shows what is switched off, too.
   */
  public function renderFragment(array $sections, string $title, ?string $langcode = NULL): Response {
    $inner = $this->composeLanding(['type' => 'landing', 'sections' => $sections], $langcode, TRUE);
    $content = $this->renderPage(static fn(array $sections): array => [
      '#type' => 'html_tag',
      '#tag' => 'main',
      '#attributes' => ['id' => 'main-content'],
      'content' => $sections,
    ], $inner, TRUE);
    $path = $this->moduleList->getPath('aincient_pages');
    $content .= $this->islands($content, $path);
    $css = base_path() . $path . '/assets/aincient-pages.css?v=' . AssetVersion::of("$path/assets/aincient-pages.css");
    return new Response($this->shell($content, $css, $title, $this->brand->cssVariables(), '', FALSE));
  }

  /**
   * Script tags for the islands the rendered markup needs, or ''.
   *
   * Each island is progressive enhancement over markup that already works with
   * no JavaScript, and is loaded only when its hook attribute is in $content:
   *  - gallery (DECISIONS 0523): carousel controls + lightbox, for a carousel
   *    or lightbox gallery. The studio previews get it too, so the author can
   *    try the controls before publishing.
   *  - slides (0567): arrows, dots, keys and opt-in autoplay for a Slides
   *    carousel (a single slide needs none, but loads it for one code path).
   *  - site-menu (atelier-cms#40): Escape / tap-outside / close-on-widen for
   *    the site header's narrow-screen menu disclosure.
   * The bespoke shell bypasses #attached (the consent.js precedent); the
   * static export picks the files up from these script tags.
   */
  private function islands(string $content, string $path): string {
    $tags = '';
    foreach (['data-gallery=' => 'gallery', 'data-slides=' => 'slides', 'data-site-menu' => 'site-menu'] as $hook => $island) {
      if (str_contains($content, $hook)) {
        $src = htmlspecialchars(base_path() . $path . "/js/$island.js?v=" . AssetVersion::of("$path/js/$island.js"), ENT_QUOTES);
        $tags .= "\n<script src=\"$src\" defer></script>";
      }
    }
    return $tags;
  }

  /**
   * Render the site chrome (header + footer) around a placeholder body, WITHOUT
   * persisting — the Header/Footer studios' live-preview seam.
   *
   * The caller (ChromeController) builds the header/footer props from the studio
   * DRAFT (draft chrome layout + draft identity + draft menus), so the iframe
   * shows exactly what Publish will produce. Reuses the same shell + brand CSS +
   * web fonts as a real page, so the chrome reskins with the live Foundations.
   */
  public function renderChrome(array $headerProps, array $footerProps): Response {
    // The draft Breadcrumbs switch is a header setting but not a header prop:
    // when on, the preview shows a sample trail under the header.
    $trailOn = (bool) ($headerProps['breadcrumbs'] ?? FALSE);
    unset($headerProps['breadcrumbs']);
    $header = $this->component('site-header', $headerProps);
    $this->chrome->cacheability()->applyTo($header);
    $trail = $trailOn ? $this->component('breadcrumb', [
      'items' => [
        ['label' => (string) t('Home'), 'url' => '#'],
        ['label' => (string) t('Services'), 'url' => '#'],
      ],
      'current' => (string) t('Web design'),
    ]) : [];
    $body = $this->chromePreviewBody();
    $build = [
      $header,
      $trail,
      $body,
      $this->component('site-footer', $footerProps),
    ];
    $content = (string) $this->renderer->renderInIsolation($build);
    $path = $this->moduleList->getPath('aincient_pages');
    $content .= $this->islands($content, $path);
    $css = base_path() . $path . '/assets/aincient-pages.css?v=' . AssetVersion::of("$path/assets/aincient-pages.css");
    // Chrome preview is always a studio surface — never show the consent banner.
    return new Response($this->shell($content, $css, 'Chrome preview', $this->brand->cssVariables(), '', FALSE));
  }

  /** A neutral placeholder page body so chrome is previewed in real context. */
  private function chromePreviewBody(): array {
    return [
      '#type' => 'inline_template',
      '#template' => <<<TWIG
        <main class="mx-auto max-w-7xl px-6 py-20">
          <p class="text-sm font-semibold uppercase tracking-wide text-primary">Preview</p>
          <h1 class="mt-3 font-display text-4xl font-bold tracking-tight text-foreground">Welcome — your site, top to bottom</h1>
          <p class="mt-4 max-w-2xl text-lg text-muted-foreground">This stand-in page sits between your header and footer, so you can see how they wrap a real one. Shape the menus, layout, and routing in the editor panel, and this preview follows along as you go.</p>
          {% set cards = [
            { 'title': 'A warm hello', 'body': 'Where your story opens — a few lines about who you are and the work you make.' },
            { 'title': 'What visitors find', 'body': 'The pages, the words, the everyday updates. Everything someone came here to see.' },
            { 'title': 'Come say hi', 'body': 'A clear way to reach you, so a first visit can turn into a conversation.' }
          ] %}
          <div class="mt-12 grid gap-4 sm:grid-cols-3">
            {% for card in cards %}
              <div class="rounded-[var(--card-radius)] border border-[color:var(--card-border)] bg-card p-6 text-card-foreground shadow-[var(--card-shadow)]">
                <p class="font-display text-lg font-semibold">{{ card.title }}</p>
                <p class="mt-2 text-sm text-muted-foreground">{{ card.body }}</p>
              </div>
            {% endfor %}
          </div>
        </main>
      TWIG,
    ];
  }

  /**
   * Render a hand-authored brief file (the spike demos).
   *
   * The briefs reference the shipped photo set (images/, see its CATALOG.md) by
   * a `%module%/…` placeholder rather than a hardcoded path: these are plain
   * files, not media entities — a brief can't name a not-yet-created entity —
   * so resolve the placeholder to a real URL here, once, before decoding.
   * Keeps the demos working offline and wherever the module is installed.
   */
  public function render(string $brief): Response {
    $path = $this->moduleList->getPath('aincient_pages');
    $json = (string) file_get_contents("$path/briefs/$brief.json");
    $json = str_replace('%module%/', base_path() . $path . '/', $json);
    return $this->respond(json_decode($json, TRUE));
  }

  /**
   * The node canonical controller (installed via PageRouteSubscriber).
   *
   * aincient_page nodes render chrome-less from their page-schema; every other
   * bundle is delegated to the stock NodeViewController, unchanged.
   */
  public function nodeCanonical(NodeInterface $node, string $view_mode = 'full', ?string $langcode = NULL): mixed {
    if ($node->bundle() === 'aincient_page' && $node->hasField('field_page_structure')) {
      // $node arrives in the active content language; resolve() merges its
      // structure + content layers (inheriting the source layout / copy where
      // this translation hasn't diverged) back into the renderable schema.
      return $this->respond($this->store->resolve($node), $node);
    }
    return $this->classResolver
      ->getInstanceFromDefinition(NodeViewController::class)
      ->view($node, $view_mode, $langcode);
  }

  /**
   * The markup of a page, without the sections that cannot be shown.
   *
   * One broken section must not take the page from its visitors. Only when
   * the page as a whole fails are its sections tried one by one.
   *
   * @param callable(array): array $page
   *   Puts the sections into the page around them.
   * @param array $sections
   *   The page's sections.
   * @param bool $preview
   *   Whether an editor looks at it: they are told where the section was.
   */
  private function renderPage(callable $page, array $sections, bool $preview): string {
    try {
      $build = $page($sections);
      return (string) $this->renderer->renderInIsolation($build);
    }
    catch (\Throwable $e) {
      $found = FALSE;
      foreach ($sections as $i => $section) {
        try {
          $one = $section;
          $this->renderer->renderInIsolation($one);
        }
        catch (\Throwable $why) {
          $found = TRUE;
          $sections[$i] = $this->leftOut(self::componentOf($section), $why, $preview) ?? [];
        }
      }
      if (!$found) {
        throw $e;
      }
      $build = $page($sections);
      return (string) $this->renderer->renderInIsolation($build);
    }
  }

  /**
   * What stands where a section cannot be shown: nothing for visitors, a line
   * for an editor. The reason goes to the log.
   */
  private function leftOut(string $component, \Throwable $why, bool $preview): ?array {
    \Drupal::logger('aincient_pages')->error('A "@component" section could not be shown and was left out of the page: @reason', [
      '@component' => $component,
      '@reason' => $why->getMessage(),
    ]);
    return $preview ? [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['ain-left-out'], 'role' => 'note', 'style' => 'margin:0;padding:2rem;text-align:center;border:1px dashed currentColor'],
      '#value' => new TranslatableMarkup('This section (@component) cannot be shown. Visitors do not see it. Check its values, or remove it.', ['@component' => str_replace(['-', '_'], ' ', substr((string) strrchr(':' . $component, ':'), 1))]),
    ] : NULL;
  }

  /**
   * The component of a section's render array, inside its wrappers.
   */
  private static function componentOf(array $build): string {
    while (!isset($build['#component']) && is_array($build['section'] ?? NULL)) {
      $build = $build['section'];
    }
    return (string) ($build['#component'] ?? '');
  }

  /** Shared: compose a page-schema → SDC → chrome-less HTML response. */
  private function respond(array $data, ?NodeInterface $node = NULL, ?string $langcode = NULL): Response {
    // The language to resolve embeds + global blocks + raw internal hrefs in:
    // the page's own, else the stateless seam's explicit language, else NULL
    // (the spike briefs / an unborn draft → current content language).
    $langcode = $node?->language()->getId() ?? $langcode;
    // Stamp each placed section with its stable slot id for the studio's
    // click-to-focus, but ONLY on the stateless preview seam ($node === NULL);
    // the canonical published render stays byte-identical (no editor hooks leak
    // onto the live site).
    $inner = $this->catalog->for((string) ($data['type'] ?? ''))->isComposition()
      ? $this->composeLanding($data, $langcode, $node === NULL)
      : $this->composeBlog($data);

    // Wrap every page in the brand header + footer (the site chrome), with the
    // page's own sections inside a <main> landmark (a11y: landmark-one-main).
    $before = array_merge([$this->siteHeader()], $node !== NULL ? $this->breadcrumb($node) : []);
    $after = $this->siteFooter();
    $content = $this->renderPage(static fn(array $sections): array => [
      ...$before,
      [
        '#type' => 'html_tag',
        '#tag' => 'main',
        '#attributes' => ['id' => 'main-content'],
        'content' => $sections,
      ],
      $after,
    ], $inner, $node === NULL);

    // Operator chrome (the editor pill) — only on a REAL canonical render, never
    // the studio's stateless preview / spike briefs ($node === NULL, which live
    // inside the console already). hook_aincient_pages_shell_bottom() lets
    // sibling modules (aincient_chat) contribute a render array; because this
    // bespoke shell hand-builds its <head> and never runs the #attached
    // pipeline, each contribution must be SELF-CONTAINED (it links its own CSS).
    if ($node !== NULL) {
      // invokeAllWith (not invokeAll) so each module's render array stays whole —
      // invokeAll would array_merge them and collide on shared keys like #markup.
      \Drupal::moduleHandler()->invokeAllWith(
        'aincient_pages_shell_bottom',
        function (callable $hook) use ($node, &$content): void {
          $bottom = $hook($node);
          if (is_array($bottom) && $bottom !== []) {
            $content .= (string) $this->renderer->renderInIsolation($bottom);
          }
        },
      );
    }

    $path = $this->moduleList->getPath('aincient_pages');
    $css = base_path() . $path . '/assets/aincient-pages.css?v=' . AssetVersion::of("$path/assets/aincient-pages.css");
    // Collection island — progressive enhancement over the already-correct list
    // (DECISIONS 0329). Loaded ONLY when an index-mode collection actually
    // rendered (the data hook is in the markup) and only on a real canonical
    // render, never the stateless studio preview whose unsaved hash has no JSON
    // yet. The bespoke shell bypasses #attached, so link the self-contained,
    // deferred script directly — the consent.js precedent.
    if ($node !== NULL && str_contains($content, 'data-collection="index"')) {
      $islandSrc = htmlspecialchars(base_path() . $path . '/js/collection.js?v=' . AssetVersion::of("$path/js/collection.js"), ENT_QUOTES);
      $content .= "\n<script src=\"$islandSrc\" defer></script>";
    }
    $content .= $this->islands($content, $path);
    // The site brand: a :root override injected after the stylesheet, so the
    // design tokens reskin every component with no rebuild.
    $brandCss = $this->brand->cssVariables();
    // SEO: the bespoke shell bypasses Drupal's <head> pipeline, so render the
    // node's metatag tags (title/description/canonical/OG) into it directly.
    $metaHtml = $node ? $this->metatagHead($node) : '';
    // Consent banner only on a REAL canonical render; the stateless studio
    // preview ($node === NULL) suppresses it (see shell()).
    return new Response($this->shell($content, $css, $data['title'] ?? 'AIncient', $brandCss, $metaHtml, $node !== NULL));
  }

  /**
   * Render the node's metatag output as <head> HTML (empty if metatag absent).
   */
  private function metatagHead(NodeInterface $node): string {
    if (!\Drupal::hasService('metatag.manager')) {
      return '';
    }
    $manager = \Drupal::service('metatag.manager');
    // PageMetatags, not the manager's entity helper directly: the FRONT page's
    // defaults live in a branch of the manager only its own page pipeline
    // reaches, so the shell used to canonicalise the home page to /node/<id>
    // (issue #29). See PageMetatags for the precedence it restores.
    $tags = $this->metatags->tags($node);
    // Fire hook_metatags_alter() — the same override seam the standard route
    // render (metatag_get_tags_from_route) provides. The chrome-less page builds
    // its head straight off the manager, so without this an alter like the
    // og_image token → absolute-URL resolution (aincient_pages_metatags_alter)
    // would never reach it. Mirrors metatag.module's invocation shape.
    $entity = $node;
    $context = ['entity' => &$entity];
    \Drupal::service('module_handler')->alter('metatags', $tags, $context);
    $elements = $manager->generateRawElements($tags, $entity);
    $html = '';
    foreach ($elements as $element) {
      // metatag returns html_head-shaped arrays (#tag/#attributes/#value); they
      // need #type html_tag to render as standalone <head> markup.
      $element += ['#type' => 'html_tag'];
      $html .= (string) $this->renderer->renderInIsolation($element);
    }
    return $html;
  }

  /**
   * LANDING regime — compose the section list under the grammar guardrails.
   *
   * A `block` slot expands here: the referenced global block's OWN sections are
   * spliced inline in place of the slot (one level deep — a block can't contain
   * a block), so editing the block updates every page that references it.
   */
  private function composeLanding(array $data, ?string $langcode = NULL, bool $identify = FALSE): array {
    $build = [];
    $this->lcpImagePending = TRUE;
    // Tone rhythm: when a section doesn't pin a tone, alternate so stacked
    // sections don't blur together. (A guardrail the agent gets for free.)
    $rhythm = ['default', 'muted'];
    $r = 0;
    // The DISCOVERED palette, not the kind's: a slot the site or kind has since
    // stopped offering is kept by PageStore and must still render (DECISIONS
    // 0455, P0). Narrowing governs new placements; the admission gate is the floor.
    $discovered = $this->catalog->discovered();
    // A short name means what the page's kind offers under it (0539); render
    // against discovery under the name discovery gives that same component.
    $type = is_string($data['type'] ?? NULL) ? $data['type'] : '';
    $components = new PageComponents($type === '' ? $discovered : $this->catalog->for($type), $discovered);
    foreach ($data['sections'] ?? [] as $section) {
      $name = $components->forDiscovered((string) ($section['component'] ?? ''));
      $section['component'] = $name;
      // Guardrail: only known placeable components (sections + layout + refs)
      // — by short name, or by full id for the hidden one of a pair (0539).
      if (!$discovered->isPlaceable($name)) {
        continue;
      }

      // Global block: splice the referenced block's resolved sections inline.
      // The ref is either a legacy `block:<id>` token (an aincient_block NODE) or,
      // as blocks migrate onto the media bundle (DECISIONS 0137), a `media:<id>`
      // token pointing at a `block` media entity — same scheme as media/embed.
      // The in-page link target (`#<slug>`, AnchorSlug) is a wrapper
      // concern, never an SDC prop — lift it out before the section renders.
      $anchor = is_string($section['props']['anchor'] ?? NULL) ? $section['props']['anchor'] : '';
      unset($section['props']['anchor']);

      if ($name === 'block') {
        $ref = is_string($section['props']['ref'] ?? NULL) ? trim($section['props']['ref']) : '';
        $parsed = $ref !== '' ? $this->embed->parse($ref) : NULL;
        $inner = match ($parsed['type'] ?? '') {
          'block' => $this->blocks->resolveSections((string) $parsed['id'], $langcode),
          'media' => $this->blocks->resolveMediaSections((string) $parsed['id'], $langcode),
          default => NULL,
        };
        if ($inner === NULL) {
          continue;
        }
        // The block's sections read relative to the BLOCK's kind (a media
        // block is the `block` kind; a legacy block node reads as a landing
        // page): resolve them through it, as the page's own sections (0539).
        $innerComponents = new PageComponents($this->catalog->for(($parsed['type'] ?? '') === 'media' ? BlockStore::KIND : 'landing'), $discovered);
        $group = [];
        foreach ($inner as $innerSection) {
          $innerSection['component'] = $innerComponents->forDiscovered((string) ($innerSection['component'] ?? ''));
          try {
            $b = $this->renderSection($innerSection, $langcode, $identify);
          }
          catch (\Throwable $e) {
            $b = $this->leftOut((string) $innerSection['component'], $e, $identify);
          }
          if ($b !== NULL) {
            $group[] = $b;
          }
        }
        // One anchor for the whole spliced block (it is one slot on this page).
        if ($anchor !== '' && $group !== []) {
          $build[] = $this->anchorSection($group, $anchor);
        }
        else {
          array_push($build, ...$group);
        }
        continue;
      }

      // Tone rhythm applies to the inline section palette only.
      if (!isset($section['props']['tone']) && in_array($name, ComponentCatalog::TONE_RHYTHM, TRUE)) {
        $section['props']['tone'] = $rhythm[$r++ % 2];
      }
      // Slides opening the page is its hero (C-07): its first heading is the
      // page's <h1>. Renderer-internal, never stored (PageStore drops it).
      if ($name === 'slides') {
        $section['props']['opener'] = $build === [];
      }
      try {
        $b = $this->renderSection($section, $langcode, $identify);
      }
      catch (\Throwable $e) {
        $b = $this->leftOut($name, $e, $identify);
      }
      if ($b !== NULL) {
        $b = $identify ? $this->identifySection($b, (string) ($section['id'] ?? '')) : $b;
        $build[] = $anchor !== '' ? $this->anchorSection($b, $anchor) : $b;
      }
    }
    return $build;
  }

  /**
   * Wrap a placed section so it is reachable as `#<anchor>` — the section's
   * `anchor` structural prop rendered as a plain block wrapper's id.
   *
   * A wrapper rather than an attribute on the SDC's own <section>: the
   * components don't print `attributes`, and a pack component (W7) never would,
   * so the id has to live one level out to work for every placeable alike. The
   * `.ain-anchor` class carries the scroll offset (aincient-pages.css) so a jump
   * lands with breathing room, not flush to the viewport edge. This is the LIVE
   * render path too (unlike identifySection) — the id IS the feature.
   */
  private function anchorSection(array $build, string $anchor): array {
    return [
      '#type' => 'container',
      '#attributes' => ['id' => $anchor, 'class' => ['ain-anchor']],
      'section' => $build,
    ];
  }

  /**
   * Wrap a placed section's render array so the studio preview can map a click
   * in the canvas back to the section's editing card (click-to-focus).
   *
   * Only the stateless preview seam calls this ($identify in composeLanding) —
   * the canonical published render never does, so live pages carry no editor
   * hooks. The wrapper is rendered `display:contents` in the preview (a rule the
   * console injects into the iframe, {@see injectSelectionStyles}), so it emits
   * no box and cannot shift layout — it exists purely as a queryable, clickable
   * carrier for the stable slot id. A section with no id (shouldn't happen after
   * PageStore::validate) is left unwrapped rather than stamped with an empty id.
   */
  private function identifySection(array $build, string $id): array {
    if ($id === '') {
      return $build;
    }
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['ain-sec-wrap'], 'data-ain-sec' => $id],
      'section' => $build,
    ];
  }

  /**
   * Build ONE placed section to a render array (or NULL to skip it).
   *
   * Normal sections + layout containers render through the typed-prop SDC path
   * ({@see component()}). An `embed` resolves its `entity` token to a render array
   * via {@see EntityEmbedResolver::render()} and hands it to the component's `body`
   * SLOT — the entity-general path (Phase 4b), kept separate from the string-prop
   * path because a rendered entity is a render array, not a typed string. A `block`
   * is never passed here (it is expanded by the caller).
   *
   * $preview is the studio-canvas flag (the same seam as composeLanding's
   * $identify): it only widens what renders — an empty `collection` strip shows
   * a placeholder on the canvas instead of vanishing — never what a live page emits.
   */
  private function renderSection(array $section, ?string $langcode = NULL, bool $preview = FALSE): ?array {
    $name = (string) ($section['component'] ?? '');
    $props = $section['props'] ?? [];

    if ($name === 'collection') {
      return $this->renderCollection($props, $langcode, $preview);
    }

    if ($name === 'markdown') {
      // The authored `markdown` source becomes the SDC's sanitised `html` prop
      // (CommonMark + Xss). A render-string prop, so no slot is needed.
      $source = is_string($props['markdown'] ?? NULL) ? $props['markdown'] : '';
      $clean = $this->clean(array_diff_key($props, ['markdown' => TRUE]));
      $clean['html'] = $this->markdown->toSafeHtml($source);
      return $this->component('markdown', $clean, $langcode);
    }

    if ($name === 'accordion') {
      // Flatten each panel's bounded child blocks to a body_html string (an SDC
      // slot can't nest per array row — the ROW_PICTURES precedent), so the
      // renderer never nests SDC components and the flat model holds. The
      // <details name> exclusivity group is the section's stable slot id.
      $clean = $this->clean($props);
      $clean['panels'] = $this->renderPanels(is_array($props['panels'] ?? NULL) ? $props['panels'] : [], $langcode);
      $clean['name'] = 'acc-' . (string) ($section['id'] ?? substr(md5((string) json_encode($props)), 0, 8));
      // `exclusive` is a typed SDC boolean — cast defensively (PageStore already
      // coerces, but the SDC throws on a string, so never hand it one).
      if (isset($clean['exclusive']) && !is_bool($clean['exclusive'])) {
        $clean['exclusive'] = filter_var($clean['exclusive'], FILTER_VALIDATE_BOOLEAN);
      }
      return $this->component('accordion', $clean, $langcode);
    }

    if ($name === 'embed') {
      $token = is_string($props['entity'] ?? NULL) ? trim($props['entity']) : '';
      $rendered = $token !== '' ? $this->embed->render($token, $langcode) : NULL;
      // Nothing to show and no framing copy → skip the band entirely.
      $framing = $this->clean(array_diff_key($props, ['entity' => TRUE]));
      if ($rendered === NULL && $framing === []) {
        return NULL;
      }
      $build = $this->component('embed', $framing, $langcode);
      $build['#slots']['body'] = $rendered ?? ['#markup' => ''];
      return $build;
    }

    return $this->component($name, $this->clean($props), $langcode);
  }

  /**
   * Render a `collection` — a live listing resolved server-side into
   * article-teaser tiles (DECISIONS 0329; plans/collection-listings.md).
   *
   * Content in the HTML: the tiles are rendered from a real entity query, so
   * the list is correct and crawlable with no JavaScript. A `strip` shows up to
   * `limit` tiles and an optional "View all" link; an `index` shows the first
   * `per_page` tiles (the island's "Load more" and the archive complete the set
   * in a later phase). An empty live strip skips the band entirely; on the
   * studio canvas ($preview) it renders a placeholder instead of vanishing.
   *
   * The listing's cache metadata (node_list + every listed node's tags) rides
   * on the render array, so publishing a post invalidates the pages that list it.
   */
  private function renderCollection(array $props, ?string $langcode, bool $preview): ?array {
    $mode = ($props['mode'] ?? 'strip') === 'index' ? 'index' : 'strip';
    $spec = [
      'source' => $props['source'] ?? NULL,
      'sort' => $props['sort'] ?? NULL,
    ];
    $limit = $mode === 'index'
      ? (int) ($props['per_page'] ?? 12)
      : (int) ($props['limit'] ?? 3);

    $resolved = $this->collections->resolve($spec, $langcode, max(1, $limit));
    $articles = array_map(
      static fn (array $r) => CollectionResolver::teaserProps($r),
      $resolved['records'],
    );

    // A live strip that lists nothing shows nothing; on the canvas it keeps a
    // placeholder so "where did my section go?" is never a support question.
    if ($articles === [] && $mode === 'strip' && !$preview) {
      return NULL;
    }

    $bag = $this->clean([
      'tone' => $props['tone'] ?? NULL,
      'eyebrow' => $props['eyebrow'] ?? NULL,
      'heading' => $props['heading'] ?? NULL,
      'subheading' => $props['subheading'] ?? NULL,
      'cta_label' => $props['cta_label'] ?? NULL,
      'cta_url' => $props['cta_url'] ?? NULL,
    ]);
    $bag['mode'] = $mode;
    $bag['columns'] = (int) ($props['columns'] ?? 3);
    $bag['articles'] = $articles;
    $bag['total'] = $resolved['total'];
    $bag['empty'] = $preview && $articles === [];

    // Index mode addresses its JSON index + archive by the query's content hash
    // — the same hash the route and the export inventory resolve against — and
    // hands the island its prefetch source + page size.
    if ($mode === 'index') {
      $hash = $this->collectionInventory->specHash($spec);
      $bag['hash'] = $hash;
      $bag['per_page'] = $limit;
      $bag['json_url'] = $this->routeUrl('aincient_pages.collection_data', ['file' => $hash . '.json'], $resolved['cacheability']);
      $bag['archive_url'] = $this->routeUrl('aincient_pages.collection_archive', ['hash' => $hash], $resolved['cacheability']);
    }

    $build = $this->component('collection', $bag, $langcode);
    $resolved['cacheability']->applyTo($build);
    return $build;
  }

  /**
   * A routed URL string, with its (route-only) cacheability bubbled into $into.
   */
  private function routeUrl(string $route, array $params, CacheableMetadata $into): string {
    $generated = Url::fromRoute($route, $params)->toString(TRUE);
    $into->addCacheableDependency($generated);
    return $generated->getGeneratedUrl();
  }

  /**
   * Render an accordion's panels to the SDC shape `[{label, open, body_html}]`.
   *
   * Each panel's child blocks (gated again against ACCORDION_BLOCKS — defence in
   * depth behind PageStore) are rendered through the SAME section pipeline
   * ({@see renderSection}), so a child gets the identical prop validation, image
   * resolution and brand tokens as a top-level section, then flattened to one
   * HTML string. Blocks render in their `bare` variant (no section chrome —
   * every ACCORDION_BLOCKS member declares one) because the panel already owns
   * the surface band + spacing. This is the accordion analogue of
   * {@see rowPictures()}: a slot can't nest per array row, so we pre-render.
   */
  private function renderPanels(array $panels, ?string $langcode): array {
    $out = [];
    foreach ($panels as $panel) {
      if (!is_array($panel)) {
        continue;
      }
      $html = '';
      foreach (is_array($panel['blocks'] ?? NULL) ? $panel['blocks'] : [] as $block) {
        $name = is_array($block) ? (string) ($block['component'] ?? '') : '';
        if (!in_array($name, ComponentCatalog::ACCORDION_BLOCKS, TRUE)) {
          continue;
        }
        $childProps = is_array($block['props'] ?? NULL) ? $block['props'] : [];
        $childProps['variant'] = 'bare';
        $built = $this->renderSection(['component' => $name, 'props' => $childProps], $langcode);
        if ($built !== NULL) {
          $html .= (string) $this->renderer->renderInIsolation($built);
        }
      }
      $out[] = [
        'label' => (string) ($panel['label'] ?? ''),
        'open' => !empty($panel['open']),
        'body_html' => $html,
      ];
    }
    return $out;
  }

  /**
   * BLOG regime — a LOCKED recipe. Layout is fixed; only content varies.
   */
  private function composeBlog(array $data): array {
    $build = [];
    $this->lcpImagePending = TRUE;
    $build[] = $this->component('article-header', $this->clean([
      'eyebrow' => $data['category'] ?? NULL,
      'title' => $data['title'] ?? '',
      'lead' => $data['lead'] ?? NULL,
      'author' => $data['author'] ?? NULL,
      'date' => $data['date'] ?? NULL,
      'cover' => $data['cover'] ?? NULL,
    ]));
    // The blog body is authored as Markdown (body_md); compile it to sanitised
    // HTML here (CommonMark + Xss::filterAdmin) for the prose SDC. Render-cached
    // with the page, so the conversion is paid once per revision.
    $build[] = $this->component('prose', ['html' => $this->markdown->toSafeHtml((string) ($data['body_md'] ?? ''))]);
    if (!empty($data['author'])) {
      $build[] = $this->component('byline', $this->clean([
        'author' => $data['author'],
        'bio' => $data['author_bio'] ?? NULL,
      ]));
    }
    return $build;
  }

  /**
   * Per-(component, prop) IMAGE STYLE map — right-sizes each rendered image.
   *
   * The reference axis (Phase 4a) stored media as tokens but resolved them at
   * original size; this is the tuning pass that picks a fit-for-purpose core
   * image style per slot. Looked up `[component][prop]` first, then a by-prop-
   * name fallback under `'*'` (the component context is constant across a
   * section's whole prop tree, so a row field — `logos[].image`, an `avatar` —
   * resolves against the SAME component key as the section). Only media tokens
   * are styled; raw URLs still pass through untouched. Styles are all core
   * `image` module entities (shipped on every install).
   *
   * This is also the FINAL home for the images that DELIBERATELY don't go
   * through Rift (the responsive-image Phase 4 decision): `logos[].image` and
   * the people `avatar`s (`testimonials`, `team`). They're small, fixed-size,
   * decorative marks — a logo cloud is `h-8 w-auto object-contain`, an avatar a
   * 40–112px `rounded-full` — so a responsive <picture>/srcset or container
   * query buys nothing; a single right-sized core image style is correct and
   * cheaper. Not an oversight: they have no entry in VIEW_MODES / ROW_PICTURES
   * by design. See the module AGENTS.md (rift integration) + DECISIONS 2026-06-23.
   */
  private const IMAGE_STYLE_FALLBACKS = [
    // By prop-name floor for components that declare no per-prop style in their
    // atelier metadata (`avatar`s stay on a plain thumbnail by design —
    // decorative, fixed-size; a pack image prop with no tuning gets `large`).
    'cover' => 'wide', 'avatar' => 'thumbnail', 'image' => 'large',
  ];

  /**
   * Per-(component, prop) RIFT VIEW MODE map — the responsive-image upgrade.
   *
   * Where {@see IMAGE_STYLES} flattens a media token to ONE fixed-size <img>,
   * a (component, prop) listed here renders that token through Rift as a
   * responsive <picture> (or container-query element) in the named view mode —
   * pulled out of the typed-string props into an SDC #slot ({@see component()}).
   * The view mode names a config bundle in rift.settings (aspect ratio, sizes,
   * breakpoints, formats). PRESENCE here is the switch: only components whose
   * twig has been converted to an image SLOT appear, so every other image prop
   * still flows through the URL path (IMAGE_STYLES) untouched. Migrating a
   * component = convert its twig + add its line here.
   */
  // (W3) The per-(component, prop) view-mode map now lives in each component's
  // own `thirdPartySettings.atelier.image_props.<prop>.view_mode` — read via
  // imageProp(). PRESENCE of a view_mode is still the switch: only components
  // whose twig has an image SLOT declare one.

  /**
   * (component, prop) SLOT pairs whose Rift picture uses CONTAINER-QUERY mode —
   * sized by the element's container, not the viewport. Empty: the only
   * container-query consumers are the repeatables (grid cards / gallery images),
   * whose per-cell image can't be a top-level slot — they go through
   * {@see ROW_PICTURES} instead. A converted single-image SLOT whose width ≈
   * viewport (hero/content/cover) stays on the default <picture> builder.
   */
  // (W3) Container-query mode is `image_props.<prop>.container_query: true` in
  // the component's atelier metadata; no built-in single-image slot uses it
  // today (the repeatables go through `rows` instead).

  /**
   * TRUE until the page's first image slot renders — the LCP candidate.
   *
   * Set by the compose entry points ({@see composeLanding}, {@see composeBlog}),
   * consumed in section order by {@see component} and {@see rowPictures}: the
   * first image-bearing section gets `fetchpriority="high"` on its <img> (an
   * eager plain <img> on the no-rift fallback), every later image slot gets
   * `loading="lazy"`. Selectivity is the point of the hint — promoting every
   * hero would defeat it. A repeatable first section (grid/gallery) claims the
   * slot WITHOUT promoting: its many images must not all compete, but they must
   * not be lazy either.
   */
  private bool $lcpImagePending = FALSE;

  /**
   * Repeatables whose per-ROW image renders as a container-query Rift picture.
   *
   * SDC slots are flat top-level regions — they can't nest per array row, so a
   * grid card's / gallery cell's image can't be lifted to a slot like the
   * single-image components (VIEW_MODES). Instead {@see rowPictures()} resolves
   * each row's media token to a CQ picture and flattens it to an HTML string in
   * a sibling `<image>_html` field, which the twig emits with |raw (falling back
   * to the plain <img src> the URL path already produced). Keyed by the PLACED
   * component (grid renders cards in-twig; gallery renders images inline):
   * [component => ['rows' => <array prop>, 'image' => <token key>, 'view_mode']].
   */
  // (W3) The row-pictures map is `thirdPartySettings.atelier.rows` on the
  // component ({rows-prop: {image: <row field>, view_mode: <rift bundle>}}) —
  // read via rowPictures().

  private function component(string $name, array $props, ?string $langcode = NULL): array {
    // Belt: `anchor` is rendered by the slot wrapper (composeLanding) and is not
    // declared by any component, so it must never reach the SDC's prop validator
    // — whichever path (a panel child, a spliced block section) led here.
    unset($props['anchor']);
    // Renderer-internal `variant` (the chrome-light `bare` mode): the SDC
    // validates the enum BEFORE Twig's |default(), and PageStore strips the prop
    // (it is not a declared author prop), so an absent variant would reach the SDC
    // as "" and 500. Backfill the top-level default; renderPanels() has already
    // set 'bare' for a nested block. See ComponentCatalog::RENDERER_VARIANT_COMPONENTS.
    if (in_array($name, ComponentCatalog::RENDERER_VARIANT_COMPONENTS, TRUE) && ($props['variant'] ?? '') === '') {
      $props['variant'] = 'default';
    }
    // A component that GAINS a `variant` enum (gallery, DECISIONS 0523) has
    // stored slots saved before it existed: an absent variant reaches the SDC
    // as "" and 500s the page. Backfill the declared default (the first listed),
    // the same value PageContent::clampProps() writes on the next save.
    if (($props['variant'] ?? '') === '') {
      $variants = $this->catalog->discovered()->variantsFor($name);
      if ($variants) {
        $props['variant'] = $variants[0];
      }
    }
    // Typed SDC booleans (accordion `exclusive`, gallery `lightbox`): the SDC
    // throws on a string, so never hand it one, whichever path led here.
    foreach (ComponentCatalog::BOOLEAN_PROPS as $flag) {
      if (isset($props[$flag]) && !is_bool($props[$flag])) {
        $props[$flag] = filter_var($props[$flag], FILTER_VALIDATE_BOOLEAN);
      }
    }
    // Typed row fields (pricing tiers: `features` list, `featured` bool),
    // atelier-cms#47 — also repairs rows a studio text box saved as strings.
    $props = ComponentCatalog::normalizeRows($props);
    // The declared types (0667): a value stored before they were checked, or
    // one that does not fit, must not break the page. The SDC throws on it.
    $schema = $this->catalog->discovered()->placeable($name)['schema'] ?? [];
    $props = PropSchema::coerce($props, $schema);
    foreach ($schema as $prop => $entry) {
      if (!empty($entry['link']) && is_string($props[$prop] ?? NULL) && !LinkAddress::isSafe($props[$prop])) {
        unset($props[$prop]);
      }
    }
    // Image SLOTS: a (component, prop) mapped in VIEW_MODES renders through Rift
    // as a responsive <picture> render array in the named view mode, lifted OUT
    // of the validated string props into an SDC #slot (a render array can't live
    // in a typed string prop — same reason `embed` feeds its body via a slot).
    // Only converted components are mapped, so every other image prop still
    // flows through the URL path in resolveEmbeds() below (back-compat).
    // Image fit (0552): crop | whole picks the view mode; absent = crop. An
    // unknown value never reaches the SDC enum (it would 500 the page).
    $fit = self::fitOf($props);
    if (array_key_exists('fit', $props) && !PropSchema::hasOwnChoices($schema['fit'] ?? [], PageContent::FITS) && !in_array($props['fit'], PageContent::FITS, TRUE)) {
      unset($props['fit']);
    }
    // A stored card_tone outside the shared enum would trip the SDC (500).
    if (array_key_exists('card_tone', $props) && !PropSchema::hasOwnChoices($schema['card_tone'] ?? [], ComponentCatalog::TONES) && !in_array($props['card_tone'], ComponentCatalog::TONES, TRUE)) {
      unset($props['card_tone']);
    }
    if ($name === 'logos' && array_key_exists('size', $props) && !in_array($props['size'], PageContent::SIZES, TRUE)) {
      unset($props['size']);
    }
    $slots = [];
    foreach ($this->imageProps($name) as $prop => $tuning) {
      $viewMode = self::viewModeFor($tuning, $fit);
      if ($viewMode === '' || !array_key_exists($prop, $props)) {
        continue;
      }
      // The value is now a SLOT, never a prop — remove it so SDC's typed-prop
      // validation never sees the (no-longer-declared) prop, whatever happens
      // below (resolved picture, dangling token, or raw URL).
      $value = $props[$prop];
      unset($props[$prop]);
      if (!is_string($value) || $value === '') {
        continue;
      }
      // LCP seam: the page's first image slot is the LCP candidate — promote
      // it; every later one lazy-loads (Rift emits no `loading` on its own).
      $lcp = $this->lcpImagePending;
      $imgAttributes = $lcp ? ['fetchpriority' => 'high'] : ['loading' => 'lazy'];
      if ($this->embed->isToken($value)) {
        $picture = $this->embed->picture($value, $viewMode, $langcode, $this->containerQuery($name, $prop), $imgAttributes);
        if ($picture !== NULL) {
          $slots[$prop] = $picture;
          $this->lcpImagePending = FALSE;
        }
        else {
          // No rift (or no buildable picture) → fall back to a plain <img> from
          // the token's image-style URL + alt, so the slot still shows the image.
          $url = $this->embed->url($value, $this->imageStyleFor($name, $prop));
          if (is_string($url) && $url !== '') {
            $slots[$prop] = $this->imgSlot($url, (string) $this->embed->alt($value), $lcp);
            $this->lcpImagePending = FALSE;
          }
        }
      }
      else {
        // Back-compat: a raw image URL (spike briefs) → a plain <img> in the
        // slot, so non-token values still render after the prop→slot move.
        $slots[$prop] = $this->imgSlot($value, '', $lcp);
        $this->lcpImagePending = FALSE;
      }
    }
    // Repeatable rows (grid cards, gallery images): pre-render each cell's image
    // to a Rift picture (HTML), since a slot can't nest per row.
    $props = $this->rowPictures($name, $props, $langcode);

    // Link props (cta_url / secondary_url / a logo row's url) may hold a page
    // reference token instead of a URL — resolved (access-checked) here, BEFORE
    // resolveEmbeds() would flatten it like an image and leave a dead button
    // behind. A dangling target takes its label with it.
    $props = $this->embed->resolveLinks($props, $langcode);

    $build = [
      '#type' => 'component',
      // The provider comes from discovery (W3): a pack component renders from
      // its own module. Unknown names keep the historic prefix (they only
      // reach here from trusted internal calls; a bad name fails loudly).
      '#component' => $this->catalog->discovered()->pluginId($name) ?? ComponentCatalog::BUILTIN_PROVIDER . ":$name",
      '#props' => $this->resolveEmbeds($props, $name),
    ];
    if ($slots !== []) {
      $build['#slots'] = $slots;
    }
    return $build;
  }

  /**
   * Rift third-party settings for a row (cell) picture: none (DECISIONS 0555).
   *
   * Cells are plain <picture>s sized per `columns` by their view mode; container
   * queries would trade the real <img> for a background. GridCellBuilderTest
   * reads this to prove which builder renders a cell.
   */
  public const ROW_PICTURE_SETTINGS = [];

  /**
   * Pre-render a repeatable's per-row image as a Rift picture.
   *
   * For a component with a `rows` map, walks its row array and adds an
   * `<image>_html` sibling to each row whose image is a resolvable media token —
   * a Rift picture flattened to markup (the slot mechanism can't nest per row).
   * The view mode follows the section's `columns` and `fit` (0555, 0552). The
   * raw token is LEFT in place so {@see resolveEmbeds()} still flattens it to a
   * URL for the twig's no-rift / raw-URL fallback branch.
   */
  private function rowPictures(string $name, array $props, ?string $langcode): array {
    $rows = $this->catalog->discovered()->def($name)['rows'] ?? [];
    $rowsProp = array_key_first($rows);
    if ($rowsProp === NULL) {
      return $props;
    }
    if (!empty($rows[$rowsProp]['row_fit'])) {
      return $this->slidePictures($rowsProp, $rows[$rowsProp], $props, $langcode);
    }
    $map = ['rows' => $rowsProp, 'image' => (string) ($rows[$rowsProp]['image'] ?? 'image'), 'view_mode' => self::viewModeFor($rows[$rowsProp], self::fitOf($props), self::columnsOf($props))];
    $styles = $rows[$rowsProp]['styles'] ?? [];
    $map['styles'] = is_array($styles) ? array_filter(array_map('strval', $styles), static fn($k) => preg_match('/^[a-z]+$/', (string) $k) === 1, ARRAY_FILTER_USE_KEY) : [];
    if ($map['view_mode'] === '' || !is_array($props[$map['rows']] ?? NULL)) {
      return $props;
    }
    // LCP seam: a repeatable that IS the page's first image-bearing section
    // claims the LCP slot without promoting — its many images must not all
    // compete for priority, but they must not lazy-load either. Later
    // repeatables lazy-load every row.
    $imgAttributes = $this->lcpImagePending ? [] : ['loading' => 'lazy'];
    foreach ($props[$map['rows']] as $i => $row) {
      $token = is_array($row) ? ($row[$map['image']] ?? NULL) : NULL;
      if (!is_string($token) || !$this->embed->isToken($token)) {
        continue;
      }
      // Extra per-row URLs in named image styles (`styles: {suffix: style}`,
      // '' = the original file): the gallery carousel's uncropped slide and the
      // lightbox's full-size image (DECISIONS 0523). Rift's view modes crop to
      // a fixed ratio, so these are plain URLs, not pictures.
      foreach ($map['styles'] as $suffix => $style) {
        $url = $this->embed->url($token, $style === '' ? NULL : $style);
        if ($url !== NULL) {
          $props[$map['rows']][$i][$map['image'] . '_' . $suffix] = $url;
        }
      }
      $picture = $this->embed->picture($token, $map['view_mode'], $langcode, self::ROW_PICTURE_SETTINGS, $imgAttributes);
      if ($picture !== NULL) {
        $props[$map['rows']][$i][$map['image'] . '_html'] = (string) $this->renderer->renderInIsolation($picture);
        $this->lcpImagePending = FALSE;
      }
    }
    return $props;
  }

  /**
   * Pre-render the pictures of rows that each carry their own fit (slides, 0567).
   *
   * Per row: the fit is the row's own `fit` when set, else worked out from the
   * picture (C-04): wider than {@see WHOLE_RATIO} shows whole, anything else
   * is cut around its focus point to the band at the section's `height`
   * (`heights.<height>`; whole = `view_modes.whole`). The resolved fit is
   * written back on the row for the twig; the stored schema is untouched.
   * With `eager_first` the first row loads eagerly (and takes the page's LCP
   * slot when it is still open) and every later row lazy-loads (C-07).
   *
   * @param array<string, mixed> $map
   *   The component's `rows.<prop>` metadata.
   */
  private function slidePictures(string $rowsProp, array $map, array $props, ?string $langcode): array {
    if (!is_array($props[$rowsProp] ?? NULL)) {
      return $props;
    }
    $field = (string) ($map['image'] ?? 'image');
    $heights = is_array($map['heights'] ?? NULL) ? $map['heights'] : [];
    $height = is_string($props['height'] ?? NULL) && isset($heights[$props['height']]) ? $props['height'] : array_key_first($heights);
    $cropMode = $height !== NULL ? (string) $heights[$height] : '';
    $wholeMode = (string) ($map['view_modes']['whole'] ?? '');
    $first = TRUE;
    foreach ($props[$rowsProp] as $i => $row) {
      if (!is_array($row)) {
        continue;
      }
      $token = $row[$field] ?? NULL;
      $isToken = is_string($token) && $this->embed->isToken($token);
      $fit = in_array($row['fit'] ?? NULL, PageContent::FITS, TRUE)
        ? $row['fit']
        : self::fitFromSize($isToken ? $this->embed->dimensions($token) : NULL);
      $props[$rowsProp][$i]['fit'] = $fit;
      if (!empty($map['eager_first']) && $first) {
        $attributes = $this->lcpImagePending ? ['loading' => 'eager', 'fetchpriority' => 'high'] : ['loading' => 'eager'];
      }
      else {
        $attributes = ['loading' => 'lazy'];
      }
      $first = FALSE;
      $viewMode = $fit === 'whole' ? $wholeMode : $cropMode;
      if (!$isToken || $viewMode === '') {
        continue;
      }
      $picture = $this->embed->picture($token, $viewMode, $langcode, self::ROW_PICTURE_SETTINGS, $attributes);
      if ($picture !== NULL) {
        $props[$rowsProp][$i][$field . '_html'] = (string) $this->renderer->renderInIsolation($picture);
        $this->lcpImagePending = FALSE;
      }
    }
    return $props;
  }

  /**
   * A picture wider than this (width ÷ height) shows whole when no fit is set:
   * a banner or panorama cut to a band would lose its sides (C-04).
   */
  public const WHOLE_RATIO = 2.0;

  /**
   * The fit for a picture of this size when none is set (C-04): whole when it
   * is wider than {@see WHOLE_RATIO}, otherwise crop (also for an unknown size).
   *
   * @param array{0: int, 1: int}|null $size
   */
  public static function fitFromSize(?array $size): string {
    if ($size === NULL || $size[1] <= 0) {
      return 'crop';
    }
    return $size[0] / $size[1] > self::WHOLE_RATIO ? 'whole' : 'crop';
  }

  /** The section's columns (2|3|4); absent or unknown = 3, the SDC default. */
  private static function columnsOf(array $props): int {
    $columns = (int) ($props['columns'] ?? 3);
    return in_array($columns, [2, 3, 4], TRUE) ? $columns : 3;
  }

  /** The section's image fit (0552): 'whole' or 'crop' (absent/unknown). */
  private static function fitOf(array $props): string {
    return ($props['fit'] ?? NULL) === 'whole' ? 'whole' : 'crop';
  }

  /**
   * The Rift view mode for an image prop or row map at a fit: for a row map
   * with `columns.<n>` (0555) its `columns.<n>.<fit>`, else its
   * `view_modes.<fit>`, else its single `view_mode`, else ''.
   */
  private static function viewModeFor(mixed $tuning, string $fit, ?int $columns = NULL): string {
    if (!is_array($tuning)) {
      return '';
    }
    $byColumns = $columns !== NULL ? ($tuning['columns'][$columns][$fit] ?? NULL) : NULL;
    if (is_string($byColumns) && $byColumns !== '') {
      return $byColumns;
    }
    $byFit = $tuning['view_modes'][$fit] ?? NULL;
    return is_string($byFit) && $byFit !== '' ? $byFit : (string) ($tuning['view_mode'] ?? '');
  }

  /** Rift third-party settings enabling container-query mode for a slot, or []. */
  private function containerQuery(string $component, string $prop): array {
    return !empty($this->imageProps($component)[$prop]['container_query'])
      ? ['rift_container_query' => ['enable_container_queries' => TRUE]]
      : [];
  }

  /** The component's per-image-prop tuning map from its atelier metadata. */
  private function imageProps(string $component): array {
    $map = $this->catalog->discovered()->def($component)['image_props'] ?? [];
    return is_array($map) ? $map : [];
  }

  /**
   * A plain <img> render array for an image slot (rift-absent / raw-URL path).
   *
   * $lcp marks the page's first image slot: eager + fetchpriority="high" (a
   * lazy LCP image is the classic anti-pattern); everything else lazy-loads.
   */
  private function imgSlot(string $src, string $alt, bool $lcp = FALSE): array {
    return [
      '#type' => 'inline_template',
      '#template' => '<img src="{{ src }}" alt="{{ alt }}"{% if lcp %} fetchpriority="high"{% else %} loading="lazy"{% endif %}>',
      '#context' => ['src' => $src, 'alt' => $alt, 'lcp' => $lcp],
    ];
  }

  /**
   * Resolve embed tokens in a prop tree to URLs, adding `<key>_alt` siblings.
   *
   * The single render-time seam for the reference axis: any string prop holding
   * an embed token (media:ID / entity:…@viewmode — see EntityEmbedResolver) is
   * replaced with its resolved URL — through the per-prop image style from
   * {@see IMAGE_STYLES} for a media image — and for a media image we also surface
   * the entity's alt text as `<key>_alt`. Raw URLs and plain strings pass through
   * untouched (back-compat); a dangling reference collapses to '' so the twig's
   * `{% if image %}` simply hides it. Recurses into nested arrays so tokens
   * inside repeatables (gallery images, logos, avatars) resolve too — carrying
   * the section's `$component` down so a row field styles against its section.
   */
  private function resolveEmbeds(array $props, string $component): array {
    foreach ($props as $key => $value) {
      if (is_string($value) && $this->embed->isToken($value)) {
        $style = is_string($key) ? $this->imageStyleFor($component, $key) : NULL;
        $props[$key] = $this->embed->url($value, $style) ?? '';
        if (is_string($key)) {
          $alt = $this->embed->alt($value);
          if ($alt !== NULL) {
            $props[$key . '_alt'] = $alt;
          }
        }
      }
      elseif (is_array($value)) {
        $props[$key] = $this->resolveEmbeds($value, $component);
      }
    }
    return $props;
  }

  /**
   * The image style for a (component, prop) image slot, or NULL for original.
   */
  private function imageStyleFor(string $component, string $prop): ?string {
    $style = $this->imageProps($component)[$prop]['style'] ?? NULL;
    return is_string($style) && $style !== ''
      ? $style
      : (self::IMAGE_STYLE_FALLBACKS[$prop] ?? NULL);
  }

  /** The brand header, shown on every page (nav = core 'main' menu). */
  private function siteHeader(): array {
    $header = $this->component('site-header', $this->chrome->headerProps());
    // The switcher's `<current>` links vary by route — without this the header
    // is cached route-agnostically and one page's links leak onto the next.
    $this->chrome->cacheability()->applyTo($header);
    return $header;
  }

  /**
   * The breadcrumb under the header on a nested page (DECISIONS 0556), or
   * nothing. Its cache metadata follows the structure, the switch and the
   * trail's pages.
   *
   * @return list<array<string, mixed>>
   */
  private function breadcrumb(NodeInterface $node): array {
    $crumb = $this->chrome->breadcrumb($node);
    if ($crumb === NULL) {
      return [];
    }
    $build = $this->component('breadcrumb', $crumb['props']);
    $crumb['cache']->applyTo($build);
    return [$build];
  }

  /** The brand footer, shown on every page (nav = core 'footer' menu). */
  private function siteFooter(): array {
    return $this->component('site-footer', $this->chrome->footerProps());
  }

  /** Drop null props so SDC's typed schema validation doesn't trip on them. */
  private function clean(array $props): array {
    return array_filter($props, static fn($v) => $v !== NULL);
  }

  private function shell(string $content, string $cssUrl, string $title, string $brandCss = '', string $metaHtml = '', bool $showConsent = TRUE): string {
    $title = htmlspecialchars($title, ENT_QUOTES);
    // cssVariables() only ever emits ":root{--token:#hex;…}" — safe to inline.
    $brandStyle = $brandCss !== '' ? "\n  <style>$brandCss</style>" : '';
    // The brand's own fonts, bundled or downloaded: plain links from this site,
    // never Google (DECISIONS 0663). Mirrors aincient_theme.theme.
    $fontLink = '';
    foreach ($this->brand->fontHrefs() as $fontHref) {
      $fontLink .= "\n  <link rel=\"stylesheet\" href=\"" . htmlspecialchars($fontHref, ENT_QUOTES) . "\">";
    }
    // The always-on, self-hosted emoji font (DECISIONS 0058). This shell emits
    // raw HTML (no render array), so the library can't be #attached — link its
    // CSS directly from the module's own origin, the same module-path pattern as
    // the main stylesheet. The font_sans/font_display stacks fall back to it.
    $modulePath = base_path() . $this->moduleList->getPath('aincient_pages');
    $emojiHref = htmlspecialchars("$modulePath/fonts/noto-emoji.css", ENT_QUOTES);
    $emojiLink = "\n  <link rel=\"stylesheet\" href=\"$emojiHref\">";
    // The out-of-box DEFAULT brand fonts (Schibsted Grotesk body + Fraunces
    // display), always self-hosted + always linked — offline-first, no Google
    // request, no consent gate. Mirrors the emoji-font posture; $fontLink above
    // remains for an operator's OWN chosen fonts (empty by default).
    $brandFontHref = htmlspecialchars("$modulePath/fonts/brand-fonts.css", ENT_QUOTES);
    $brandFontLink = "\n  <link rel=\"stylesheet\" href=\"$brandFontHref\">";
    // The operator-uploaded favicon (Globals studio). This bespoke shell bypasses
    // Drupal's <head> pipeline (so hook_page_attachments_alter never runs here),
    // so emit the <link rel="icon"> directly, mirroring the themed render path.
    $favicon = $this->identity->faviconLink();
    if ($favicon !== NULL) {
      $href = htmlspecialchars($favicon['href'], ENT_QUOTES);
      $type = htmlspecialchars($favicon['type'], ENT_QUOTES);
    }
    else {
      // Fall back to the bundled default (the Atelier mark) so the tab icon and the
      // literal /favicon.ico request (FaviconController) agree. Link the module
      // asset directly — a plain static file every webserver serves — rather
      // than /favicon.ico, which stock .htaccess exempts from the rewrite.
      $href = htmlspecialchars("$modulePath/images/favicon.ico", ENT_QUOTES);
      $type = 'image/x-icon';
    }
    $faviconLink = "\n  <link rel=\"icon\" href=\"$href\" type=\"$type\">";
    // The GDPR consent banner — same files as the themed library, linked
    // directly (raw HTML can't #attach a library). Emitted only when something
    // third-party is active (today: the owner's analytics); the config rides in
    // a JSON <script> that consent.js reads (no drupalSettings here).
    // The banner is a LIVE-SITE GDPR affordance; the studio preview iframes
    // (chrome preview + the stateless page preview) suppress it — the Globals
    // Privacy tab already shows the live consequence of the draft, and a banner
    // computed from the SAVED config would misrepresent an unsaved draft toggle.
    $consentBlock = '';
    if ($showConsent && $this->consent->isActive()) {
      $consentCss = htmlspecialchars("$modulePath/css/consent.css", ENT_QUOTES);
      $consentJs = htmlspecialchars("$modulePath/js/consent.js", ENT_QUOTES);
      // configJson() is server-built JSON (no user HTML); safe between <script>.
      $consentJson = $this->consent->configJson();
      $consentBlock = "\n  <link rel=\"stylesheet\" href=\"$consentCss\">"
        . "\n  <script type=\"application/json\" id=\"aincient-consent-config\">$consentJson</script>"
        . "\n  <script src=\"$consentJs\" defer></script>";
    }
    // The owner's analytics tag (DECISIONS 0550): consent-gated unless waived.
    // Same rule as the banner — a live-site affordance, never in a studio
    // preview, so an editor's own previews are not counted as visits.
    $analyticsTag = '';
    if ($showConsent) {
      $tag = $this->analytics->tagHtml();
      $analyticsTag = $tag !== '' ? "\n  $tag" : '';
    }
    // Pack stylesheets (W5): catalog-declared, pre-compiled CSS from enabled
    // component packs — linked AFTER ours, in pack order, so pack rules win
    // ties against the bundle while the brand :root override (below) still
    // reaches them. Same module-path pattern as the main stylesheet, so the
    // static exporter picks them up from the markup like any other asset.
    $packLinks = $this->packStylesheetLinks();
    // metatag emits its own <title>; only fall back to the hand-written one when
    // there are no metatags (spike briefs, or metatag disabled).
    $metaBlock = $metaHtml !== '' ? "\n  $metaHtml" : '';
    $titleTag = str_contains($metaHtml, '<title') ? '' : "\n  <title>$title</title>";
    // The page shell is hand-written rather than themed, so nothing fills in
    // html_attributes for us: negotiate the interface language here or every
    // translated page ships `lang="en"` (wrong for screen readers and search).
    $language = $this->languageManager->getCurrentLanguage();
    $htmlLang = htmlspecialchars($language->getId(), ENT_QUOTES);
    $htmlDir = $language->getDirection() === LanguageInterface::DIRECTION_RTL ? 'rtl' : 'ltr';
    return <<<HTML
<!doctype html>
<html lang="$htmlLang" dir="$htmlDir">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">$faviconLink$brandFontLink$fontLink$emojiLink
  <link rel="stylesheet" href="$cssUrl">$packLinks$brandStyle$consentBlock$analyticsTag$metaBlock$titleTag
</head>
<body class="min-h-screen bg-background text-foreground antialiased font-sans">
$content
</body>
</html>
HTML;
  }

  /**
   * The <link> tags for every catalog-declared pack stylesheet (W5).
   *
   * NEVER FATAL: a declared file that is missing on disk is skipped — a pack
   * with a broken asset must not 500 (or blank) every page render; the gate
   * and pack-validate own telling the developer.
   */
  private function packStylesheetLinks(): string {
    $links = '';
    foreach ($this->catalog->discovered()->stylesheets() as $sheet) {
      $modulePath = $this->moduleList->getPath($sheet['provider']);
      if ($modulePath === '' || !is_file("$modulePath/{$sheet['path']}")) {
        continue;
      }
      $href = htmlspecialchars(base_path() . "$modulePath/{$sheet['path']}?v=" . AssetVersion::of("$modulePath/{$sheet['path']}"), ENT_QUOTES);
      $links .= "\n  <link rel=\"stylesheet\" href=\"$href\">";
    }
    return $links;
  }

}
