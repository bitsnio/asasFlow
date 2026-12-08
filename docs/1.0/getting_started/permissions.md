# Roles & Permissions

---

- [Overview](#overview)
- [Permission Naming Convention](#naming-convention)
- [Facade & Service Reference](#api-reference)
    - [Syncing Menu Permissions (`syncPermissions`)](#sync-permissions)
    - [Listing Permissions (`getAllPermissions` / `getDefinitions`)](#list-permissions)
    - [Creating Module-Based Roles (`createRoleWithModuleBasedPermissions`)](#create-module-role)
    - [Reading & Formatting Role Permissions (`getRolePermissions`)](#get-role-permissions)
    - [Updating, Adding & Revoking Role Permissions](#modify-role-permissions)
    - [Assigning Roles to Users (`assignRoleToUsers`)](#assign-roles-to-users)
    - [Route Permission Resolution (`getRequiredPermission`)](#route-permission)
    - [Cache Management (`clearCache`)](#clear-cache)
- [Multi-Tenancy & Super Admin Behavior](#tenancy-and-super-admin)
- [Seeding Roles Across Modules](#seeding-roles)

<a name="overview"></a>
## Overview

AsasFlow builds on top of `spatie/laravel-permission` (guard `api` by default) using each module's `config/menu.php` as the single source of truth for permissions.

Use the `Bitsnio\AsasFlow\Facades\Permission` facade (backed by `Bitsnio\AsasFlow\Foundation\Support\PermissionService`) and AsasFlow's tenant-aware `Bitsnio\AsasFlow\Foundation\Models\Role` model to sync permissions, build module-based or granular roles, and assign roles to users.

---

<a name="naming-convention"></a>
## Permission Naming Convention

Permissions are automatically derived from the full `config/menu.php` hierarchy:

- **Resource CRUD permissions** follow `<module>.<group>.<resource>.<crud>`:
  ```text
  core.access.users.view
  core.access.users.create
  core.access.users.update
  core.access.users.delete
  ```
- **Custom resource actions** use the kebab-case action key directly (**without** `.execute`):
  ```text
  core.access.users.activate
  core.access.users.deactivate
  core.access.users.edit-roles
  core.access.users.reset-password
  ```
- Each permission's `description` comes from the resource's `'permissions'` map (for CRUD) or the action's `'permissionLabel'` (for custom actions).

---

<a name="api-reference"></a>
## Facade & Service Reference

Import the facade:

```php
use Bitsnio\AsasFlow\Facades\Permission;
```

| Method | Purpose |
| :--- | :--- |
| `syncPermissions(?string $moduleName = null): void` | Sync permissions from `config/menu.php` into the `permissions` table. |
| `getDefinitions(?string $moduleName = null): array` | Return `PermissionDefinition[]` discovered from module menus. |
| `getAllPermissions(?string $moduleName = null, bool $labelValueFormat = false): array` | Return cached permissions as raw arrays or `[{label, value}]` dropdown options. |
| `getRequiredPermission(string $route, string $method): ?string` | Resolve the permission name required for a given route path and HTTP verb. |
| `createRoleWithModuleBasedPermissions(...)` | Create/update a role from one or more modules with optional explicit inclusions and exclusions. |
| `getRolePermissions(int\|string $role, string $guardName = 'api', bool $labelValueFormat = false)` | Fetch assigned permissions for a role by ID or name (as `Collection` or `[{label, value}]`). |
| `assignPermissionsToRole(int\|string $role, ?array $permissionNames = [], bool $sync = true, string $guardName = 'api')` | Sync or attach permissions to a role. |
| `updateRolePermissions(int\|string $role, ?array $permissionNames = [], string $guardName = 'api')` | Replace all permissions on a role. |
| `addPermissionsToRole(int\|string $role, ?array $permissionsToAdd = [], string $guardName = 'api')` | Add permissions to a role without removing existing ones. |
| `revokePermissionsFromRole(int\|string $role, ?array $permissionsToRemove = [], string $guardName = 'api')` | Remove specific permissions from a role. |
| `assignRoleToUsers(array\|string\|int $roles, array\|int\|string $userIds, bool $replaceExisting = true, string $guardName = 'api')` | Assign or sync roles (by ID or name) to one or more users within the tenant. |
| `clearCache(array $modules = []): void` | Clear Spatie and AsasFlow permission caches. |

> [!TIP]
> All methods that accept a `$permissionNames`, `$permissionsToAdd`, `$permissionsToRemove`, or `$exceptPermissions` array accept **nullable `?array`** AND automatically normalize both flat permission strings (`['core.access.users.view']`) and frontend dropdown objects (`[['label' => 'View users', 'value' => 'core.access.users.view']]`).

---

<a name="sync-permissions"></a>
### Syncing Menu Permissions (`syncPermissions`)

Creates or updates every permission defined in `config/menu.php` (including `description`) and clears caches:

```php
// Sync permissions across all enabled modules
Permission::syncPermissions();

// Sync permissions for a single module
Permission::syncPermissions('Core');
```

---

<a name="list-permissions"></a>
### Listing Permissions (`getAllPermissions` / `getDefinitions`)

```php
// Full permission definitions across all modules
$all = Permission::getAllPermissions();

// Dropdown-ready [{label, value}] format for a single module
$coreOptions = Permission::getAllPermissions('Core', true);
// => [['label' => 'View users', 'value' => 'core.access.users.view'], ...]
```

---

<a name="create-module-role"></a>
### Creating Module-Based Roles (`createRoleWithModuleBasedPermissions`)

```php
Permission::createRoleWithModuleBasedPermissions(
    string $roleName,
    ?string $roleDescription,
    string|array|null $moduleNames,
    ?array $permissionNames = [],
    ?array $exceptPermissions = [],
    string $guardName = 'api'
): array
```

- Pass a single module name (`'Crm'`), multiple modules (`['Core', 'Crm', 'Vms']`), or `null`/`[]` (all modules).
- Pass `$permissionNames` to restrict to a specific allow-list (spanning one or multiple modules).
- Pass `$exceptPermissions` to grant everything in the module(s) **except** the listed permissions.
- Automatically creates any missing permissions in Spatie before syncing them to the role.

```php
// 1. Grant full access across all modules EXCEPT creating/deleting tenants
Permission::createRoleWithModuleBasedPermissions(
    roleName: 'tenant-admin',
    roleDescription: 'Full operational access except tenant provisioning',
    moduleNames: ['Core', 'Crm', 'Vms', 'FieldOps', 'Receivables', 'Payables'],
    permissionNames: [],
    exceptPermissions: [
        'core.tenancy.tenants.create',
        'core.tenancy.tenants.delete',
    ],
);

// 2. Grant an explicit cross-module permission list (e.g. Customer portal role)
Permission::createRoleWithModuleBasedPermissions(
    roleName: 'customer',
    roleDescription: 'Customer portal access for work orders and contracts',
    moduleNames: ['Crm', 'Receivables'],
    permissionNames: [
        'crm.orders.work-orders.view',
        'crm.orders.work-orders.create',
        'crm.agreements.customer-contracts.view',
        'receivables.billing.customer-invoices.view',
    ],
);
```

---

<a name="get-role-permissions"></a>
### Reading & Formatting Role Permissions (`getRolePermissions`)

```php
use Bitsnio\AsasFlow\Facades\Permission;
use Bitsnio\AsasFlow\Foundation\Models\Role;

// Return Eloquent Collection of Spatie Permission models
$collection = Permission::getRolePermissions($roleId, 'api', false);

// Return [{label, value}] array ready for Formly multi-select pre-selection
$labelValue = Permission::getRolePermissions('tenant-admin', 'api', true);

// Or directly on the Role model
$role = Role::findOrFail($roleId);
$formatted = $role->getFormattedPermissions(true);  // [['label' => ..., 'value' => ...]]
$flatNames = $role->getFormattedPermissions(false); // ['core.access.users.view', ...]
```

---

<a name="modify-role-permissions"></a>
### Updating, Adding & Revoking Role Permissions

```php
// Replace all permissions on a role (by ID or role name)
Permission::updateRolePermissions($roleId, [
    'crm.orders.work-orders.view',
    'crm.orders.work-orders.create',
]);

// Add permissions without removing existing ones
$added = Permission::addPermissionsToRole('customer', [
    'crm.orders.work-orders.cancel',
]);

// Revoke specific permissions
$revoked = Permission::revokePermissionsFromRole('customer', [
    'crm.orders.work-orders.cancel',
]);
```

---

<a name="assign-roles-to-users"></a>
### Assigning Roles to Users (`assignRoleToUsers`)

```php
Permission::assignRoleToUsers(
    array|string|int $roles,
    array|int|string $userIds,
    bool $replaceExisting = true,
    string $guardName = 'api'
): array
```

- Accepts role **IDs** or **names** (single value or array), and user **IDs** (single value or array).
- Looks up users at the **tenant level** (`withoutSiteScope()`), so tenant admins can assign roles to users across all sites in their tenant.
- Throws `InvalidArgumentException` if a target user ID does not exist in the current tenant or if no matching roles are found.
- Automatically clears the cached permission-filtered menu (`Menu::clearUserMenuCache($userIds)`) for every affected user.

```php
// Replace roles for multiple users (by role name or ID)
Permission::assignRoleToUsers(['customer'], [3, 5], replaceExisting: true);
Permission::assignRoleToUsers([2, 4], 3, replaceExisting: false);
```

---

<a name="route-permission"></a>
### Route Permission Resolution (`getRequiredPermission`)

Resolve the expected permission string for any API route and HTTP method:

```php
$perm = Permission::getRequiredPermission('core/access/users', 'POST');
// => 'core.access.users.create'

$actionPerm = Permission::getRequiredPermission('core/access/users/reset-password', 'POST');
// => 'core.access.users.reset-password'
```

---

<a name="clear-cache"></a>
### Cache Management (`clearCache`)

Clears both Spatie's `PermissionRegistrar` cache and AsasFlow's cached permission lists:

```php
Permission::clearCache();          // All modules
Permission::clearCache(['Core']);  // Specific module(s)
```

---

<a name="tenancy-and-super-admin"></a>
## Multi-Tenancy & Super Admin Behavior

- `Bitsnio\AsasFlow\Foundation\Models\Role` uses `BelongsToTenant` and is tenant-scoped (`tenant_id`), while exempt from `site_id` (`site_exempt_tables` includes `'roles'`).
- `permissions` are global definitions shared across tenants (listed in `exempt_tables`).
- Users holding the `super-admin` role automatically pass all menu visibility checks in `MenuService::userCan()`.
- When fetching `GET /schema?link=core/access/roles&id={id}`, `MenuService` automatically formats `model.permissions` in `[{label, value}]` structure via `Role::getFormattedPermissions(true)`.

---

<a name="seeding-roles"></a>
## Seeding Roles Across Modules

Combine `Permission::syncPermissions()`, `Permission::createRoleWithModuleBasedPermissions()`, and `Permission::assignRoleToUsers()` inside a module seeder (generated via `php artisan asasflow:make-seeder CoreRolesSeeder Core`):

```php
Permission::syncPermissions();

Permission::createRoleWithModuleBasedPermissions(
    roleName: 'vendor',
    roleDescription: 'Vendor portal role',
    moduleNames: ['Vms', 'FieldOps'],
    permissionNames: [
        'vms.agreements.vendor-contracts.view',
        'field-ops.dispatch.service-visits.view',
        'field-ops.dispatch.service-visits.update',
    ],
);

Permission::assignRoleToUsers('vendor', $vendorUser->id, true);
```

See [Database Seeders & Factories](/{{route}}/{{version}}/getting_started/seeders_and_factories) for the full seeding workflow.
