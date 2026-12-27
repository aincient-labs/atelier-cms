<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_content\Kernel;

use Aincient\PageModel\Catalog\AdmissionGate;
use Drupal\aincient_pages\Controller\PageSpikeController;
use Drupal\aincient_studio_content\Controller\PageController;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * A pack's form comes from its own file, and its values stay typed (0667).
 */
#[Group('aincient')]
#[RunTestsInSeparateProcesses]
final class TypedPackFormTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'link', 'menu_link_content', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'atelier_test_typed_pack',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  /**
   * Each control, label and choice as the file declares it.
   */
  public function testTheFormFollowsTheComponentFile(): void {
    $manifest = json_decode((string) PageController::create($this->container)->manifest(new Request())->getContent(), TRUE);
    $entry = array_column($manifest['sections'], NULL, 'component')['timetable'];
    $props = array_column($entry['props'], NULL, 'name');

    $this->assertSame(['Note under the hours', 'multiline', 'One or two sentences.'], [$props['note']['label'], $props['note']['control'], $props['note']['help']]);
    $this->assertSame(['Free seats', 'number', 1, 20], [$props['seats']['label'], $props['seats']['control'], $props['seats']['min'], $props['seats']['max']]);
    $this->assertSame(['booking' => ['true']], $props['seats']['show_when']);
    $this->assertTrue($props['booking']['boolean']);
    $this->assertSame(['Who may come', 'line'], [$props['limit']['label'], $props['limit']['control']], 'A sentence, not our number box.');
    $this->assertSame([['left', 'right'], 'right', 'On the left'], [$props['side']['enum'], $props['side']['default'], $props['side']['options']['left']]);
    $this->assertTrue($props['points']['list']);
    $this->assertSame('[{place,day,open,mood}]', $props['stops']['shape']);
    $this->assertSame(['open'], $props['stops']['boolean_fields']);
    $this->assertSame(['mood' => ['', 'calm', 'busy']], $props['stops']['enum_fields']);
    $this->assertSame(['Place', 'Day', 'Open now', 'How busy'], array_column($props['stops']['fields'], 'label'));
    $this->assertSame(['number', 7], [$props['stops']['fields']['day']['control'], $props['stops']['fields']['day']['max']]);
  }

  /**
   * The assistant reads what the pack says about its own words, and no
   * built-in section gets longer for it.
   */
  public function testTheAssistantReadsThePacksMeanings(): void {
    $manifest = $this->container->get('aincient_pages.catalog')->for('landing')->manifest();
    $this->assertStringContainsString('props: heading, note, seats(integer 1-20), booking(boolean), limit, side(left|right), size(1|2|3), height, fit(tight|loose), page, points:[text], stops:[{place,day(integer 1-7),open(boolean),mood(calm|busy)}]', $manifest);
    $this->assertStringContainsString('meaning: note = a line under the hours; seats = how many seats are free (integer);', $manifest);
    $this->assertSame(1, substr_count($manifest, '    meaning: '));
  }

  /**
   * Text in a typed field is stored typed.
   */
  public function testValuesAreStoredTyped(): void {
    $result = $this->container->get('aincient_pages.store')->applyOps(
      ['type' => 'landing', 'title' => 'Fixture', 'sections' => []],
      [['op' => 'add_section', 'component' => 'timetable', 'props' => $this->untyped()]],
    );
    $this->assertSame([], $result['rejected']);
    $props = $result['schema']['sections'][0]['props'];
    $this->assertSame([20, TRUE, ['Parking', 'Lift']], [$props['seats'], $props['booking'], $props['points']]);
    $this->assertArrayNotHasKey('side', $props, 'A choice the component does not have.');
    $this->assertSame([1, FALSE], [$props['stops'][0]['day'], $props['stops'][0]['open']]);
  }

  /**
   * A page saved before the form knew the types still renders.
   */
  public function testAnOldPageWithTextValuesRenders(): void {
    $compose = new \ReflectionMethod(PageSpikeController::class, 'composeLanding');
    $build = $compose->invoke(PageSpikeController::create($this->container), [
      'type' => 'landing',
      'sections' => [['id' => 'aaaa', 'component' => 'timetable', 'props' => $this->untyped()]],
    ]);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('20 seats', $html);
    $this->assertStringContainsString('<li>Lift</li>', $html);
    $this->assertStringContainsString('Kiel closed', $html);
  }

  /**
   * The pack check has nothing to say about a described form.
   */
  public function testTheFixturePassesThePackCheck(): void {
    $verdicts = AdmissionGate::check($this->container->get('plugin.manager.sdc')->getDefinitions());
    $this->assertSame([], $verdicts['atelier_test_typed_pack:timetable']['errors']);
    $this->assertSame([], $verdicts['atelier_test_typed_pack:timetable']['warnings']);
  }

  private function untyped(): array {
    return [
      'heading' => 'Hours',
      'seats' => '99',
      'booking' => 'yes',
      'side' => 'above',
      'points' => "Parking\n\nLift",
      'stops' => [['id' => 'abcd', 'place' => 'Kiel', 'day' => '1', 'open' => 'false', 'mood' => '']],
    ];
  }

}
