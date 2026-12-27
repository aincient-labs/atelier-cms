<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Aincient\PageModel\BrandTokenSourceInterface;
use Aincient\PageModel\ColorContrast;
use Aincient\PageModel\DesignTokens;
use Aincient\PageModel\FontCatalogue;
use Aincient\PageModel\TokenResolver;
use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;

/**
 * The site's FOUNDATIONS: the design-token layer (the abstract visual language)
 * — read & written by both the AI brand studio and the no-AI editor.
 *
 * Tokens are stored as CSS values and injected at render time as CSS variables
 * (the Tailwind utilities reference those vars, so changing them reskins every
 * page with NO rebuild). Brand IDENTITY (name/tagline/voice/logo/footer note)
 * lives separately in {@see SiteIdentity}; this layer is tokens + web fonts only.
 */
final class BrandRepository implements BrandTokenSourceInterface {

  public const CONFIG = 'aincient_pages.brand';

  /**
   * The monochrome emoji typeface — the family name the font_sans/font_display
   * stacks fall back to and the self-hosted @font-face declares.
   *
   * Agent-generated content reaches for emoji freely; without a pinned font each
   * visitor's OS renders its own set (Apple/Google/Microsoft/tofu), so the same
   * page looks different — and sometimes broken — per device. The MONOCHROME
   * "Noto Emoji" has no colour of its own, so emoji inherit their element's text
   * colour and read as on-brand glyphs with zero markup. This is infrastructure,
   * NOT a brand choice — never surfaced as a tunable token or in the Web-fonts
   * list (kept invisible by design, see decisions/DECISIONS.md 0058). And because
   * the user CAN'T opt out of it (unlike the brand font, which they may point at a
   * system stack), it is SELF-HOSTED — served from our own origin via the
   * `aincient_pages/emoji-font` library, never Google Fonts, so it leaks no
   * visitor IP. Vendored under fonts/ by scripts/fetch-emoji-font.php.
   */
  public const EMOJI_FONT = 'Noto Emoji';

  /**
   * The tokens that name a font, palette tier first.
   */
  public const FONT_TOKENS = ['font_family_display', 'font_family_base', 'font_display', 'font_sans'];

  /**
   * Device families with many cuts (“HelveticaNeue-Light”): the start counts.
   */
  private const DEVICE_FAMILIES = '/^(arial|avenir|baskerville|bodoni|gill ?sans|georgia|helvetica|hiragino|lucida|ms p?(gothic|mincho)|nimbus|rockwell|segoe|sf ?(mono|pro|compact)|times)/i';

  /**
   * How long a save or cron leaves a font alone whose download just failed.
   */
  public const FONT_WAIT = 3600;

  /**
   * Names that lead a font-family value and are never downloaded: CSS words and
   * the fonts that come with Windows, Office, macOS, iOS and Linux. Lower case.
   */
  private const DEVICE_FONTS = [
    'serif', 'sans-serif', 'system-ui', 'monospace', 'cursive', 'fantasy', 'math', 'emoji', 'inherit', 'initial', 'unset', 'revert',
    'american typewriter', 'arial', 'arial black', 'arial narrow', 'avenir', 'avenir next', 'baskerville',
    'blinkmacsystemfont', 'book antiqua', 'bookman old style', 'calibri', 'cambria', 'candara', 'century gothic',
    'charter', 'cochin', 'comic sans ms', 'consolas', 'constantia', 'copperplate', 'corbel', 'courier',
    'courier new', 'didot', 'franklin gothic medium', 'futura', 'garamond', 'geneva', 'georgia', 'gill sans',
    'gill sans mt', 'helvetica', 'helvetica neue', 'hoefler text', 'impact', 'iowan old style', 'lucida console',
    'lucida grande', 'lucida sans', 'lucida sans unicode', 'menlo', 'monaco', 'optima', 'palatino',
    'palatino linotype', 'rockwell', 'segoe ui', 'sf mono', 'sf pro', 'sf pro display', 'sf pro text', 'sitka text',
    'tahoma', 'times', 'times new roman', 'trebuchet ms', 'verdana',
    'academy engraved let', 'al nile', 'aptos', 'athelas', 'bahnschrift', 'bell mt', 'big caslon', 'bodoni 72',
    'bodoni mt', 'bradley hand', 'bradley hand itc', 'brush script mt', 'calisto mt', 'century', 'century schoolbook',
    'chalkboard', 'chalkboard se', 'chalkduster', 'cooper black', 'dejavu sans', 'dejavu sans mono', 'dejavu serif',
    'din alternate', 'din condensed', 'ebrima', 'franklin gothic', 'gabriola', 'goudy old style', 'haettenschweiler',
    'heiti sc', 'herculanum', 'hiragino sans', 'ink free', 'leelawadee ui', 'liberation mono', 'liberation sans',
    'liberation serif', 'lucida bright', 'lucida handwriting', 'malgun gothic', 'marker felt', 'meiryo',
    'microsoft sans serif', 'microsoft yahei', 'ms gothic', 'ms sans serif', 'ms serif', 'mv boli', 'new york',
    'nirmala ui', 'noteworthy', 'papyrus', 'perpetua', 'phosphate', 'pingfang sc', 'raavi', 'savoye let', 'seravek',
    'segoe print', 'segoe script', 'segoe ui variable', 'signpainter', 'simsun', 'skia', 'snell roundhand',
    'superclarendon', 'sylfaen', 'symbol', 'trattatello', 'tw cen mt', 'yu gothic', 'yu mincho', 'zapfino',
  ];

