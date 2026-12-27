<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_components\Kernel;

use Drupal\aincient_studio_components\Controller\ConstraintController;
use Drupal\aincient_studio_components\Controller\SwapController;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\aincient_pages\Kernel\EditorialWorkflowTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Swap-all through the Components studio seam (D-07, plan B S3.12/S3.13).
 *
 * The service's behaviour per S3 item is proven in aincient_pages'
 * ComponentSwapTest; this covers the routes (same gate as the constraint
 * save, CSRF on the writes), the JSON shapes and the refusals.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class SwapControllerTest extends KernelTestBase {

  use EditorialWorkflowTestTrait;
  use UserCreationTrait;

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
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('aincient_core', ['aincient_draft_document', 'aincient_draft', 'aincient_draft_version', 'aincient_channel', 'aincient_op', 'aincient_draft_actor']);
    $this->installConfig(['system', 'workflows', 'content_moderation', 'aincient_pages']);
    if (NodeType::load('aincient_page') === NULL) {
      NodeType::create(['type' => 'aincient_page', 'name' => 'Page', 'new_revision' => TRUE])->save();
    }
    foreach (['field_page_structure' => 'string_long', 'field_page_content' => 'string_long', 'field_page_type' => 'string'] as $name => $type) {
      if (FieldStorageConfig::loadByName('node', $name) === NULL) {
        FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type])->save();
      }
      if (FieldConfig::loadByName('node', 'aincient_page', $name) === NULL) {
        FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'aincient_page', 'label' => $name])->save();
      }
    }
    $this->setUpEditorialWorkflow(['aincient_page']);
    $this->setUpCurrentUser(['uid' => 2], [
      'access content', 'view any unpublished content', 'view latest version',
      'edit any aincient_page content', 'create aincient_page content',
      'use aincient_editorial transition create_new_draft', 'use aincient_editorial transition publish',
    ]);
  }

  private function controller(): SwapController {
    return SwapController::create($this->container);
  }

  private function json(JsonResponse $response): array {
    return json_decode((string) $response->getContent(), TRUE) + ['status' => $response->getStatusCode()];
  }

  private function post(string $method, string $name, mixed $body): array {
    $request = new Request(content: is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));
    $request->setMethod('POST');
    return $this->json($this->controller()->{$method}($name, $request));
  }

  /**
   * A published landing page holding the pack's testimonials, then the
   * owner picks the built-in through the constraint save.
   */
  private function outdatedPage(): string {
    $store = $this->container->get('aincient_pages.store');
    $id = $store->store(['type' => 'landing', 'title' => 'Proof', 'sections' => [
      ['id' => 'quote01', 'component' => 'testimonials', 'props' => ['heading' => 'Kind words', 'quote' => 'Q', 'author' => 'Ada']],
    ]]);
    $store->publish($id);
    $request = new Request(content: json_encode(['pairs' => ['testimonials' => ['use' => self::BUILTIN, 'per_kind' => FALSE]]], JSON_THROW_ON_ERROR));
    ConstraintController::create($this->container)->save($request);
    return $id;
  }

  /**
   * Usage → preview → apply, with the documented shapes.
   */
  public function testUsagePreviewApply(): void {
    $id = $this->outdatedPage();

    $usage = $this->json($this->controller()->usage('testimonials'));
    $this->assertSame(200, $usage['status']);
    $this->assertSame([self::BUILTIN, self::PACK], $usage['pair']);
    $this->assertSame(['pages' => 1, 'to_switch' => 1], $usage['members'][self::PACK]);
    $this->assertSame(1, $usage['to_switch']);
    $this->assertSame(self::BUILTIN, $usage['kinds']['landing']);

    $get = $this->json($this->controller()->preview('testimonials', new Request(['limit' => '10'])));
    $post = $this->post('preview', 'testimonials', ['limit' => 10, 'offset' => 0]);
    unset($get['status'], $post['status']);
    $this->assertSame($get, $post);
    $this->assertSame(['name', 'total', 'offset', 'limit', 'pages'], array_keys($get));
    $page = $get['pages'][0];
    $this->assertSame(['nid', 'title', 'kind', 'langcodes', 'vid', 'pending_draft', 'sections', 'dropped', 'blockers', 'notes', 'can_apply'], array_keys($page));
    $this->assertSame([['id' => 'quote01', 'from' => self::PACK, 'to' => self::BUILTIN]], $page['sections']);
    $this->assertSame(['en' => ['quote01' => ['author', 'quote']]], $page['dropped']);

    $result = $this->post('apply', 'testimonials', ['pages' => [$id => $page['vid']]]);
    $this->assertSame(200, $result['status']);
    $this->assertSame((int) $id, $result['done'][0]['nid']);
    $this->assertSame(['nid', 'vid', 'state', 'sections', 'pending_draft', 'translations', 'left'], array_keys($result['done'][0]));
    $this->assertSame([], $result['skipped']);
    $this->assertSame([], $result['failed']);

    // Idempotent: the same payload again changes nothing.
    $again = $this->post('apply', 'testimonials', ['pages' => [$id => $page['vid']]]);
    $this->assertSame([], $again['done']);
    $this->assertSame('changed', $again['skipped'][0]['reason']);
    $this->assertSame(0, $this->json($this->controller()->usage('testimonials'))['to_switch']);
  }

  /**
   * Refusals: no pair, bad bodies, more than a batch.
   */
  public function testRefusals(): void {
    $this->assertSame(422, $this->json($this->controller()->usage('hero'))['status']);
    $this->assertSame(422, $this->json($this->controller()->preview('hero', new Request()))['status']);
    $this->assertSame(422, $this->post('apply', 'hero', ['pages' => [1 => 1]])['status']);
    $this->assertSame(422, $this->post('apply', 'testimonials', 'nope')['status']);
    $this->assertSame(422, $this->post('apply', 'testimonials', ['pages' => []])['status']);
    $this->assertSame(422, $this->post('apply', 'testimonials', ['pages' => ['x' => 1]])['status']);
    $this->assertSame(422, $this->post('apply', 'testimonials', ['pages' => [1 => 'v']])['status']);
    $tooMany = $this->post('apply', 'testimonials', ['pages' => array_fill_keys(range(1, 51), 1)]);
    $this->assertSame(422, $tooMany['status']);
    $this->assertStringContainsString('At most 50', $tooMany['error']);
  }

  /**
   * S3.12 — the routes take the constraint save's permission; the writes
   * carry the X-CSRF-Token requirement.
   */
  public function testRoutesShareTheConstraintGate(): void {
    $this->container->get('router.builder')->rebuild();
    $provider = $this->container->get('router.route_provider');
    $gate = $provider->getRouteByName('aincient_studio_components.constraint_save')->getRequirement('_permission');
    foreach (['swap_usage', 'swap_preview', 'swap_apply'] as $route) {
      $this->assertSame($gate, $provider->getRouteByName("aincient_studio_components.$route")->getRequirement('_permission'), $route);
    }
    $this->assertSame('TRUE', $provider->getRouteByName('aincient_studio_components.swap_apply')->getRequirement('_csrf_request_header_token'));
    $this->assertSame('TRUE', $provider->getRouteByName('aincient_studio_components.swap_preview')->getRequirement('_csrf_request_header_token'));
    $this->assertNull($provider->getRouteByName('aincient_studio_components.swap_usage')->getRequirement('_csrf_request_header_token'));
  }

}
