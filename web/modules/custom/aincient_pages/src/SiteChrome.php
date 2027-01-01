<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Aincient\PageModel\ColorContrast;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Menu\MenuLinkTreeInterface;
use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\Core\Language\LanguageManager;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Psr\Log\LoggerInterface;

/**
 * The site chrome: the brand header + footer that wrap EVERY anonymous page.
 *
 * Single source of truth for the header/footer so the two render paths stay
 * consistent: the generated-page controller (full-bleed, at the aincient_page
 * node's own canonical URL) and the
 * `aincient_theme` front-end theme (every Drupal-native page) both build their
 * chrome from here. Identity (name/logo/tagline/footer note) comes from
 * {@see SiteIdentity}; the design-token style override from {@see BrandRepository}
 * (Foundations); the nav from Drupal's core `main`/`footer` menus.
 */
final class SiteChrome {

  /**
   * How deep the chrome nav renders. Top level + this many sublevels of nesting
   * (so 3 == top + 2 nested levels). Bump this to allow deeper dropdowns.
   */
  public const MAX_DEPTH = 3;

  /**
   * The default-on product attribution shown in the footer note bar.
   *
   * Uses the canonical PRODUCT name in full — "Atelier CMS by AIncient Labs" —
   * never the short form "Atelier" alone, because this credit is the one brand
   * surface that ships on every self-hosted site and is what people then search
   * for. This is AIncient's OWN brand (never the
   * operator's), so it lives here as a constant, not in the operator-editable
   * identity/chrome config; operators toggle only its VISIBILITY via the footer
   * `show_credit` setting ({@see ChromeRepository}).
   *
   * The `?ref=built-with` tag makes the attribution loop measurable: this credit
   * ships on every exported/self-hosted site, so referral visits back to the
   * marketing site are self-identifying regardless of the host domain (Umami
   * reads the query param). The path currently 302s to the homepage, forwarding
   * the query string, until a real product page exists.
   */
  public const CREDIT_LABEL = 'Atelier CMS by AIncient Labs';
  public const CREDIT_URL = 'https://aincient-labs.com/product/atelier?ref=built-with';

  /** The footer attribution credit as an SDC prop `{label, href}`. */
  public static function credit(): array {
    return ['label' => self::CREDIT_LABEL, 'href' => self::CREDIT_URL];
  }

  private bool $menuMissing = FALSE;

  public function __construct(
    private readonly MenuLinkTreeInterface $menuTree,
    private readonly BrandRepository $brand,
    private readonly SiteIdentity $identity,
    private readonly ChromeRepository $chrome,
    private readonly LanguageManagerInterface $languageManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RouteMatchInterface $routeMatch,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly ?SiteStructure $structure = NULL,
    private readonly ?ColorContrast $contrast = NULL,
    private readonly ?CacheTagsInvalidatorInterface $cacheTags = NULL,
    private readonly ?LoggerInterface $logger = NULL,
    private readonly ?KillSwitch $noPageCache = NULL,
  ) {}

  /**
   * The background token behind the logo on each surface (DECISIONS 0559).
   * The header is `bg-background/85`, the footer `--site-footer-bg`, and the
   * auth/maintenance identity panel `--foreground` (aincient_theme input.css).
   */
  public const LOGO_SURFACES = [
    'header' => 'background',
    'footer' => 'site_footer_bg',
    'panel' => 'foreground',
  ];

  /**
   * Whether a surface's background is dark under the given brand tokens (the
   * saved brand when NULL). NULL when it cannot be told.
   *
   * @param array<string, string>|null $tokens
   */
  public function surfaceIsDark(string $surface, ?array $tokens = NULL): ?bool {
    $token = self::LOGO_SURFACES[$surface] ?? NULL;
    if ($token === NULL || $this->contrast === NULL) {
      return NULL;
    }
    return $this->contrast->isDark($token, $tokens ?? $this->brand->tokens());
  }

  /**
   * The logo props for one surface: the pick plus, when `auto` has a choice,
   * both candidates (see {@see SiteIdentity::logoFor()}).
   *
   * @return array{logo_url: string, logo_url_light: string, logo_url_dark: string}
   */
  public function logoProps(string $surface, string $variant = 'auto', ?string $logo = NULL, ?string $logoDark = NULL): array {
    return $this->identity->logoFor($this->surfaceIsDark($surface), $variant, $logo, $logoDark);
  }

