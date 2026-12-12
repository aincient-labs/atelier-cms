<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tripwire: adding a capability re-opens the deferred taint-gate question.
 *
 * The attachment taint + tool gate (DECISIONS 0368) is DEFERRED, and safely so:
 * the gate only matters once the AI has an autonomous path to an irreversible or
 * outward-facing action, and today it does not — every Atelier capability is
 * reversible/internal (preview, propose, read, draft edit, generate a draft),
 * and publish/export/mail/delete are HUMAN actions, not agent tools. So there is
 * nothing to gate, and wiring a runtime gate now would protect nothing.
 *
 * The risk in deferring a security control is that it rots into a silent hole:
 * someone later adds a `PublishPage` or `SendEmail` capability and there is no
 * gate AND no alarm. This test IS the alarm. It freezes the current capability
 * roster; adding or removing a capability fails it, forcing a conscious pass over
 * the question the failure message asks. No Drupal bootstrap — it reads the
 * plugin files off disk, so it cannot be defeated by container state.
 *
 * Studio modules (web/modules/studio, DECISIONS 0430) are ours and may own
 * capabilities, so the roster guard watches both tiers.
 */
#[Group('aincient_core')]
final class CapabilityRosterTaintGuardTest extends UnitTestCase {

  /**
   * The capabilities that exist today, ALL reviewed as taint-safe.
   *
   * Taint-safe = reversible AND internal: it makes no change a person cannot
   * trivially undo, and emits nothing outward-facing or irreversible (no publish
   * to the live site, no export off disk, no mail, no delete, no third-party
   * send). A read-only capability qualifies by definition.
   *
   * @var array<int, string>
   */
  private const REVIEWED_TAINT_SAFE = [
    'BrandPicker',
    'FindReference',
    'GenerateAltText',
    'GenerateImage',
    'ListPages',
    'OnboardingPanel',
    'PreviewBrand',
    'PreviewChrome',
    'PreviewPage',
    'ProposeBrandStatus',
    // Stages a component-governance change in the Components studio draft;
    // the human publishes it after the impact list. Writes nothing, never a
    // pack (DECISIONS 0455, P2). Taint-safe.
    'ProposeComponentConstraint',
    'ProposeDesignTokens',
    'ProposeMediaName',
    // The Navigation agent's menu + special-page tool (DECISIONS 0563 m6):
    // checks proposed links and special pages WITHOUT writing and emits a card;
    // the owner's Apply only stages them in the room's draft, and the owner's
    // Publish makes them live. Taint-safe.
    'ProposeNavigation',
    // The Redirects agent's change tool (DECISIONS 0560, room:D-05): checks
    // proposed adds/edits/deletes against the store's rules WITHOUT writing and
    // emits a card; the owner's Apply saves them through the room's routes under
    // the owner's permission. A hostile missing-address path can at worst put a
    // wrong row in a card a person reviews. Taint-safe.
    'ProposeRedirects',
    // Read-only docs search + page read over the docs SHIPPED in this release
    // (aincient_core/docs), not fetched: our own text, so nothing tainted
    // enters the model through them (plans/docs-search.md D5). Taint-safe.
    'ReadDocsPage',
    'ReadMetaTags',
    // Read-only: the missing-addresses log. Its paths are visitor-typed (outside
    // text), JSON-quoted, capped and labelled as data; the only tool they can
    // steer is ProposeRedirects, which writes nothing. Taint-safe.
    'ReadMissingAddresses',
    // Read-only: one page of the site's redirects. Taint-safe.
    'ReadRedirects',
    'ResetPreview',
    // Routing-only: emits a `logo_handoff` card that deep-links to Identity →
    // Logo when an attached image is meant as the logo/favicon. It PLACES
    // nothing — no field write, no upload, no media — so it is reversible AND
    // internal (DECISIONS 0372, Phase 3). Taint-safe.
    'RouteLogoImage',
    'RunPageAudit',
    'SearchDocs',
    'StudioTour',
  ];

  /**
   * The capability roster is frozen; a change must reconfirm the taint decision.
   */
  public function testCapabilityRosterIsUnchangedSinceTheTaintReview(): void {
    // From tests/src/Unit up to web/modules: Unit → src → tests → aincient_core
    // → custom → modules. Both of our tiers, custom and studio (two globs:
    // GLOB_BRACE is not portable).
    $tiers = dirname(__DIR__, 5);
    $found = [];
    $files = array_merge(
      glob($tiers . '/custom/*/src/Plugin/AiCapability/*.php') ?: [],
      glob($tiers . '/studio/*/src/Plugin/AiCapability/*.php') ?: [],
    );
    foreach ($files as $file) {
      $found[] = basename($file, '.php');
    }
    sort($found);

    $expected = self::REVIEWED_TAINT_SAFE;
    sort($expected);

    $message = <<<'TXT'
The Atelier capability roster changed since the taint-gate review (DECISIONS 0368).

If you ADDED a capability: decide whether it is taint-safe (reversible AND internal
— a preview, proposal, read, draft edit, or draft generation). If it can publish to
the live site, export off disk, send mail, delete, or otherwise take an irreversible
or outward-facing action, it is NOT taint-safe: the attachment taint + tool gate
(deferred in 0368) must be built and wired BEFORE that capability ships — an
attachment can carry a prompt injection that drives the agent to call it. If it is
taint-safe, add its class short name to REVIEWED_TAINT_SAFE here.

If you REMOVED a capability: drop it from REVIEWED_TAINT_SAFE.
TXT;

    $this->assertSame($expected, $found, $message);
  }

}
