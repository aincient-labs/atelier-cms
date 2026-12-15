<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_components\Kernel;

use Drupal\aincient_studio_components\Controller\ConstraintController;
use Drupal\aincient_studio_components\Controller\KindController;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * A kind names one member of a same-name pair (release B, D-03 per kind).
 *
 * The studio's kind lists speak short names; `pair_picks` on a kind save keeps
 * the FULL id of the picked member, which the compiler's per-kind choice reads.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class KindPairPicksTest extends KernelTestBase {

  private const BUILTIN = 'atelier:testimonials';
  private const PACK = 'atelier_test_pair_pack:testimonials';

  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'key',
    'workflows', 'content_moderation', 'config_ignore', 'aincient_core', 'atelier', 'aincient_pages',
    'aincient_chat', 'aincient_studio_components', 'atelier_test_pair_pack',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    NodeType::create(['type' => 'aincient_page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_page_structure', 'entity_type' => 'node', 'type' => 'string_long'])->save();
    FieldConfig::create(['field_name' => 'field_page_structure', 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => 'S'])->save();
    $this->installConfig(['system', 'workflows', 'content_moderation', 'aincient_pages']);
    $request = new Request(content: json_encode(['pairs' => ['testimonials' => ['use' => self::PACK, 'per_kind' => TRUE]]], JSON_THROW_ON_ERROR));
    ConstraintController::create($this->container)->save($request);
  }

  private function saveKind(string $kind, array $body): array {
    $request = new Request(content: json_encode($body, JSON_THROW_ON_ERROR));
    $response = KindController::create($this->container)->save($kind, $request);
    return json_decode((string) $response->getContent(), TRUE) + ['status' => $response->getStatusCode()];
  }

  private function offered(string $kind): ?string {
    return $this->container->get('aincient_pages.catalog')->for($kind)->pluginId('testimonials');
  }

  private function storedKeys(string $kind): array {
    return array_map('strval', array_keys($this->container->get('entity_type.manager')->getStorage('page_kind')->load($kind)->components()));
  }

  /**
   * Hold mode: the pick swaps the short entry for the picked full id.
   */
  public function testPickKeepsTheFullIdOfEitherMember(): void {
    $this->assertSame(self::PACK, $this->offered('landing'));
    $result = $this->saveKind('landing', [
      'include_new' => FALSE,
      'components' => ['hero' => [], 'testimonials' => []],
      'pair_picks' => ['testimonials' => self::BUILTIN],
    ]);
    $this->assertSame(200, $result['status']);
    $this->assertContains('pair_picks', $result['applied']);
    $this->assertContains(self::BUILTIN, $this->storedKeys('landing'));
    $this->assertNotContains(self::PACK, $this->storedKeys('landing'));
    $this->assertSame(self::BUILTIN, $this->offered('landing'));

    // And back to the pack's.
    $this->saveKind('landing', [
      'include_new' => FALSE,
      'components' => ['hero' => [], 'testimonials' => []],
      'pair_picks' => ['testimonials' => self::PACK],
    ]);
    $this->assertSame(self::PACK, $this->offered('landing'));
    $this->assertSame(1, count(array_filter($this->storedKeys('landing'), static fn(string $k): bool => str_ends_with($k, ':testimonials'))));
  }

  /**
   * Automatic mode: the pick is a naming; a later save without one keeps it.
   */
  public function testAutomaticKindKeepsItsNamingAcrossSaves(): void {
    $this->saveKind('landing', ['include_new' => TRUE, 'components' => [], 'pair_picks' => ['testimonials' => self::BUILTIN]]);
    $this->assertSame([self::BUILTIN], array_values(array_filter($this->storedKeys('landing'), static fn(string $k): bool => str_ends_with($k, ':testimonials'))));
    $this->assertSame(self::BUILTIN, $this->offered('landing'));
    // The studio resends an empty list in automatic mode — the naming stays.
    $this->saveKind('landing', ['include_new' => TRUE, 'components' => [], 'opener' => '']);
    $this->assertSame(self::BUILTIN, $this->offered('landing'));
  }

  /**
   * A pick never turns a component on that the kind does not offer.
   */
  public function testPickDoesNotOfferWhatTheKindDoesNot(): void {
    $result = $this->saveKind('landing', ['include_new' => FALSE, 'components' => ['hero' => []], 'pair_picks' => ['testimonials' => self::BUILTIN]]);
    $this->assertNull($this->offered('landing'));
    $this->assertNotContains(self::BUILTIN, $this->storedKeys('landing'));
    $this->assertNotContains('pair_picks', $result['applied'], 'A pick that wrote nothing is not reported as applied.');
    $this->assertContains('components', $result['applied']);

    // An empty allow list with include_new off: the pick is dropped, and said so.
    $result = $this->saveKind('landing', ['include_new' => FALSE, 'components' => [], 'pair_picks' => ['testimonials' => self::BUILTIN]]);
    $this->assertSame(200, $result['status']);
    $this->assertNotContains(self::BUILTIN, $this->storedKeys('landing'));
    $this->assertNotContains('pair_picks', $result['applied']);
  }

  /**
   * Bad picks are a 422 and store nothing.
   */
  public function testBadPicksAreRefused(): void {
    $before = $this->storedKeys('landing');
    $result = $this->saveKind('landing', ['components' => ['hero' => []], 'pair_picks' => ['testimonials' => 'atelier:hero']]);
    $this->assertSame(422, $result['status']);
    $this->assertStringContainsString('testimonials', $result['error']);
    $result = $this->saveKind('landing', ['pair_picks' => ['hero' => self::BUILTIN]]);
    $this->assertSame(422, $result['status']);
    $this->assertSame($before, $this->storedKeys('landing'));
  }

  /**
   * The dry run sees an unsaved site pair choice.
   */
  public function testCheckTakesTheStagedPairChoice(): void {
    $request = new Request(content: json_encode(['scope' => 'site', 'draft' => ['pairs' => ['testimonials' => ['use' => self::BUILTIN, 'per_kind' => FALSE]]]], JSON_THROW_ON_ERROR));
    $response = KindController::create($this->container)->check($request);
    $this->assertSame(200, $response->getStatusCode());
    // A kind dry run takes pair_picks, and refuses a bad one.
    $request = new Request(content: json_encode(['scope' => 'landing', 'draft' => ['pair_picks' => ['testimonials' => self::BUILTIN]]], JSON_THROW_ON_ERROR));
    $this->assertSame(200, KindController::create($this->container)->check($request)->getStatusCode());
    $request = new Request(content: json_encode(['scope' => 'landing', 'draft' => ['pair_picks' => ['testimonials' => 'nope:x']]], JSON_THROW_ON_ERROR));
    $this->assertSame(422, KindController::create($this->container)->check($request)->getStatusCode());
  }

}
