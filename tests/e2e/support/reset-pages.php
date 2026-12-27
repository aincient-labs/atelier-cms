<?php

/**
 * @file
 * Return the e2e fixture pages to their published state.
 *
 * Run between spec files that write:
 *
 *   ddev drush php:script /var/www/html/tests/e2e/support/reset-pages.php
 *
 * Two things leak between tests otherwise, and both produce failures that look
 * like studio bugs but are not:
 *
 *  - a FORWARD DRAFT left by a Save-draft test, which makes the next test open
 *    an already-dirty page and hit the unsaved-changes guard on navigation;
 *  - what a test typed and never saved: it stays in the page's SHARED DRAFT, and
 *    the next test opens that.
 *
 * Deleting the non-default revisions is the same thing "discard draft" does, so
 * this leaves the fixture in exactly the state the seed produced.
 */

declare(strict_types=1);

$storage = \Drupal::entityTypeManager()->getStorage('node');

// Drive this off the seeded ids, NOT off a title LIKE. Matching on the current
// title is circular: a test that renamed a page is exactly the case this script
// exists to undo, and a probe title like "E2E Fixture Page (saved draft)" left
// on the SECOND page would then be "restored" to the FIRST page's name — the
// reset would corrupt the fixture it is meant to repair.
$fixture = json_decode((string) \Drupal::state()->get('aincient_e2e.fixture', '{}'), TRUE) ?: [];
$titles = [
  (int) ($fixture['pageNid'] ?? 0) => 'E2E Fixture Page',
  (int) ($fixture['otherPageNid'] ?? 0) => 'E2E Second Page',
];
unset($titles[0]);
$ids = array_keys($titles);

$dropped = 0;
foreach ($ids as $nid) {
  $node = $storage->load($nid);
  if (!$node) {
    continue;
  }
  $default_vid = (int) $node->getRevisionId();
  foreach ($storage->revisionIds($node) as $vid) {
    if ((int) $vid !== $default_vid) {
      $storage->deleteRevision((int) $vid);
      $dropped++;
    }
  }
  // Restore the seeded title in case a test's own restore step never ran.
  $expected = $titles[(int) $nid];
  if ($node->label() !== $expected) {
    $node->setTitle($expected);
    $node->setNewRevision(FALSE);
    $node->save();
  }
}

$active = \Drupal::database()->select('aincient_draft', 'd')->fields('d', ['id'])->condition('d.state', 'active');
$active->innerJoin('aincient_draft_document', 'p', '[p].[id] = [d].[document]');
$active->condition('p.kind', 'page')->condition('p.name', array_map('strval', $ids) ?: ['0'], 'IN');
foreach ($active->execute()->fetchCol() as $draft) {
  \Drupal::service('aincient_core.drafts.store')->end((int) $draft, NULL, 'Browser test reset.');
}

print "reset {$dropped} draft revision(s) across " . count($ids) . " fixture page(s)\n";
