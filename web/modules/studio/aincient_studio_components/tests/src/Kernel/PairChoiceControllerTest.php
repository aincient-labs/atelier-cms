<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_components\Kernel;

use Drupal\aincient_studio_components\Controller\ConstraintController;
use Drupal\Core\Config\ConfigImporter;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Config\StorageComparer;
use Drupal\Core\Config\StorageInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The pair choice through the Components studio seam (D-03, plan B S1/S2).
 *
 * atelier_test_pair_pack ships `testimonials` beside the built-in: the pair.
 * Storage round-trip + each refusal, what the state reports per kind, and the
 * m4-e3 proof that a converge-style full config import cannot wipe the choice.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PairChoiceControllerTest extends KernelTestBase {

  private const BUILTIN = 'atelier:testimonials';
  private const PACK = 'atelier_test_pair_pack:testimonials';

  protected static $modules = [
    'system',
    'user',
    'field', 'filter', 'text', 'node', 'key',
    'workflows', 'content_moderation', 'config_ignore', 'aincient_core', 'atelier', 'aincient_pages',
    'aincient_chat', 'aincient_studio_components', 'atelier_test_pair_pack',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'workflows', 'content_moderation', 'aincient_pages']);
  }

  private function controller(): ConstraintController {
    return ConstraintController::create($this->container);
  }

  private function save(array $payload): array {
    $response = $this->controller()->save(new Request(content: json_encode($payload, JSON_THROW_ON_ERROR)));
    return json_decode((string) $response->getContent(), TRUE) + ['status' => $response->getStatusCode()];
  }

  private function state(): array {
    return json_decode((string) $this->controller()->manifest()->getContent(), TRUE);
  }

  private function pair(array $state): array {
    $this->assertCount(1, $state['pairs']);
    return $state['pairs'][0];
  }

  /**
   * Before any choice: the default is what the compiler offers today.
   */
  public function testStateReportsThePairWithItsDefault(): void {
    $pair = $this->pair($this->state());
    $this->assertSame('testimonials', $pair['name']);
    $this->assertSame([self::BUILTIN, self::PACK], array_column($pair['options'], 'id'));
    $this->assertSame(['Atelier (built-in)', 'Atelier test pair pack'], array_column($pair['options'], 'label'));
    $this->assertFalse($pair['chosen']);
    $this->assertSame(self::PACK, $pair['use']);
    $this->assertFalse($pair['per_kind']);
    $this->assertSame(self::PACK, $pair['kinds']['landing']);
  }

  /**
   * Round-trip: saved, stored sorted with full ids, state follows per kind.
   */
  public function testSaveRoundTrip(): void {
    $result = $this->save(['pairs' => ['testimonials' => ['use' => self::BUILTIN, 'per_kind' => FALSE]]]);
    $this->assertSame(200, $result['status']);
    $this->assertSame(['pairs'], $result['applied']);
    $this->assertSame(['testimonials' => ['use' => self::BUILTIN, 'per_kind' => FALSE]], $this->config('aincient_pages.site_constraint')->get('pairs'));

    $pair = $this->pair($result);
    $this->assertTrue($pair['chosen']);
    $this->assertSame(self::BUILTIN, $pair['use']);
    $this->assertSame(self::BUILTIN, $pair['kinds']['landing'], 'The kind result is read through the compiler.');
    $this->assertSame($pair, $this->pair($this->state()));
    $this->assertSame(self::BUILTIN, $this->container->get('aincient_pages.catalog')->for('landing')->pluginId('testimonials'));

    // Other keys keep their merge behaviour: a tones publish leaves pairs alone.
    $this->save(['tones' => ['inverted']]);
    $this->assertSame(self::BUILTIN, $this->config('aincient_pages.site_constraint')->get('pairs.testimonials.use'));

    // An empty object clears the choice.
    $this->save(['pairs' => (object) []]);
    $this->assertSame([], $this->config('aincient_pages.site_constraint')->get('pairs'));
    $this->assertSame(self::PACK, $this->pair($this->state())['use']);
  }

  /**
   * The choice for a pack that is not installed now waits for it, also when the
   * others are cleared.
   */
  public function testTheChoiceForAnAbsentPackIsKept(): void {
    $away = ['use' => 'away_pack:quote', 'per_kind' => TRUE];
    $here = ['use' => self::BUILTIN, 'per_kind' => FALSE];
    $stored = fn(): array => $this->config('aincient_pages.site_constraint')->get('pairs');
    $this->config('aincient_pages.site_constraint')->set('pairs', ['quote' => $away])->save();
    $this->save(['pairs' => ['testimonials' => $here]]);
    $this->assertSame(['quote' => $away, 'testimonials' => $here], $stored());
    $this->save(['pairs' => (object) []]);
    $this->assertSame(['quote' => $away], $stored());
  }

  /**
   * Each bad write is refused with a named message and stores nothing.
   */
   #[DataProvider('badWrites')]
  public function testBadWritesAreRefused(array $pairs, string $message): void {
    $result = $this->save(['pairs' => $pairs]);
    $this->assertSame(422, $result['status']);
    $this->assertStringContainsString($message, $result['error']);
    $this->assertNull($this->config('aincient_pages.site_constraint')->get('pairs'));
  }

  public static function badWrites(): array {
    return [
      'not a pair' => [['hero' => ['use' => 'atelier:hero', 'per_kind' => FALSE]], '"hero" is not a same-name pair'],
      'unknown name' => [['nope' => ['use' => 'atelier:nope', 'per_kind' => FALSE]], '"nope" is not a same-name pair'],
      'use not one of the pair' => [['testimonials' => ['use' => 'acme:testimonials', 'per_kind' => FALSE]], 'must name one of'],
      'use missing' => [['testimonials' => ['per_kind' => FALSE]], 'must name one of'],
      'short use' => [['testimonials' => ['use' => 'testimonials', 'per_kind' => FALSE]], 'must name one of'],
      'per_kind missing' => [['testimonials' => ['use' => self::BUILTIN]], 'per_kind for "testimonials" must be true or false'],
      'per_kind not boolean' => [['testimonials' => ['use' => self::BUILTIN, 'per_kind' => 'yes']], 'per_kind for "testimonials" must be true or false'],
    ];
  }

  public function testPairsMustBeAnObject(): void {
    $result = $this->save(['pairs' => 'testimonials']);
    $this->assertSame(422, $result['status']);
    $this->assertStringContainsString('pairs must be an object', $result['error']);
  }

  /**
   * A refusal leaves the rest of the same request unapplied (nothing saved).
   */
  public function testRefusalStoresNothingFromTheSameRequest(): void {
    $result = $this->save(['components' => ['newsletter'], 'pairs' => ['hero' => ['use' => 'atelier:hero', 'per_kind' => FALSE]]]);
    $this->assertSame(422, $result['status']);
    $this->assertNull($this->config('aincient_pages.site_constraint')->get('components'));
  }

  /**
   * m4-e3: converge's full config import, from a sync set that has never heard
   * of `pairs`, leaves the choice alone and the agent still gets the chosen one.
   */
  public function testChoiceSurvivesAFullConfigImport(): void {
    $this->save(['pairs' => ['testimonials' => ['use' => self::BUILTIN, 'per_kind' => TRUE]]]);
    $catalog = $this->container->get('aincient_pages.catalog');
    $this->assertStringNotContainsString('One big customer quote, centred.', $catalog->for('landing')->manifest());

    // The sync set: everything active EXCEPT the site constraint, plus one
    // real change so the import has work to do (proves it actually ran).
    $active = $this->container->get('config.storage');
    $sync = new MemoryStorage();
    foreach ($active->getAllCollectionNames() as $collection) {
      $sync->createCollection($collection)->deleteAll();
    }
    foreach (array_merge([StorageInterface::DEFAULT_COLLECTION], $active->getAllCollectionNames()) as $collection) {
      $from = $active->createCollection($collection);
      $to = $sync->createCollection($collection);
      foreach ($from->listAll() as $name) {
        if ($name !== 'aincient_pages.site_constraint') {
          $to->write($name, $from->read($name));
        }
      }
    }
    $this->assertFalse($sync->exists('aincient_pages.site_constraint'));
    $system = $sync->read('system.site');
    $system['name'] = 'Imported by converge';
    $sync->write('system.site', $system);

    $storage = $this->container->get('config.import_transformer')->transform($sync);
    $comparer = new StorageComparer($storage, $active);
    $this->assertTrue($comparer->createChangelist()->hasChanges());
    $this->assertNotContains('aincient_pages.site_constraint', $comparer->getChangelist('delete'), 'The fence keeps the constraint out of the deletions.');
    $importer = new ConfigImporter(
      $comparer,
      $this->container->get('event_dispatcher'),
      $this->container->get('config.manager'),
      $this->container->get('lock'),
      $this->container->get('config.typed'),
      $this->container->get('module_handler'),
      $this->container->get('module_installer'),
      $this->container->get('theme_handler'),
      $this->container->get('string_translation'),
      $this->container->get('extension.list.module'),
      $this->container->get('extension.list.theme'),
    );
    $importer->import();
    $this->container->get('config.factory')->reset();

    $this->assertSame('Imported by converge', $this->config('system.site')->get('name'), 'The import ran.');
    $this->assertSame(['testimonials' => ['use' => self::BUILTIN, 'per_kind' => TRUE]], $this->config('aincient_pages.site_constraint')->get('pairs'), 'The choice survived the full import.');

    $catalog->reset();
    $this->container->get('cache_tags.invalidator')->invalidateTags(['config:core.extension']);
    $catalog->reset();
    $landing = $catalog->for('landing');
    $this->assertSame(self::BUILTIN, $landing->pluginId('testimonials'));
    $this->assertStringNotContainsString('One big customer quote, centred.', $landing->manifest(), 'The agent is still offered the chosen one.');
  }

  /**
   * B1: a pair-free state is unchanged apart from an empty `pairs` list.
   */
  public function testPairFreeSiteGetsAnEmptyPairsList(): void {
    // Uninstall runs other modules' uninstall hooks against the entity tables.
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->container->get('module_installer')->uninstall(['atelier_test_pair_pack']);
    $this->container->get('aincient_pages.catalog')->reset();
    $state = $this->state();
    $this->assertSame([], $state['pairs']);
    $this->assertSame(1, count(array_keys($state)) - count(array_keys(array_diff_key($state, ['pairs' => 1]))));
  }

}
