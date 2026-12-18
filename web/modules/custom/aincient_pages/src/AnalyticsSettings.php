<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;

/**
 * Bring-your-own analytics (DECISIONS 0550).
 *
 * The owner connects the provider they already use — Umami, Plausible, Matomo,
 * Google Analytics (0587), PostHog (0588), or a Custom one given as ONE https script URL plus named `data-*` attributes —
 * and Atelier renders a single tag for it on public pages. Never inline code,
 * never a free script box: every value is validated here and every attribute is
 * escaped where it is written out. Set only in the owner's settings form; there
 * is no assistant capability for it (0368).
 *
 * The tag joins the consent model's Analytics category: it ships as an inert
 * `<script type="text/plain" data-consent="analytics">` that consent.js turns
 * live once the visitor accepts. For a cookieless provider (Umami, Plausible,
 * Custom) the owner may waive the gate — their legal call, off by default —
 * and the tag then renders as a plain script that brings up no banner.
 *
 * Config `aincient_pages.analytics` is config-ignored: owner data that a
 * converge `cim` must not reset.
 */
final class AnalyticsSettings {

  public const CONFIG = 'aincient_pages.analytics';

  public const NONE = 'none';

  /**
   * Provider id → label, in the form's order.
   */
  public const PROVIDERS = [
    'umami' => 'Umami',
    'plausible' => 'Plausible',
    'matomo' => 'Matomo',
    'google' => 'Google Analytics',
    'posthog' => 'PostHog',
    'custom' => 'Custom',
  ];

  /**
   * Providers whose tag may run without consent (cookieless by default).
   *
   * Matomo sets cookies unless configured otherwise, and Google Analytics and
   * PostHog set cookies by default, so none of them is offered a waiver.
   */
  public const WAIVABLE = ['umami', 'plausible', 'custom'];

  public const PLAUSIBLE_DEFAULT_SCRIPT = 'https://plausible.io/js/script.js';

  /**
   * Most named attributes a Custom provider may carry.
   */
  public const CUSTOM_MAX_ATTRIBUTES = 8;

  /**
   * The module-relative path of our own Matomo loader (no inline JS).
   */
  public const MATOMO_LOADER = 'js/matomo-loader.js';

  /**
   * The module-relative path of our own Google Analytics (gtag.js) loader.
   */
  public const GOOGLE_LOADER = 'js/ga-loader.js';

  /**
   * The module-relative path of our own PostHog loader.
   */
  public const POSTHOG_LOADER = 'js/posthog-loader.js';

