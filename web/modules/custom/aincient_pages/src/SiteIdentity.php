<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Routing\RouteBuilderInterface;
use Drupal\file\FileInterface;

/**
 * The site's BRAND IDENTITY — name, tagline, voice, logo, footer note.
 *
 * This is the "Brand" layer of the studio taxonomy (a Globals item): the
 * concrete, site-wide content that says who the site IS. It is deliberately
 * distinct from the design-token layer (Foundations / {@see BrandRepository}),
 * which holds the abstract visual language. Identity is the single source of
 * truth consumed by the site header/footer ({@see SiteChrome}) and the page
 * agent's brief — never duplicated.
 *
 * The header/footer NAV does NOT live here; it comes from Drupal's core
 * `main`/`footer` menus (see {@see SiteChrome::nav()}).
 */
final class SiteIdentity {

  public const CONFIG = 'aincient_pages.identity';

  public const GUIDELINE_KEYS = ['name', 'tagline', 'description', 'tone', 'imagery_style', 'imagery_avoid'];

  /**
   * The site-information keys (the operator-owned slice of core's system.site).
   * `mail` is a plain address; the three page slots hold `entity:node:<id>`
   * reference tokens ('' = no opinion → the shipped system.site default wins).
   */
  public const SITE_KEYS = ['mail', 'front', 'page_403', 'page_404'];

