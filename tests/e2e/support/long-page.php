<?php

/**
 * @file
 * A very long page for specs/13-long-page.spec.ts.
 *
 *   drush php:script …/long-page.php -- make <title>    makes it, prints its id
 *   drush php:script …/long-page.php -- live <id>       title|sections|length of the last text
 *   drush php:script …/long-page.php -- delete <id>
 */

declare(strict_types=1);

[$what, $which] = $extra;
$nodes = \Drupal::entityTypeManager()->getStorage('node');
$store = \Drupal::service('aincient_pages.store');

if ($what === 'make') {
  $sections = [];
  for ($i = 1; $i <= 100; $i++) {
    // About a third of a megabyte in all.
    $sections[] = ['component' => 'markdown', 'props' => ['markdown' => "## Part $i\n\n" . str_repeat('A sentence of the kind people really write, with some length to it. ', 50)]];
  }
  $node = $nodes->create(['type' => 'aincient_page', 'uid' => 1, 'moderation_state' => 'published']);
  $store->writeSchema($node, ['type' => 'landing', 'title' => $which, 'sections' => $sections]);
  $node->save();
  print $node->id();
}
elseif ($what === 'live') {
  $node = $nodes->load((int) $which);
  $sections = $store->resolve($node)['sections'];
  print implode('|', [$node->label(), count($sections), strlen(end($sections)['props']['markdown'])]);
}
else {
  $nodes->load((int) $which)?->delete();
}
