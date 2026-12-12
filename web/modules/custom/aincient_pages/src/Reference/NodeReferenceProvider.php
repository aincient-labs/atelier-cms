<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Reference;

use Drupal\aincient_pages\ConsoleDeepLink;
use Drupal\aincient_pages\EntityEmbedResolver;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * The `entity:node:<id>` reference type — embeddable content (pages, articles).
 *
 * Absorbs the query that used to live in EmbedController::find (every node the
 * user may view, EXCEPT global blocks — those are placed via a `block` slot, not
 * embedded) and adds the descriptor's gloss (address + teaser description), thumb
 * (first referenced media image, best-effort), status and edit link. Drafts are
 * listed with status `unpublished`: a draft is a link target, hidden until it is
 * published (DECISIONS 0563). The default view mode is implicit in the
 * bare token; the studio appends a `@viewmode` suffix when one is chosen.
 */
final class NodeReferenceProvider implements ReferenceProviderInterface {

  /**
   * The bundle that is a global block, not an embeddable page.
   */
  private const BLOCK_BUNDLE = 'aincient_block';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityEmbedResolver $embed,
  ) {}

  public function typeKey(): string {
    return 'node';
  }

  public function search(?string $query, int $limit): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $q = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', self::BLOCK_BUNDLE, '<>')
      ->sort('changed', 'DESC')
      ->range(0, $limit);
    $query = $query !== NULL ? trim($query) : '';
    if ($query !== '') {
      // Title, or the page's address ("/team" finds the page living there).
      $match = $q->orConditionGroup()->condition('title', $query, 'CONTAINS');
      $byAddress = $this->nidsByAddress($query);
      if ($byAddress !== []) {
        $match->condition('nid', $byAddress, 'IN');
      }
      $q->condition($match);
    }
    $out = [];
    foreach ($storage->loadMultiple($q->execute()) as $node) {
      if ($node instanceof NodeInterface) {
        $out[] = $this->toDescriptor($node);
      }
    }
    return $out;
  }

  /**
   * Node ids whose address alias contains $text (at most 200).
   *
   * @return list<int>
   */
  private function nidsByAddress(string $text): array {
    if (!$this->entityTypeManager->hasDefinition('path_alias')) {
      return [];
    }
    $aliases = $this->entityTypeManager->getStorage('path_alias');
    $ids = $aliases->getQuery()
      ->accessCheck(FALSE)
      ->condition('alias', $text, 'CONTAINS')
      ->condition('path', '/node/%', 'LIKE')
      ->range(0, 200)
      ->execute();
    $nids = [];
    foreach ($aliases->loadMultiple($ids) as $alias) {
      if (preg_match('#^/node/(\d+)$#', (string) $alias->get('path')->value, $m)) {
        $nids[] = (int) $m[1];
      }
    }
    return array_values(array_unique($nids));
  }

  public function describe(int $id): ?array {
    $node = $this->entityTypeManager->getStorage('node')->load($id);
    // Permissive: preview any node a stored token points at (even an access-
    // controlled one resolves for the admin viewing the studio).
    return $node instanceof NodeInterface ? $this->toDescriptor($node) : NULL;
  }

  private function toDescriptor(NodeInterface $node): array {
    // An aincient_page edits in the Content studio (/atelier/content/node/<nid>),
    // not the raw node form. A node no studio owns (e.g. a plain article) keeps
    // its backend edit form — there is no studio equivalent to send it to.
    $editUrl = ConsoleDeepLink::editUrl($node)?->toString()
      ?? ($node->hasLinkTemplate('edit-form') ? $node->toUrl('edit-form')->toString() : NULL);
    $address = $node->isNew() ? '' : rawurldecode($node->toUrl()->toString());
    return ReferenceDescriptor::create(
      token: 'entity:node:' . $node->id(),
      type: 'node',
      label: (string) $node->label(),
      description: implode(' — ', array_filter([$address, $this->summary($node)])),
      thumb: $this->thumb($node),
      published: $node->isPublished(),
      editUrl: $editUrl,
      meta: ['bundle' => $node->bundle(), 'address' => $address],
    );
  }

  /**
   * A one-line gloss: the teaser description, else the body summary, or ''.
   *
   * An Atelier page has no body (it is built from sections); its teaser
   * description is the one sentence an editor wrote about it.
   */
  private function summary(NodeInterface $node): string {
    $text = '';
    if ($node->hasField('field_teaser_description') && !$node->get('field_teaser_description')->isEmpty()) {
      $text = (string) $node->get('field_teaser_description')->value;
    }
    elseif ($node->hasField('body') && !$node->get('body')->isEmpty()) {
      $item = $node->get('body')->first();
      $text = (string) ($item->summary ?? '');
      if (trim($text) === '') {
        $text = (string) ($item->value ?? '');
      }
    }
    $text = trim(strip_tags($text));
    return $text === '' ? '' : Unicode::truncate($text, 140, TRUE, TRUE);
  }

  /**
   * A thumbnail URL from the node's first referenced media image, best-effort.
   *
   * Covers the common case (content that references a media image); a raw image
   * field gets no thumb here (the card falls back to a generic icon) — kept
   * deliberately narrow so token semantics stay inside EntityEmbedResolver.
   */
  private function thumb(NodeInterface $node): ?string {
    foreach ($node->getFieldDefinitions() as $name => $def) {
      if ($def->getType() !== 'entity_reference'
        || $def->getSetting('target_type') !== 'media'
        || $node->get($name)->isEmpty()) {
        continue;
      }
      $mid = $node->get($name)->first()->target_id ?? NULL;
      $url = $mid ? $this->embed->url('media:' . $mid, 'media_library') : NULL;
      if ($url !== NULL) {
        return $url;
      }
    }
    return NULL;
  }

}
