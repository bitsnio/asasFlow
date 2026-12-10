# Menu Format & Code Generators

---

- [Overview & Two-Phase Workflow](#overview)
- [Defining `config/menu.php`](#menu-format)
    - [Node Properties](#node-properties)
    - [Resource Custom Actions](#custom-actions)
    - [Convention-Driven Schema Resolvers (`resolver => true`)](#custom-resolvers)
- [Permissions Convention](#permissions-convention)
- [Phase 1: Menu Scaffolding (`asasflow:generate-controllers`)](#phase-1)
- [Phase 2: Schema Syncing (`asasflow:generate-from-schema`)](#phase-2)
- [Safe Incremental Updates & Generated-File Ownership](#ownership)
- [Menu Caching & `schema_updated_at`](#caching)
- [Post-Generation Checklist](#checklist)

<a name="overview"></a>
## Overview & Two-Phase Workflow

In AsasFlow, each module's `Modules/{Module}/config/menu.php` is the single source of truth for navigation hierarchy, RESTful API routes, custom resource actions, permission definitions, and schema links.

AsasFlow uses a **two-phase, idempotent code generation workflow** so you can iterate rapidly without losing custom business logic:

1. **Phase 1 — Menu Scaffolding (`php artisan asasflow:generate-controllers`)**:
   Reads `Modules/{Module}/config/menu.php` and generates or incrementally syncs:
   - Resource controllers (with CRUD methods, custom action methods, and convention schema resolver stubs)
   - FormRequest classes (`HandlesApiValidation`)
   - API `JsonResource` classes
   - Starter JSON schema files (`schema/{Resource}.json` and custom action schemas `schema/{resource}.{action}.json`)
   - Modular API routes (`routes/api.php`)
2. **Phase 2 — Schema Syncing (`php artisan asasflow:generate-from-schema`)**:
   Reads your populated `Modules/{Module}/schema/*.json` files and generates or updates:
   - Eloquent models (including `$fillable`, `$casts`, `BelongsToTenant`, and relational methods)
   - Database migrations (including `tenant_id` / `site_id` columns and relational child tables)
   - Mode-aware `FormRequest` validation rules (`POST` vs `PUT`/`PATCH`)
   - `JsonResource` fields (preserving custom developer fields outside the managed block)
   - Relational controller sync (`DB::transaction()` for `"relation": true` properties)

---

<a name="menu-format"></a>
## Defining `config/menu.php`

Every module's `Modules/{Module}/config/menu.php` returns a root `'module'` array with nested `'children'`:

- Nodes **without** `'type'` act as **navigation / route groups** (e.g. `access`, `tenancy`).
- Nodes with `'type' => 'resource'` generate **one resource controller**, RESTful `Route::apiResource(...)` endpoints, and optional resource-level custom actions on that same controller.
- Controllers, Requests, and Resources are placed under the nested path **without** repeating the module name (e.g. `Modules\Core\Http\Controllers\Access\Users\UsersController`).

```php
<?php

declare(strict_types=1);

return [
    'module' => [
        'name' => 'Core',
        'title' => 'System Administration',
        'icon' => 'settings-2-outline',
        'middleware' => ['auth:api'],

        'children' => [
            [
                'name' => 'access',
                'title' => 'Access Management',
                'icon' => 'shield-outline',

                'children' => [
                    [
                        'name' => 'users',
                        'title' => 'Users',
                        'type' => 'resource',
                        'icon' => 'people-outline',
                        'model' => true,

                        'permissions' => [
                            'view' => 'View users',
                            'create' => 'Create users',
                            'update' => 'Update users',
                            'delete' => 'Delete users',
                        ],

                        'actions' => [
                            'activate' => [
                                'method' => 'POST',
                                'permissionLabel' => 'Activate users',
                                'icon' => 'pi pi-check-circle',
                                'scope' => 'bulk',
                                'confirm' => true,
                                'schema' => false,
                                'presentation' => 'dialog',
                            ],
                            'editRoles' => [
                                'method' => 'POST',
                                'permissionLabel' => 'View and Edit User Roles',
                                'icon' => 'pi pi-user-edit',
                                'scope' => 'row',
                                'confirm' => false,
                                'schema' => true,
                                'resolver' => true,
                                'presentation' => 'dialog',
                            ],
                            'resetPassword' => [
                                'method' => 'POST',
                                'permissionLabel' => 'Reset user password',
                                'icon' => 'pi pi-key',
                                'scope' => 'row',
                                'confirm' => false,
                                'schema' => true,
                                'presentation' => 'dialog',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
```

<a name="node-properties"></a>
### Node Properties

| Property | Type | Purpose |
| :--- | :--- | :--- |
| `name` | `string` | Machine name used to derive route segments, controller/request/resource namespaces, and permission paths. |
| `title` | `string` | Human-readable label shown in the frontend navigation menu. |
| `type` | `string` | Omit (or `'group'`) for groups; `'resource'` for CRUD resources. |
| `icon` | `string` | Icon identifier passed to the frontend menu payload. |
| `hidden` | `bool` | Hides the node from visible frontend navigation while keeping routes/permissions active. |
| `model` | `bool\|array` | `true` enables Eloquent model generation & binding; `false` disables model generation (e.g. for package-owned models like `Role`, `Permission`, `Tenant`). |
| `schema` | `string` | Optional custom schema filename override (without `.json`). Defaults to StudlyCase resource name. |
| `middleware` | `array` | Route middleware applied to this group/resource and inherited by children. |
| `permissions` | `array` | Human-readable descriptions for CRUD actions (`view`, `create`, `update`, `delete`). |
| `actions` | `array` | Map of custom action definitions belonging to the resource controller. |
| `resolver` | `bool\|array` | Enables a convention-driven resource schema resolver (`resolveSchema()` on the resource controller). |
| `children` | `array` | Nested groups or resources. |

<a name="custom-actions"></a>
### Resource Custom Actions

Each key under `'actions'` is camelCase and maps directly to a controller method and kebab-case route segment (e.g. `resetPassword` → `UsersController::resetPassword()` at `POST /core/access/users/reset-password`).

| Action Property | Default | Description |
| :--- | :--- | :--- |
| `method` | `'POST'` | HTTP verb (`GET`, `POST`, `PUT`, `PATCH`, `DELETE`). |
| `permissionLabel` | Auto-generated | Human-readable permission description saved to Spatie Permissions. |
| `icon` | `'pi pi-bolt'` | PrimeIcons icon class returned in the formatted menu payload. |
| `scope` | `'bulk'` | Frontend execution scope: `'row'`, `'bulk'`, or `'page'`. |
| `confirm` | `true` | Whether the frontend displays a confirmation prompt before executing. |
| `schema` | `false` | Set `true` (or custom name string) to generate & expose `schema/{resource}.{action}.json` (e.g. `users.reset-password.json`). |
| `presentation` | `'dialog'` | How an action with a schema opens in the UI: `'dialog'` or `'page'`. |
| `hidden` | `false` | Hides the action from visible UI action bars while keeping route & permission active (e.g. `login`, `logout`). |
| `resolver` | `false` | Set `true` (or `['enabled' => true, 'on' => ['create', 'edit']]`) to use a convention-driven custom schema data resolver. |

<a name="custom-resolvers"></a>
### Convention-Driven Schema Resolvers (`'resolver' => true`)

When an action schema (like `users.edit-roles.json`) or resource schema needs custom backend data fetching instead of default `Model::findOrFail($id)`:

1. Add `'resolver' => true` to the action (or resource) in `config/menu.php`.
2. Run `php artisan asasflow:generate-controllers {Module}` (or `--controllers-only`).
3. AsasFlow automatically scaffolds and syncs the convention method on the resource controller:
   - Custom action `editRoles` → `resolveEditRolesSchema(int|string|null $id, array $context = []): array`
   - Resource-level resolver → `resolveSchema(int|string|null $id, array $context = []): array`
4. Every subsequent run of `asasflow:generate-controllers` checks for any missing action or resolver methods and appends only the missing ones without touching existing methods.

See [Schema Formatting & Scenarios — Scenario 9](/{{route}}/{{version}}/how_to_use/schema_formatting#scenario-custom-resolvers) for full implementation examples.

---

<a name="permissions-convention"></a>
## Permissions Convention

Permissions are derived automatically from the full menu path (including the module prefix):

- **Resource CRUD permissions**: `<module>.<group>.<resource>.(view|create|update|delete)`
  ```text
  core.access.users.view
  core.access.users.create
  core.access.users.update
  core.access.users.delete
  ```
- **Custom resource actions** use the kebab-case action key directly (**without** `.execute`):
  ```text
  core.access.users.activate
  core.access.users.edit-roles
  core.access.users.reset-password
  ```

See [Roles & Permissions](/{{route}}/{{version}}/getting_started/permissions) for syncing permissions, creating module-based roles, and assigning roles to users.

---

<a name="phase-1"></a>
## Phase 1: Menu Scaffolding (`asasflow:generate-controllers`)

Generate or incrementally sync controllers, requests, resources, starter schemas, and routes for one, multiple, or all modules:

```bash
# Single module
php artisan asasflow:generate-controllers Core

# Multiple modules (space or comma separated)
php artisan asasflow:generate-controllers Core Crm Vms
php artisan asasflow:generate-controllers Core,Crm,Vms

# All modules with a config/menu.php
php artisan asasflow:generate-controllers --all
```

### Options

| Option | Description |
| :--- | :--- |
| `--all` | Run across all enabled modules that contain `config/menu.php`. |
| `--only=all` | Target a single artifact: `all`, `controllers`, `requests`, `resources`, `schemas`, or `routes`. |
| `--controllers-only` / `--requests-only` / `--resources-only` / `--schemas-only` / `--routes-only` | Shorthand flags equivalent to `--only=...`. |
| `--force` | Regenerate existing generated files (Note: developer-owned schema files are never overwritten). |
| `--trace` | Print the resolved menu/route hierarchy tree. |

### What Phase 1 Generates

For `Core` → `access` → `users`:
- `Modules/Core/app/Http/Controllers/Access/Users/UsersController.php`
- `Modules/Core/app/Http/Requests/Access/Users/UsersRequest.php`
- `Modules/Core/app/Http/Resources/Access/Users/UsersResource.php`
- `Modules/Core/schema/Users.json` (plus `users.edit-roles.json`, `users.reset-password.json`, etc. for actions with `'schema' => true`)
- `Modules/Core/routes/api.php`

---

<a name="phase-2"></a>
## Phase 2: Schema Syncing (`asasflow:generate-from-schema`)

After populating your `Modules/{Module}/schema/*.json` files (see [Schema Formatting & Scenarios](/{{route}}/{{version}}/how_to_use/schema_formatting)), run Phase 2 to generate or update models, migrations, validation rules, resource fields, and relational controller logic:

```bash
# Sync all schemas in a module
php artisan asasflow:generate-from-schema Core

# Sync a single schema only
php artisan asasflow:generate-from-schema Core --schema=Users

# Sync only specific artifacts
php artisan asasflow:generate-from-schema Core --only=requests
php artisan asasflow:generate-from-schema Core --only=resources

# Preview targets without writing files
php artisan asasflow:generate-from-schema Core --dry-run
```

### Options

| Option | Description |
| :--- | :--- |
| `--schema=Name` | Limit generation to a single schema/model (e.g. `--schema=Users`). |
| `--only=all` | Restrict to `all`, `models`, `migrations`, `requests`, `resources`, or `controllers`. |
| `--force` | Force regeneration of selected artifacts. |
| `--dry-run` | Preview what would be created or updated without writing files. |
| `--trace` | Display the schema generation tree. |

### Schema-Driven Capabilities Applied in Phase 2

- **Single-DB Multi-Tenancy**: Models automatically use `BelongsToTenant` and receive `tenant_id` (and `site_id` unless in `site_exempt_tables`).
- **Automatic Codes**: Columns configured under `Modules/{Module}/config/config.php` `'codes'` are made `nullable` in `FormRequest` rules and auto-generated on `creating`. See [Automatic Code Generation](/{{route}}/{{version}}/how_to_use/code_generation).
- **Operation-Scoped Field Restrictions**: Schemas defining `operations.edit` / `operations.create` (`exclude`, `readonly`) or `hideOnEdit` / `readOnlyOnEdit` automatically generate separate `PUT`/`PATCH` vs `POST` validation rules in `FormRequest` and projected `schema`/`model` payloads on `GET /schema`.
- **Relational Child Tables (`"relation": true`)**: Automatically creates child migration, child model (`BelongsTo`), parent relation (`HasMany` / `HasOne`), and transactional `store()`/`update()` sync in the controller.
- **Virtual Properties (`"virtual": true`)**: Ignored by `MigrationGenerator` and `ModelGenerator` (no DB column or `$fillable` entry).
- **Package-Owned Models (`"generator": { "model": false, "migration": false }`)**: Skips model/migration generation and binds `GET /schema` to package models (`Role`, `Permission`, `Tenant`, `TenantDomain`).

---

<a name="ownership"></a>
## Safe Incremental Updates & Generated-File Ownership

AsasFlow is designed so re-running generators never destroys your custom code:

| Artifact | Synchronization Strategy |
| :--- | :--- |
| **Controllers** | `ControllerActionSynchronizer` checks existing methods and appends **only missing** CRUD, custom action, or resolver (`resolve*Schema`) methods at the bottom of the class. |
| **Routes (`routes/api.php`)** | `RouteFileSynchronizer` incrementally injects only missing routes while preserving custom route definitions. |
| **Models** | Only replaces code inside `// @asasflow:generated-fillable:start..end`, `generated-casts`, and `generated-relations` markers. |
| **Migrations** | Before execution, updates `// @asasflow:columns:start..end` in-place while preserving custom columns, unique constraints, and indexes placed outside the markers. After execution, adds new columns via `Schema::hasColumn`-guarded `*_add_columns_to_{table}_table.php` alter migrations and reports any removed/modified column drift — pass `--force` to safely re-sync **only** the `@asasflow:columns` block in-place for `migrate:fresh` without overwriting custom code outside the markers. |
| **FormRequests** | Only replaces rules inside `// @asasflow:generated-rules:start..end` (including mode-aware `PUT`/`PATCH` vs `POST` rules). |
| **API Resources** | Only replaces fields inside `// @asasflow:generated-fields:start..end` **inside `return [ ... ];`**, preserving custom computed fields added outside the markers (e.g. `'site' => $this->site?->name,`). |
| **JSON Schemas** | Developer-owned after initial creation; never overwritten by generators. |

Example of custom fields preserved inside a generated `JsonResource`:

```php
public function toArray(Request $request): array
{
    return [
    // @asasflow:generated-fields:start
        'id' => $this->id,
        'firstName' => $this->firstName,
        'lastName' => $this->lastName,
        'email' => $this->email,
        'site_id' => $this->site_id,
    // @asasflow:generated-fields:end
        'site' => $this->site?->name,
    ];
}
```

---

<a name="caching"></a>
## Menu Caching & `schema_updated_at`

- Both `asasflow:generate-controllers` and `asasflow:generate-from-schema` automatically call `Menu::clearCache()` upon completion.
- In addition, `MenuService` hashes the modification times of `config/menu.php` and `schema/*.json` into the cache key, so editing any menu or schema file automatically invalidates stale caches on the next request.
- Every resource and action with a schema exposes `"schema_updated_at"` (Unix timestamp) in both the formatted menu and `GET /schema` responses so frontends can safely cache Create schemas in `localStorage` and re-fetch only when updated.

---

<a name="checklist"></a>
## Post-Generation Checklist

1. Run `php artisan route:list --path={module}` to verify expected URIs, HTTP verbs, and middleware.
2. Run `php artisan migrate` after Phase 2 generates new migrations.
3. Implement custom action methods and any `resolve{Action}Schema()` methods in the resource controller.
4. Sync permissions (`Permission::syncPermissions()`) or run your module seeders (`php artisan asasflow:seed {Module}`).
5. Add Pest/PHPUnit tests covering CRUD, custom actions, and permissions.
