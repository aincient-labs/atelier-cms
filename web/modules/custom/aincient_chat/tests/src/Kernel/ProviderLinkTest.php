<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_chat\Kernel;

use Aincient\Inference\ProviderCall;
use Drupal\aincient_chat\Chat\ProviderFailureSurface;
use Drupal\aincient_core\InstallCapabilities;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * "Reconnect provider" is offered only to people the page lets in.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class ProviderLinkTest extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = ['system', 'user', 'key', 'workflows', 'content_moderation', 'aincient_core', 'atelier', 'aincient_pages', 'aincient_chat'];

  public function testTheLinkFollowsThePagesPermission(): void {
    $this->installEntitySchema('user');
    $this->createUser();
    $action = static fn(): ?array => ProviderFailureSurface::action(ProviderCall::KIND_AUTH, InstallCapabilities::setupUrl(...));
    $this->setCurrentUser($this->createUser(['use aincient operator console']));
    $this->assertNull($action());
    $this->setCurrentUser($this->createUser(['administer site configuration']));
    $this->assertStringEndsWith('/admin/config/aincient/models', $action()['url']);
  }

}
