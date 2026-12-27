<?php

/**
 * @file
 * Seeds the deterministic fixture the Playwright studio gate runs against.
 *
 * Run inside the web container, after `ddev atelier-install`:
 *
 *   ddev drush php:script /var/www/html/tests/e2e/support/seed.php
 *
 * Everything it creates goes through the SAME services the product uses —
 * `aincient_pages.store` for pages, `aincient_pages.block_store` for blocks,
 * `aincient_pages.media` for images — so the fixture cannot be shaped in a way
 * the console could never produce. It is idempotent: a second run reuses what
 * the first created rather than piling up near-duplicate pages.
 *
 * It writes a manifest of the ids it settled on to the Drupal State key
 * `aincient_e2e.fixture`; the suite reads that back (support/env.ts) so no spec
 * hardcodes a node id.
 *
 * This file is dev-only. `tests/` is not in `bin/atelier.manifest`, so it never
 * ships to the public atelier-cms artifact.
 */

declare(strict_types=1);

use Drupal\Core\Session\AccountInterface;
use Drupal\user\Entity\User;

$entity_type_manager = \Drupal::entityTypeManager();
$state = \Drupal::state();

/**
 * Find a published `aincient_page` by title, or NULL.
 */
$find_page = static function (string $title) use ($entity_type_manager): ?int {
  $ids = $entity_type_manager->getStorage('node')->getQuery()
    ->accessCheck(FALSE)
    ->condition('type', 'aincient_page')
    ->condition('title', $title)
    ->range(0, 1)
    ->execute();
  return $ids ? (int) reset($ids) : NULL;
};

/**
 * Create a published page from a schema unless one with that title exists.
 *
 * Mirrors `aincient_demo_install()`: create the node with an explicit
 * `moderation_state`, then let PageStore::writeSchema() clamp the schema through
 * the same grammar the agent goes through. A bare `status = TRUE` is ignored
 * once content_moderation owns the publish flag, and PageStore::store() alone
 * lands in Draft — which would leave the fixture in the wrong state for the
 * "a published page offers Archive" assertion.
 */
$ensure_page = static function (array $schema) use ($find_page, $entity_type_manager): int {
  $existing = $find_page($schema['title']);
  if ($existing !== NULL) {
    return $existing;
  }
  $node = $entity_type_manager->getStorage('node')->create([
    'type' => 'aincient_page',
    'uid' => 1,
    'moderation_state' => 'published',
  ]);
  \Drupal::service('aincient_pages.store')->writeSchema($node, $schema);
  $node->save();
  return (int) $node->id();
};

// ---------------------------------------------------------------- the pages

$page_nid = $ensure_page([
  'type' => 'landing',
  'title' => 'E2E Fixture Page',
  // Too short on purpose: the Checks studio always has this one row to fix, on
  // whatever site name and default description the install has.
  'meta' => ['description' => 'Too short.'],
  'sections' => [
    [
      'component' => 'hero',
      'props' => [
        'variant' => 'centered',
        'eyebrow' => 'Fixture',
        'heading' => 'E2E fixture hero heading',
        'subheading' => 'A stable subject for the studio gate. Do not edit by hand.',
        'cta_label' => 'Fixture call to action',
        'cta_url' => '/',
      ],
    ],
    [
      'component' => 'markdown',
      'props' => [
        'markdown' => "## Fixture prose\n\nA second section so section reorder, remove and add have something to act on.",
      ],
    ],
    [
      'component' => 'faq',
      'props' => [
        'heading' => 'Fixture questions',
        'items' => [
          ['question' => 'Is this a fixture?', 'answer' => 'Yes.'],
        ],
      ],
    ],
  ],
]);

// A site seeded before the page had a description gets it now.
$page = $entity_type_manager->getStorage('node')->load($page_nid);
$page_schema = \Drupal::service('aincient_pages.store')->resolve($page);
if (($page_schema['meta']['description'] ?? '') !== 'Too short.') {
  $page_schema['meta']['description'] = 'Too short.';
  \Drupal::service('aincient_pages.store')->writeSchema($page, $page_schema);
  $page->save();
}

$other_page_nid = $ensure_page([
  'type' => 'landing',
  'title' => 'E2E Second Page',
  'sections' => [
    [
      'component' => 'hero',
      'props' => [
        'variant' => 'centered',
        'heading' => 'E2E second page',
      ],
    ],
  ],
]);

