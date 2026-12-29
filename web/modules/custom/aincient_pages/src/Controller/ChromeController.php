<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Controller;

use Drupal\aincient_pages\BrandRepository;
use Drupal\aincient_pages\ChromeRepository;
use Drupal\aincient_pages\ConsentSettings;
use Drupal\aincient_pages\EntityEmbedResolver;
use Drupal\aincient_pages\LockedConfig;
use Drupal\aincient_pages\MenuRepository;
use Drupal\aincient_pages\SiteChrome;
use Drupal\aincient_pages\SiteIdentity;
use Drupal\aincient_pages\SiteStructure;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * JSON/HTML API for the Globals studios (Header / Footer / Brand identity).
 *
 * The chrome parallel of {@see BrandController} / the Content studio's PageController: the
 * studio edits a preview-only DRAFT (chrome layout + identity + the two chrome
 * menus) client-side, renders it live through {@see preview()}, and persists it
 * only on Publish ({@see save()}). Three stores back it: {@see ChromeRepository}
 * (layout variants), {@see SiteIdentity} (name/tagline/logo/footer note), and
 * {@see MenuRepository} (the editable `main`/`footer` links). Gated like the
 * other console endpoints (`administer aincient pages`).
 */
final class ChromeController implements ContainerInjectionInterface {

  /** Human labels for the chrome layout settings (the rail renders these). */
  private const LABELS = [
    'header' => [
      'logo_position' => 'Logo position',
      'logo_size' => 'Logo size',
      'logo_variant' => 'Header logo',
      'sticky' => 'Stick to top on scroll',
      'nav_alignment' => 'Nav alignment',
      'breadcrumbs' => 'Show breadcrumbs on nested pages',
    ],
    'footer' => [
      'layout' => 'Footer layout',
      'logo_size' => 'Logo size',
      'logo_variant' => 'Footer logo',
      'show_tagline' => 'Show tagline',
      'show_credit' => 'Show "Made with Atelier" credit',
    ],
  ];

