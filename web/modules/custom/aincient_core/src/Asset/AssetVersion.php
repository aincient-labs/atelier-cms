<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Asset;

/**
 * The cache-busting `?v=` value for a static asset we link by hand.
 *
 * A short hash of the file's CONTENT, never its mtime: release images cap
 * every file's mtime at SOURCE_DATE_EPOCH (reproducible builds), so an
 * mtime-based `?v=` was identical across releases and browsers kept the
 * previous release's CSS after an update (atelier-cms#48: new header markup,
 * old stylesheet, the Menu button showed on desktop). The content hash moves
 * exactly when the file does, in dev, in the appliance and in a static export.
 *
 * Hashes are memoised per path and mtime+size for the process lifetime.
 */
final class AssetVersion {

  /**
   * Memoised hashes, keyed by "path|mtime|size".
   *
   * @var array<string, string>
   */
  private static array $memo = [];

  /**
   * The version string for a file path (relative to the docroot or absolute).
   *
   * Returns '' when the file can't be read, so a missing asset still renders
   * a valid URL (`…css?v=`), as the mtime code did.
   */
  public static function of(string $path): string {
    $stat = @stat($path);
    if ($stat === FALSE) {
      return '';
    }
    $key = $path . '|' . $stat['mtime'] . '|' . $stat['size'];
    if (!isset(self::$memo[$key])) {
      $hash = @hash_file('xxh64', $path);
      self::$memo[$key] = $hash === FALSE ? '' : substr($hash, 0, 12);
    }
    return self::$memo[$key];
  }

  /**
   * "$url?v=<hash>" for a file served at base_path() . $path.
   */
  public static function url(string $path): string {
    return base_path() . $path . '?v=' . self::of($path);
  }

}
