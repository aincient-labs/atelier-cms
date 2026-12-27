<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Kernel;

use Drupal\aincient_core\Drush\Commands\SharedDraftsCommands;
use Drupal\aincient_core\Hook\SharedDraftsRequirement;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\KernelTests\KernelTestBase;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Every install and upgrade makes the pages ready for shared drafts.
 *
 * @group aincient_core
 */
#[RunTestsInSeparateProcesses]
final class SharedDraftsPreparationTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'aincient_core'];

  private int $prepared = 0;

  private bool $fails = FALSE;

  #[Hook('aincient_shared_drafts_prepare')]
  public function prepare(): void {
    if ($this->fails) {
      throw new \LogicException('Not ready.');
    }
    $this->prepared++;
  }

  /**
   * It runs at every upgrade. A site that was ready once is told apart from one
   * that never was: the first fails its upgrade, the second only warns (0656).
   */
  public function testItSaysWhetherAnEarlierRunWorked(): void {
    $say = function (): array {
      $command = SharedDraftsCommands::create($this->container);
      $output = new BufferedOutput();
      $command->setInput(new ArrayInput([]));
      $command->setOutput($output);
      $command->setLogger(new DrushLoggerManager());
      return [$command->prepare(), trim($output->fetch())];
    };
    $warned = fn(): bool => str_contains(json_encode($this->container->get(SharedDraftsRequirement::class)->runtimeRequirements()['aincient_core_shared_drafts']['description']['#items'] ?? []), 'prepare-shared-drafts');
    $this->installSchema('aincient_core', ['aincient_draft_document', 'aincient_draft', 'aincient_op']);
    $this->fails = TRUE;
    $this->assertSame([1, 'Not ready.'], $say());
    $this->assertTrue($warned());
    $this->fails = FALSE;
    $this->assertSame([0, 'The pages are ready for shared drafts.'], $say());
    $this->assertFalse($warned());
    $this->assertSame([0, 'The pages are ready for shared drafts.'], $say());
    $this->assertSame(2, $this->prepared);
    $this->fails = TRUE;
    $this->assertSame([1, 'Not ready; an earlier run was.'], $say());
    $this->assertFalse($warned());
  }

  /**
   * The drafts of a page are locked by who publishes: the shipped reviewer.
   */
  public function testTheReviewerMayStartANewDraft(): void {
    $role = static fn(string $id): array => \Drupal\Component\Serialization\Yaml::decode((string) file_get_contents(DRUPAL_ROOT . "/../config/sync/user.role.$id.yml"))['permissions'];
    $this->assertContains('start new shared draft', $role('content_reviewer'));
    $this->assertNotContains('start new shared draft', $role('content_editor'));
  }

}
