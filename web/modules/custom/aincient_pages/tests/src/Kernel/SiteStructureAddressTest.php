<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\SiteStructure;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\node\Entity\NodeType;
use Drupal\pathauto\Entity\PathautoPattern;
use Drupal\system\Entity\Menu;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Page addresses follow the site structure (DECISIONS 0556, plan M1).
 *
 * The reporter's case (atelier-cms #41): Web design under Services lives at
 * /services/web-design, and every move leaves a 301 from the old address. Also
 * the cascade under a renamed parent, typed and per-language segments, refused
 * reserved segments, and the 0.35.0 update, which must move no address and
 * leave the header alone until the owner runs Update addresses.
 *
 * @group aincient
 * @covers \Drupal\aincient_pages\SiteStructure
 */
#[RunTestsInSeparateProcesses]
final class SiteStructureAddressTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'text', 'link', 'file',
    'language', 'content_translation',
    'token', 'path', 'path_alias', 'pathauto', 'redirect',
    'node', 'workflows', 'content_moderation', 'menu_link_content',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_chat', 'aincient_studio_content', 'aincient_studio_site',
  ];

  use ConsoleCallTrait;
  use EditorialWorkflowTestTrait;
  use UserCreationTrait;

  private SiteStructure $structure;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('menu_link_content');
    $this->installEntitySchema('configurable_language');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'language', 'pathauto']);
    // redirect's install config carries a view (needs views); only its
    // settings matter here: auto_redirect on, 301.
    $this->config('redirect.settings')->setData([
      'auto_redirect' => TRUE,
      'default_status_code' => 301,
      'passthrough_querystring' => TRUE,
      'warning' => FALSE,
      'ignore_admin_path' => TRUE,
      'access_check' => TRUE,
      'route_normalizer_enabled' => TRUE,
    ])->save();
    ConfigurableLanguage::createFromLangcode('de')->save();

    NodeType::create(['type' => 'aincient_page', 'name' => 'AIncient page'])->save();
    ContentLanguageSettings::loadByEntityTypeBundle('node', 'aincient_page')
      ->setLanguageAlterable(TRUE)
      ->setThirdPartySetting('content_translation', 'enabled', TRUE)
      ->save();

    $settings = $this->config('pathauto.settings');
    $settings->set('safe_tokens', array_merge((array) $settings->get('safe_tokens'), ['ain-address']))->save();
    PathautoPattern::create([
      'id' => 'aincient_page',
      'label' => 'AIncient page',
      'type' => 'canonical_entities:node',
      'pattern' => '/[node:ain-address]',
      'selection_criteria' => [],
    ])->save();
    // aincient_pages ships the structure menu in config/optional.
    $this->assertNotNull(Menu::load(SiteStructure::MENU));

    $this->structure = $this->container->get('aincient_pages.site_structure');
  }

  private function page(string $title): ContentEntityInterface {
    $node = $this->container->get('entity_type.manager')->getStorage('node')->create([
      'type' => 'aincient_page',
      'title' => $title,
      'status' => 1,
      'langcode' => 'en',
    ]);
    $node->save();
    return $node;
  }

  private function alias(ContentEntityInterface $node, string $langcode = 'en'): ?string {
    return $this->structure->currentAlias((int) $node->id(), $langcode);
  }

  /**
   * @return array<string, string> source path => redirect target uri
   */
  private function redirects(): array {
    $out = [];
    foreach ($this->container->get('entity_type.manager')->getStorage('redirect')->loadMultiple() as $redirect) {
      $out[$redirect->getSourcePathWithQuery()] = $redirect->getRedirect()['uri'] . ' ' . $redirect->getStatusCode();
    }
    ksort($out);
    return $out;
  }

  /**
   * The page index every page picker reads (0563 m7): structure order with
   * parents, drafts included, and a page outside the structure still listed.
   */
  public function testPageIndexFollowsTheStructure(): void {
    $services = $this->page('Services');
    $web = $this->page('Web design');
    $this->structure->placeUnder($web, (int) $services->id());
    $contact = $this->page('Contact');
    $contact->setUnpublished()->save();
    $loose = $this->page('Loose');
    $this->structure->detach((int) $loose->id());

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(\Drupal\aincient_pages\Controller\ReferenceController::class);
    $pages = json_decode((string) $controller->pages()->getContent(), TRUE)['pages'];
    $byTitle = array_column($pages, NULL, 'title');

    $this->assertSame(['Services', 'Web design', 'Contact', 'Loose'], array_column($pages, 'title'));
    $this->assertSame(['Services'], $byTitle['Web design']['parents']);
    $this->assertSame('entity:node:' . $web->id(), $byTitle['Web design']['token']);
    $this->assertSame($this->alias($web), $byTitle['Web design']['address']);
    $this->assertFalse($byTitle['Contact']['published']);
    $this->assertTrue($byTitle['Services']['published']);
    $this->assertSame([], $byTitle['Loose']['parents']);
  }

  /**
   * A new page lands at the top level of the structure (D-08).
   */
  public function testNewPageLandsAtTopLevel(): void {
    $about = $this->page('About us');
    $tree = $this->structure->tree();
    $this->assertSame([(int) $about->id()], array_column($tree, 'page'));
    $this->assertSame('/about-us', $this->alias($about));
  }

  /**
   * The reporter's case, then a cascade under a renamed parent (D-02, D-03).
   */
  public function testReporterCaseAndCascade(): void {
    $services = $this->page('Services');
    $web = $this->page('Web design');
    $seo = $this->page('SEO');
    $this->assertSame('/web-design', $this->alias($web));

    $moved = $this->structure->publish([
      ['page' => $services->id(), 'children' => [
        ['page' => $web->id(), 'children' => [['page' => $seo->id()]]],
      ]],
    ]);
    $this->assertSame('/services/web-design', $this->alias($web));
    $this->assertSame('/services/web-design/seo', $this->alias($seo));
    $this->assertEqualsCanonicalizing(
      [['/web-design', '/services/web-design'], ['/seo', '/services/web-design/seo']],
      array_map(static fn($m) => [$m['from'], $m['to']], $moved),
    );
    $this->assertSame([
      '/seo' => 'internal:/node/' . $seo->id() . ' 301',
      '/web-design' => 'internal:/node/' . $web->id() . ' 301',
    ], $this->redirects());

    // Renaming Services moves every page under it, each with a 301.
    $services->setTitle('Our services')->save();
    $this->assertSame('/our-services', $this->alias($services));
    $this->assertSame('/our-services/web-design', $this->alias($web));
    $this->assertSame('/our-services/web-design/seo', $this->alias($seo));
    $redirects = $this->redirects();
    $this->assertSame('internal:/node/' . $web->id() . ' 301', $redirects['/services/web-design']);
    $this->assertSame('internal:/node/' . $seo->id() . ' 301', $redirects['/services/web-design/seo']);
    $this->assertSame('internal:/node/' . $services->id() . ' 301', $redirects['/services']);

    // The owner types a segment: only that page and its children move.
    $this->structure->publish([
      ['page' => $services->id(), 'children' => [
        ['page' => $web->id(), 'segments' => ['en' => 'Webdesign'], 'children' => [['page' => $seo->id()]]],
      ]],
    ]);
    $this->assertSame('/our-services', $this->alias($services));
    $this->assertSame('/our-services/webdesign', $this->alias($web));
    $this->assertSame('/our-services/webdesign/seo', $this->alias($seo));

    // Deleting a parent lifts its children one level, with a 301.
    $web->delete();
    $this->assertSame('/our-services/seo', $this->alias($seo));
    $this->assertSame([(int) $services->id()], array_column($this->structure->tree(), 'page'));
    $this->assertSame((int) $seo->id(), $this->structure->tree()[0]['children'][0]['page']);
  }

  /**
   * The preview lists what a draft will move before anything is saved.
   */
  public function testPreviewListsMovesWithoutSaving(): void {
    $services = $this->page('Services');
    $web = $this->page('Web design');
    $preview = $this->structure->preview([
      ['page' => $services->id(), 'children' => [['page' => $web->id()]]],
    ]);
    $this->assertSame([[
      'page' => (int) $web->id(),
      'langcode' => 'en',
      'title' => 'Web design',
      'from' => '/web-design',
      'to' => '/services/web-design',
    ]], $preview);
    $this->assertSame('/web-design', $this->alias($web));
    $this->assertSame([], $this->redirects());
  }

  /**
   * Each translation has its own segment, from its own title until typed (C-07).
   */
  public function testTranslationsHaveTheirOwnSegments(): void {
    $services = $this->page('Services');
    $web = $this->page('Web design');
    $services->addTranslation('de', ['title' => 'Leistungen'])->save();
    $web->addTranslation('de', ['title' => 'Webgestaltung'])->save();
    $this->structure->publish([
      ['page' => $services->id(), 'children' => [
        ['page' => $web->id(), 'segments' => ['de' => 'webdesign']],
      ]],
    ]);
    $this->assertSame('/services/web-design', $this->alias($web));
    $this->assertSame('/leistungen/webdesign', $this->alias($web, 'de'));
    $this->assertSame('/leistungen', $this->alias($services, 'de'));
  }

  /**
   * Reserved words and system addresses are refused as top-level segments.
   */
  public function testReservedSegmentsAreRefused(): void {
    $page = $this->page('Atelier');
    // A title on a reserved word is suffixed by pathauto, as before.
    $this->assertSame('/atelier-0', $this->alias($page));
    foreach (['atelier', 'aincient', 'user'] as $segment) {
      try {
        $this->structure->publish([['page' => $page->id(), 'segments' => ['en' => $segment]]]);
        $this->fail("The segment '$segment' must be refused at the top level.");
      }
      catch (\InvalidArgumentException $e) {
        $this->assertStringContainsString($segment, $e->getMessage());
      }
    }
    // Below another page the word is not reserved.
    $parent = $this->page('Company');
    $this->structure->publish([['page' => $parent->id(), 'children' => [['page' => $page->id(), 'segments' => ['en' => 'atelier']]]]]);
    $this->assertSame('/company/atelier', $this->alias($page));
  }

  /**
   * The 0.35.0 update moves no address and leaves the header alone (D-06,
   * C-02); Update addresses then lists and applies every move.
   */
  public function testUpdateChangesNoAddressUntilUpdateAddresses(): void {
    // A site from before the update: no structure, flat addresses, a header
    // that nests Web design under Services.
    Menu::load(SiteStructure::MENU)->delete();
    $this->structure->reset();
    $services = $this->page('Services');
    $web = $this->page('Web design');
    $contact = $this->page('Contact');
    $links = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $top = $links->create(['menu_name' => 'main', 'title' => 'Services', 'link' => ['uri' => 'entity:node/' . $services->id()], 'weight' => 0]);
    $top->save();
    $links->create(['menu_name' => 'main', 'title' => 'Web design', 'link' => ['uri' => 'internal:/web-design'], 'parent' => 'menu_link_content:' . $top->uuid()])->save();
    $links->create(['menu_name' => 'main', 'title' => 'Blog', 'link' => ['uri' => 'https://example.com/blog'], 'weight' => 1])->save();
    $headerBefore = $this->headerSnapshot();
    $aliasesBefore = [$this->alias($services), $this->alias($web), $this->alias($contact)];

    $this->container->get('module_handler')->loadInclude('aincient_pages', 'install');
    aincient_pages_update_10021();
    $this->structure->reset();

    $this->assertFalse($this->structure->nested());
    $this->assertFalse($this->config("aincient_pages.chrome")->get("header.breadcrumbs"));
    $this->assertSame($headerBefore, $this->headerSnapshot());
    $this->assertSame($aliasesBefore, [$this->alias($services), $this->alias($web), $this->alias($contact)]);
    $tree = $this->structure->tree();
    $this->assertSame([(int) $services->id(), (int) $contact->id()], array_column($tree, 'page'));
    $this->assertSame([(int) $web->id()], array_column($tree[0]['children'], 'page'));

    // Saving pages after the update still moves nothing.
    $web->setTitle('Web design')->save();
    $services->save();
    $this->assertSame($aliasesBefore, [$this->alias($services), $this->alias($web), $this->alias($contact)]);
    $this->assertSame([], $this->redirects());

    // Update addresses lists the one move, then applies it with a 301.
    $preview = $this->structure->previewNested();
    $this->assertSame([['/web-design', '/services/web-design']], array_map(static fn($m) => [$m['from'], $m['to']], $preview));
    $this->assertSame('/web-design', $this->alias($web), 'The preview saves nothing.');
    $this->structure->applyNested();
    $this->assertTrue($this->structure->nested());
    $this->assertSame('/services/web-design', $this->alias($web));
    $this->assertSame(['/web-design' => 'internal:/node/' . $web->id() . ' 301'], $this->redirects());
    $this->assertSame($headerBefore, $this->headerSnapshot());
  }

  /**
   * The sitemap order is the structure's, parents before children (m2-5).
   */
  public function testSitemapOrderFollowsTheStructure(): void {
    $a = $this->page('Alpha');
    $b = $this->page('Beta');
    $c = $this->page('Gamma');
    $this->structure->publish([
      ['page' => $c->id(), 'children' => [['page' => $a->id()]]],
      ['page' => $b->id()],
    ]);
    $this->assertSame([(int) $c->id() => 0, (int) $a->id() => 1, (int) $b->id() => 2], $this->structure->order());
    // Pages outside the structure (any other node) keep their order, after.
    $this->assertSame([$c->id(), $a->id(), $b->id(), '99'], $this->structure->sortNids(['99', $a->id(), $b->id(), $c->id()]));
  }

  /**
   * @return list<array{string, string, string, int}>
   */
  private function headerSnapshot(): array {
    $out = [];
    foreach ($this->container->get('entity_type.manager')->getStorage('menu_link_content')->loadByProperties(['menu_name' => 'main']) as $link) {
      $out[] = [$link->getTitle(), (string) $link->get('link')->uri, (string) $link->get('parent')->value, (int) $link->get('weight')->value];
    }
    return $out;
  }

  /** What happens when an address is saved. */
  private ?\Closure $onAlias = NULL;

  #[Hook('path_alias_presave')]
  public function aliasSaved(): void {
    ($this->onAlias ?? static fn() => NULL)();
  }

  /**
   * Update addresses that fails halfway is offered again, for what is left.
   */
  public function testUpdateAddressesCanBeRepeatedAfterAFailure(): void {
    $this->container->get('state')->set(SiteStructure::STATE_NESTED, FALSE);
    $services = $this->page('Services');
    $web = $this->page('Web design');
    $seo = $this->page('SEO');
    $this->structure->placeUnder($web, (int) $services->id());
    $this->structure->placeUnder($seo, (int) $services->id());
    $this->assertCount(2, $this->structure->previewNested());

    $saves = 0;
    $this->onAlias = static function () use (&$saves): void {
      if (++$saves === 2) {
        throw new \RuntimeException('The database went away.');
      }
    };
    try {
      $this->structure->applyNested();
      $this->fail('The failure is passed on.');
    }
    catch (\Throwable $e) {
      $this->assertStringContainsString('The database went away.', $e->getMessage());
    }
    $this->onAlias = NULL;

    $this->assertFalse($this->structure->nested());
    $this->assertCount(1, $this->structure->previewNested());
    $this->structure->applyNested();
    $this->assertTrue($this->structure->nested());
    $this->assertSame(['/services/web-design', '/services/seo'], [$this->alias($web), $this->alias($seo)]);
  }

  /**
   * The same from Navigation: what would move is shown first, moves nothing,
   * and needs the permission.
   */
  public function testAddressesFromNavigation(): void {
    $this->installSchema('aincient_core', ['aincient_once']);
    $this->container->get('router.builder')->rebuild();
    $this->createUser();
    $anna = $this->createUser(['use aincient studio globals', 'access content']);
    $services = $this->page('Services');
    $web = $this->page('Web design');
    $tree = ['tree' => [['page' => (int) $services->id(), 'children' => [['page' => (int) $web->id()]]]]];
    [$status, $said] = $this->console($anna, '/atelier/structure/preview', $tree);
    $this->assertSame([200, ['/services/web-design']], [$status, array_column($said['moves'] ?? [], 'to')], json_encode($said));
    $this->assertSame(400, $this->console($anna, '/atelier/structure/preview', [])[0]);

    // A site from before 0.35.0: its addresses wait for the button.
    $this->container->get('state')->set(SiteStructure::STATE_NESTED, FALSE);
    $this->structure->placeUnder($web, (int) $services->id());
    [, $said] = $this->console($anna, '/atelier/structure/update-addresses', NULL);
    $this->assertSame([FALSE, 1], [$said['nested'], count($said['moves'])]);
    $this->assertSame('/web-design', $this->alias($web));
    [$status, $said] = $this->console($anna, '/atelier/structure/update-addresses', []);
    $this->assertSame([200, 1], [$status, count($said['moves'])]);
    $this->assertSame('/services/web-design', $this->alias($web));

    $this->expectException(AccessDeniedHttpException::class);
    $this->console($this->createUser(['access content']), '/atelier/structure/update-addresses', []);
  }

  /**
   * A visitor who looks at an old address during the publish does not switch
   * its redirect off for good.
   */
  public function testVisitorDuringPublishDoesNotLoseTheRedirect(): void {
    $services = $this->page('Services');
    $web = $this->page('Web design');
    $this->structure->placeUnder($web, (int) $services->id());
    $cid = 'redirect_prefix_list:services';
    $cache = $this->container->get('cache.default');
    $cache->delete($cid);

    $transaction = $this->container->get('database')->startTransaction();
    $this->structure->publish([
      ['page' => (int) $services->id(), 'segments' => [], 'children' => []],
      ['page' => (int) $web->id(), 'segments' => [], 'children' => []],
    ]);
    // The visitor cannot see the redirect yet and notes that there is none.
    $cache->set($cid, FALSE);
    unset($transaction);

    $this->assertSame('/web-design', $this->alias($web));
    $this->assertTrue($this->container->get('redirect.prefix_list')->hasRedirectsWithPrefix('services/web-design'));
  }

  /**
   * "Add page here": the page and its place are kept together, or neither, and
   * asked for twice it is one page.
   */
  public function testAddPageHere(): void {
    $this->installSchema('aincient_core', ['aincient_once']);
    $this->installEntitySchema('content_moderation_state');
    $this->setUpEditorialWorkflow(['aincient_page']);
    foreach (['field_page_structure', 'field_page_content'] as $name) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string_long', 'translatable' => TRUE])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name])->save();
    }
    $this->container->get('router.builder')->rebuild();
    $this->createUser();
    $anna = $this->createUser(['use aincient studio globals', 'use aincient studio content', 'create aincient_page content', 'access content', 'use aincient_editorial transition create_new_draft']);
    $services = $this->page('Services');
    $pages = fn (): array => $this->container->get('database')->query('SELECT [title] FROM {node_field_data} ORDER BY [nid]')->fetchCol();

    $body = ['title' => 'Web design', 'parent' => (int) $services->id()];
    $number = '0a51d6a4-3c5e-4b3f-9b1c-0d5a4a7c1e01';
    [$status, $first] = $this->console($anna, '/atelier/structure/add-page', $body, $number);
    $this->assertSame(200, $status, json_encode($first));
    [, $second] = $this->console($anna, '/atelier/structure/add-page', $body, $number);
    $this->assertSame($first, $second);
    $this->assertSame(['Services', 'Web design'], $pages());

    [$status, $json] = $this->console($anna, '/atelier/structure/add-page', ['title' => 'Lost', 'parent' => 999], '0a51d6a4-3c5e-4b3f-9b1c-0d5a4a7c1e02');
    $this->assertSame(409, $status, json_encode($json));
    $this->assertSame(['Services', 'Web design'], $pages(), 'No page without its place.');
  }

}
