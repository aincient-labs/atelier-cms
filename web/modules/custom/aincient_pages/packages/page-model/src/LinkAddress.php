<?php

declare(strict_types=1);

namespace Aincient\PageModel;

/**
 * Whether a link field holds an address a visitor can follow.
 *
 * A browser runs `javascript:` and the like on click, so only the schemes
 * below are links. Asked when a link is written and again when it is shown.
 */
final class LinkAddress {

  private const SCHEMES = ['http', 'https', 'mailto', 'tel', 'sms', 'ftp', 'sftp', 'webcal', 'whatsapp', 'geo'];

  /**
   * Schemes of our own reference tokens (`entity:node:12`, `media:4`).
   */
  private const TOKENS = ['entity', 'media', 'block'];

  public static function isSafe(string $address): bool {
    // Browsers skip blanks and control characters: "java\nscript:" runs.
    $address = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $address);
    $scheme = strstr($address, ':', TRUE);
    if ($scheme === FALSE || strpbrk($scheme, '/?#') !== FALSE) {
      // A path, a query or a `#place` on this page.
      return TRUE;
    }
    return in_array(strtolower($scheme), [...self::SCHEMES, ...self::TOKENS], TRUE);
  }

}
