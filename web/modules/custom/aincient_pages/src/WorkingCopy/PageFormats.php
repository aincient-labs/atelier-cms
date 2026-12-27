<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\WorkingCopy;

use Drupal\aincient_core\WorkingCopy\WorkingCopyFormat;
use Drupal\aincient_core\WorkingCopy\WorkingCopyFormats;

/**
 * The formats of a page's document (0649).
 *
 * A change to what is stored (a renamed field, another shape of a value) is a
 * new entry with its step, and the update that rewrites the pages uses the same
 * step. A field that is only new needs none. `PageFormatTest` fails when text
 * would get lost without one; docs/document-formats.md is made from this list.
 */
final class PageFormats {

  public static function all(): WorkingCopyFormats {
    return new WorkingCopyFormats('page', [
      new WorkingCopyFormat('page/1', '0.45.0', 'The first format with a name: type, title, teaser and search fields, and a list of sections, each with an id, a component named in full and its props.'),
    ]);
  }

}
