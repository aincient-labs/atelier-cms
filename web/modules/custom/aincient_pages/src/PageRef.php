<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\path_alias\AliasRepositoryInterface;

/**
 * One page reference, whatever its spelling (0563 m5).
 *
 * The same page reaches us five ways: the reference token `entity:node:N`
 * (pickers, find_reference), Drupal's menu link `entity:node/N`, a redirect's
 * `internal:/node/N`, a bare id `N` (structure moves, redirect proposals) and
 * an address `/about`. Every place the assistant or a person hands us a page
 * reads it through {@see self::nid()}; every place we show one says
 * {@see self::describe()} (`entity:node:N (/address)`). Storage keeps the form
 * Drupal needs (menu links, redirects, system.site): this is the edge, not the
 * storage format.
 */
final class PageRef {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ?AliasManagerInterface $aliasManager = NULL,
    private readonly ?AliasRepositoryInterface $aliasRepository = NULL,
    private readonly ?LanguageManagerInterface $languageManager = NULL,
  ) {}

  /**
   * The node id a reference spells WITHOUT any lookup, or NULL.
   *
   * Accepts `N`, `entity:node:N`, `entity:node/N`, `internal:/node/N`,
   * `/node/N` and `node/N`. An address (alias) needs {@see self::nid()}.
   */
  public static function parse(string|int|null $ref): ?int {
    if (is_int($ref)) {
      return $ref > 0 ? $ref : NULL;
    }
    $ref = trim((string) $ref);
    if (preg_match('#^(?:entity:node[:/]|internal:/node/|/?node/)?(\d+)$#', $ref, $m)) {
      $nid = (int) $m[1];
      return $nid > 0 ? $nid : NULL;
    }
    return NULL;
  }

  /**
   * The id of an existing node a reference points at, or NULL.
   *
   * Tries the spellings {@see self::parse()} knows, then the reference as an
   * address (`/about`, with or without the leading slash). A reference to a node
   * that does not exist is NULL.
   */
  public function nid(string|int|null $ref): ?int {
    $nid = self::parse($ref);
    if ($nid === NULL && is_string($ref)) {
      $nid = $this->nidOfAddress($ref);
    }
    if ($nid === NULL) {
      return NULL;
    }
    return $this->entityTypeManager->getStorage('node')->load($nid) !== NULL ? $nid : NULL;
  }

  /**
   * The reference token for a node id.
   */
  public static function token(int $nid): string {
    return 'entity:node:' . $nid;
  }

  /**
   * The address visitors use for a page: its alias, else `/node/N`.
   */
  public function address(int $nid): string {
    $path = '/node/' . $nid;
    // The repository, not the alias manager: the manager's prefix list is built
    // once per request, so a page given its address in this request would read
    // as /node/N.
    $langcode = $this->languageManager?->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId() ?? LanguageInterface::LANGCODE_NOT_SPECIFIED;
    $row = $this->aliasRepository?->lookupBySystemPath($path, $langcode);
    return is_array($row) && !empty($row['alias']) ? (string) $row['alias'] : $path;
  }

  /**
   * The one way a page is shown to the assistant: `entity:node:N (/address)`.
   */
  public function describe(int $nid): string {
    return self::token($nid) . ' (' . $this->address($nid) . ')';
  }

  /**
   * The node id behind an address (`/about`), or NULL.
   */
  private function nidOfAddress(string $ref): ?int {
    $ref = trim($ref);
    if ($this->aliasManager === NULL || $ref === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $ref) || str_contains($ref, '?') || str_contains($ref, '#')) {
      return NULL;
    }
    $path = '/' . ltrim($ref, '/');
    $system = $this->aliasManager->getPathByAlias($path);
    return preg_match('#^/node/(\d+)$#', $system, $m) ? (int) $m[1] : NULL;
  }

}
