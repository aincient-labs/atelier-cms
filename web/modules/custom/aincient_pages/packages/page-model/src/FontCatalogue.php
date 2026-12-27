<?php

declare(strict_types=1);

namespace Aincient\PageModel;

/**
 * The fonts Atelier knows: every upright family Google Fonts serves.
 *
 * The data ships with the code (data/fonts.php, made by
 * aincient_pages/scripts/build-font-catalogue.php), so looking a font up makes
 * no request (DECISIONS 0663).
 */
final class FontCatalogue {

  /**
   * The raw records, keyed by family name.
   *
   * @var array<string, array<string, mixed>>|null
   */
  private ?array $fonts = NULL;

  /**
   * Lower-case name => name as Google spells it.
   *
   * @var array<string, string>|null
   */
  private ?array $names = NULL;

  /**
   * The record of a font, whatever the case of its name; NULL if unknown.
   */
  public function find(string $name): ?FontRecord {
    $this->fonts ??= require __DIR__ . '/../data/fonts.php';
    $name = trim($name);
    if (!isset($this->fonts[$name])) {
      $this->names ??= array_combine(array_map('strtolower', array_keys($this->fonts)), array_keys($this->fonts));
      $name = $this->names[strtolower($name)] ?? '';
      if ($name === '') {
        return NULL;
      }
    }
    $record = $this->fonts[$name];
    return new FontRecord(
      $name,
      $record['kind'],
      $record['weights'],
      $record['range'] ?? NULL,
      $record['serif'] ?? FALSE,
      $record['loose'] ?? FALSE,
      $record['licence'] ?? 'ofl',
    );
  }

  /**
   * The licence file that goes with a copy of the font: copyright, then terms.
   */
  public function licenceText(FontRecord $font): string {
    $copyrights = json_decode((string) file_get_contents(__DIR__ . '/../data/font-copyrights.json'), TRUE);
    return trim(($copyrights[$font->name] ?? '') . "\n\n" . file_get_contents(__DIR__ . '/../data/licences/' . $font->licence . '.txt')) . "\n";
  }

}
