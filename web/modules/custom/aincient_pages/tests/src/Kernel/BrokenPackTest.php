<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\Hook\ComponentRequirements;
use Drupal\aincient_pages\Theme\ComponentLibraryTrial;
use Drupal\aincient_pages\Theme\TolerantComponentDiscovery;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Filesystem\Filesystem;

/**
 * One component file that cannot be read costs that component, never the
 * pages, the console and every other component.
 *
 * @group aincient_pages
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class BrokenPackTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'options', 'filter', 'file', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'atelier_test_broken_pack',
  ];

  private const LEFT_OUT = [
    'torn', 'words', 'misfit', 'overrides-text', 'replaces-list', 'own-id', 'own-provider', 'empty', 'no-fields',
    'list', 'group-list', 'fields-text', 'no-template', 'css-group', 'js-weight', 'header-text', 'no-license',
    'class-list', 'override', 'moved-files', 'bare-dependency', 'attributes-text',
    'js-type', 'deprecated-list',
  ];

  /**
   * Not right either, but a live site shows them. Core names them to
   * developers only.
   */
  private const SHOWN_LIVE = ['field-text', 'js-bare', 'license-text', 'moved-text'];

  /**
   * With PHP's assertions, as here, and without them, as on a live site: core
   * checks more with them.
   *
   * @return array<string, array{int}>
   */
  public static function assertions(): array {
    return ['development' => [1], 'live' => [0]];
  }

  #[DataProvider('assertions')]
  public function testTheOtherComponentsStay(int $assertions): void {
    // Where php.ini switches them off for good, only the live case can run.
    if (ini_get('zend.assertions') !== '-1') {
      ini_set('zend.assertions', (string) $assertions);
    }
    elseif ($assertions === 1) {
      $this->markTestSkipped('PHP runs without assertions here.');
    }
    $manager = $this->container->get('plugin.manager.sdc');
    $definitions = $manager->getDefinitions();
    $this->assertArrayHasKey('atelier:hero', $definitions);
    foreach (self::LEFT_OUT as $left_out) {
      $this->assertArrayNotHasKey("atelier_test_broken_pack:$left_out", $definitions);
      $this->assertArrayHasKey("atelier_test_broken_pack:$left_out", $manager->leftOut());
    }
    if ($assertions === 0) {
      $this->assertCount(count(self::LEFT_OUT), $manager->leftOut());
      foreach (self::SHOWN_LIVE as $shown) {
        $this->assertArrayHasKey("atelier_test_broken_pack:$shown", $definitions);
      }
    }
    // What core does for every page: each component, then each library.
    $this->assertCount(count($definitions), $manager->getAllComponents());
    $libraries = $this->container->get('library.discovery')->getLibrariesByExtension('core');
    $this->assertArrayHasKey('components.atelier_test_broken_pack--fine', $libraries);
    // Core writes name and address into the joined file.
    $license = $libraries['components.atelier_test_broken_pack--license-text']['license'] ?? ['name' => 'MIT', 'url' => ''];
    $this->assertSame(['MIT', ''], [$license['name'], $license['url']]);
    $this->assertTrue($this->container->get('aincient_pages.catalog')->for('landing')->isPlaceable('hero'));
  }

  public function testTheOwnerIsTold(): void {
    $rows = $this->container->get(ComponentRequirements::class)->runtimeRequirements();
    $row = $rows['aincient_pages_components'] ?? [];
    $text = (string) $this->container->get('renderer')->renderInIsolation($row['description']);
    foreach (self::LEFT_OUT as $left_out) {
      $this->assertStringContainsString("atelier_test_broken_pack:$left_out", $text);
    }
    $this->assertStringNotContainsString('atelier_test_broken_pack:fine', $text);
  }

  public function testThePackCheckNamesThem(): void {
    $report = $this->container->get('aincient_pages.pack_validator')->validate('atelier_test_broken_pack');
    $said = json_encode($report, JSON_UNESCAPED_SLASHES);
    foreach (self::LEFT_OUT as $left_out) {
      $this->assertStringContainsString("atelier_test_broken_pack:$left_out", $said);
    }
  }

  /**
   * On its own: core warns about this one while it makes the component.
   */
  public function testADependencyThatIsNoText(): void {
    $trial = new ComponentLibraryTrial($this->container->get('stream_wrapper_manager'), $this->container->get('library.libraries_directory_file_finder'));
    $trial->read('components.a--b', ['css' => ['component' => ['a.css' => []]], 'dependencies' => ['core/jquery']]);
    $this->expectException(\TypeError::class);
    $trial->read('components.a--b', ['css' => ['component' => ['a.css' => []]], 'dependencies' => [['core/jquery']]]);
  }

  /**
   * Files and folders the site may not read.
   */
  public function testWhatCannotBeOpened(): void {
    // A real folder, with real permissions.
    $dir = sys_get_temp_dir() . '/' . $this->randomMachineName();
    foreach (['good', 'shut', 'closed'] as $name) {
      mkdir("$dir/$name", 0777, TRUE);
      file_put_contents("$dir/$name/$name.component.yml", "name: $name\n");
    }
    $expected = [];
    chmod("$dir/shut/shut.component.yml", 0);
    chmod("$dir/closed", 0);
    // For root every file is open.
    if (!is_readable("$dir/closed")) {
      array_push($expected, 'pack:shut', 'pack:closed');
    }
    $left_out = [];
    $found = (new TolerantComponentDiscovery(['pack' => $dir], static function (string $id, string $why) use (&$left_out): void {
      $left_out[$id] = $why;
    }))->getDefinitions();
    chmod("$dir/closed", 0777);
    (new Filesystem())->remove($dir);
    $this->assertArrayHasKey('pack:good', $found);
    $this->assertEqualsCanonicalizing($expected, array_keys($left_out));
    $this->assertSame([], array_intersect_key($found, $left_out));
  }

}
