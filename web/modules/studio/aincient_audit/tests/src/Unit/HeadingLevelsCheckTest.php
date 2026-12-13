<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_audit\Unit;

use Drupal\aincient_audit\Check\HeadingLevelsCheck;
use Drupal\Tests\UnitTestCase;

/**
 * The heading-levels rules (atelier-cms#51 slice).
 *
 * @group aincient
 */
final class HeadingLevelsCheckTest extends UnitTestCase {

  /**
   * The rules need neither dependency (PageStore is final, so not mocked).
   */
  private function check(): HeadingLevelsCheck {
    return (new \ReflectionClass(HeadingLevelsCheck::class))->newInstanceWithoutConstructor();
  }

  /**
   * @return list<string>
   */
  private function ids(string $html): array {
    return array_column($this->check()->findingsFor(HeadingLevelsCheck::headings($html)), 'id');
  }

  public function testReadsHeadingsInOrder(): void {
    $this->assertSame([
      ['level' => 1, 'text' => 'Fernway'],
      ['level' => 2, 'text' => 'Our rooms'],
      ['level' => 3, 'text' => 'The loft'],
    ], HeadingLevelsCheck::headings('<section><h1> Fernway </h1></section><h2>Our <em>rooms</em></h2><div><h3>The loft</h3></div>'));
  }

  public function testAWellFormedOutlinePasses(): void {
    $this->assertSame(['headings.ok'], $this->ids('<h1>A</h1><h2>B</h2><h3>C</h3><h2>D</h2>'));
  }

  public function testGoingBackUpSeveralLevelsIsFine(): void {
    $this->assertSame(['headings.ok'], $this->ids('<h1>A</h1><h2>B</h2><h3>C</h3><h4>D</h4><h2>E</h2>'));
  }

  public function testNoMainHeading(): void {
    $this->assertSame(['headings.no_h1'], $this->ids('<h2>A</h2><h3>B</h3>'));
  }

  public function testSeveralMainHeadings(): void {
    $findings = $this->check()->findingsFor(HeadingLevelsCheck::headings('<h1>Welcome</h1><h1>Pricing</h1>'));
    $this->assertSame('headings.many_h1', $findings[0]['id']);
    $this->assertStringContainsString('“Welcome”, “Pricing”', $findings[0]['detail']);
  }

  public function testASkippedLevelIsReportedOncePerJump(): void {
    $this->assertSame(['headings.skip.2-4'], $this->ids('<h1>A</h1><h2>B</h2><h4>C</h4><h2>D</h2><h4>E</h4>'));
  }

  public function testFindingsAreAdvisory(): void {
    foreach ($this->check()->findingsFor(HeadingLevelsCheck::headings('<h2>A</h2><h4>B</h4>')) as $finding) {
      $this->assertSame('warn', $finding['severity']);
      $this->assertSame('structure', $finding['dimension']);
    }
  }

}