  /**
   * Image style for rendering the logo at display size. Core's `large` is a
   * no-crop `image_scale` to 480×480 (no upscale) → any logo aspect ratio is
   * preserved, and even a huge upload decodes as a ≤480px webp rather than its
   * full-resolution original (which, rendered in the rail + both preview
   * iframes at once, stalled the tab on big files).
   */
  public const LOGO_STYLE = 'large';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly EntityEmbedResolver $embed,
    private readonly RouteBuilderInterface $routeBuilder,
    private readonly LockedConfig $locked,
  ) {}

  /** The brand-voice guidelines map (name/tagline/description/tone + imagery_style/imagery_avoid). */
  public function guidelines(): array {
    return $this->configFactory->get(self::CONFIG)->get('guidelines') ?: [];
  }

  public function name(): string {
    return (string) ($this->guidelines()['name'] ?? '');
  }

  public function tagline(): string {
    return (string) ($this->guidelines()['tagline'] ?? '');
  }

  /**
   * Whether the "Build with Atelier" line shows on the auth screens.
   *
   * The one Atelier mark on a screen that otherwise belongs entirely to the
   * site owner — so it is theirs to remove. Absent config reads as TRUE: the
   * line is on by default, including on databases upgraded from before the key
   * existed.
   */
  public function buildWith(): bool {
    $value = $this->configFactory->get(self::CONFIG)->get('build_with');
    return $value === NULL ? TRUE : (bool) $value;
  }

  public function footerNote(): string {
    return (string) ($this->configFactory->get(self::CONFIG)->get('footer_note') ?? '');
  }

  /** The brand logo as a `media:<id>` token (or '' when none is set). */
  public function logo(): string {
    return (string) ($this->configFactory->get(self::CONFIG)->get('logo') ?? '');
  }

  /** Public URL of the brand logo at display size, or '' if none. */
  public function logoUrl(): string {
    return $this->logoUrlForToken($this->logo());
  }

  /**
   * Root-relative URL of a `media:<id>` logo token at display size: a small
   * {@see self::LOGO_STYLE} derivative for raster formats, the original for
   * vector/unsupported sources the image toolkit can't process (SVG). '' for an
   * empty / dangling token. Shared with the studio preview so a freshly-picked
   * logo renders from the same cheap derivative as the saved one.
   */
  public function logoUrlForToken(string $token): string {
    $token = trim($token);
    if ($token === '') {
      return '';
    }
    return $this->embed->url($token, self::LOGO_STYLE) ?? '';
  }

  /**
   * The logo for dark backgrounds as a `media:<id>` token, or '' when none is
   * set (the surfaces then show {@see self::logo()}). DECISIONS 0559.
   */
  public function logoDark(): string {
    return (string) ($this->configFactory->get(self::CONFIG)->get('logo_dark') ?? '');
  }

  /** Persist the logo for dark backgrounds as a `media:<id>` token ('' clears it). */
  public function setLogoDark(string $token): void {
    $this->replace(['logo_dark' => $token]);
  }

  /**
   * The logo URL for one surface (DECISIONS 0559).
   *
   * @param bool|null $dark
   *   Whether the surface's background is dark (NULL = unknown → the logo).
   * @param string $variant
   *   The surface's `logo_variant`: `auto` follows $dark, `logo`/`dark` force.
   * @param string|null $logo
   *   A draft logo token to use instead of the saved one (studio preview).
   * @param string|null $logoDark
   *   A draft dark-background logo token, likewise.
   *
   * @return array{logo_url: string, logo_url_light: string, logo_url_dark: string}
   *   `logo_url` is the pick; the other two are both candidates, set only when
   *   `auto` has a real choice to make (so the studio preview can re-pick from
   *   the frame's computed background as the draft colours change).
   */
  public function logoFor(?bool $dark, string $variant = 'auto', ?string $logo = NULL, ?string $logoDark = NULL): array {
    $light = $this->logoUrlForToken($logo ?? $this->logo());
    $darkUrl = $this->logoUrlForToken($logoDark ?? $this->logoDark());
    $useDark = $darkUrl !== '' && ($variant === 'dark' || ($variant === 'auto' && $dark === TRUE));
    $auto = $variant === 'auto' && $darkUrl !== '' && $light !== '';
    return [
      'logo_url' => $useDark ? $darkUrl : $light,
      'logo_url_light' => $auto ? $light : '',
      'logo_url_dark' => $auto ? $darkUrl : '',
    ];
  }

  /** A compact brand brief for the AI's page-designer prompt (or ''). */
  public function promptBrief(): string {
    $g = $this->guidelines();
    $lines = [];
    foreach ([
      'name' => 'Brand',
      'tagline' => 'Tagline',
      'description' => 'About',
      'tone' => 'Tone of voice',
      // Imagery direction — the art-direction the image agent should follow when
      // generating/selecting pictures (and the page agent when it picks imagery).
      'imagery_style' => 'Imagery style',
      'imagery_avoid' => 'Imagery to avoid',
    ] as $k => $label) {
      $v = trim((string) ($g[$k] ?? ''));
      if ($v !== '') {
        $lines[] = "$label: $v";
      }
    }
    return $lines ? implode("\n", $lines) : '';
  }

  /**
   * Merge + persist identity changes. Guideline keys are whitelisted; the footer
   * note is set only when provided. Returns a human-readable list of what changed.
   *
   * @return string[]
   */
  public function update(array $guidelines = [], ?string $footerNote = NULL): array {
    $applied = $this->locked->change(self::CONFIG, function (Config $config) use ($guidelines, $footerNote): array {
      $applied = [];

      $g = $config->get('guidelines') ?: [];
      foreach ($guidelines as $key => $value) {
        if (in_array($key, self::GUIDELINE_KEYS, TRUE) && is_string($value)) {
          $g[$key] = trim($value);
          $applied[] = $key;
        }
      }
      $config->set('guidelines', $g);

      if ($footerNote !== NULL) {
        $config->set('footer_note', trim($footerNote));
        $applied[] = 'footer note';
      }

      $config->save();
      return $applied;
    });
    $this->resetOverriddenSiteConfig();
    return $applied;
  }

  /**
   * Set fields as they are given, in one save.
   *
   * @param array<string, string> $fields
   *   The guideline keys, `footer_note`, `logo`, `logo_dark`, `favicon`.
   */
  public function replace(array $fields): void {
    if ($fields === []) {
      return;
    }
    $this->locked->change(self::CONFIG, static function (Config $config) use ($fields): void {
      foreach ($fields as $key => $value) {
        $config->set(in_array($key, self::GUIDELINE_KEYS, TRUE) ? "guidelines.$key" : $key, trim($value));
      }
      $config->save();
    });
    $this->resetOverriddenSiteConfig();
  }

  /** Persist the brand logo as a `media:<id>` token ('' clears it). */
  public function setLogo(string $token): void {
    $this->replace(['logo' => $token]);
  }

  /** The favicon as a `media:<id>` token (or '' when none is set). */
  public function favicon(): string {
    return (string) ($this->configFactory->get(self::CONFIG)->get('favicon') ?? '');
  }

  /**
   * The favicon as an `html_head_link` value (`href` + `type`), or NULL when none
   * is set. Unlike the logo the favicon is served RAW — no image style: browsers
   * want the small icon exactly as uploaded. The MIME comes off the source file so
   * the `<link>` carries the right `type`.
   */
  public function faviconLink(): ?array {
    $file = $this->faviconFile();
    if ($file === NULL) {
      return NULL;
    }
    return [
      'href' => $this->fileUrlGenerator->generateString($file->getFileUri()),
      'type' => $file->getMimeType() ?: 'image/png',
    ];
  }

  /** The favicon's source file entity (raw bytes for /favicon.ico), or NULL. */
  public function faviconFile(): ?FileInterface {
    return $this->embed->mediaFile($this->favicon());
  }

  /** Public URL of the favicon (the raw source file), or '' if none. */
  public function faviconUrl(): string {
    $link = $this->faviconLink();
    return $link['href'] ?? '';
  }

  /** Persist the favicon as a `media:<id>` token ('' clears it). */
  public function setFavicon(string $token): void {
    $this->replace(['favicon' => $token]);
  }

  /**
   * The site-information map ({@see self::SITE_KEYS}, each '' when unset).
   *
   * These feed {@see \Drupal\aincient_pages\Config\SiteInformationOverrider},
   * which layers them over core's `system.site` at config-read time — identity
   * stays the single write target; system.site is never written.
   */
  public function site(): array {
    $site = $this->configFactory->get(self::CONFIG)->get('site') ?: [];
    $out = [];
    foreach (self::SITE_KEYS as $key) {
      $out[$key] = trim((string) ($site[$key] ?? ''));
    }
    return $out;
  }

  /**
   * Why {@see updateSite()} would skip one of these values, in words for the
   * person who typed it; NULL when it takes them all.
   */
  public function siteError(array $values): ?string {
    $mail = is_string($values['mail'] ?? NULL) ? trim($values['mail']) : '';
    if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
      return sprintf('“%s” is not an email address.', $mail);
    }
    foreach (['front' => 'front page', 'page_403' => 'page for “no access”', 'page_404' => 'page for “not found”'] as $key => $name) {
      $token = is_string($values[$key] ?? NULL) ? trim($values[$key]) : '';
      if ($token !== '' && self::tokenToPath($token) === '') {
        return sprintf('The %s has to be one of the pages.', $name);
      }
    }
    return NULL;
  }

  /**
   * Merge + persist site-information changes. Keys are whitelisted; an invalid
   * value (a malformed email, a non-node token) is skipped, and '' clears a slot
   * back to the shipped system.site default. Returns what changed.
   *
   * @return string[]
   */
  public function updateSite(array $values): array {
    $labels = [
      'mail' => 'site email',
      'front' => 'front page',
      'page_403' => '403 page',
      'page_404' => '404 page',
    ];
    $site = $this->site();
    $applied = $changed = [];
    $routingChanged = FALSE;
    foreach ($values as $key => $value) {
      if (!in_array($key, self::SITE_KEYS, TRUE) || !is_string($value)) {
        continue;
      }
      $value = trim($value);
      if ($value !== '') {
        if ($key === 'mail' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
          continue;
        }
        if ($key !== 'mail' && self::tokenToPath($value) === '') {
          continue;
        }
      }
      // A page slot (front/403/404) whose target actually changed drives route
      // resolution via the system.site override, so the router's cached
      // path→route map has to be rebuilt below — otherwise stale redirects
      // persist (with the redirect module's route normalizer on, `/` keeps
      // 301ing to the OLD front node's alias until a router rebuild). See
      // DECISIONS 0232.
      if ($key !== 'mail' && $value !== ($site[$key] ?? '')) {
        $routingChanged = TRUE;
      }
      $changed[$key] = $value;
      $applied[] = $labels[$key];
    }
    if ($applied !== []) {
      $this->locked->change(self::CONFIG, static fn (Config $config) => $config->set('site', $changed + ((array) $config->get('site')) + $site)->save());
      $this->resetOverriddenSiteConfig();
      if ($routingChanged) {
        $this->routeBuilder->rebuild();
      }
    }
    return $applied;
  }

  /**
   * Drop the factory's cached system.site so SAME-REQUEST readers re-run the
   * override chain with the identity that was just saved. (Core only resets the
   * config that was written — it can't know identity feeds system.site through
   * {@see \Drupal\aincient_pages\Config\SiteInformationOverrider}.)
   */
  private function resetOverriddenSiteConfig(): void {
    $this->configFactory->reset('system.site');
  }

  /**
   * An `entity:node:<id>` reference token as the internal path core's
   * system.site page slots expect (`/node/<id>`), or '' for anything else.
   * Pure string work — no entity load — because this runs inside the config
   * override on essentially every request (the front-page matcher).
   */
  public static function tokenToPath(string $token): string {
    return preg_match('/^entity:node:(\d+)$/', trim($token), $m) ? '/node/' . $m[1] : '';
  }

}
