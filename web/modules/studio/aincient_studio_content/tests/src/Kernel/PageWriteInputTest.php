<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_studio_content\Kernel;

use Drupal\aincient_studio_content\Controller\BlockController;
use Drupal\aincient_studio_content\Controller\PageController;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * A blank page title is a 400, not a 500 from the node's NOT NULL title column
 * (contract suite, lean m1-3). An absent title still defaults.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class PageWriteInputTest extends KernelTestBase {

  protected static $modules = [
    'system',
    'user',
    'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['workflows', 'content_moderation', 'aincient_pages']);
  }

  private function post(string $method, array $body): array {
    $request = Request::create('/atelier/page/' . $method, 'POST', content: json_encode($body));
    $response = PageController::create($this->container)->{$method}($request);
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE)];
  }

  public static function blankTitles(): array {
    return [
      'empty' => [''],
      'whitespace' => ['   '],
      'false' => [FALSE],
    ];
  }

  #[DataProvider('blankTitles')]
  public function testSaveRejectsBlankTitle(mixed $title): void {
    [$status, $body] = $this->post('save', ['schema' => ['type' => 'landing', 'title' => $title]]);
    $this->assertSame(400, $status);
    $this->assertSame('A page needs a title.', $body['error']);
  }

  public static function longTitles(): array {
    return [
      'page title' => ['title', FALSE],
      'teaser title' => ['teaser', FALSE],
      'reusable block' => ['title', TRUE],
    ];
  }

  /**
   * More than the title columns hold is refused in the words an existing page's
   * draft uses, not a 500 from the database (contract suite, 0.46.0).
   */
  #[DataProvider('longTitles')]
  public function testSaveRejectsLongTitle(string $where, bool $block): void {
    $long = str_repeat('ä', 256);
    $body = ['schema' => $where === 'title' ? ['type' => 'landing', 'title' => $long] : ['type' => 'landing', 'title' => 'A page', 'teaser' => ['title' => $long]]];
    $controller = $block ? BlockController::create($this->container) : PageController::create($this->container);
    $response = $controller->save(Request::create('/', 'POST', content: json_encode($body)));
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame('A title can have at most 255 characters.', json_decode((string) $response->getContent(), TRUE)['error']);
  }

  /**
   * `base` is the sent page as the server tidies it, without the ops: what
   * differs between it and `schema` is the agent's, and nothing else.
   */
  public function testApplyAlsoAnswersTheSentPageTidied(): void {
    [$status, $body] = $this->post('apply', [
      'schema' => ['type' => 'landing', 'title' => 'Q&amp;A', 'meta' => ['description' => ' '], 'sections' => []],
      'ops' => [['op' => 'set_meta', 'description' => 'By the agent']],
    ]);
    $this->assertSame(200, $status);
    $this->assertSame(['type' => 'landing', 'title' => 'Q&A', 'sections' => []], $body['base']);
    $this->assertSame($body['base'] + ['meta' => ['description' => 'By the agent']], array_merge($body['base'], $body['schema']));
  }

  public static function outOfRangeDocIds(): array {
    return [
      'past int4' => ['72007470188'],
      'int4 + 1' => [2147483648],
      'zero' => ['0'],
    ];
  }

  /**
   * A preview's `doc.id` past PostgreSQL int4 has no keep set; it used to reach
   * loadHead() and 500 (contract suite, POST /page/preview).
   */
  #[DataProvider('outOfRangeDocIds')]
  public function testPreviewKeepSetIgnoresOutOfRangeDocId(mixed $id): void {
    $keepSet = new \ReflectionMethod(PageController::class, 'previewKeepSet');
    $this->assertSame([], $keepSet->invoke(PageController::create($this->container), ['doc' => ['kind' => 'page', 'id' => $id]], NULL));
  }

}