  /** Props for the `atelier:site-header` SDC. */
  public function headerProps(): array {
    $header = $this->chrome->header();
    return [
      'name' => $this->identity->name(),
      'nav' => $this->nav('main'),
      'language_links' => $this->languageLinks(),
    ] + $this->logoProps('header', $header['logo_variant'])
      + array_diff_key($header, ['breadcrumbs' => TRUE, 'logo_variant' => TRUE]);
  }

  /**
   * Props for the `atelier:breadcrumb` SDC on a page, with the cache metadata
   * the trail depends on, or NULL where no trail shows (DECISIONS 0556).
   *
   * A trail shows only when the header's Breadcrumbs switch is on and the page
   * sits below the top level of the site structure (D-05), never on the front
   * page. The cache metadata names the structure menu, the chrome settings and
   * every page in the trail, so a move, a rename or the switch rebuilds it.
   *
   * @return array{props: array{items: list<array{label: string, url: string}>, current: string}, cache: \Drupal\Core\Cache\CacheableMetadata}|null
   */
  public function breadcrumb(ContentEntityInterface $node): ?array {
    $cache = (new CacheableMetadata())
      ->addCacheTags(['config:' . ChromeRepository::CONFIG, 'config:system.menu.' . SiteStructure::MENU])
      ->addCacheableDependency($node);
    if ($this->structure === NULL || !$this->chrome->header()['breadcrumbs'] || $this->isFrontPage()) {
      return NULL;
    }
    $trail = $this->structure->trail($node);
    if ($trail === []) {
      return NULL;
    }
    // Like a parent: named, but not linked, when it cannot be opened.
    $current = $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId();
    $home = $this->canViewFrontPage($current, $cache) ? Url::fromRoute('<front>')->toString() : '';
    $items = [['label' => (string) t('Home', [], ['langcode' => $node->language()->getId()]), 'url' => $home]];
    foreach ($trail as $step) {
      $items[] = ['label' => $step['label'], 'url' => $step['url']];
      $cache->addCacheTags(['node:' . $step['page']]);
    }
    return [
      'props' => ['items' => $items, 'current' => (string) $node->label()],
      'cache' => $cache,
    ];
  }

  /**
   * Visitor-facing language-switch links for the current page, as a flat list of
   * `{langcode, label, native, url, active, translated}`.
   *
   * Empty on a single-language site (the common case) — the header hides the
   * switcher when this is empty. Each entry points at the SAME page under that
   * language's URL (path-prefix negotiation); `active` marks the language being
   * viewed and `translated` says whether the visitor can open this page in that
   * language (FALSE when it has no translation there or an unpublished one: the
   * link then leads to that language's front page — the header marks those
   * rather than hiding them, so the switcher's shape stays stable across a
   * site's pages). `url` is empty when that front page cannot be opened, either.
   *
   * `label` is the language's name in the SITE's language (what Drupal's
   * language list holds); `native` is its endonym — "Deutsch", not "German" —
   * because a visitor scanning a 9-language list is looking for their own
   * language written the way they write it. Falls back to `label` for a custom
   * language core has no endonym for.
   */
  /**
   * Cacheability collected while building the chrome (see languageLinks()).
   */
  private ?CacheableMetadata $cacheability = NULL;

  /**
   * The cache metadata the chrome's links depend on.
   *
   * MUST be applied to the render array that carries headerProps(): the
   * language switcher points at `<current>`, whose outbound route processor
   * varies by route. Without it the header is cached route-agnostically and
   * the first page rendered in a process poisons every later one — which is
   * exactly what the static exporter did (front page first, so every frozen
   * page linked the language FRONT pages instead of its own translations).
   */
  public function cacheability(): CacheableMetadata {
    return $this->cacheability ?? new CacheableMetadata();
  }