  public function __construct(
    private readonly ChromeRepository $chrome,
    private readonly SiteIdentity $identity,
    private readonly MenuRepository $menus,
    private readonly SiteChrome $siteChrome,
    private readonly BrandRepository $brand,
    private readonly ConsentSettings $consent,
    private readonly EntityEmbedResolver $embed,
    private readonly ClassResolverInterface $classResolver,
    private readonly LockBackendInterface $lock,
    private readonly Connection $database,
    private readonly KeyValueFactoryInterface $keyValue,
    private readonly LockedConfig $lockedConfig,
    private readonly ?SiteStructure $structure = NULL,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('aincient_pages.chrome_repository'),
      $container->get('aincient_pages.site_identity'),
      $container->get('aincient_pages.menu_repository'),
      $container->get('aincient_pages.chrome'),
      $container->get('aincient_pages.brand'),
      $container->get('aincient_pages.consent'),
      $container->get('aincient_pages.embed_resolver'),
      $container->get('class_resolver'),
      $container->get('lock'),
      $container->get('database'),
      $container->get('keyvalue'),
      $container->get('aincient_pages.locked_config'),
      $container->has('aincient_pages.site_structure') ? $container->get('aincient_pages.site_structure') : NULL,
    );
  }

  /**
   * GET /atelier/chrome/manifest — the current chrome state + the editing vocab.
   *
   * The single source the Globals studio renders from: current layout settings,
   * the enum/bool options per setting (so the rail builds selects/toggles), the
   * identity fields (with the resolved logo URL), and the two editable menus.
   */
  public function manifest(): JsonResponse {
    return new JsonResponse([
      'registry' => $this->registry(),
      'logo_surfaces' => $this->logoSurfaces(),
    ] + $this->state());
  }

  /**
   * Whether each chrome surface's background is dark under the SAVED brand
   * (TRUE/FALSE, NULL = cannot tell): the Identity card's "add a logo for dark
   * backgrounds" hint reads it (DECISIONS 0559).
   *
   * @return array{header: bool|null, footer: bool|null}
   */
  private function logoSurfaces(): array {
    return [
      'header' => $this->siteChrome->surfaceIsDark('header'),
      'footer' => $this->siteChrome->surfaceIsDark('footer'),
    ];
  }

  /**
   * The site structure for the Structure view (DECISIONS 0556), or NULL on a
   * site without one.
   */
  private function structureState(): ?array {
    if ($this->structure === NULL || !$this->structure->available()) {
      return NULL;
    }
    return $this->structure->view(\Drupal::languageManager()->getDefaultLanguage()->getId());
  }

  /**
   * POST /atelier/chrome/preview — render the chrome around a placeholder body,
   * from the studio DRAFT, WITHOUT persisting.
   *
   * Body: `{ chrome?: {header,footer}, identity?: {…, logo (media token)}, menus?: {main,footer} }`.
   * Layout variants are markup/class changes (not pure CSS vars), so unlike the
   * brand preview this renders server-side with the draft props and returns the
   * full HTML document the studio iframe shows via `srcdoc`.
   */
  public function preview(Request $request): Response {
    $draft = json_decode((string) $request->getContent(), TRUE);
    $draft = is_array($draft) ? $draft : [];
    $layout = $this->chrome->applyDraft(is_array($draft['chrome'] ?? NULL) ? $draft['chrome'] : []);
    $identity = is_array($draft['identity'] ?? NULL) ? $draft['identity'] : [];
    $menus = is_array($draft['menus'] ?? NULL) ? $draft['menus'] : [];

    $name = trim((string) ($identity['guidelines']['name'] ?? $this->identity->name()));
    $tagline = trim((string) ($identity['guidelines']['tagline'] ?? $this->identity->tagline()));
    // The draft carries `media:<id>` logo TOKENS (the unified picker's value);
    // each surface picks between them by its background (DECISIONS 0559),
    // falling back to the saved logos when the draft hasn't touched them.
    $draftLogo = array_key_exists('logo', $identity) ? (string) $identity['logo'] : NULL;
    $draftLogoDark = array_key_exists('logo_dark', $identity) ? (string) $identity['logo_dark'] : NULL;
    $note = trim((string) ($identity['footer_note'] ?? $this->identity->footerNote()));
    if ($note === '') {
      $note = '© ' . date('Y') . ' ' . ($name !== '' ? $name : 'AIncient');
    }

    $headerProps = [
      'name' => $name,
      'nav' => $this->draftNav($menus['main'] ?? NULL, 'main'),
    ] + $this->siteChrome->logoProps('header', (string) $layout['header']['logo_variant'], $draftLogo, $draftLogoDark)
      + array_diff_key($layout['header'], ['logo_variant' => TRUE]);
    $footerProps = [
      'name' => $name,
      'tagline' => $tagline,
      'nav' => $this->draftNav($menus['footer'] ?? NULL, 'footer'),
      'note' => $note,
      'credit' => SiteChrome::credit(),
    ] + $this->siteChrome->logoProps('footer', (string) $layout['footer']['logo_variant'], $draftLogo, $draftLogoDark)
      + array_diff_key($layout['footer'], ['logo_variant' => TRUE]);

    return $this->spike()->renderChrome($headerProps, $footerProps);
  }

  /**
   * POST /atelier/chrome/save — publish the studio's working chrome draft.
   *
   * Body: `{ chrome?: {header,footer}, identity?: {guidelines, footer_note, logo,
   * logo_dark, favicon, site}, menus?: {main:[…], footer:[…]} }` — `logo`/`favicon` are
   * `media:<id>` tokens (or '' to clear); `site` is `{mail, front, page_403,
   * page_404}` where the page slots are `entity:node:<id>` tokens ('' = shipped
   * system.site default). Persists layout (ChromeRepository), identity + site
   * information (SiteIdentity) and reconciles the two menus (MenuRepository).
   * Menus and structure are saved whole, so they come with the `versions` they
   * were made from; a setting comes with the value it was changed `from`:
   * `{header, footer, site}`. 409 `changed` with the saved state when somebody
   * else changed one of them since. Returns the saved state (incl. server-assigned menu-link
   * ids).
   */
  public function save(Request $request): JsonResponse {
    $data = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($data)) {
      return new JsonResponse(['error' => 'Expected a JSON object.'], 400);
    }
    if (self::savesTheBrand($data)) {
      return self::reload();
    }
    // Two people who publish at once: the second one is compared with the first.
    for ($i = 0; !$this->lock->acquire(self::class, 120); $i++) {
      if ($i === 3) {
        return new JsonResponse(['error' => 'Somebody else is publishing right now. Try again in a moment.'], 503);
      }
      $this->lock->wait(self::class, 5);
    }
    try {
      // What the one before published, not what was read while waiting.
      $this->lockedConfig->forget([SiteIdentity::CONFIG, ChromeRepository::CONFIG]);
      return $this->again($data) ?? $this->outdated($data) ?? $this->store($data);
    }
    finally {
      $this->lock->release(self::class);
    }
  }

  private function store(array $data): JsonResponse {
    // A refused segment in the structure refuses the whole publish, before
    // anything is written (DECISIONS 0556).
    $structureTree = is_array($data['structure']['tree'] ?? NULL) && $this->structure?->available()
      ? $data['structure']['tree'] : NULL;
    if ($structureTree !== NULL && ($refused = $this->structure->firstSegmentError($structureTree)) !== NULL) {
      return new JsonResponse(['error' => $refused], 422);
    }

    // Nor is anything called published that would be thrown away.
    if (is_array($data['identity']['site'] ?? NULL) && ($refused = $this->identity->siteError($data['identity']['site'])) !== NULL) {
      return new JsonResponse(['error' => $refused], 422);
    }

    $applied = [];
    if (is_array($data['chrome'] ?? NULL)) {
      $applied = array_merge($applied, $this->chrome->update($data['chrome']));
    }

    if (is_array($data['identity'] ?? NULL)) {
      $identity = $data['identity'];
      // Site information (mail + the front/403/404 page slots): stored on the
      // identity, layered over core's system.site at read time by
      // SiteInformationOverrider — system.site itself is never written. The
      // page slots are `entity:node:<id>` tokens ('' = shipped default).
      if (is_array($identity['site'] ?? NULL)) {
        $applied = array_merge($applied, $this->identity->updateSite($identity['site']));
      }
    }

    // The menus and the structure last, and all together or not at all. When
    // they fail, the same publish can be sent again: a setting that already has
    // the value it is given is no clash.
    $moved = [];
    $transaction = $this->database->startTransaction();
    try {
      foreach (['main', 'footer'] as $menu) {
        if (is_array($data['menus'][$menu] ?? NULL)) {
          $this->menus->sync($menu, $data['menus'][$menu]);
          $applied[] = $menu . ' menu';
        }
      }
      // The site structure (DECISIONS 0556): every page that moves gets a 301
      // from its old address (segments were checked above).
      if ($structureTree !== NULL) {
        $moved = $this->structure->publish($structureTree);
        $applied[] = 'site structure';
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction);
    $this->last()->set('publish', [
      'sent' => self::fingerprint($data),
      'versions' => $this->versions($data),
      'settings' => $this->settings($data),
      'moved' => $moved,
    ]);

    return new JsonResponse([
      'applied' => $applied,
      'moved' => $moved,
    ] + $this->state());
  }

  /**
   * What is saved now. The versions come back with a save of a menu or the
   * structure: those are saved whole.
   */
  private function state(): array {
    $menus = ['main' => $this->menus->tree('main'), 'footer' => $this->menus->tree('footer')];
    return [
      'chrome' => $this->chrome->all(),
      'identity' => $this->identityState(),
      'privacy' => $this->privacyState(),
      'menus' => $menus,
      // Of the very links in this answer, not of what is saved a moment later.
      'menu_versions' => array_map(MenuRepository::version(...), $menus),
      'structure' => $this->structureState(),
    ];
  }

  /**
   * The answer to a save of a whole menu or structure, or of a setting, that was
   * changed since it was read, or that does not say what it was made from (an
   * older console).
   */
  private function outdated(array $data): ?JsonResponse {
    $now = $this->versions($data);
    $from = is_array($data['versions'] ?? NULL) ? $data['versions'] : [];
    if (array_diff_key($now, $from) !== []) {
      return self::reload();
    }
    $clash = $now !== array_intersect_key(array_replace($now, $from), $now);
    foreach ($this->settings($data) as $section => $settings) {
      $was = is_array($data['from'][$section] ?? NULL) ? $data['from'][$section] : [];
      if (array_diff_key($settings, $was) !== []) {
        return self::reload();
      }
      $sent = $section === 'site' ? $data['identity']['site'] : $data['chrome'][$section];
      foreach ($settings as $key => $value) {
        $clash = $clash || ($value !== $was[$key] && $value !== $sent[$key]);
      }
    }
    return !$clash ? NULL : new JsonResponse([
      'error' => 'Somebody else published a change meanwhile. Nothing was published.',
      'code' => 'changed',
    ] + $this->state(), 409);
  }

  /**
   * The answer to the very publish that was the last one done: its first answer
   * was lost. What it was made from is outdated by itself, by nobody else.
   */
  private function again(array $data): ?JsonResponse {
    $last = $this->last()->get('publish');
    return $last && $last['sent'] === self::fingerprint($data) && $last['versions'] === $this->versions($data) && ($last['settings'] ?? NULL) === $this->settings($data)
      ? new JsonResponse(['applied' => [], 'moved' => $last['moved']] + $this->state()) : NULL;
  }

  private function last(): KeyValueStoreInterface {
    return $this->keyValue->get('aincient_pages.chrome');
  }

  private static function fingerprint(array $data): string {
    return hash('sha256', serialize($data));
  }

  /**
   * The versions of what is saved now, of the parts that are to be saved whole.
   */
  private function versions(array $data): array {
    $now = [];
    foreach (['main', 'footer'] as $menu) {
      if (is_array($data['menus'][$menu] ?? NULL)) {
        $now[$menu] = MenuRepository::version($this->menus->tree($menu));
      }
    }
    if (is_array($data['structure']['tree'] ?? NULL) && $this->structure?->available()) {
      $now['structure'] = $this->structure->version();
    }
    return $now;
  }

  /**
   * The settings that are to be saved, with the values they have now.
   *
   * @return array<string, array<string, mixed>>
   *   Keyed by `header`, `footer` and `site`; without what is no setting.
   */
  private function settings(array $data): array {
    $now = [];
    foreach ($this->chrome->all() + ['site' => $this->identity->site()] as $section => $values) {
      $sent = $section === 'site' ? ($data['identity']['site'] ?? NULL) : ($data['chrome'][$section] ?? NULL);
      if (is_array($sent) && ($known = array_intersect_key($values, $sent)) !== []) {
        $now[$section] = $known;
      }
    }
    return $now;
  }

  /**
   * The identity fields the studio edits.
   *
   * Logo + favicon are `media:<id>` TOKENS now (the unified Library picker's
   * value) — the studio's ReferenceField resolves each token to its own preview,
   * so no server-resolved URL is needed here.
   */
  private function identityState(): array {
    $g = $this->identity->guidelines();
    return [
      'guidelines' => [
        'name' => (string) ($g['name'] ?? ''),
        'tagline' => (string) ($g['tagline'] ?? ''),
        'description' => (string) ($g['description'] ?? ''),
        'tone' => (string) ($g['tone'] ?? ''),
        'imagery_style' => (string) ($g['imagery_style'] ?? ''),
        'imagery_avoid' => (string) ($g['imagery_avoid'] ?? ''),
      ],
      'footer_note' => $this->identity->footerNote(),
      'logo' => $this->identity->logo(),
      'logo_dark' => $this->identity->logoDark(),
      'favicon' => $this->identity->favicon(),
      'site' => $this->identity->site(),
    ];
  }

  /**
   * POST /atelier/chrome/fonts/retry — try the missing brand fonts again.
   *
   * Answers with the same `privacy` state the manifest carries.
   */
  public function retryFonts(): JsonResponse {
    $this->brand->fetchFonts();
    return new JsonResponse(['privacy' => $this->privacyState()]);
  }

  /**
   * What Settings shows about privacy: where the brand fonts stand, and whether
   * visitors see a consent banner ({@see ConsentSettings::isActive()}).
   */
  private function privacyState(): array {
    return [
      'fonts' => $this->brand->fontStatus(),
      'banner_active' => $this->consent->isActive(),
    ];
  }

  /**
   * The chrome layout vocabulary as a frontend manifest: per section, a list of
   * settings with type (enum|bool), allowed values + default + label.
   */
  private function registry(): array {
    $out = [];
    foreach (ChromeRepository::REGISTRY as $section => $settings) {
      $rows = [];
      foreach ($settings as $key => $def) {
        $rows[] = [
          'key' => $key,
          'label' => self::LABELS[$section][$key] ?? $key,
          'type' => isset($def['enum']) ? 'enum' : 'bool',
          'enum' => $def['enum'] ?? NULL,
          'default' => $def['default'],
        ];
      }
      $out[$section] = $rows;
    }
    return $out;
  }

  /**
   * A draft menu's links as the SDC nav shape `[{label, url, below}]` (enabled
   * only, nested recursively), or the saved live nav when the draft didn't touch
   * this menu.
   */
  private function draftNav(mixed $draft, string $menu): array {
    if (!is_array($draft)) {
      // Reuse the saved live nav (already resolved to {label, url, below}).
      return $this->siteChrome->nav($menu);
    }
    $nav = [];
    foreach ($draft as $link) {
      if (!is_array($link)) {
        continue;
      }
      if (isset($link['enabled']) && !$link['enabled']) {
        continue;
      }
      $title = trim((string) ($link['title'] ?? ''));
      if ($title === '') {
        continue;
      }
      $children = is_array($link['children'] ?? NULL) ? $link['children'] : [];
      $nav[] = [
        'label' => $title,
        'url' => $this->navUrl((string) ($link['url'] ?? '')),
        'below' => $this->draftNav($children, $menu),
      ];
    }
    return $nav;
  }

  /**
   * A draft link's `url` as a browser-followable href for the preview iframe.
   *
   * A page-reference link carries a console TOKEN (`entity:node:5`) — resolve it
   * to the node's canonical URL so the previewed link points somewhere real
   * (mirrors what the live nav does via core's menu-link resolution). A dangling
   * / not-yet-picked reference falls back to `#`; a plain path/URL passes through.
   */
  private function navUrl(string $url): string {
    $url = trim($url);
    if ($url === '') {
      return '#';
    }
    if (EntityEmbedResolver::isWellFormed($url)) {
      return $this->embed->url($url) ?? '#';
    }
    return $url;
  }

  /** The page renderer, resolved lazily (it's a controller, not a service). */
  private function spike(): PageSpikeController {
    return $this->classResolver->getInstanceFromDefinition(PageSpikeController::class);
  }

  /**
   * Whether this is a Publish of the Identity studio from before the site's
   * update: the names, the logos and the logo's place are in the shared brand
   * draft now (0671).
   */
  private static function savesTheBrand(array $data): bool {
    $logo = ['logo_position' => 1, 'logo_size' => 1, 'logo_variant' => 1];
    $chrome = is_array($data['chrome'] ?? NULL) ? $data['chrome'] : [];
    foreach (['header', 'footer'] as $section) {
      if (is_array($chrome[$section] ?? NULL) && array_intersect_key($chrome[$section], $logo) !== []) {
        return TRUE;
      }
    }
    return is_array($data['identity'] ?? NULL) && array_diff_key($data['identity'], ['site' => 1]) !== [];
  }

  /**
   * The answer to a tab from before an update. Not a 409: older consoles take
   * that for a newer version, and drop what was typed.
   */
  public static function reload(): JsonResponse {
    return new JsonResponse(['error' => 'This site was updated. Copy what you typed, then load the page again.', 'code' => 'reload'], 422);
  }

}
