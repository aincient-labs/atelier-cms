<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * card_tone on the four card grids (pricing, features, testimonials, team):
 * absent = auto (the stored look), the section's own tone falls back to auto,
 * and the grammar keeps only a tone the site offers.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class CardToneTest extends KernelTestBase {

  protected static $modules = [
    'system',
    'user',
    'link',
    'menu_link_content',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  private const ROWS = [
    'pricing' => ['tiers' => [['name' => 'A', 'price' => '1', 'cta_label' => 'Go'], ['name' => 'B', 'price' => '2', 'featured' => TRUE, 'cta_label' => 'Go']]],
    'features' => ['features' => [['title' => 'F', 'body' => 'b']]],
    'testimonials' => ['quotes' => [['quote' => 'Q', 'author' => 'A']]],
    'team' => ['members' => [['name' => 'Ann', 'role' => 'R']]],
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  public static function components(): array {
    return array_combine(array_keys(self::ROWS), array_map(fn($c) => [$c], array_keys(self::ROWS)));
  }

  private function renderCards(string $component, array $props): string {
    $catalog = $this->container->get('aincient_pages.catalog')->for('landing');
    $build = ['#type' => 'component', '#component' => $catalog->pluginId($component), '#props' => $props + self::ROWS[$component]];
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    // The cards only: everything after the section heading band.
    return substr($html, strpos($html, '<div class="grid') ?: (strpos($html, 'mx-auto grid') ?: 0));
  }

  #[DataProvider('components')]
  public function testCardToneSetsTheSurfaceAndOwnToneFallsBack(string $component): void {
    $this->assertStringContainsString('bg-foreground text-background', $this->renderCards($component, ['tone' => 'brand', 'card_tone' => 'inverted']));
    $this->assertStringContainsString('bg-card text-card-foreground', $this->renderCards($component, ['tone' => 'brand', 'card_tone' => 'default']));
    // Brand cards on a brand section would vanish: auto instead.
    $this->assertSame(
      $this->renderCards($component, ['tone' => 'brand']),
      $this->renderCards($component, ['tone' => 'brand', 'card_tone' => 'brand']),
    );
  }

  public function testTeamGetsCardsOnlyWhenAsked(): void {
    $this->assertStringNotContainsString('rounded-[var(--card-radius)]', $this->renderCards('team', ['tone' => 'default']));
    $this->assertStringContainsString('rounded-[var(--card-radius)]', $this->renderCards('team', ['tone' => 'default', 'card_tone' => 'muted']));
  }

  public function testFeaturedTierFollowsTheCard(): void {
    // Light cards on a brand section: the badge and the featured button take
    // the primary colour again so they stand out on the light card.
    $html = $this->renderCards('pricing', ['tone' => 'brand', 'card_tone' => 'default']);
    $this->assertStringContainsString('bg-primary text-primary-foreground', $html);
  }

  public function testGrammarKeepsOnlyAnOfferedTone(): void {
    $store = $this->container->get('aincient_pages.store');
    $cardTone = fn(mixed $v) => $store->validate([
      'type' => 'landing',
      'title' => 'T',
      'sections' => [['component' => 'features', 'props' => ['card_tone' => $v] + self::ROWS['features']]],
    ])['sections'][0]['props']['card_tone'] ?? 'unset';
    $this->assertSame('inverted', $cardTone('inverted'));
    $this->assertSame('unset', $cardTone(''));
    $this->assertSame('unset', $cardTone('neon'));
    // A component that doesn't declare it never stores it.
    $hero = $store->validate(['type' => 'landing', 'title' => 'T', 'sections' => [['component' => 'hero', 'props' => ['heading' => 'H', 'card_tone' => 'brand']]]]);
    $this->assertArrayNotHasKey('card_tone', $hero['sections'][0]['props']);
  }

}
