<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\ChromeRepository;
use Drupal\aincient_pages\Controller\ChromeController;
use Drupal\aincient_pages\MenuRepository;
use Drupal\aincient_pages\SiteIdentity;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The clobber-trap guard for the studio-seam split (DECISIONS 0372).
 *
 * After the split, three surfaces persist through ONE shared endpoint —
 * /atelier/chrome/save — each sending only its OWN slice: Identity the
 * guidelines/logo/logo-knobs, Navigation & Pages the menus/routing/arrangement,
 * Settings the site email + privacy. This proves the save MERGES by provided
 * key: publishing one surface's partial payload leaves every other surface's
 * fields untouched. If save ever regressed to replace-semantics, these fail.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class ChromePartialSaveMergeTest extends KernelTestBase {

  protected static $modules = [
    'system',
    'user',
    'link',
    'menu_link_content',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('menu_link_content');
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function controller(): ChromeController {
    return ChromeController::create($this->container);
  }

  private function identity(): SiteIdentity {
    return $this->container->get('aincient_pages.site_identity');
  }

  private function chrome(): ChromeRepository {
    return $this->container->get('aincient_pages.chrome_repository');
  }

  private function menus(): MenuRepository {
    return $this->container->get('aincient_pages.menu_repository');
  }

  /** POST a JSON slice to ChromeController::save(), made from what is saved. */
  private function save(array $slice): JsonResponse {
    $slice += ['from' => $this->chrome()->all() + ['site' => $this->identity()->site()]];
    $request = Request::create('/atelier/chrome/save', 'POST', [], [], [], [], json_encode($slice));
    return $this->controller()->save($request);
  }

  /** Seed a full, mixed chrome state across all three surfaces' concerns. */
  private function seedFullState(): void {
    // Identity slice.
    $this->identity()->update(['name' => 'Lumen', 'tagline' => 'Light, organised'], '© 2026 Lumen');
    $this->identity()->setLogo('media:11');
    $this->identity()->setFavicon('media:12');
    // Settings + routing slices (both live on identity.site).
    $this->identity()->updateSite(['mail' => 'hello@lumen.test']);
    // Arrangement (Navigation) + logo knobs (Identity) both live on chrome.
    $this->chrome()->update([
      'header' => ['nav_alignment' => 'center', 'logo_size' => 'small'],
      'footer' => ['layout' => 'stacked'],
    ]);
    // A menu (Navigation).
    $this->menus()->sync('main', [
      ['title' => 'About', 'url' => '/about', 'enabled' => TRUE],
    ]);
  }

  /**
   * Publishing ONLY the Settings slice (mail) leaves Identity, logo knobs,
   * arrangement and the menu intact.
   */
  public function testSettingsSliceDoesNotClobberOtherSurfaces(): void {
    $this->seedFullState();

    $this->save(['identity' => ['site' => ['mail' => 'ops@lumen.test']]]);

    // The one field it owns changed.
    $this->assertSame('ops@lumen.test', $this->identity()->site()['mail']);

    // Everything the OTHER surfaces own is untouched.
    $this->assertSame('Lumen', $this->identity()->name());
    $this->assertSame('© 2026 Lumen', $this->identity()->footerNote());
    $this->assertSame('media:11', $this->identity()->logo());
    $this->assertSame('media:12', $this->identity()->favicon());
    $this->assertSame('center', $this->chrome()->header()['nav_alignment']);
    $this->assertSame('small', $this->chrome()->header()['logo_size']);
    $this->assertSame('stacked', $this->chrome()->footer()['layout']);
    $tree = $this->menus()->tree('main');
    $this->assertCount(1, $tree);
    $this->assertSame('About', $tree[0]['title']);
  }

  /**
   * Two people change the same setting: the second is told, and nothing of
   * theirs is published, not even what nobody else touched.
   */
  public function testASettingSomebodyElseChangedMeanwhileIsNotOverwritten(): void {
    $this->seedFullState();
    $seen = ['from' => $this->chrome()->all() + ['site' => $this->identity()->site()]];
    $this->assertSame(200, $this->save(['identity' => ['site' => ['mail' => 'anna@lumen.test']]] + $seen)->getStatusCode());

    $mine = ['chrome' => ['footer' => ['layout' => 'inline']], 'identity' => ['site' => ['mail' => 'ben@lumen.test']]];
    $said = $this->save($mine + $seen);
    $this->assertSame(409, $said->getStatusCode());
    $answer = json_decode((string) $said->getContent(), TRUE);
    $this->assertSame('changed', $answer['code']);
    $this->assertSame('anna@lumen.test', $answer['identity']['site']['mail']);
    $this->assertSame('anna@lumen.test', $this->identity()->site()['mail']);
    $this->assertSame('stacked', $this->chrome()->footer()['layout']);

    // Having seen it, the person may publish theirs.
    $this->assertSame(200, $this->save($mine)->getStatusCode());
    $this->assertSame('ben@lumen.test', $this->identity()->site()['mail']);
  }

  /**
   * The header and the footer likewise; other settings, or the same value, are
   * no clash.
   */
  public function testOnlyTheSameSettingWithAnotherValueIsAClash(): void {
    $this->seedFullState();
    $seen = ['from' => $this->chrome()->all() + ['site' => $this->identity()->site()]];
    $layout = static fn(string $value): array => ['chrome' => ['footer' => ['layout' => $value]]] + $seen;
    $this->assertSame(200, $this->save($layout('inline'))->getStatusCode());
    $this->assertSame(200, $this->save($layout('inline'))->getStatusCode());
    $this->assertSame(200, $this->save(['chrome' => ['header' => ['nav_alignment' => 'start']]] + $seen)->getStatusCode());
    $this->assertSame(200, $this->save(['identity' => ['site' => ['mail' => 'ops@lumen.test']]] + $seen)->getStatusCode());
    $this->chrome()->update(['footer' => ['layout' => 'stacked']]);
    $this->assertSame(200, $this->save($layout('inline'))->getStatusCode());
    $this->chrome()->update(['header' => ['nav_alignment' => 'center']]);
    $this->assertSame(200, $this->save(['chrome' => ['header' => ['nav_alignment' => 'start']]] + $seen)->getStatusCode());
    $this->chrome()->update(['header' => ['nav_alignment' => 'end']]);
    $this->assertSame(409, $this->save(['chrome' => ['header' => ['nav_alignment' => 'start']]] + $seen)->getStatusCode());
  }

  /**
   * Somebody else published while this one waited for its turn: what this
   * request had read before is not what is saved now.
   */
  public function testAChangeMadeWhileWaitingIsAClash(): void {
    $this->seedFullState();
    $seen = $this->identity()->site();
    $saved = $this->container->get('config.storage')->read(SiteIdentity::CONFIG);
    $saved['site']['mail'] = 'anna@lumen.test';
    // Past the config cache, as from another server process.
    $this->container->get('database')->update('config')->fields(['data' => serialize($saved)])->condition('name', SiteIdentity::CONFIG)->execute();
    $this->assertSame(409, $this->save(['identity' => ['site' => ['mail' => 'ben@lumen.test']], 'from' => ['site' => $seen]])->getStatusCode());
  }

  /**
   * The answer was lost and the console sends the same again: the site itself
   * tidied the value, nobody else changed it.
   */
  public function testTheSamePublishAgainIsNoClash(): void {
    $this->seedFullState();
    $again = ['identity' => ['site' => ['mail' => ' ops@lumen.test ']], 'from' => ['site' => ['mail' => 'hello@lumen.test']]];
    $this->assertSame(200, $this->save($again)->getStatusCode());
    $this->assertSame(200, $this->save($again)->getStatusCode());
    // But not once somebody else has.
    $this->identity()->updateSite(['mail' => 'anna@lumen.test']);
    $this->assertSame(409, $this->save($again)->getStatusCode());
  }

  /**
   * A tab from before the update does not say what it started from.
   */
  public function testATabFromBeforeTheUpdateLoadsAgain(): void {
    $this->seedFullState();
    $said = $this->save(['identity' => ['site' => ['mail' => 'ops@lumen.test']], 'from' => []]);
    $this->assertSame(422, $said->getStatusCode());
    $this->assertSame('reload', json_decode((string) $said->getContent(), TRUE)['code']);
    $this->assertSame('hello@lumen.test', $this->identity()->site()['mail']);
  }

  /**
   * What would be thrown away is not called published.
   */
  public function testAnAddressThatIsNoneIsRefusedAndNothingPublished(): void {
    $this->seedFullState();
    $said = $this->save(['chrome' => ['footer' => ['layout' => 'columns']], 'identity' => ['site' => ['mail' => 'ops@']]]);
    $this->assertSame(422, $said->getStatusCode());
    $this->assertStringContainsString('ops@', json_decode((string) $said->getContent(), TRUE)['error']);
    $this->assertSame('hello@lumen.test', $this->identity()->site()['mail']);
    $this->assertSame('stacked', $this->chrome()->footer()['layout']);
    $this->assertSame(422, $this->save(['identity' => ['site' => ['front' => 'media:3']]])->getStatusCode());
    // Empty is the shipped default.
    $this->assertSame(200, $this->save(['identity' => ['site' => ['mail' => '']]])->getStatusCode());
  }

  /**
   * The Identity slice is published with the shared brand draft (0671): what it
   * writes leaves the Settings email, the routing, the arrangement and the menu
   * intact, and other fields of its own too.
   */
  public function testIdentitySliceDoesNotClobberOtherSurfaces(): void {
    $this->seedFullState();

    $this->identity()->replace(['name' => 'Aurora', 'logo' => 'media:99']);
    $this->chrome()->update(['header' => ['logo_size' => 'large']]);

    // Identity's own fields changed.
    $this->assertSame('Aurora', $this->identity()->name());
    $this->assertSame('media:99', $this->identity()->logo());
    $this->assertSame('large', $this->chrome()->header()['logo_size']);

    // Untouched guidelines merge (tagline survives a name-only payload).
    $this->assertSame('Light, organised', $this->identity()->guidelines()['tagline']);
    // The other surfaces' fields survive.
    $this->assertSame('hello@lumen.test', $this->identity()->site()['mail']);
    $this->assertSame('center', $this->chrome()->header()['nav_alignment']);
    $this->assertSame('stacked', $this->chrome()->footer()['layout']);
    $tree = $this->menus()->tree('main');
    $this->assertCount(1, $tree);
    $this->assertSame('About', $tree[0]['title']);
  }

  /**
   * A menu is saved whole. Made from an older one, it would delete the links
   * that somebody else added since.
   */
  public function testAMenuMadeFromAnOlderOneIsRefused(): void {
    $this->seedFullState();
    $read = json_decode((string) $this->controller()->manifest()->getContent(), TRUE);
    $mine = [...$read['menus']['main'], ['title' => 'Mine', 'url' => '/mine', 'enabled' => TRUE]];
    $theirs = [...$read['menus']['main'], ['title' => 'Theirs', 'url' => '/theirs', 'enabled' => TRUE]];
    $titles = fn(): array => array_column($this->menus()->tree('main'), 'title');

    $this->assertSame(200, $this->save(['menus' => ['main' => $theirs], 'versions' => $read['menu_versions']])->getStatusCode());
    $refused = $this->save(['menus' => ['main' => $mine], 'identity' => ['site' => ['front' => 'entity:node:1']], 'versions' => $read['menu_versions']]);
    $answer = json_decode((string) $refused->getContent(), TRUE);
    $this->assertSame([409, 'changed'], [$refused->getStatusCode(), $answer['code']]);
    $this->assertSame(['About', 'Theirs'], array_column($answer['menus']['main'], 'title'));
    $this->assertSame(['About', 'Theirs'], $titles());
    $this->assertSame('', (string) $this->identity()->site()['front'], 'All or nothing.');

    $mine = [...$answer['menus']['main'], ['title' => 'Mine', 'url' => '/mine', 'enabled' => TRUE]];
    $this->assertSame(200, $this->save(['menus' => ['main' => $mine], 'versions' => $answer['menu_versions']])->getStatusCode());
    $this->assertSame(['About', 'Theirs', 'Mine'], $titles());

    // The answer was lost, and the same publish comes again: it is done.
    $again = $this->save(['menus' => ['main' => $mine], 'versions' => $answer['menu_versions']]);
    $this->assertSame([200, ['About', 'Theirs', 'Mine']], [$again->getStatusCode(), array_column(json_decode((string) $again->getContent(), TRUE)['menus']['main'], 'title')]);
    $this->assertCount(3, $titles());

    // The footer was not touched by anybody: its version still holds.
    $this->assertSame(200, $this->save(['menus' => ['footer' => []], 'versions' => ['footer' => $read['menu_versions']['footer']]])->getStatusCode());
    // A tab from before the update does not say what its menu was made from.
    $old = $this->save(['menus' => ['main' => []]]);
    $this->assertSame([422, 'reload'], [$old->getStatusCode(), json_decode((string) $old->getContent(), TRUE)['code']]);
    $this->assertSame(['About', 'Theirs', 'Mine'], $titles());
  }

}
