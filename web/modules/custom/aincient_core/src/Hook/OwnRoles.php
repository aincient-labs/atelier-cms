<?php

declare(strict_types=1);

namespace Drupal\aincient_core\Hook;

use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Config\ConfigImporterEvent;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Config\StorageTransformEvent;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\user\Entity\Role;
use Drupal\user\PermissionHandlerInterface;
use Drupal\user\RoleInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps the owner's roles through the import of every update (0677, 0684).
 *
 * A role we do not ship stays as it is. A role we ship gets our permissions and
 * keeps the ones the owner added. So a release cannot take a role or one of its
 * permissions away by leaving it out of config/sync: that needs an update hook.
 *
 * Core refuses the whole import when a role depends on something that goes away
 * with it, so exactly those permissions are left out.
 *
 * Off where we develop ($settings['aincient_keep_roles'] = FALSE): there an
 * import has to show what config/sync says, or the next export undoes it.
 */
final class OwnRoles implements EventSubscriberInterface {

  /**
   * Permissions of modules an import switched off: role => module => names.
   */
  private const WAITING = 'aincient_core.role_permissions_waiting';

  private const PREFIX = 'user.role.';

  public function __construct(
    private readonly StorageInterface $active,
    private readonly StateInterface $state,
    private readonly ModuleExtensionList $modules,
    // Absent only where the user module is, which is in tests.
    private readonly ?PermissionHandlerInterface $permissions = NULL,
  ) {}

  public static function getSubscribedEvents(): array {
    return [
      // After config_ignore (-100): what it puts back exists after the import.
      ConfigEvents::STORAGE_TRANSFORM_IMPORT => ['keepRoles', -200],
      ConfigEvents::IMPORT_VALIDATE => 'rememberPermissions',
    ];
  }

  public function keepRoles(StorageTransformEvent $event): void {
    $source = $event->getStorage()->createCollection(StorageInterface::DEFAULT_COLLECTION);
    $modules = $source->read('core.extension')['module'] ?? [];
    if (!$modules || !$this->permissions || !Settings::get('aincient_keep_roles', TRUE)) {
      return;
    }
    $active = $this->active->createCollection(StorageInterface::DEFAULT_COLLECTION);
    $definitions = $this->permissions->getPermissions();
    $existing = array_flip($source->listAll());
    $stays = static function (string $permission) use ($definitions, $modules, $existing): bool {
      $definition = $definitions[$permission] ?? NULL;
      return $definition && isset($modules[$definition['provider']])
        && !array_diff_key(array_flip($definition['dependencies']['module'] ?? []), $modules)
        && !array_diff_key(array_flip($definition['dependencies']['config'] ?? []), $existing);
    };

    foreach ($active->listAll(self::PREFIX) as $name) {
      $role = $active->read($name);
      $shipped = $source->read($name);
      $kept = array_values(array_filter($role['permissions'], $stays));
      if (!$shipped) {
        // Core checks the dependencies as written, so never the old ones.
        $role['third_party_settings'] = array_intersect_key($role['third_party_settings'] ?? [], $modules);
        $source->write($name, $this->with(array_filter($role, fn($value, $key) => $key !== 'third_party_settings' || $value, ARRAY_FILTER_USE_BOTH), $kept, $definitions));
        $this->keepCompanions($event->getStorage(), $name, $role['id']);
        continue;
      }
      // Another uuid would delete the role and take it from every account.
      $merged = array_replace($shipped, ['uuid' => $role['uuid']]);
      if ($added = array_diff($kept, $shipped['permissions'])) {
        $merged = $this->with($merged, [...$shipped['permissions'], ...$added], $definitions, $shipped['dependencies'] ?? []);
      }
      if ($merged !== $shipped) {
        $source->write($name, $merged);
      }
    }
  }

