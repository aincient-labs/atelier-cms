<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_content\Unit;

use Drupal\aincient_studio_content\Plugin\AiCapability\PreviewPage;
use Drupal\Tests\UnitTestCase;

/**
 * The 0576 link rule's pure parts: "did the user type this path" and the note.
 *
 * The end-to-end rule (a dead path left empty unless typed) is covered in the
 * kernel PreviewPageLinkWarningsTest.
 *
 * @group aincient
 */
final class PreviewPageLinkRuleTest extends UnitTestCase {

  public function testMentionsMatchesWholePathsOnly(): void {
    $this->assertTrue(PreviewPage::mentions('link it to /tickets, thanks', '/tickets'));
    $this->assertTrue(PreviewPage::mentions('Link to /Tickets', '/tickets'), 'Case-insensitive.');
    $this->assertTrue(PreviewPage::mentions('use /events/2026 please', '/events/2026'));
    $this->assertTrue(PreviewPage::mentions('(/tickets)', '/tickets'));
    $this->assertFalse(PreviewPage::mentions('a "Get tickets" button', '/tickets'), 'The word is not the path.');
    $this->assertFalse(PreviewPage::mentions('link to /tickets-2026', '/tickets'), 'A longer path is another path.');
    $this->assertFalse(PreviewPage::mentions('link to /events/tickets', '/tickets'), 'A sub-path elsewhere is not it.');
    $this->assertFalse(PreviewPage::mentions('see example.com/tickets', '/tickets'), 'Part of another host.');
    $this->assertFalse(PreviewPage::mentions('anything', '/'), 'The front page is never "typed" by accident.');
  }

  public function testNoteCombinesRefusalAndLinks(): void {
    $this->assertNull(PreviewPage::note('applied', []));
    $links = PreviewPage::note('applied', [['href' => '/tickets', 'at' => 'slides.slides.0.cta_url'], ['href' => '/tickets', 'at' => 'cta.cta_url']]);
    $this->assertStringContainsString('"/tickets"', $links);
    $this->assertSame(1, substr_count($links, '"/tickets"'), 'Each address is named once.');
    $this->assertStringContainsString('find_reference', $links);
    $both = PreviewPage::note('partially_applied', [['href' => '/x', 'at' => 'hero.cta_url']]);
    $this->assertStringContainsString('refused', $both);
    $this->assertStringContainsString('"/x"', $both);
  }

}