  /**
   * State key: font token => the value shown while its new font is missing.
   */
  public const STANDINS = 'aincient_pages.font_standins';

  /**
   * The brand design-intent stages — a durable, shared state the studio and the
   * brand agent both read (distinct from the editor WRITE-lock, which is a
   * single-writer fencing mutex; this is intent, not a mutex).
   *
   * - 'ideating' — diverge freely; a named theme/mood may sweep the whole palette.
   * - 'guided'   — honour supplied inputs, don't invent new directions.
   * - 'polish'   — minimal surgical changes; no cross-axis drift.
   */
  public const STAGE_IDEATING = 'ideating';
  public const STAGE_GUIDED = 'guided';
  public const STAGE_POLISH = 'polish';
  public const STAGES = [self::STAGE_IDEATING, self::STAGE_GUIDED, self::STAGE_POLISH];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly DesignTokens $designTokens,
    private readonly BrandFontVendor $fontVendor,
    private readonly TokenResolver $resolver,
    private readonly ColorContrast $contrast,
    private readonly FontCatalogue $fonts,
    private readonly StateInterface $state,
    private readonly CacheTagsInvalidatorInterface $cacheTags,
    private readonly CacheTagsChecksumInterface $cacheTagsChecksum,
    private readonly LockedConfig $locked,
  ) {}

  public function tokens(): array {
    return $this->configFactory->get(self::CONFIG)->get('tokens') ?: [];
  }

  /**
   * A compact VISUAL brief — a handful of key brand tokens rendered as plain
   * text — so an image agent can generate on-brand pictures. Complements the
   * identity brief (name/voice, {@see \Drupal\aincient_pages\SiteIdentity::promptBrief})
   * with the concrete look: lead palette, typefaces, corner language, and border
   * weight.
   *
   * Every value is resolved to a HUMAN-READABLE descriptor, never a raw CSS
   * `var()` chain: concrete colours (hex/oklch) pass through; a Tier-0 Tailwind
   * reference like `var(--color-fuchsia-300)` becomes "fuchsia 300"; font stacks
   * collapse to the lead family name; radii and border widths become words
   * ("sharp, square corners", "bold borders"). '' when nothing useful resolves
   * (a fresh, untouched brand).
   */
  public function visualBrief(): string {
    $lines = [];

    // The lead palette — the four tokens that set the overall colour feel.
    foreach ([
      'primary' => 'Primary colour',
      'accent' => 'Accent colour',
      'background' => 'Background',
      'foreground' => 'Text colour',
    ] as $token => $label) {
      $desc = $this->colorDescriptor($token);
      if ($desc !== '') {
        $lines[] = $label . ': ' . $desc;
      }
    }

    // Typefaces — the heading/brand + body families the site actually renders in
    // (system-font stacks carry no brand signal, so they're dropped). Collapsed to
    // one line when heading and body share a family.
    $heading = $this->fontName('font_family_display');
    $body = $this->fontName('font_family_base');
    if ($heading !== '' && $heading === $body) {
      $lines[] = 'Typeface: ' . $heading;
    }
    else {
      if ($heading !== '') {
        $lines[] = 'Heading font: ' . $heading;
      }
      if ($body !== '') {
        $lines[] = 'Body font: ' . $body;
      }
    }

    // Corner language (card radius is the general-purpose representative).
    $corners = $this->radiusDescriptor('card_radius');
    if ($corners !== '') {
      $lines[] = 'Corners: ' . $corners;
    }

    // Border weight (hairline vs. bold neo-brutalist outlines).
    $borders = $this->borderDescriptor();
    if ($borders !== '') {
      $lines[] = 'Borders: ' . $borders;
    }

    return $lines ? implode("\n", $lines) : '';
  }

  /**
   * The effective stored value for a token: the user override if set, else the
   * registry default.
   */
  public function effectiveValue(string $name): string {
    $stored = $this->tokens();
    if (array_key_exists($name, $stored)) {
      return trim((string) $stored[$name]);
    }
    return trim((string) ($this->designTokens->get($name)['default'] ?? ''));
  }

  /**
   * The colour each background tone gives on this site, as hex, for the swatches
   * of the component forms (0667). A tone that resolves to no colour is left out.
   *
   * @return array{tone: array<string, string>, card_tone: array<string, string>}
   */
  public function toneColors(): array {
    $tokens = ['default' => 'background', 'muted' => 'muted', 'brand' => 'primary', 'inverted' => 'foreground'];
    $color = function (string $token): ?string {
      $value = $this->effectiveValue($token);
      return self::isHex($value) ? $value : $this->contrast->hexApproximation($value, $this->tokens());
    };
    return [
      'tone' => array_filter(array_map($color, $tokens)),
      'card_tone' => array_filter(array_map($color, ['default' => 'card'] + $tokens)),
    ];
  }

  /**
   * Resolve a `var(--x)` reference chain down to a concrete value where the
   * target is a known registry token; a Tier-0 Tailwind reference (`--color-*`,
   * not in the registry) is returned verbatim for the descriptors to NAME.
   *
   * Delegates to the shared {@see TokenResolver} — this used to be one of three
   * independent chain-walkers, and the divergence between them is what let an
   * unresolved swatch reference reach the agent's prompt (DECISIONS 0408). The
   * stop-at-Tier-0 shallowness is deliberate, not a gap: see
   * {@see TokenResolver::resolveInRegistry}.
   */
  private function resolveValue(string $value): string {
    return $this->resolver->resolveInRegistry($value, $this->tokens());
  }

  /**
   * A readable colour descriptor for a colour token: concrete values pass through;
   * a Tailwind palette reference like `var(--color-fuchsia-300)` becomes
   * "fuchsia 300"; anything else unresolvable yields ''.
   */
  private function colorDescriptor(string $name): string {
    $stored = $this->effectiveValue($name);
    $value = $this->resolveValue($stored);
    if ($value === '') {
      return '';
    }
    if (!str_starts_with($value, 'var(')) {
      return $value;
    }
    if (preg_match('/^var\(--color-([a-z]+)-(\d+)\)$/i', $value, $m)) {
      // Name AND value: the name is the better prompt ingredient ("fuchsia
      // 300" tells an image model more than an oklch triple), but the hex is
      // what makes it reproducible — so give both rather than choosing.
      $hex = $this->contrast->hexApproximation($stored, $this->tokens());
      return $m[1] . ' ' . $m[2] . ($hex !== NULL ? ' (' . $hex . ')' : '');
    }
    return '';
  }

  /**
   * The lead family name from a font-family token's resolved stack — the first
   * entry, dequoted (`"Inter Tight", …` → "Inter Tight"). Generic/system
   * fallbacks (`sans-serif`, `system-ui`, …) carry no brand signal and yield '',
   * so a site on the default system stack contributes no typeface line.
   */
  private function fontName(string $name): string {
    $stack = $this->resolveValue($this->effectiveValue($name));
    if ($stack === '') {
      return '';
    }
    $first = trim(trim(explode(',', $stack)[0]), "\"' \t");
    $generic = [
      'ui-sans-serif', 'ui-serif', 'ui-monospace', 'ui-rounded',
      'system-ui', 'sans-serif', 'serif', 'monospace', 'cursive', 'fantasy',
    ];
    return in_array(strtolower($first), $generic, TRUE) ? '' : $first;
  }

  /**
   * Describe the corner language from a radius token's resolved length: 0 → sharp
   * square corners; a huge pill radius → fully rounded; otherwise the length.
   */
  private function radiusDescriptor(string $name): string {
    $value = $this->resolveValue($this->effectiveValue($name));
    if ($value === '') {
      return '';
    }
    if (str_contains($value, '9999')) {
      return 'fully rounded (pill-shaped)';
    }
    if (preg_match('/^0(px|rem|em)?$/', $value)) {
      return 'sharp, square corners (no rounding)';
    }
    return 'rounded corners (' . $value . ')';
  }

  /**
   * Describe the border weight from the resolved `border_width`: none, thin
   * hairline, or bold/heavy (the neo-brutalist look).
   */
  private function borderDescriptor(): string {
    $value = $this->resolveValue($this->effectiveValue('border_width'));
    if ($value === '') {
      return '';
    }
    if (preg_match('/^([\d.]+)px$/', $value, $m)) {
      $px = (float) $m[1];
      if ($px <= 0) {
        return 'no borders';
      }
      return $px <= 1
        ? 'thin hairline borders (' . $value . ')'
        : 'bold, heavy borders (' . $value . ')';
    }
    return $value . ' borders';
  }

  /**
   * The current brand design-intent status.
   *
   * Defaults to `{stage: 'ideating', locked: false}` on a fresh site — a new
   * brand should be free to diverge. Always returns a well-formed pair (an
   * unknown stored stage falls back to the default) so callers never validate.
   *
   * @return array{stage: string, locked: bool}
   */
  public function status(): array {
    $stored = $this->configFactory->get(self::CONFIG)->get('status');
    $stage = is_array($stored) ? (string) ($stored['stage'] ?? '') : '';
    return [
      'stage' => in_array($stage, self::STAGES, TRUE) ? $stage : self::STAGE_IDEATING,
      'locked' => is_array($stored) && !empty($stored['locked']),
    ];
  }

  /**
   * Persist the brand design-intent status IMMEDIATELY (not via the token
   * draft→Publish cycle) — status is a MODE, so the saved config is its single
   * source of truth the moment it changes. An unknown stage is coerced to the
   * default rather than rejected.
   *
   * @return array{stage: string, locked: bool}
   *   The status as persisted.
   */
  public function setStatus(string $stage, bool $locked): array {
    $stage = in_array($stage, self::STAGES, TRUE) ? $stage : self::STAGE_IDEATING;
    $this->locked->change(self::CONFIG, static fn (Config $config) => $config->set('status', ['stage' => $stage, 'locked' => $locked])->save());
    return ['stage' => $stage, 'locked' => $locked];
  }

  /**
   * The operator's OWN chosen web-font families to DYNAMICALLY load, e.g.
   * ['Inter', 'Playfair Display'].
   *
   * Empty by default: the out-of-box default typefaces (Fraunces + Schibsted
   * Grotesk) are BUNDLED and self-hosted via the always-on aincient_pages/
   * brand-fonts library, so nothing needs dynamic loading on a fresh site (and
   * so no Google request is made and no consent banner shows). This list only
   * fills once the operator picks/adds fonts in the brand studio — those layer
   * on top, bundled or downloaded ({@see fontHrefs}). Names are strictly
   * validated and user input never becomes a raw URL, so this can't be an
   * injection vector.
   *
   * @return string[]
   */
  public function fontFamilies(): array {
    $list = $this->configFactory->get(self::CONFIG)->get('font_families');
    if (!is_array($list) || !$list) {
      return [];
    }
    return array_values(array_filter($list, [self::class, 'isFontName']));
  }

  /**
   * Every font the brand asks for: the web-font list plus the fonts its tokens
   * name. The two are stored apart and can disagree; a font named in either is
   * loaded.
   *
   * @param array<string, mixed>|null $brand
   *   The brand config data; the saved brand when left out.
   *
   * @return list<string>
   *   Family names.
   */
  public function wantedFamilies(?array $brand = NULL): array {
    $tokens = $brand === NULL ? $this->tokens() : (array) ($brand['tokens'] ?? []);
    $listed = $brand === NULL ? $this->fontFamilies() : array_filter((array) ($brand['font_families'] ?? []), [self::class, 'isFontName']);
    $named = array_filter(array_map(fn (string $token): string => $this->webFont($tokens[$token] ?? ''), self::FONT_TOKENS));
    return array_values(array_unique(array_map('trim', [...$listed, ...$named])));
  }

  /**
   * The stylesheets both public render paths link for the brand's fonts.
   *
   * All from this site (DECISIONS 0663): bundled or downloaded. A font that is
   * not here yet has no link, and the page shows its stand-in or its fallback.
   *
   * @return list<string>
   *   Stylesheet URLs.
   */
  public function fontHrefs(): array {
    $shown = array_filter(array_map(fn (string $value): string => $this->webFont($value), $this->shownFontTokens()));
    return array_values(array_unique($this->fontVendor->hrefs([...$this->fontFamilies(), ...array_values($shown)])));
  }

  /**
   * Where each of the brand's fonts stands.
   *
   * @return list<array{name: string, state: string, reason: string}>
   */
  public function fontStatus(): array {
    return array_map($this->fontVendor->status(...), $this->wantedFamilies());
  }

  /**
   * Downloads the fonts the saved brand asks for and the site does not have.
   *
   * Makes outbound requests: on a brand save, a retry, an update or cron only.
   *
   * @param array<string, mixed>|null $before
   *   The brand as it was before a save. A font that does not arrive then
   *   leaves the font it replaces on the site until a later try succeeds.
   *   Only the fonts new in this save are tried whatever happened before.
   * @param int $wait
   *   Skip a font whose last try failed less than this many seconds ago.
   */
  public function fetchFonts(?array $before = NULL, int $wait = 0): void {
    // First, so the old font shows while the download runs, and stays when it is
    // cut off or another save comes in between.
    $this->recordStandins($before);

    $wanted = $this->wantedFamilies();
    $result = $before === NULL
      ? $this->fontVendor->ensure($wanted, $wait)
      : $this->fontVendor->ensure($wanted, self::FONT_WAIT, array_values(array_diff($wanted, $this->wantedFamilies($before))));
    if ($result['downloaded']) {
      // A page rendered while the download ran lacks the font.
      $this->refreshPages();
    }
  }

  /**
   * Notes what each font token shows while its own font is not on this site.
   *
   * The value it had before the save, when the site can show that one;
   * otherwise the stand-in it has already.
   */
  private function recordStandins(?array $before): void {
    $tokens = $this->tokens();
    $old = (array) $this->state->get(self::STANDINS, []);
    $standins = [];
    foreach (self::FONT_TOKENS as $token) {
      $family = $this->webFont($tokens[$token] ?? '');
      if ($family === '' || $this->fontVendor->has($family)) {
        continue;
      }
      $previous = (string) ($before['tokens'][$token] ?? '');
      $previousFamily = $this->webFont($previous);
      if ($before !== NULL && ($previousFamily === '' || $this->fontVendor->has($previousFamily))) {
        $standins[$token] = $previous;
      }
      elseif (array_key_exists($token, $old)) {
        $standins[$token] = $old[$token];
      }
    }
    if ($standins !== $old) {
      $this->state->set(self::STANDINS, $standins);
      $this->refreshPages();
    }
  }

  /**
   * Has every page that shows the brand rendered again.
   *
   * The brand save cleared this tag already, and core skips a tag cleared twice
   * in one request unless its checksum was read in between.
   */
  private function refreshPages(): void {
    $tag = 'config:' . self::CONFIG;
    $this->cacheTagsChecksum->getCurrentChecksum([$tag]);
    $this->cacheTags->invalidateTags([$tag]);
  }

  /**
   * The stored font tokens as the site shows them now.
   *
   * A font that is not here gives way to its stand-in, and a font stored
   * without a fallback ('Cormorant Garamond') gets the one from its record.
   *
   * @return array<string, string>
   *   Token => value. A stand-in of '' means the shipped default, so the token
   *   is left out.
   */
  private function shownFontTokens(): array {
    $stored = $this->tokens();
    $standins = NULL;
    $shown = [];
    foreach (self::FONT_TOKENS as $token) {
      $value = trim((string) ($stored[$token] ?? ''));
      if ($value === '') {
        continue;
      }
      $family = $this->webFont($value);
      if ($family !== '' && !$this->fontVendor->has($family)) {
        $standins ??= (array) $this->state->get(self::STANDINS, []);
        $value = (string) ($standins[$token] ?? $value);
        if ($value === '') {
          continue;
        }
        $family = $this->webFont($value);
      }
      $record = $this->fonts->find($family);
      $generic = preg_match('/(?:^|,)\s*(?:ui-)?(?:serif|sans-serif|monospace|cursive|fantasy|system-ui)\s*(?:,|$)/i', $value);
      $shown[$token] = $record && !$generic ? $value . ', ' . $record->fallback() : $value;
    }
    return $shown;
  }

  /**
   * The downloadable font a font-family value leads with.
   *
   * A name the catalogue does not know (new at Google, or misspelled) counts
   * too, so it is asked for and reported. '' for a font of the visitor's device.
   */
  private function webFont(mixed $value): string {
    $first = trim(explode(',', (string) $value)[0], "\"' \t");
    $known = $this->fonts->find($first)?->name;
    if ($known !== NULL) {
      return $known;
    }
    // Wider than isFontName(): “Satoshi-Variable” can't be at Google, and the
    // downloader says so without asking.
    return preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} ._'+-]{0,49}$/u", $first)
      && !str_starts_with(strtolower($first), 'ui-')
      && !preg_match(self::DEVICE_FAMILIES, $first)
      && !in_array(strtolower($first), self::DEVICE_FONTS, TRUE) ? $first : '';
  }

  /**
   * The `:root { --token: value; … }` override for the current brand (or '').
   *
   * Emits every stored override that still validates against the registry — any
   * token, any tier, any CSS value type. Each value is re-validated here so the
   * inline <style> can never carry an unsafe string (defense in depth).
   *
   * Font values come out as shown now ({@see shownFontTokens}). A heading font
   * that is drawn tight already (Anton) is not tightened further, unless the
   * brand sets that spacing itself.
   */
  public function cssVariables(): string {
    $fonts = $this->shownFontTokens();
    $stored = $fonts + array_diff_key($this->tokens(), array_flip(self::FONT_TOKENS));
    $heading = $this->fonts->find($this->webFont($fonts['font_display'] ?? '') ?: $this->webFont($fonts['font_family_display'] ?? ''));
    if ($heading?->loose) {
      $stored += ['tracking_tight' => '0em'];
    }
    $decl = [];
    foreach ($this->designTokens->all() as $name => $def) {
      // Derived tokens (e.g. the synthesised shadow rungs) are emitted only to the
      // base CSS as calc() over the axis vars — never as an override.
      if (!empty($def['derived'])) {
        continue;
      }
      if (!array_key_exists($name, $stored)) {
        continue;
      }
      $value = (string) $stored[$name];
      if ($this->designTokens->validate($name, $value)) {
        $decl[] = '--' . $def['css_var'] . ':' . $this->designTokens->normalize($name, $value);
      }
    }
    return $decl ? ':root{' . implode(';', $decl) . '}' : '';
  }

  /**
   * Merge + persist Foundations changes. Token values are validated per type
   * against the registry (DesignTokens); web fonts are set only when provided.
   * Returns a human-readable list of what changed.
   *
   * @return string[]
   */
  public function update(array $tokens = [], ?array $fonts = NULL): array {
    return $this->locked->change(self::CONFIG, function (Config $config) use ($tokens, $fonts): array {
      $applied = [];

      $current = $config->get('tokens') ?: [];
      foreach ($tokens as $key => $value) {
        // Preserve the value verbatim (oklch/var/rem must survive); only known,
        // valid tokens are stored.
        if (is_string($value) && $this->designTokens->validate($key, trim($value))) {
          $current[$key] = $this->designTokens->normalize($key, $value);
          $applied[] = $key . ' → ' . $current[$key];
        }
      }
      $config->set('tokens', $current);

      if ($fonts !== NULL) {
        $valid = array_values(array_filter(array_map('trim', $fonts), [self::class, 'isFontName']));
        $config->set('font_families', $valid);
        $applied[] = 'web fonts';
      }

      $config->save();
      return $applied;
    });
  }

  /**
   * Set tokens as they are given, '' for the shipped value, in one save. The
   * web fonts to load follow from the font tokens.
   *
   * @param array<string, string> $tokens
   *   Token => value, checked by the caller.
   */
  public function replace(array $tokens): void {
    if ($tokens === []) {
      return;
    }
    $this->locked->change(self::CONFIG, function (Config $config) use ($tokens): void {
      $all = array_filter($tokens + ($config->get('tokens') ?: []), static fn (mixed $value): bool => $value !== '');
      $config->set('tokens', $all);
      if (array_intersect(self::FONT_TOKENS, array_keys($tokens)) !== []) {
        $config->set('font_families', array_values(array_filter($this->wantedFamilies(['tokens' => $all]), [self::class, 'isFontName'])));
      }
      $config->save();
    });
  }

  public static function isHex(mixed $value): bool {
    return is_string($value) && (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $value);
  }

  /** A safe Google-Font family name (letters/digits/spaces only). */
  public static function isFontName(mixed $value): bool {
    return is_string($value) && (bool) preg_match('/^[A-Za-z0-9 ]{1,50}$/', trim($value));
  }

}
