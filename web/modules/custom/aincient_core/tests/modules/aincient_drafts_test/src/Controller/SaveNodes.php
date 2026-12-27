<?php

declare(strict_types=1);

namespace Drupal\aincient_drafts_test\Controller;

use Drupal\node\Entity\Node;
use Symfony\Component\HttpFoundation\Response;

/**
 * TEST ONLY: makes every page sticky, as Drupal's bulk action does.
 */
final class SaveNodes {

  public function save(): Response {
    foreach (Node::loadMultiple() as $node) {
      $node->setSticky(TRUE)->save();
    }
    return new Response('Saved.');
  }

}