  /**
   * Whether the CURRENT route is the site's front page.
   *
   * Deliberately NOT `path.matcher`: PathMatcher::isFrontPage() memoizes its
   * answer in a service that lives for the whole process and is never reset.
   * That is harmless in a web request (one page per process) and wrong in the
   * static exporter, which renders every page in ONE process — the front page
   * goes first, so every later page inherited its TRUE and emitted front-page
   * language links. Same reasoning as PageMetatags::isFrontPage().
   */
  private function isFrontPage(): bool {
    if ($this->routeMatch->getRouteName() === NULL) {
      return FALSE;
    }
    $url = Url::fromRouteMatch($this->routeMatch);
    if (!$url->isRouted()) {
      return FALSE;
    }
    $front = trim((string) $this->configFactory->get('system.site')->get('page.front'));
    return $front !== '' && '/' . $url->getInternalPath() === $front;
  }

  public function languageLinks(): array {
    $languages = $this->languageManager->getLanguages();
    if (count($languages) < 2) {
      return [];
    }
    $current = $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId();
    // The current page as a route URL, re-emitted once per language: setting the
    // `language` option runs the URL path processor so each href carries that
    // language's path prefix (e.g. `/de/…`). More predictable than
    // getLanguageSwitchLinks(), which returns nothing in the full-bleed page
    // controller's route context.
    // Error pages have no translations of their own: `<current>` there would
    // emit `/de/system/404`, which is neither a real page (the exporter's link
    // check flags it) nor useful to a visitor. Send them to each language's
    // front page instead.
    $errorRoute = in_array($this->routeMatch->getRouteName(), ['system.404', 'system.403'], TRUE);
    $route = ($errorRoute || $this->isFrontPage()) ? '<front>' : '<current>';
    // Core's canonical endonym table, keyed by langcode => [English, native].
    $standard = LanguageManager::getStandardLanguageList();
    $entity = $this->routeEntity();
    $metadata = $this->cacheability ?? new CacheableMetadata();
    $links = [];
    foreach ($languages as $langcode => $language) {
      $translated = $entity === NULL || $this->canView($entity, $langcode, $metadata);
      // A language this page has no translation in, or only an archived or draft
      // one the visitor may not open, has no page to link to: in a
      // FROZEN snapshot that target simply does not exist (the export holds a
      // page once per real translation), and on the live site it would render
      // the default-language copy under a foreign prefix — the "English text
      // under a 简体中文 label" the pitch-demo report called out. Point at that
      // language's front page instead; the row still carries its "untranslated"
      // marker, so the affordance stays honest and live matches frozen.
      $target = $translated ? $route : '<front>';
      // Empty when there is nothing to open in this language at all.
      $href = '';
      if ($target !== '<front>' || $this->canViewFrontPage($langcode, $metadata)) {
        // toString(TRUE): the plain toString() DISCARDS the bubbleable metadata,
        // including the 'route' cache context RouteProcessorCurrent adds for
        // `<current>`. Dropping it is what let one page's switcher be reused on
        // every other page. Collect it and let cacheability() hand it on.
        $generated = Url::fromRoute($target)->setOption('language', $language)->toString(TRUE);
        $metadata = $metadata->merge(CacheableMetadata::createFromObject($generated));
        $href = $generated->getGeneratedUrl();
      }
      $links[] = [
        'langcode' => $langcode,
        'label' => $language->getName(),
        'native' => (string) ($standard[$langcode][1] ?? $language->getName()),
        'url' => $href,
        'active' => $langcode === $current,
        'translated' => $translated,
      ];
    }
    // The set of links (and which one is active) also varies by the negotiated
    // URL language, and by the entity whose translations they were read from.
    $metadata->addCacheContexts(['languages:' . LanguageInterface::TYPE_URL]);
    if ($entity !== NULL) {
      $metadata->addCacheableDependency($entity);
    }
    $this->cacheability = $metadata;
    return $links;
  }

  /**
   * Whether the visitor can open the entity in this language.
   *
   * Each language has its own state, so a translation that exists may still be
   * archived or a draft. Collects what the answer depends on in $metadata.
   */
  private function canView(ContentEntityInterface $entity, string $langcode, CacheableMetadata $metadata): bool {
    if (!$entity->hasTranslation($langcode)) {
      return FALSE;
    }
    $access = $entity->getTranslation($langcode)->access('view', NULL, TRUE);
    $metadata->addCacheableDependency($access);
    return $access->isAllowed();
  }

