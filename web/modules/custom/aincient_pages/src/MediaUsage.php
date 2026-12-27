<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\aincient_core\WorkingCopy\Engine\DraftStore;
use Drupal\aincient_pages\WorkingCopy\PageDraftLifecycle;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;

/**
 * Where an image's `media:<id>` token is still placed.
 *
 * An image that is deleted, or discarded (unpublished, DECISIONS 0512), no
 * longer renders. So both are refused while it is still placed in what visitors
 * see or somebody is working on: the live version of a page or a block, the
 * newest version in each language (schema, per-language copy, a page's teaser
 * and sharing image), a page's or the brand's shared draft, the site identity (logo, favicon)
 * or the header/footer chrome. Older versions and locked drafts do not count
 * ({@see self::lockedDrafts()}).
 */
final class MediaUsage {

  /**
   * Schema-carrying fields, per entity type => [bundle, fields].
   */
  private const FIELDS = [
    'node' => ['aincient_page', ['field_page_structure', 'field_page_content', 'field_teaser_image', 'field_metatag']],
    'media' => ['block', ['field_page_structure', 'field_page_content']],
  ];

  private const CONFIGS = [
    SiteIdentity::CONFIG => 'Site identity',
    ChromeRepository::CONFIG => 'Header and footer',
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly DraftStore $drafts,
    private readonly NodeModeration $moderation,
    private readonly LanguageManagerInterface $languageManager,
  ) {}

