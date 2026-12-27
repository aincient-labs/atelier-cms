<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_core\Kernel;

use Drupal\Core\Config\StorageComparer;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aincient_core\Traits\UpdateImportTrait;
use Drupal\node\Entity\NodeType;
use Drupal\system\Entity\Action;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * An update imports what we ship: the owner's roles stay, and ours only gain
 * (0677, 0684).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class OwnRolesTest extends KernelTestBase {

  use UpdateImportTrait;

  protected static $modules = ['system', 'user', 'key', 'field', 'text', 'filter', 'node', 'dblog', 'contextual', 'aincient_core'];

  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'filter', 'node']);
    Role::create(['id' => 'content_editor', 'label' => 'Content editor', 'permissions' => ['access content']])->save();
    $this->shipWhatIsThere();
  }

  private function ship(string $id, array $permissions): void {
    $name = "user.role.$id";
    $this->shipped->write($name, ['permissions' => $permissions] + $this->shipped->read($name));
  }

  public function testAnOwnRoleStaysAndSoDoTheAccounts(): void {
    Role::create(['id' => 'intern', 'label' => 'Intern', 'permissions' => ['access content', 'access user profiles']])->save();
    $anna = User::create(['name' => 'anna', 'status' => 1, 'roles' => ['intern']]);
    $anna->save();
    $this->container->get('config.storage')->createCollection('language.de')->write('user.role.intern', ['label' => 'Praktikum']);
    // As the role form makes them.
    foreach (['add', 'remove'] as $verb) {
      Action::create(['id' => "user_{$verb}_role_action.intern", 'type' => 'user', 'label' => $verb, 'configuration' => ['rid' => 'intern'], 'plugin' => "user_{$verb}_role_action"])->save();
    }
    $actions = $this->container->get('config.storage')->listAll('system.action.user_');
    $this->assertContains('system.action.user_add_role_action.intern', $actions);
    $this->update();
    $this->assertSame($actions, $this->container->get('config.storage')->listAll('system.action.user_'));
    $this->assertEqualsCanonicalizing(['access content', 'access user profiles'], Role::load('intern')?->getPermissions());
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $this->assertTrue(User::load($anna->id())->hasRole('intern'));
    $this->assertSame(['label' => 'Praktikum'], $this->container->get('config.storage')->createCollection('language.de')->read('user.role.intern'));
  }

  public function testARoleWeShipKeepsWhatWasAddedAndGetsWhatIsNew(): void {
    Role::load('content_editor')->grantPermission('access user profiles')->save();
    $this->ship('content_editor', ['access content', 'view own unpublished content']);
    $this->update();
    $this->assertEqualsCanonicalizing(['access content', 'access user profiles', 'view own unpublished content'], Role::load('content_editor')->getPermissions());
  }

  /**
   * Ours under the same name, made anew: it must not leave the accounts.
   */
  public function testARoleOfTheSameNameKeepsItsAccounts(): void {
    $bert = User::create(['name' => 'bert', 'status' => 1, 'roles' => ['content_editor']]);
    $bert->save();
    $this->shipped->write('user.role.content_editor', ['uuid' => '6c6ac1ca-b3f9-4222-9042-2fc63d2fd881'] + $this->shipped->read('user.role.content_editor'));
    $this->update();
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $this->assertTrue(User::load($bert->id())->hasRole('content_editor'));
  }

  /**
   * What goes away with the update takes its permission along; the rest of the
   * role stays and the import is not refused.
   */
  public function testAPermissionOfSomethingThatGoesAwayDoesNotStopTheUpdate(): void {
    NodeType::create(['type' => 'old', 'name' => 'Old'])->save();
    foreach (['intern', 'content_editor'] as $id) {
      $role = Role::load($id) ?? Role::create(['id' => $id, 'label' => $id]);
      $role->grantPermission('access content')->grantPermission('access site reports')->grantPermission('create old content')->grantPermission('access user profiles')->save();
    }
    $this->shipWithout('dblog');
    // A module of ours that provides a permission is gone.
    $this->config('user.role.intern')->set('permissions', [...Role::load('intern')->getPermissions(), 'nobody knows this'])->save();
    $this->update();
    foreach (['intern', 'content_editor'] as $id) {
      $this->assertNotContains('create old content', Role::load($id)->getPermissions());
      $this->assertNotContains('nobody knows this', Role::load($id)->getPermissions());
      $this->assertContains('access user profiles', Role::load($id)->getPermissions());
    }
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('dblog'));
  }

  /**
   * An import that repeats itself has nothing to do.
   */
  public function testTheNextStartFindsNothingToImport(): void {
    Role::create(['id' => 'intern', 'label' => 'Intern', 'permissions' => ['access user profiles', 'access content']])->save();
    Role::load('content_editor')->grantPermission('access user profiles')->grantPermission('administer nodes')->save();
    // A role tied to a module by hand.
    Role::create(['id' => 'tied', 'label' => 'Tied', 'permissions' => ['administer nodes'], 'dependencies' => ['enforced' => ['module' => ['node']]]])->save();
    $this->update();
    // As core writes them itself.
    foreach (['intern', 'content_editor', 'tied'] as $id) {
      Role::load($id)->save();
    }
    $this->assertContains('access user profiles', Role::load('intern')->getPermissions());
    $this->assertContains('access user profiles', Role::load('content_editor')->getPermissions());
    $comparer = new StorageComparer($this->container->get('config.import_transformer')->transform($this->shipped), $this->container->get('config.storage'));
    $this->assertSame(['create' => [], 'update' => [], 'delete' => [], 'rename' => []], $comparer->createChangelist()->getChangelist());
  }

  /**
   * A permission that moved to another module, and settings of one that leaves.
   */
  public function testOldDependenciesDoNotStopTheUpdate(): void {
    Role::create(['id' => 'intern', 'label' => 'Intern', 'permissions' => ['access user profiles']])->save();
    // Written past the schema check: no module here has settings for a role.
    $storage = $this->container->get('config.storage');
    $storage->write('user.role.intern', [
      'dependencies' => ['module' => ['contextual', 'dblog', 'user']],
      'third_party_settings' => ['contextual' => ['a' => 'b']],
    ] + $storage->read('user.role.intern'));
    $this->shipWithout('dblog');
    $this->shipWithout('contextual');
    $this->update();
    $role = Role::load('intern');
    $this->assertSame(['access user profiles'], $role->getPermissions());
    $this->assertSame([], $role->getDependencies());
  }

  /**
   * Where we develop, an import does what config/sync says.
   */
  public function testADevelopmentSiteShowsWhatWasTakenAway(): void {
    $this->setSetting('aincient_keep_roles', FALSE);
    Role::load('content_editor')->grantPermission('access user profiles')->save();
    $this->update();
    $this->assertSame(['access content'], Role::load('content_editor')->getPermissions());
  }

}