  /**
   * Whether the visitor can open the front page in this language.
   *
   * TRUE for a front page that is no translatable entity (a listing, say). One
   * without a translation opens in the language core picks for the address, so
   * that version is asked (the route's upcast does not skip unpublished ones).
   */
  private function canViewFrontPage(string $langcode, CacheableMetadata $metadata): bool {
    $site = $this->configFactory->get('system.site');
    $metadata->addCacheableDependency($site);
    $path = trim((string) $site->get('page.front'));
    $front = str_starts_with($path, '/') ? $this->linkTarget(Url::fromUri('internal:' . $path)) : NULL;
    if ($front === NULL) {
      return TRUE;
    }
    $metadata->addCacheableDependency($front);
    $opened = $this->entityRepository->getTranslationFromContext($front, $langcode, ['operation' => 'entity_upcast']);
    return $this->canView($front, $opened->language()->getId(), $metadata);
  }

  /**
   * The content entity the current route renders, or NULL when there isn't one.
   *
   * Used only to answer "is this page translated into language X". A route with
   * no entity (a view, a listing, the login form) returns NULL, which the caller
   * reads as "can't tell" and treats every language as available — better than
   * marking everything untranslated on pages where translation isn't an entity
   * property at all.
   *
   * Note this reads the FIRST content-entity upcast parameter, which is the page
   * being viewed on every canonical route we render chrome for.
   */
  private function routeEntity(): ?ContentEntityInterface {
    foreach ($this->routeMatch->getParameters() as $parameter) {
      if ($parameter instanceof ContentEntityInterface && $parameter->isTranslatable()) {
        return $parameter;
      }
    }
    return NULL;
  }

  /** Props for the `atelier:site-footer` SDC. */
  public function footerProps(): array {
    $note = $this->identity->footerNote();
    if ($note === '') {
      $note = '© ' . date('Y') . ' ' . ($this->identity->name() ?: 'AIncient');
    }
    $footer = $this->chrome->footer();
    return [
      'name' => $this->identity->name(),
      'tagline' => $this->identity->tagline(),
      'nav' => $this->nav('footer'),
      'note' => $note,
      'credit' => self::credit(),
    ] + $this->logoProps('footer', $footer['logo_variant'])
      + array_diff_key($footer, ['logo_variant' => TRUE]);
  }

  /**
   * A Drupal menu as a nested [{label, url, below: [...]}] tree.
   *
   * Sourced from core's menu system (managed at /admin/structure/menu, or the
   * Globals studio for `main`/`footer`) — access-checked and sorted by the menu's
   * own weights. Nesting is capped at {@see self::MAX_DEPTH}; `below` holds the
   * same shape recursively (empty for a leaf).
   *
   * A menu that cannot be read never takes the page along: a cached one that
   * names a deleted link is read afresh, else the page comes without a menu.
   */
  public function nav(string $menuName): array {
    try {
      return $this->readNav($menuName);
    }
    catch (\Throwable $e) {
      $this->logger?->warning('The menu @menu could not be read and is read afresh: @message', ['@menu' => $menuName, '@message' => $e->getMessage()]);
    }
    try {
      $this->cacheTags?->invalidateTags(['config:system.menu.' . $menuName]);
      return $this->readNav($menuName);
    }
    catch (\Throwable $e) {
      $this->logger?->error('Pages are shown without the menu @menu: @message', ['@menu' => $menuName, '@message' => $e->getMessage()]);
      // The next visitor gets another try, not this page from the cache.
      $this->noPageCache?->trigger();
      $this->menuMissing = TRUE;
      return [];
    }
  }

  /**
   * Whether a menu was left out since this was last asked. The static export
   * asks after every page: such a page must not be frozen.
   */
  public function tookMenuMissing(): bool {
    $missing = $this->menuMissing;
    $this->menuMissing = FALSE;
    return $missing;
  }

  /**
   * @return array<mixed>
   */
  private function readNav(string $menuName): array {
    $params = (new MenuTreeParameters())->onlyEnabledLinks()->setMaxDepth(self::MAX_DEPTH);
    $tree = $this->menuTree->transform($this->menuTree->load($menuName, $params), [
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
      ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
    ]);
    return $this->toLinks($tree);
  }

