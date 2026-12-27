<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_chat\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aincient_core\Traits\UpdateImportTrait;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Every update switches the component packs off and on again: a role gets back
 * what it may do in them (0684).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class OwnRolesPackTest extends KernelTestBase {

  use UpdateImportTrait;

  private const STUDIO = 'use aincient studio aincient_pack_studio_test';
  private const WAITING = 'aincient_core.role_permissions_waiting';

  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'key', 'aincient_core', 'workflows', 'content_moderation',
    'atelier', 'aincient_pages', 'aincient_chat', 'aincient_pack_studio_test', 'contextual', 'aincient_roles_test',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user']);
    Role::create(['id' => 'content_editor', 'label' => 'Content editor'])->save();
    $this->shipWhatIsThere();
    $this->shipWithout('aincient_pack_studio_test');
    $this->shipWithout('aincient_roles_test');
    $this->shipWithout('contextual');
    Role::create(['id' => 'intern', 'label' => 'Intern'])->save();
    foreach (['intern', 'content_editor'] as $id) {
      Role::load($id)->grantPermission(self::STUDIO)->grantPermission('use roles test')->grantPermission('access user profiles')->save();
    }
  }

  private function assertPermissions(array $expected, string $id): void {
    \Drupal::entityTypeManager()->getStorage('user_role')->resetCache();
    $this->assertEqualsCanonicalizing($expected, Role::load($id)->getPermissions());
  }

  public function testTwoPacksOneAfterTheOther(): void {
    $this->update();
    $this->assertPermissions(['access user profiles'], 'intern');
    \Drupal::service('module_installer')->install(['aincient_roles_test']);
    $this->assertPermissions(['access user profiles', 'use roles test'], 'intern');
    \Drupal::service('module_installer')->install(['aincient_pack_studio_test']);
    foreach (['intern', 'content_editor'] as $id) {
      $this->assertPermissions(['access user profiles', 'use roles test', self::STUDIO], $id);
    }
    $this->assertSame([], \Drupal::state()->get(self::WAITING));
  }

  /**
   * Killed after the import, or a pack that did not start: imported once more.
   */
  public function testASecondImportBeforeThePacksAreBack(): void {
    $this->update();
    $this->update();
    \Drupal::service('module_installer')->install(['aincient_pack_studio_test', 'aincient_roles_test']);
    $this->assertPermissions(['access user profiles', 'use roles test', self::STUDIO], 'intern');
  }

  public function testANewRoleOfTheSameNameInheritsNothing(): void {
    $this->update();
    Role::load('intern')->delete();
    Role::create(['id' => 'intern', 'label' => 'Another one'])->save();
    \Drupal::service('module_installer')->install(['aincient_roles_test']);
    $this->assertPermissions([], 'intern');
  }

  /**
   * A module the pack needs, which we do not ship, comes back with it as well.
   */
  public function testAModuleThePackRequires(): void {
    Role::load('intern')->grantPermission('access contextual links')->save();
    $this->update();
    \Drupal::service('module_installer')->install(['aincient_roles_test']);
    $this->assertPermissions(['access contextual links', 'access user profiles', 'use roles test'], 'intern');
  }

  /**
   * What we retire from core does not come back when an owner switches it on.
   */
  public function testAModuleOfCoreIsNotRemembered(): void {
    \Drupal::service('module_installer')->install(['help']);
    Role::load('intern')->grantPermission('access help pages')->save();
    $this->update();
    \Drupal::service('module_installer')->install(['help']);
    $this->assertPermissions(['access user profiles'], 'intern');
  }

}