  /**
   * Notes the permissions that go only because their pack is switched off.
   *
   * The import switches every component pack off, and converge.sh switches it on
   * again right after, with the modules it requires. Any other module of core or
   * contrib is gone for good, and what it allowed as well.
   */
  public function rememberPermissions(ConfigImporterEvent $event): void {
    $all = $event->getConfigImporter()->getExtensionChangelist('module', 'uninstall');
    $packs = array_filter($all, fn(string $module): bool => !preg_match('#^core/|(^|/)contrib/#', $this->modules->getPath($module)));
    // What a pack requires comes back with it, wherever it is from.
    $list = $this->modules->getList();
    $off = array_filter($all, static fn(string $module): bool => in_array($module, $packs, TRUE)
      || array_any($packs, static fn(string $pack): bool => isset($list[$pack]->requires[$module])));
    if (!$off || !$this->permissions) {
      return;
    }
    $definitions = $this->permissions->getPermissions();
    $waiting = $this->state->get(self::WAITING, []);
    foreach ($this->active->listAll(self::PREFIX) as $name) {
      $role = $this->active->read($name);
      foreach ($role['permissions'] as $permission) {
        $needs = [$definitions[$permission]['provider'] ?? '', ...$definitions[$permission]['dependencies']['module'] ?? []];
        foreach ($definitions[$permission]['dependencies']['config'] ?? [] as $config) {
          $needs = [...$needs, ...$this->active->read($config)['dependencies']['module'] ?? [], ...$this->active->read($config)['dependencies']['enforced']['module'] ?? []];
        }
        foreach (array_intersect($off, $needs) as $module) {
          $waiting[$role['id']][$module][$permission] = $permission;
        }
      }
    }
    if ($waiting) {
      $this->state->set(self::WAITING, $waiting);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for user_role.
   *
   * A new role of the same name must not inherit anything.
   */
  #[Hook('user_role_delete')]
  public function forgetRole(RoleInterface $role): void {
    $waiting = $this->state->get(self::WAITING, []);
    if (isset($waiting[$role->id()])) {
      unset($waiting[$role->id()]);
      $this->state->set(self::WAITING, $waiting);
    }
  }

  /**
   * Implements hook_modules_installed().
   */
  #[Hook('modules_installed')]
  public function givePermissionsBack(array $modules, bool $is_syncing): void {
    $waiting = $this->state->get(self::WAITING, []);
    if (!$waiting || $is_syncing || !$this->permissions) {
      return;
    }
    $definitions = $this->permissions->getPermissions();
    foreach ($waiting as $id => $by_module) {
      $back = array_merge([], ...array_values(array_map('array_values', array_intersect_key($by_module, array_flip($modules)))));
      $role = $back ? Role::load($id) : NULL;
      if ($role) {
        foreach (array_intersect($back, array_keys($definitions)) as $permission) {
          $role->grantPermission($permission);
        }
        $role->save();
      }
      $waiting[$id] = array_diff_key($by_module, array_flip($modules));
    }
    $this->state->set(self::WAITING, array_filter($waiting));
  }

  /**
   * A role with these permissions, and with the dependencies core gives it.
   */
  private function with(array $role, array $permissions, array $definitions, array $known = []): array {
    unset($known['enforced']);
    $needs = [$known, ['module' => array_keys($role['third_party_settings'] ?? [])]];
    foreach ($permissions as $permission) {
      // One we only just ship has no definition yet; its module is in $known.
      $needs[] = ['module' => array_filter([$definitions[$permission]['provider'] ?? NULL])];
      $needs[] = $definitions[$permission]['dependencies'] ?? [];
    }
    $dependencies = array_filter(array_map(static function (array $names): array {
      // Core leaves out the role's own module.
      $names = array_values(array_diff(array_unique($names), ['user']));
      sort($names, SORT_FLAG_CASE);
      return $names;
    }, array_merge_recursive(...$needs)));
    ksort($dependencies);
    if (isset($role['dependencies']['enforced'])) {
      $dependencies['enforced'] = $role['dependencies']['enforced'];
    }
    sort($permissions);
    // The import compares the order of the keys as well.
    return array_replace($role, ['dependencies' => $dependencies, 'permissions' => $permissions]);
  }

  /**
   * Keeps an own role's translations and its two actions on the people list.
   */
  private function keepCompanions(StorageInterface $source, string $name, string $id): void {
    foreach (["system.action.user_add_role_action.$id", "system.action.user_remove_role_action.$id"] as $action) {
      if (($data = $this->active->read($action)) && !$source->exists($action)) {
        $source->write($action, $data);
      }
    }
    foreach ($this->active->getAllCollectionNames() as $collection) {
      if ($data = $this->active->createCollection($collection)->read($name)) {
        $source->createCollection($collection)->write($name, $data);
      }
    }
  }

}
