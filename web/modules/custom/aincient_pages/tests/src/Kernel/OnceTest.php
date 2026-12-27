<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_core\Once\Once;
use Drupal\Core\Database\Database;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Work that is done once (docs/requests.md): the service, and pages through it.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class OnceTest extends DraftEngineTestBase {

  use ConsoleCallTrait;

  private const A = '0a51d6a4-3c5e-4b3f-9b1c-0d5a4a7c1e01';
  private const B = '0a51d6a4-3c5e-4b3f-9b1c-0d5a4a7c1e02';

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('aincient_core', [Once::TABLE]);
    $this->container->get('router.builder')->rebuild();
  }

  private function service(): Once {
    return $this->container->get('aincient_core.once');
  }

  private function titles(): array {
    return $this->container->get('database')->query('SELECT [title] FROM {node_field_data} ORDER BY [nid]')->fetchCol();
  }

  private function notes(): int {
    return (int) $this->container->get('database')->query('SELECT COUNT(*) FROM {' . Once::TABLE . '}')->fetchField();
  }

  /**
   * A new page asked for twice is one page, and the second answer is the first.
   */
  public function testAPageIsMadeOnce(): void {
    $anna = $this->editor('anna');
    $body = ['schema' => ['type' => 'landing', 'title' => 'Prices', 'sections' => []]];
    [$status, $first] = $this->console($anna, '/atelier/page/save', $body, self::A);
    $this->assertSame(200, $status, json_encode($first));
    $this->assertSame([200, $first], $this->console($anna, '/atelier/page/save', $body, self::A));
    $this->assertSame(['Prices'], $this->titles());

    // Asked for: only by the one who did it.
    $this->assertSame([200, ['state' => 'done', 'answer' => $first]], $this->console($anna, '/atelier/once/' . self::A, NULL));
    $ben = $this->editor('ben');
    $this->assertSame([200, ['state' => 'unknown']], $this->console($ben, '/atelier/once/' . self::A, NULL));

    // Another number is another page; so is one's own number of somebody else.
    $this->console($anna, '/atelier/page/save', $body, self::B);
    $this->console($ben, '/atelier/page/save', $body, self::A);
    $this->assertSame(['Prices', 'Prices', 'Prices'], $this->titles());

    // Something else under a used number is refused.
    $body['schema']['title'] = 'Contact';
    [$status, $json] = $this->console($anna, '/atelier/page/save', $body, self::A);
    $this->assertSame([409, 'other_number'], [$status, $json['code']]);
    $this->assertCount(3, $this->titles());
  }

  /**
   * Publishing again under the number says what the first one did.
   */
  public function testPublishAgain(): void {
    $anna = $this->editor('anna');
    $node = $this->page();
    $body = ['node_id' => (string) $node->id(), 'base_vid' => (int) $node->getRevisionId()];
    [$status, $first] = $this->console($anna, '/atelier/page/publish', $body, self::A);
    $this->assertSame(200, $status, json_encode($first));
    $this->assertSame([200, $first], $this->console($anna, '/atelier/page/publish', $body, self::A));
    $this->assertSame(409, $this->console($anna, '/atelier/page/publish', $body, self::B)[0], 'Without it, the page has moved on.');
  }

  /**
   * A refusal is not noted: what was wrong may be right by the next time.
   */
  public function testARefusalIsNotNoted(): void {
    $body = ['schema' => ['type' => 'landing', 'title' => ' ', 'sections' => []]];
    $this->assertSame(400, $this->console($this->editor('anna'), '/atelier/page/save', $body, self::A)[0]);
    $this->assertSame(0, $this->notes());
  }

  public function testTheNumber(): void {
    $anna = $this->editor('anna');
    $body = ['schema' => ['type' => 'landing', 'title' => 'Prices', 'sections' => []]];
    $this->assertSame(400, $this->console($anna, '/atelier/page/save', $body, 'seven')[0]);
    $this->assertSame([], $this->titles());
    // A page loaded before the update sends none.
    $this->assertSame(200, $this->console($anna, '/atelier/page/save', $body)[0]);
    $this->assertSame([['Prices'], 0], [$this->titles(), $this->notes()]);
  }

  /**
   * What was done is undone when it ends badly, however it does.
   */
  public function testAllOrNothing(): void {
    $write = function (int $status): JsonResponse {
      $this->page();
      return new JsonResponse(['error' => 'No.'], $status);
    };
    $this->assertSame(409, $this->service()->run(1, self::A, 'f', fn () => $write(409))->getStatusCode());
    $this->assertSame([], $this->titles());
    try {
      $this->service()->run(1, self::A, 'f', function () use ($write): never {
        $write(200);
        throw new \LogicException('Broken.');
      });
      $this->fail('It is told.');
    }
    catch (\LogicException) {
    }
    $this->assertSame([[], 0], [$this->titles(), $this->notes()]);
    $this->assertFalse($this->container->get('database')->inTransaction());
    $this->assertSame(200, $this->service()->run(1, self::A, 'f', fn () => $write(200))->getStatusCode());
    $this->assertSame([['About'], 1], [$this->titles(), $this->notes()]);
  }

  /**
   * While another process is at it, nobody else begins; its end lets the next
   * one in, also when it died.
   */
  public function testWhileItIsBeingDone(): void {
    Database::addConnectionInfo('once_second', 'default', Database::getConnectionInfo('default')['default']);
    $second = Database::getConnection('default', 'once_second');
    $held = $second->startTransaction();
    $second->query('SELECT pg_advisory_xact_lock(hashtextextended(:name, 0))', [':name' => $second->getPrefix() . 'aincient_core.once:1:' . self::A]);

    $work = fn (): JsonResponse => new JsonResponse(['done' => TRUE]);
    $this->assertSame(['state' => 'working'], json_decode($this->service()->ask(1, self::A)->getContent(), TRUE));
    $refused = $this->service()->run(1, self::A, 'f', $work);
    $this->assertSame([409, 'working'], [$refused->getStatusCode(), json_decode($refused->getContent(), TRUE)['code']]);
    $this->assertSame(200, $this->service()->run(1, self::B, 'f', $work)->getStatusCode(), 'Another number does not wait.');

    $held->rollBack();
    $this->assertSame(['state' => 'unknown'], json_decode($this->service()->ask(1, self::A)->getContent(), TRUE));
    $this->assertSame(200, $this->service()->run(1, self::A, 'f', $work)->getStatusCode());
  }

  /**
   * Update 11023 makes the table a new site has; old answers go.
   */
  public function testTheTable(): void {
    $database = $this->container->get('database');
    $columns = fn (): array => $database->query('SELECT column_name, data_type, is_nullable FROM information_schema.columns WHERE table_name = :t ORDER BY ordinal_position', [':t' => $database->getPrefix() . Once::TABLE])->fetchAll(\PDO::FETCH_ASSOC);
    $fresh = $columns();
    $database->schema()->dropTable(Once::TABLE);
    $this->container->get('module_handler')->loadInclude('aincient_core', 'install');
    aincient_core_update_11023();
    aincient_core_update_11023();
    $this->assertSame($fresh, $columns());

    $work = fn (): JsonResponse => new JsonResponse([]);
    $this->service()->run(1, self::A, 'f', $work);
    $this->service()->run(1, self::B, 'f', $work);
    $database->update(Once::TABLE)->fields(['created' => time() - 8 * 86400])->condition('number', self::A)->execute();
    $this->service()->cleanUp();
    // Cron between new code and its update.
    $this->container->get('database')->schema()->renameTable(Once::TABLE, 'elsewhere');
    $this->service()->cleanUp();
    $this->container->get('database')->schema()->renameTable('elsewhere', Once::TABLE);
    $this->assertSame([self::B], $database->query('SELECT [number] FROM {' . Once::TABLE . '}')->fetchCol());
  }

}
