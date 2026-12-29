<?php

declare(strict_types=1);

namespace Drupal\aincient_export;

use Drupal\aincient_pages\SiteChrome;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Orchestrates one static export: inventory → render → package.
 *
 * Not final so SnapshotStore can be unit-tested with a test double.
 *
 * Static HTML is the first adapter over the site's structured inventory
 * (DECISIONS 0181); this class owns the pipeline order so later adapters can
 * reuse the inventory/derivative steps and swap the serialization.
 */
class Exporter {

  /**
   * Marker file proving a directory was produced by this exporter.
   *
   * The output directory is wiped on every run; the marker is the guard
   * against pointing --out at a directory we did not create.
   */
  public const MARKER = '.aincient-export.json';

  public function __construct(
    private readonly PathInventory $pathInventory,
    private readonly StaticRenderer $renderer,
    private readonly LinkChecker $linkChecker,
    private readonly Packager $packager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ?SiteChrome $chrome = NULL,
  ) {}

  /**
   * Runs a full export.
   *
   * @throws \RuntimeException
   *   When the output directory is unsafe to clear or cannot be created, or a
   *   file did not fit on the disk; then what this export wrote is removed.
   */
  public function export(ExportOptions $options, ?callable $progress = NULL): ExportResult {
    $out = rtrim($options->outDir, '/');
    $this->prepareOutputDirectory($out);
    try {
      return $this->writeSite($options, $out, $progress ?? static function (string $message): void {});
    }
    catch (NotWrittenException $e) {
      // The directory was empty when this began. Left as it is, it would take
      // the space that is missing, and the next export would refuse to clear it.
      // With its marker the site is complete, and only the zip did not fit.
      if (!is_file($out . '/' . self::MARKER)) {
        $this->deleteContents($out);
      }
      throw $e;
    }
  }