  public const POSTHOG_DEFAULT_HOST = 'https://eu.i.posthog.com';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ModuleExtensionList $moduleList,
  ) {}

  /**
   * The saved settings, normalised: every key present, unknown provider = none.
   *
   * @return array{provider: string, waive_consent: bool, umami: array{script_url: string, website_id: string}, plausible: array{domain: string, script_url: string}, matomo: array{url: string, site_id: string}, google: array{measurement_id: string}, posthog: array{api_key: string, host: string}, custom: array{script_url: string, attributes: list<array{name: string, value: string}>}}
   */
  public function get(): array {
    return self::normalise($this->configFactory->get(self::CONFIG)->getRawData());
  }

  /**
   * The connected provider id, or 'none'.
   */
  public function provider(): string {
    return $this->get()['provider'];
  }

  /**
   * The connected provider's label, or NULL when none is connected.
   */
  public function providerLabel(): ?string {
    return self::PROVIDERS[$this->provider()] ?? NULL;
  }

  /**
   * Whether the owner waived the consent gate (only ever TRUE for a waivable provider).
   */
  public function waived(): bool {
    $settings = $this->get();
    return $settings['waive_consent'] && in_array($settings['provider'], self::WAIVABLE, TRUE);
  }

  /**
   * Whether a provider is connected AND gated: the Analytics category is live.
   */
  public function needsConsent(): bool {
    return $this->provider() !== self::NONE && !$this->waived();
  }

  /**
   * Validate submitted settings.
   *
   * Only the chosen provider's fields are checked and kept; the others are
   * cleared, so a stale value can't come back by switching provider.
   *
   * @param array<string, mixed> $input
   *
   * @return array{settings: array<string, mixed>, errors: array<string, string>}
   *   Field path (e.g. "umami.website_id") → message. Empty errors = valid.
   */
  public static function validate(array $input): array {
    $settings = self::normalise($input);
    $provider = is_string($input['provider'] ?? NULL) ? $input['provider'] : '';
    $errors = [];
    if ($provider !== self::NONE && !isset(self::PROVIDERS[$provider])) {
      $errors['provider'] = 'Choose one of the listed providers.';
      return ['settings' => $settings, 'errors' => $errors];
    }

    $clean = self::normalise(['provider' => $provider]);
    switch ($provider) {
      case 'umami':
        $clean['umami'] = $settings['umami'];
        self::checkHttps($clean['umami']['script_url'], 'umami.script_url', $errors);
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $clean['umami']['website_id'])) {
          $errors['umami.website_id'] = 'The website ID is a UUID, like 4f8e2c1a-1b2c-4d3e-8f90-123456789abc.';
        }
        break;

      case 'plausible':
        $clean['plausible'] = $settings['plausible'];
        if ($clean['plausible']['script_url'] === '') {
          $clean['plausible']['script_url'] = self::PLAUSIBLE_DEFAULT_SCRIPT;
        }
        self::checkHttps($clean['plausible']['script_url'], 'plausible.script_url', $errors);
        // Plausible accepts a comma-separated list of domains (roll-ups).
        foreach (explode(',', $clean['plausible']['domain']) as $domain) {
          if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', trim($domain))) {
            $errors['plausible.domain'] = 'Enter the domain as Plausible knows it, like example.com (no https://).';
            break;
          }
        }
        break;

      case 'matomo':
        $clean['matomo'] = $settings['matomo'];
        self::checkHttps($clean['matomo']['url'], 'matomo.url', $errors);
        if (!preg_match('/^[1-9][0-9]{0,9}$/', $clean['matomo']['site_id'])) {
          $errors['matomo.site_id'] = 'The site ID is a whole number, like 1.';
        }
        break;

      case 'google':
        $clean['google'] = $settings['google'];
        $clean['google']['measurement_id'] = strtoupper($clean['google']['measurement_id']);
        if (!preg_match('/^G-[A-Z0-9]{4,16}$/', $clean['google']['measurement_id'])) {
          $errors['google.measurement_id'] = 'The Measurement ID starts with G-, like G-AB12CD34EF.';
        }
        break;

      case 'posthog':
        $clean['posthog'] = $settings['posthog'];
        if ($clean['posthog']['host'] === '') {
          $clean['posthog']['host'] = self::POSTHOG_DEFAULT_HOST;
        }
        $clean['posthog']['host'] = rtrim($clean['posthog']['host'], '/');
        self::checkHttps($clean['posthog']['host'], 'posthog.host', $errors);
        if (!preg_match('/^phc_[A-Za-z0-9]{20,64}$/', $clean['posthog']['api_key'])) {
          $errors['posthog.api_key'] = 'The project API key starts with phc_, from your PostHog project settings.';
        }
        break;

      case 'custom':
        $clean['custom'] = $settings['custom'];
        self::checkHttps($clean['custom']['script_url'], 'custom.script_url', $errors);
        if (count($clean['custom']['attributes']) > self::CUSTOM_MAX_ATTRIBUTES) {
          $errors['custom.attributes'] = sprintf('At most %d attributes.', self::CUSTOM_MAX_ATTRIBUTES);
        }
        $seen = [];
        foreach ($clean['custom']['attributes'] as $i => $attribute) {
          if (!preg_match('/^data-[a-z0-9-]+$/', $attribute['name'])) {
            $errors["custom.attributes.$i.name"] = 'An attribute name starts with data- and uses only a–z, 0–9 and hyphens.';
          }
          elseif (in_array($attribute['name'], ['data-consent', 'data-src'], TRUE)) {
            $errors["custom.attributes.$i.name"] = sprintf('%s is reserved for the consent banner.', $attribute['name']);
          }
          elseif (isset($seen[$attribute['name']])) {
            $errors["custom.attributes.$i.name"] = 'Each attribute name only once.';
          }
          $seen[$attribute['name']] = TRUE;
          if (preg_match('/[<>\x00-\x1F\x7F]/', $attribute['value'])) {
            $errors["custom.attributes.$i.value"] = 'A value is plain text: no < or > and no line breaks.';
          }
          elseif (mb_strlen($attribute['value']) > 500) {
            $errors["custom.attributes.$i.value"] = 'A value is at most 500 characters.';
          }
        }
        break;
    }
    $clean['waive_consent'] = $settings['waive_consent'] && in_array($provider, self::WAIVABLE, TRUE);
    return ['settings' => $clean, 'errors' => $errors];
  }

  /**
   * Save already-validated settings.
   *
   * @param array<string, mixed> $settings
   *   The `settings` half of {@see validate()} with no errors.
   */
  public function save(array $settings): void {
    $this->configFactory->getEditable(self::CONFIG)
      ->setData(self::normalise($settings))
      ->save();
  }

  /**
   * The attributes of the one analytics <script> a public page carries.
   *
   * Values are RAW: the caller escapes them (the page shell with
   * htmlspecialchars, the themed path through Drupal's attribute rendering).
   * Gated → `type="text/plain" data-consent="analytics"` with the address in
   * `data-src` (no `src` at all), which consent.js activates; waived → a plain
   * deferred script with `src`.
   *
   * @return array<string, string>|null
   *   NULL when no provider is connected.
   */
  public function scriptAttributes(): ?array {
    $settings = $this->get();
    $attributes = match ($settings['provider']) {
      'umami' => [
        'src' => $settings['umami']['script_url'],
        'data-website-id' => $settings['umami']['website_id'],
      ],
      'plausible' => [
        'src' => $settings['plausible']['script_url'] ?: self::PLAUSIBLE_DEFAULT_SCRIPT,
        'data-domain' => $settings['plausible']['domain'],
      ],
      'matomo' => [
        'src' => base_path() . $this->moduleList->getPath('aincient_pages') . '/' . self::MATOMO_LOADER,
        'data-matomo-url' => $settings['matomo']['url'],
        'data-site-id' => $settings['matomo']['site_id'],
      ],
      'google' => [
        'src' => base_path() . $this->moduleList->getPath('aincient_pages') . '/' . self::GOOGLE_LOADER,
        'data-measurement-id' => $settings['google']['measurement_id'],
      ],
      'posthog' => [
        'src' => base_path() . $this->moduleList->getPath('aincient_pages') . '/' . self::POSTHOG_LOADER,
        'data-api-key' => $settings['posthog']['api_key'],
        'data-api-host' => $settings['posthog']['host'] ?: self::POSTHOG_DEFAULT_HOST,
      ],
      'custom' => ['src' => $settings['custom']['script_url']]
        + array_column($settings['custom']['attributes'], 'value', 'name'),
      default => NULL,
    };
    if ($attributes === NULL || $attributes['src'] === '' || $attributes['src'] === '/') {
      return NULL;
    }
    // A saved value that no longer validates (hand-edited config) renders
    // nothing rather than something we never checked.
    if (self::validate($settings)['errors'] !== []) {
      return NULL;
    }
    if ($this->waived()) {
      return $attributes + ['defer' => 'defer'];
    }
    // Gated: the address rides in data-src, never src, so no browser can
    // fetch it (and send the visitor's IP to the provider) before consent,
    // whatever it does with a type="text/plain" script. consent.js moves it
    // to src once the visitor accepts Analytics — the fonts' data-href rule.
    $src = $attributes['src'];
    unset($attributes['src']);
    return ['type' => 'text/plain', 'data-consent' => 'analytics', 'data-src' => $src] + $attributes;
  }

  /**
   * The analytics tag as HTML for the hand-written page shell ('' when none).
   */
  public function tagHtml(): string {
    $attributes = $this->scriptAttributes();
    if ($attributes === NULL) {
      return '';
    }
    $html = '<script';
    foreach ($attributes as $name => $value) {
      $html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
    }
    return $html . '></script>';
  }

  /**
   * @param array<string, string> $errors
   */
  private static function checkHttps(string $url, string $field, array &$errors): void {
    $parts = parse_url($url);
    if ($url === '' || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
      || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\s<>"\'`\x00-\x1F\x7F]/', $url)) {
      $errors[$field] = 'Enter a full https:// address.';
    }
  }

  /**
   * Every key present with the right type; values trimmed.
   *
   * @param mixed $raw
   *
   * @return array{provider: string, waive_consent: bool, umami: array{script_url: string, website_id: string}, plausible: array{domain: string, script_url: string}, matomo: array{url: string, site_id: string}, google: array{measurement_id: string}, posthog: array{api_key: string, host: string}, custom: array{script_url: string, attributes: list<array{name: string, value: string}>}}
   */
  private static function normalise(mixed $raw): array {
    $raw = is_array($raw) ? $raw : [];
    $str = static function (mixed $group, string $key) use ($raw): string {
      $value = is_array($raw[$group] ?? NULL) ? ($raw[$group][$key] ?? '') : '';
      return is_scalar($value) ? trim((string) $value) : '';
    };
    $provider = is_string($raw['provider'] ?? NULL) && isset(self::PROVIDERS[$raw['provider']]) ? $raw['provider'] : self::NONE;
    $attributes = [];
    foreach ((is_array($raw['custom']['attributes'] ?? NULL) ? $raw['custom']['attributes'] : []) as $attribute) {
      if (!is_array($attribute)) {
        continue;
      }
      $name = is_scalar($attribute['name'] ?? NULL) ? strtolower(trim((string) $attribute['name'])) : '';
      $value = is_scalar($attribute['value'] ?? NULL) ? trim((string) $attribute['value']) : '';
      if ($name === '' && $value === '') {
        continue;
      }
      $attributes[] = ['name' => $name, 'value' => $value];
    }
    return [
      'provider' => $provider,
      'waive_consent' => !empty($raw['waive_consent']),
      'umami' => ['script_url' => $str('umami', 'script_url'), 'website_id' => $str('umami', 'website_id')],
      'plausible' => ['domain' => $str('plausible', 'domain'), 'script_url' => $str('plausible', 'script_url')],
      'matomo' => ['url' => $str('matomo', 'url'), 'site_id' => $str('matomo', 'site_id')],
      'google' => ['measurement_id' => $str('google', 'measurement_id')],
      'posthog' => ['api_key' => $str('posthog', 'api_key'), 'host' => $str('posthog', 'host')],
      'custom' => ['script_url' => $str('custom', 'script_url'), 'attributes' => $attributes],
    ];
  }

}