  /**
   * The places a media item is used, as short labels (capped).
   *
   * @return list<string>
   *   E.g. ["Page: Home", "Page: Home (German)", "Block: Footer CTA",
   *   "Site identity"].
   */
  public function placements(string|int $mediaId, int $limit = 5): array {
    $token = 'media:' . $mediaId;
    // `media:7` must not match `media:70`.
    $pattern = '/' . preg_quote($token, '/') . '(?!\d)/';
    $out = [];
    $seen = [];

    foreach (self::FIELDS as $entityType => [$bundle, $fields]) {
      $fields = array_values(array_filter($fields, fn(string $field): bool => $this->hasField($entityType, $bundle, $field)));
      if ($fields === []) {
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($entityType);
      // Any version that has the image, then only those that still matter. One
      // field at a time: joined, each language of a version multiplies the rows
      // of every other field. The bundle is checked on the loaded entity.
      $versions = [];
      foreach ($fields as $field) {
        $found = $storage->getQuery()->accessCheck(FALSE)->allRevisions()->condition($field, $token, 'CONTAINS')->execute();
        foreach ($found as $revisionId => $id) {
          $versions[$id][(int) $revisionId] = TRUE;
        }
      }
      ksort($versions);
      foreach ($versions as $id => $vids) {
        $label = $this->placedOn($entityType, $bundle, (string) $id, $vids, $fields, $pattern);
        if ($label === NULL) {
          continue;
        }
        if ($entityType === 'node') {
          $seen[$id] = TRUE;
        }
        $out[] = ($entityType === 'node' ? 'Page: ' : 'Block: ') . $label;
        if (count($out) >= $limit) {
          return $out;
        }
      }
    }

    foreach ($this->drafts->mentioning(PageDraftLifecycle::KIND, $token) as [$nid, $document, $langcode]) {
      // The text may be the start of a longer id.
      if (isset($seen[$nid]) || !preg_match($pattern, $document)) {
        continue;
      }
      $seen[$nid] = TRUE;
      $page = $this->entityTypeManager->getStorage('node')->load($nid);
      if ($page instanceof ContentEntityInterface) {
        $out[] = 'Shared draft: ' . $this->title($page, $langcode);
      }
      if (count($out) >= $limit) {
        return $out;
      }
    }

    foreach ($this->drafts->mentioning('brand', $token) as [, $document]) {
      if (preg_match($pattern, $document)) {
        $out[] = 'Shared draft: the brand';
      }
    }

    foreach (self::CONFIGS as $name => $label) {
      $raw = $this->configFactory->get($name)->getRawData();
      if ($raw !== [] && preg_match($pattern, (string) json_encode($raw))) {
        $out[] = $label;
      }
    }

    return array_slice($out, 0, $limit);
  }

  /**
   * The pages whose locked drafts still show a media item, to say so before it
   * is deleted. They do not hold it back: nobody can take it out of them.
   *
   * @return list<string>
   *   Page titles (capped).
   */
  public function lockedDrafts(string|int $mediaId, int $limit = 5): array {
    $token = 'media:' . $mediaId;
    $out = [];
    foreach ($this->drafts->mentioning(PageDraftLifecycle::KIND, $token, 'locked') as [$nid, $document]) {
      if (isset($out[$nid]) || !preg_match('/' . preg_quote($token, '/') . '(?!\d)/', $document)) {
        continue;
      }
      $page = $this->entityTypeManager->getStorage('node')->load($nid);
      if ($page !== NULL) {
        $out[$nid] = (string) $page->label();
      }
      if (count($out) >= $limit) {
        break;
      }
    }
    return array_values($out);
  }

  /**
   * The title of the page or block when its live version, or the newest one in
   * a language, really has the image; otherwise NULL.
   *
   * @param array<int, true> $vids
   *   The versions that have it in some language, by id.
   */
  private function placedOn(string $entityType, string $bundle, string $id, array $vids, array $fields, string $pattern): ?string {
    $storage = $this->entityTypeManager->getStorage($entityType);
    $live = $storage->load($id);
    if (!$live instanceof ContentEntityInterface || $live->bundle() !== $bundle) {
      return NULL;
    }
    if (isset($vids[(int) $live->getRevisionId()])) {
      $source = $live->getUntranslated()->language()->getId();
      foreach (array_unique([$source, ...array_keys($live->getTranslationLanguages())]) as $langcode) {
        if ($this->mentions($live, [$langcode], $fields, $pattern)) {
          return $this->title($live, $langcode);
        }
      }
    }
    $byLanguage = $this->moderation->isolatesTranslations($live);
    $langcodes = array_keys($this->languageManager->getLanguages() + $live->getTranslationLanguages());
    foreach ($byLanguage ? $langcodes : [NULL] as $langcode) {
      $vid = $this->moderation->latestVid($id, $entityType, $langcode);
      $newest = $vid !== NULL && isset($vids[$vid]) ? $storage->loadRevision($vid) : NULL;
      if (!$newest instanceof ContentEntityInterface) {
        continue;
      }
      if ($langcode !== NULL) {
        // Its copy of the other languages is as old as the version itself. A
        // language missing from the live version is a first draft, or deleted.
        if (!$newest->hasTranslation($langcode) || (!$live->hasTranslation($langcode) && $newest->wasDefaultRevision())) {
          continue;
        }
      }
      if ($this->mentions($newest, $langcode === NULL ? array_keys($newest->getTranslationLanguages()) : [$langcode], $fields, $pattern)) {
        // The title it has now: the version may hold an old copy of it.
        return $this->title($live, $langcode);
      }
    }
    return NULL;
  }

  /**
   * The title, with the language to look in when it is not the source.
   */
  private function title(ContentEntityInterface $entity, ?string $langcode): string {
    $title = (string) $entity->label();
    if ($langcode === NULL || $langcode === $entity->getUntranslated()->language()->getId()) {
      return $title;
    }
    return $title . ' (' . ($this->languageManager->getLanguage($langcode)?->getName() ?? $langcode) . ')';
  }

  /**
   * Whether an entity's fields really hold the token (not a longer id) in one
   * of these languages.
   */
  private function mentions(ContentEntityInterface $entity, array $langcodes, array $fields, string $pattern): bool {
    foreach ($langcodes as $langcode) {
      $translation = $entity->getTranslation($langcode);
      foreach ($fields as $field) {
        if ($translation->hasField($field) && preg_match($pattern, (string) $translation->get($field)->value)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  private function hasField(string $entityType, string $bundle, string $field): bool {
    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions($entityType, $bundle);
    return isset($definitions[$field]);
  }

}