  private function writeSite(ExportOptions $options, string $out, callable $notify): ExportResult {
    $result = new ExportResult($options->outDir);

    // A base URL with a path (a GitHub Pages project site, atelier-cms#56)
    // can't be rendered at that path: render against its origin and prefix
    // what is written instead. $render is what every request and URL
    // comparison below uses; $basePath rewrites the written output.
    $basePath = BasePath::fromBaseUrl($options->baseUrl);
    $render = $basePath->hasPrefix() ? $basePath->origin : $options->baseUrl;

    $notify('Rendering pages …');
    $exported_assets = [];
    $redirects = [];
    foreach ($this->pathInventory->collect() as $path) {
      $outcome = $this->renderer->renderPath($path, $render);
      // Good enough for one visitor, not for a copy that stays.
      if ($this->chrome?->tookMenuMissing()) {
        $result->failures[$path] = 'A menu could not be read, so the page came without it.';
        continue;
      }
      if ($outcome->error !== NULL) {
        $result->failures[$path] = $outcome->error;
        continue;
      }
      if ($outcome->redirectTarget !== NULL) {
        $redirects[$path] = ['target' => $outcome->redirectTarget, 'status' => $outcome->status];
        continue;
      }
      if ($outcome->status !== 200 || $outcome->content === NULL) {
        $result->skipped[$path] = $outcome->status;
        continue;
      }
      $destination = PathUtil::destination($path);
      if ($this->noPlace($out, $destination)) {
        $result->failures[$path] = 'In a static copy this address would have to be a file and a folder at once, because another page has an address below or above it.';
        continue;
      }
      $this->write($out . '/' . $destination, $outcome->isHtml() ? $basePath->html($outcome->content) : $outcome->content);
      $result->pages[$path] = $destination;
      if ($outcome->isHtml()) {
        // Assets are found in the page as rendered (site-root addresses).
        foreach (AssetExtractor::fromHtml($outcome->content) as $url) {
          if (($asset = $this->toLocalPath($url, $render)) !== NULL) {
            $this->exportAsset($asset, $options, $out, $exported_assets, $result, $basePath, $render);
          }
        }
      }
    }

    // No page at all is never a successful export: the base URL can't be
    // served (atelier-cms#56 reported "[OK] 0 pages") or nothing is published.
    if ($result->pages === []) {
      $result->failures['/'] ??= sprintf('No page could be exported from %s: every page returned %s. Check the base URL; a site in a sub-folder is exported with the full address, e.g. https://you.github.io/your-repo.', $options->baseUrl, $result->skipped ? 'an error (' . implode(', ', array_unique($result->skipped)) . ')' : 'nothing');
    }

    $notify('Writing 404, robots.txt, redirects, sitemap …');
    $this->exportNotFoundPage($options, $out, $exported_assets, $result, $basePath, $render);
    $this->copyRobotsTxt($out);
    $this->writeRedirects($out, $redirects, $result->pages, $options, $basePath, $render);
    $this->writeSitemap($out, $options->baseUrl, array_keys($result->pages));

    if ($options->runLinkCheck) {
      $notify('Checking links …');
      $result->brokenLinks = $this->linkChecker->check($out, $options->baseUrl, $options->checkIgnore);
    }

    Files::replace($out . '/' . self::MARKER, json_encode([
      'generator' => 'aincient_export',
      'pages' => count($result->pages),
      'assets' => $result->assetsCopied,
    ] + $options->markerExtra, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    if ($options->zipPath !== NULL) {
      $notify('Packaging zip …');
      $result->zipFiles = $this->packager->package($out, $options->zipPath, $options->includeConfig, $options->includeUsers);
      $result->zipPath = $options->zipPath;
    }

    return $result;
  }

  /**
   * Exports one asset: disk copy when possible, kernel replay otherwise.
   *
   * The kernel fallback covers route-generated assets that exist only after
   * a request — lazy CSS/JS aggregates and, above all, image-style
   * derivatives: Rift links `files/styles/<WxH>-webp-<q>/…` composites that
   * its download controller generates on first request, so replaying the URL
   * IS the generation step. Nothing is pre-warmed (a warmer that iterated every
   * image style wrote 240 MB of plain-style PNGs no page referenced); a
   * derivative the toolkit cannot build comes back non-200 and is recorded in
   * `$result->missingAssets` so the export fails loudly.
   *
   * @param array<string, bool> $exported
   *   Seen-set of asset paths, shared across the run.
   */
  private function exportAsset(string $path, ExportOptions $options, string $out, array &$exported, ExportResult $result, BasePath $basePath, string $render): void {
    // The query string matters for rendering (lazy CSS/JS aggregates are
    // generated from their query args) but not for identity or destination.
    $bare = urldecode(preg_replace(['/\?.*/', '/#.*/'], '', $path));
    if (isset($exported[$bare]) || $bare === '/' || $bare === '') {
      return;
    }
    $exported[$bare] = TRUE;

    $destination = $out . '/' . PathUtil::destination($bare);
    $source = DRUPAL_ROOT . $bare;
    $css_content = NULL;

    if (is_file($source)) {
      $this->ensureDirectory(dirname($destination));
      Files::copy($source, $destination);
      $result->assetsCopied++;
      if (str_ends_with(strtolower($bare), '.css')) {
        $css_content = (string) file_get_contents($source);
      }
    }
    else {
      $outcome = $this->renderer->renderPath($path, $render);
      if ($outcome->status !== 200) {
        // Referenced by a page but not servable: a derivative that failed to
        // build, an aggregate that vanished. The link checker only walks
        // a[href], so this is the one place it gets reported.
        $result->missingAssets[$bare] = $outcome->status;
        return;
      }
      if ($outcome->file !== NULL) {
        $this->ensureDirectory(dirname($destination));
        Files::copy($outcome->file, $destination);
      }
      else {
        $this->write($destination, (string) $outcome->content);
      }
      $result->assetsCopied++;
      if ($outcome->isCss()) {
        $css_content = $outcome->content;
      }
      elseif ($outcome->file !== NULL && str_ends_with(strtolower($bare), '.css')) {
        $css_content = (string) file_get_contents($outcome->file);
      }
    }

    // A font travels with its licence (DECISIONS 0663): <slug>.<n>.woff2 has it
    // in licenses/<slug>.txt beside it or one directory up.
    if (str_ends_with(strtolower($bare), '.woff2')) {
      $licence = 'licenses/' . strtok(basename($bare), '.') . '.txt';
      foreach ([dirname($bare), dirname($bare, 2)] as $directory) {
        if (is_file(DRUPAL_ROOT . "$directory/$licence")) {
          $this->exportAsset("$directory/$licence", $options, $out, $exported, $result, $basePath, $render);
          break;
        }
      }
    }

    // CSS pulls in fonts/images/@imports of its own; resolve relative refs
    // against the stylesheet location and recurse (seen-set bounds it).
    if ($css_content !== NULL) {
      if ($basePath->hasPrefix()) {
        $this->write($destination, $basePath->css($css_content));
      }
      foreach (AssetExtractor::fromCss($css_content) as $url) {
        $nested = $this->toLocalPath($url, $render);
        if ($nested === NULL && !preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) && !str_starts_with($url, '//')) {
          $nested = PathUtil::normalize(dirname($bare) . '/' . preg_replace(['/\?.*/', '/#.*/'], '', $url));
        }
        if ($nested !== NULL) {
          $this->exportAsset($nested, $options, $out, $exported, $result, $basePath, $render);
        }
      }
    }
  }

  /**
   * Renders a guaranteed-missing path and saves the themed 404 page.
   */
  private function exportNotFoundPage(ExportOptions $options, string $out, array &$exported, ExportResult $result, BasePath $basePath, string $render): void {
    $outcome = $this->renderer->renderPath('/aincient-export/404-probe', $render);
    if ($this->chrome?->tookMenuMissing()) {
      $result->failures['/404.html'] = 'A menu could not be read, so the page came without it.';
      return;
    }
    if ($outcome->status === 404 && $outcome->content !== NULL) {
      $this->write($out . '/404.html', $basePath->html($outcome->content));
      foreach (AssetExtractor::fromHtml($outcome->content) as $url) {
        if (($asset = $this->toLocalPath($url, $render)) !== NULL) {
          $this->exportAsset($asset, $options, $out, $exported, $result, $basePath, $render);
        }
      }
    }
  }

  private function copyRobotsTxt(string $out): void {
    if (is_file(DRUPAL_ROOT . '/robots.txt')) {
      Files::copy(DRUPAL_ROOT . '/robots.txt', $out . '/robots.txt');
    }
  }

  /**
   * Writes redirect entities + render-time redirects in every host's format
   * ({@see RedirectFiles}; DECISIONS 0556, C-08).
   *
   * A redirect entity's source carries no language prefix; its language does.
   * The old address a visitor has is the prefixed one, so it is added here.
   */
  private function writeRedirects(string $out, array $renderRedirects, array $pages, ExportOptions $options, BasePath $basePath, string $render): void {
    $entries = [];
    if ($this->moduleHandler->moduleExists('redirect')) {
      $prefixes = (array) (\Drupal::config('language.negotiation')->get('url.prefixes') ?? []);
      /** @var \Drupal\redirect\Entity\Redirect $redirect */
      foreach ($this->entityTypeManager->getStorage('redirect')->loadMultiple() as $redirect) {
        if ($redirect->hasField('status') && !$redirect->get('status')->isEmpty() && !$redirect->get('status')->value) {
          continue;
        }
        $langcode = (string) $redirect->language()->getId();
        $prefix = ($prefixes[$langcode] ?? '') !== '' ? '/' . $prefixes[$langcode] : '';
        try {
          $target = $redirect->getRedirectUrl()->toString();
        }
        catch (\Throwable) {
          continue;
        }
        $entries[] = [
          'source' => $prefix . '/' . ltrim($redirect->getSourcePathWithQuery(), '/'),
          'target' => $basePath->path($this->localTarget($target, $render)),
          'status' => (int) $redirect->getStatusCode(),
        ];
      }
    }
    foreach ($renderRedirects as $path => $redirect) {
      $entries[] = ['source' => $path, 'target' => $basePath->path($this->localTarget((string) $redirect['target'], $render)), 'status' => (int) $redirect['status']];
    }
    // Targets now carry any sub-path prefix; refresh pages build their
    // absolute canonical from the origin so it isn't prefixed twice.
    RedirectFiles::write($entries, $pages, $render, $options->snapshot, function (string $file, string $content) use ($out): void {
      // The rule files have the redirect too; only its own page has no place.
      if (!$this->noPlace($out, $file)) {
        $this->write($out . '/' . $file, $content);
      }
    });
  }

  /** An absolute URL on the exported site becomes root-relative. */
  private function localTarget(string $target, string $baseUrl): string {
    $base = rtrim($baseUrl, '/');
    return $base !== '' && str_starts_with($target, $base . '/') ? substr($target, strlen($base)) : $target;
  }

  private function writeSitemap(string $out, string $baseUrl, array $paths): void {
    $base = rtrim($baseUrl, '/');
    $entries = array_map(
      static fn (string $path): string => '  <url><loc>' . htmlspecialchars($base . $path, ENT_XML1) . '</loc></url>',
      $paths,
    );
    $this->write($out . '/sitemap.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n" . implode("\n", $entries) . "\n</urlset>\n");
  }

  /**
   * Normalizes an asset URL to a local absolute path, or NULL if external.
   *
   * The query string is kept — exportAsset() needs it to replay
   * route-generated assets (aggregates) and strips it for destinations.
   */
  private function toLocalPath(string $url, string $baseUrl): ?string {
    $url = trim($url);
    if ($url === '' || $url[0] === '#' || str_starts_with($url, 'data:') || str_starts_with($url, 'mailto:') || str_starts_with($url, 'tel:') || str_starts_with($url, 'javascript:')) {
      return NULL;
    }
    if (str_starts_with($url, '//')) {
      $url = 'https:' . $url;
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
      $base = rtrim($baseUrl, '/');
      if (!str_starts_with($url, $base . '/')) {
        return NULL;
      }
      $url = substr($url, strlen($base));
    }
    if ($url === '' || $url[0] !== '/') {
      return NULL;
    }
    return $url;
  }

  private function prepareOutputDirectory(string $out): void {
    if (is_dir($out)) {
      $entries = array_diff(scandir($out) ?: [], ['.', '..']);
      if ($entries && !is_file($out . '/' . self::MARKER)) {
        throw new \RuntimeException(sprintf('Refusing to clear %s: it is not empty and was not created by aincient_export (missing %s).', $out, self::MARKER));
      }
      $this->deleteContents($out);
    }
    $this->ensureDirectory($out);
  }

  private function deleteContents(string $dir): void {
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file_info) {
      $file_info->isDir() ? rmdir($file_info->getPathname()) : unlink($file_info->getPathname());
    }
  }

  /**
   * Whether a file is wanted where a folder is, or below another file:
   * /release-1.5 is written as a file, /release-1.5/notes needs it as a folder.
   */
  private function noPlace(string $out, string $destination): bool {
    if (is_dir($out . '/' . $destination)) {
      return TRUE;
    }
    for ($above = dirname($destination); $above !== '.' && $above !== '/'; $above = dirname($above)) {
      if (is_file($out . '/' . $above)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function write(string $destination, string $content): void {
    $this->ensureDirectory(dirname($destination));
    Files::write($destination, $content);
  }

  private function ensureDirectory(string $dir): void {
    if (!is_dir($dir) && !@mkdir($dir, 0775, TRUE) && !is_dir($dir)) {
      throw new NotWrittenException($dir);
    }
  }

}
