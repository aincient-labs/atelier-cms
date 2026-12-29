<?php

declare(strict_types=1);

namespace Drupal\aincient_export;

/**
 * Writes files whole or says that it could not: PHP only warns when the disk
 * is full, and leaves the part that did fit.
 */
final class Files {

  /**
   * @throws \Drupal\aincient_export\NotWrittenException
   */
  public static function write(string $destination, string $content): void {
    if (@file_put_contents($destination, $content) !== strlen($content)) {
      throw new NotWrittenException($destination);
    }
  }

  /**
   * @throws \Drupal\aincient_export\NotWrittenException
   */
  public static function copy(string $source, string $destination): void {
    $size = @filesize($source);
    $copied = @copy($source, $destination);
    clearstatcache(TRUE, $destination);
    if (!$copied || $size === FALSE || @filesize($destination) !== $size) {
      throw new NotWrittenException($destination);
    }
  }

  /**
   * Puts a new version in place of a file in one step: the old one stays when
   * the new one does not fit.
   *
   * @throws \Drupal\aincient_export\NotWrittenException
   */
  public static function replace(string $file, string $content): void {
    $new = $file . '.new';
    try {
      self::write($new, $content);
      if (!@rename($new, $file)) {
        throw new NotWrittenException($file);
      }
    }
    catch (NotWrittenException $e) {
      @unlink($new);
      throw $e;
    }
  }

}
