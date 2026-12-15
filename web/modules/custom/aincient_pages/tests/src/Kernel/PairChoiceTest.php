<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The owner's pair choice reaches the compiled catalog (D-03, plan B S1/S2).
 *
 * atelier_test_pair_pack ships a `testimonials` beside the built-in. Without
 * a choice the pack's is offered (the pack-wins ranking of 0539); a stored
 * `pairs` entry overrides that, per site or per kind.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PairChoiceTest extends KernelTestBase {

  private const BUILTIN = 'atelier:testimonials';
  private const PACK = 'atelier_test_pair_pack:testimonials';
  private const PACK_USE = 'One big customer quote, centred.';

  protected static $modules = [
    'system', 'user', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'atelier_test_pair_pack',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function constraint(?array $pairs): array {
    return $pairs === NULL ? [] : ['pairs' => $pairs];
  }

  private function offered(array $kindValues = [], ?array $pairs = NULL): ?string {
    $catalog = $this->container->get('aincient_pages.catalog');
    return $catalog->compileDraft('landing', $kindValues, $this->constraint($pairs))->pluginId('testimonials');
  }

  /**
   * No entry: today's ranking (the pack's), a kind's exact naming still wins.
   */
  public function testNoEntryKeepsTodaysRanking(): void {
    $this->assertSame(self::PACK, $this->offered());
    $this->assertSame(self::BUILTIN, $this->offered(['components' => [self::BUILTIN => []]]));
  }

  /**
   * per_kind false: the site's choice beats a kind that names the other.
   */
  public function testSiteChoiceBeatsAKindsExactNaming(): void {
    $pairs = ['testimonials' => ['use' => self::BUILTIN, 'per_kind' => FALSE]];
    $this->assertSame(self::BUILTIN, $this->offered([], $pairs));
    $this->assertSame(self::BUILTIN, $this->offered(['components' => [self::PACK => []]], $pairs), 'The site value wins over a kind naming the pack.');

    $pairs = ['testimonials' => ['use' => self::PACK, 'per_kind' => FALSE]];
    $this->assertSame(self::PACK, $this->offered(['components' => [self::BUILTIN => []]], $pairs));
  }

  /**
   * per_kind true: a kind's naming wins; a kind naming neither gets `use`.
   */
  public function testPerKindLetsTheKindsNamingWin(): void {
    $pairs = ['testimonials' => ['use' => self::BUILTIN, 'per_kind' => TRUE]];
    $this->assertSame(self::PACK, $this->offered(['components' => [self::PACK => []]], $pairs));
    $this->assertSame(self::BUILTIN, $this->offered(['components' => [self::BUILTIN => []]], $pairs));
    $this->assertSame(self::BUILTIN, $this->offered([], $pairs), 'An unnamed kind gets `use`.');
    $this->assertSame(self::BUILTIN, $this->offered(['components' => ['hero' => [], 'testimonials' => []]], $pairs), 'A kind naming neither gets `use`.');
  }

  /**
   * A kind that allows only the short name keeps exactly one of the pair.
   */
  public function testNarrowKindKeepsExactlyOne(): void {
    $pairs = ['testimonials' => ['use' => self::BUILTIN, 'per_kind' => FALSE]];
    $catalog = $this->container->get('aincient_pages.catalog');
    $landing = $catalog->compileDraft('landing', ['components' => ['testimonials' => []], 'include_new' => FALSE], $this->constraint($pairs));
    $this->assertSame(self::BUILTIN, $landing->pluginId('testimonials'));
    $this->assertSame(1, count(array_keys($landing->placeableNames(), 'testimonials', TRUE)));
    $this->assertSame([self::PACK], $landing->hiddenIds());
  }

  /**
   * A dangling `use` (not discovered) or a non-pair name changes nothing.
   */
  public function testDanglingOrNonPairEntriesAreIgnored(): void {
    $plain = $this->container->get('aincient_pages.catalog')->compileDraft('landing', [], []);
    foreach ([
      ['testimonials' => ['use' => 'acme:testimonials', 'per_kind' => FALSE]],
      ['hero' => ['use' => 'atelier:hero', 'per_kind' => FALSE]],
      ['hero' => ['use' => 'acme:hero', 'per_kind' => TRUE]],
    ] as $pairs) {
      $with = $this->container->get('aincient_pages.catalog')->compileDraft('landing', [], $this->constraint($pairs));
      $this->assertSame($plain->manifest(), $with->manifest());
      $this->assertSame($plain->hiddenIds(), $with->hiddenIds());
      $this->assertSame($plain->warnings(), $with->warnings());
    }
  }

  /**
   * B1: `pairs: {}` and no `pairs` compile identically, manifests included.
   */
  public function testEmptyPairsCompilesLikeAbsent(): void {
    $catalog = $this->container->get('aincient_pages.catalog');
    foreach (['landing', 'blog', 'block'] as $kind) {
      $absent = $catalog->compileDraft($kind, [], []);
      $empty = $catalog->compileDraft($kind, [], ['pairs' => []]);
      $this->assertSame($absent->manifest(), $empty->manifest(), $kind);
      $this->assertSame($absent->placeableNames(), $empty->placeableNames(), $kind);
      $this->assertSame($absent->hiddenIds(), $empty->hiddenIds(), $kind);
    }
  }

  /**
   * The stored config path (for() reads the config) reaches the manifest, and
   * a save is visible without a cache clear: the constraint tag covers it.
   */
  public function testStoredChoiceReachesTheAgentManifest(): void {
    $catalog = $this->container->get('aincient_pages.catalog');
    $this->assertStringContainsString(self::PACK_USE, $catalog->for('landing')->manifest());

    // An UPDATE save (the first save of a config invalidates its tag by hand,
    // the controller does that). reset() drops only the in-process memo, so a
    // fresh result proves the persistent cache entry went stale by its tag.
    $this->config('aincient_pages.site_constraint')->set('components', [])->save();
    $this->config('aincient_pages.site_constraint')->set('pairs', ['testimonials' => ['use' => self::BUILTIN, 'per_kind' => FALSE]])->save();
    $catalog->reset();
    $this->assertStringNotContainsString(self::PACK_USE, $catalog->for('landing')->manifest(), 'The saved choice shows with no cache clear.');
    $this->assertSame(self::BUILTIN, $catalog->for('landing')->pluginId('testimonials'));
  }

  /**
   * Uninstalling the pack drops the entry; the catalog is the pair-free one.
   */
  public function testUninstallingThePackDropsTheEntry(): void {
    $before = $this->container->get('aincient_pages.catalog')->compileDraft('landing', [], [])->manifest();
    $this->config('aincient_pages.site_constraint')
      ->set('pairs', ['testimonials' => ['use' => self::PACK, 'per_kind' => FALSE]])
      ->save();
    $this->container->get('module_installer')->uninstall(['atelier_test_pair_pack']);
    $this->assertSame([], $this->config('aincient_pages.site_constraint')->get('pairs'));
    $catalog = $this->container->get('aincient_pages.catalog');
    $this->assertSame(self::BUILTIN, $catalog->for('landing')->pluginId('testimonials'));
    $this->assertSame([], $catalog->for('landing')->hiddenIds());
    $this->assertNotSame($before, $catalog->for('landing')->manifest());
  }

  /**
   * An entry naming the built-in survives the pack going away (the built-in
   * is not the uninstalled provider).
   */
  public function testUninstallKeepsEntriesOfOtherProviders(): void {
    $this->config('aincient_pages.site_constraint')
      ->set('pairs', ['testimonials' => ['use' => self::BUILTIN, 'per_kind' => FALSE]])
      ->save();
    $this->container->get('module_installer')->uninstall(['atelier_test_pair_pack']);
    $this->assertSame(['testimonials' => ['use' => self::BUILTIN, 'per_kind' => FALSE]], $this->config('aincient_pages.site_constraint')->get('pairs'));
  }

}