// --------------------------------------------------------------- the block

/**
 * A reusable block lives as a `block`-bundle media entity (BlockStore), and is
 * addressed in the console as /atelier/content/block/<id>.
 */
$block_id = (int) ($state->get('aincient_e2e.block_id') ?: 0);
$block_exists = $block_id
  && $entity_type_manager->getStorage('media')->load($block_id) !== NULL;
if (!$block_exists) {
  /** @var \Drupal\aincient_pages\BlockStore $block_store */
  $block_store = \Drupal::service('aincient_pages.block_store');
  $block_id = (int) $block_store->store([
    'title' => 'E2E Fixture Block',
    'sections' => [
      [
        'component' => 'cta',
        'props' => [
          'heading' => 'E2E fixture block',
          'cta_label' => 'Go',
          'cta_url' => '/',
        ],
      ],
    ],
  ]);
  $block_store->publish((string) $block_id);
  $state->set('aincient_e2e.block_id', $block_id);
}

// --------------------------------------------------------------- the image

/**
 * One image media entity, minted from a photo that ships with aincient_pages so
 * the fixture works fully offline.
 */
$media_id = (int) ($state->get('aincient_e2e.media_id') ?: 0);
$media_exists = $media_id
  && $entity_type_manager->getStorage('media')->load($media_id) !== NULL;
if (!$media_exists) {
  $dir = DRUPAL_ROOT . '/'
    . \Drupal::service('extension.list.module')->getPath('aincient_pages') . '/images';
  $candidates = glob($dir . '/*.{webp,png,jpg,jpeg}', GLOB_BRACE) ?: [];
  if (!$candidates) {
    throw new \RuntimeException("No seed image found in $dir — cannot seed the Library fixture.");
  }
  sort($candidates);
  $path = $candidates[0];
  $row = \Drupal::service('aincient_pages.media')->createFromBytes(
    (string) file_get_contents($path),
    'e2e-fixture-' . basename($path),
    'E2E fixture image used by the studio gate.',
    'E2E Fixture Image',
  );
  $media_id = (int) $row['id'];
  $state->set('aincient_e2e.media_id', $media_id);
}

// ------------------------------------------------------- the editor account

/**
 * A non-admin console user, so the suite can assert the per-studio access gate
 * rather than only ever seeing uid 1's god-mode view.
 */
$editor = user_load_by_name('e2e_editor');
if (!$editor instanceof AccountInterface) {
  $editor = User::create([
    'name' => 'e2e_editor',
    'pass' => 'e2e_editor_pw',
    'mail' => 'e2e_editor@example.com',
    'status' => 1,
  ]);
  foreach (['content_editor'] as $rid) {
    if ($entity_type_manager->getStorage('user_role')->load($rid)) {
      $editor->addRole($rid);
    }
  }
  $editor->save();
}

// ------------------------------------------------------------- capabilities

/**
 * What the suite may attempt. The gate does not guess: the specs read these and
 * skip (loudly) rather than fail when a capability is not configured on this
 * install.
 */
$roles = (array) \Drupal::config('aincient_core.model_roles')->get('roles');

// A role without its provider's key cannot answer: a run without keys binds the
// roles only so that onboarding is not owed.
$keys = ['anthropic' => 'aincient.anthropic_api_key', 'gemini' => 'aincient.gemini_api_key', 'nanobanana' => 'aincient.nanobanana_api_key'];
$bound = static fn(string $role): bool =>
  !empty($roles[$role]['provider_id']) && !empty($roles[$role]['model_id'])
  && (!isset($keys[$roles[$role]['provider_id']]) || (string) $state->get($keys[$roles[$role]['provider_id']]) !== '');

$fixture = [
  'pageNid' => $page_nid,
  'otherPageNid' => $other_page_nid,
  'blockNid' => $block_id,
  'mediaId' => $media_id,
  // The studio switch (DECISIONS 0440), set by global setup before this runs.
  'checksEnabled' => \Drupal::service('aincient_chat.studio_switch')->isEnabled('checks'),
  'textModelBound' => $bound('task') || $bound('reasoning'),
  'imageModelBound' => $bound('image'),
];

$state->set('aincient_e2e.fixture', json_encode($fixture, JSON_THROW_ON_ERROR));

print "e2e fixture seeded:\n" . json_encode($fixture, JSON_PRETTY_PRINT) . "\n";