  /**
   * Recursively flatten a menu link tree into [{label, url, below}] nodes.
   *
   * @param array<mixed> $tree
   *   A list of \Drupal\Core\Menu\MenuLinkTreeElement, keyed/sorted by the
   *   generateIndexAndSort manipulator.
   */
  private function toLinks(array $tree): array {
    $langcode = $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId();
    $metadata = $this->cacheability ?? new CacheableMetadata();
    $metadata->addCacheContexts(['languages:' . LanguageInterface::TYPE_CONTENT]);

    $links = [];
    foreach ($tree as $element) {
      if (!$element->link->isEnabled()) {
        continue;
      }
      // Core keeps a link the visitor may not open in the tree, titled
      // "Inaccessible" and without its children, only for its cacheability.
      // That covers a page archived in the language being browsed: the access
      // check opens the page in that language.
      if ($element->access !== NULL) {
        $metadata->addCacheableDependency($element->access);
        if (!$element->access->isAllowed()) {
          continue;
        }
      }
      $url = $element->link->getUrlObject();
      $below = $element->subtree ? $this->toLinks($element->subtree) : [];
      $target = $this->linkTarget($url);
      if ($target !== NULL) {
        $metadata->addCacheableDependency($target);
      }
      // A menu entry whose target has no translation in the language being
      // browsed points at a page that does not exist here: live Drupal would
      // render the default-language copy under a foreign prefix, and in a frozen
      // snapshot there is nothing to serve at all (DECISIONS 0421). Drop it
      // rather than link it. Deliberately NOT the switcher's "mark, don't hide"
      // rule (0420): the switcher must keep a stable shape because it is how you
      // change language, while a menu listing only the pages that exist in the
      // current language is simply what a multilingual site looks like — and
      // marking would need a visible "untranslated" string that itself needs
      // translating into every language.
      // The same goes for "Home" where the front page is archived.
      $untranslated = $target !== NULL
        ? !$target->hasTranslation($langcode)
        : $url->isRouted() && $url->getRouteName() === '<front>' && !$this->canViewFrontPage($langcode, $metadata);
      if ($untranslated && $below === []) {
        continue;
      }
      $links[] = [
        'label' => (string) $element->link->getTitle(),
        // An untranslated PARENT that still has translated children stays as a
        // non-link group header (an ordinary menu pattern) so the children are
        // not orphaned; the SDC renders an empty url as a <button>/<span>.
        'url' => $untranslated ? '' : $url->toString(),
        'below' => $below,
      ];
    }
    $this->cacheability = $metadata;
    return $links;
  }

  /**
   * The translatable content entity a menu link points at, if any.
   *
   * NULL for an external link, `<front>`, or any route without a content-entity
   * parameter — those are language-agnostic and always kept.
   */
  private function linkTarget(Url $url): ?ContentEntityInterface {
    if ($url->isExternal() || !$url->isRouted()) {
      return NULL;
    }
    foreach ($url->getRouteParameters() as $type => $id) {
      if (!$this->entityTypeManager->hasDefinition($type)) {
        continue;
      }
      $entity = $this->entityTypeManager->getStorage($type)->load($id);
      if ($entity instanceof ContentEntityInterface && $entity->isTranslatable()) {
        return $entity;
      }
    }
    return NULL;
  }

  /**
   * A render array for ANY Drupal menu, by name, via the generic menu SDC.
   *
   * The reusable entry point: give it a menu machine name and a presentation
   * variant ('header' dropdown / 'footer' grouped list) and get the
   * `atelier:menu` component populated with that menu's nested links.
   */
  public function menu(string $menuName, string $variant = 'header'): array {
    return [
      '#type' => 'component',
      '#component' => 'atelier:menu',
      '#props' => [
        'items' => $this->nav($menuName),
        'name' => $menuName,
        'variant' => $variant,
      ],
    ];
  }

  /**
   * The brand `<style>` payload for the document head: a CSS-var :root override
   * scoped to `html:root` so it always wins over the stylesheet's `:root`
   * token defaults regardless of head order. Empty string when no brand tokens
   * are set.
   */
  public function brandStyle(): string {
    $css = $this->brand->cssVariables();
    // cssVariables() emits ":root{…}"; bump specificity to html:root so the
    // inline override beats the compiled stylesheet's ":root{…}" defaults no
    // matter the <head> ordering (equal-specificity selectors are order-dependent).
    return $css === '' ? '' : preg_replace('/^:root/', 'html:root', $css, 1);
  }

}
