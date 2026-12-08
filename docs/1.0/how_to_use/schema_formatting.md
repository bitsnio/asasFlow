# Schema Formatting & Scenarios Guide

---

- [Overview](#overview)
- [Base Schema Structure & Strict Validation](#base-structure)
- [Create Mode vs. Edit Mode (`GET /schema`)](#create-vs-edit)
- [All Schema Scenarios](#scenarios)
    - [Scenario 1: Virtual / UI-Only Filtering Properties (`virtual: true`)](#scenario-virtual-fields)
    - [Scenario 2: Multi-Select & Role Permissions (`label / value` Format on Edit)](#scenario-label-value)
    - [Scenario 3: Tenant-Scoped & Cascading Dropdowns (`optionsUrl`)](#scenario-dropdowns)
    - [Scenario 4: Relational Properties (`relation: true`)](#scenario-relations)
    - [Scenario 5: Package-Owned Models (`generator.model: false`)](#scenario-package-models)
    - [Scenario 6: Custom Action Schemas (`{resource}.{action}.json`)](#scenario-action-schemas)
    - [Scenario 7: Auto-Generated Codes, Read-Only & Password Fields](#scenario-special-fields)
    - [Scenario 8: Operation-Scoped Field Restrictions (`operations.edit` / `hideOnEdit`)](#scenario-operation-restrictions)
    - [Scenario 9: Convention-Driven Custom Schema Resolvers (`'resolver' => true`)](#scenario-custom-resolvers)

<a name="overview"></a>
## Overview

In AsasFlow, each module's `Modules/{Module}/schema/*.json` files drive **both** backend artifact generation (`asasflow:generate-from-schema`) and frontend dynamic form rendering (`GET /schema?link=...`).

This guide covers the required JSON structure, strict validation rules, and every supported schema formatting scenario.

---

<a name="base-structure"></a>
## Base Schema Structure & Strict Validation

Every AsasFlow resource schema file (`Modules/{Module}/schema/{SchemaName}.json`) uses a two-part wrapper containing `"schema"` (the JSON Schema + Formly widget configuration) and `"model"` (the default form model values):

```json
{
  "$id": "https://api.bitsnio.com/schemas/sites.json",
  "version": "1.0.0",
  "schema": {
    "title": "Site / Branch",
    "type": "object",
    "required": ["name"],
    "properties": {
      "name": {
        "type": "string",
        "title": "Site / Branch Name"
      },
      "is_active": {
        "type": "boolean",
        "title": "Operational Status",
        "default": true
      }
    }
  },
  "model": {
    "name": "",
    "is_active": true
  }
}
```

### Strict Schema & Model Validation Rules

To prevent silent bugs or empty edit forms, `Menu::getSchemaByLink()` enforces two strict checks:

1. **`schema.properties` vs `model` Parity**:
   Every top-level key in `schema.properties` **must** also exist in the `"model"` object, and `"model"` cannot contain extra keys that are missing from `schema.properties`.
   - If a key is missing, AsasFlow returns HTTP `422`:
     `Schema mismatch in [Roles.json]: properties [description] are missing from the 'model' section.`
2. **Schema Properties vs Eloquent Model Attributes (on Edit)**:
   When fetching a record by `id` (`GET /schema?link=...&id=2`), every non-virtual property in `schema.properties` **must** match a real database attribute, `$fillable` column, or Eloquent relationship method on the model.
   - If a property name is misspelled (e.g. `role_name` instead of `name`), AsasFlow returns HTTP `422`:
     `Schema mismatch in [Roles.json]: property [role_name] does not exist on model [Bitsnio\AsasFlow\Foundation\Models\Role]. Available model attributes: [id, tenant_id, name, description, guard_name, is_active].`

---

<a name="create-vs-edit"></a>
## Create Mode vs. Edit Mode (`GET /schema`)

The frontend fetches schemas through `GET /schema?link={menuLink}`:

| Mode | Request | Behavior |
| :--- | :--- | :--- |
| **Create Mode** | `GET /schema?link=core/access/roles` | Returns `"schema"`, the default `"model"` object from the JSON file, and `"schema_updated_at"` (Unix timestamp of the JSON file). The frontend caches this in `localStorage` and only re-fetches when the menu item's `schema_updated_at` changes. |
| **Edit Mode** | `GET /schema?link=core/access/roles&id=2` | Loads record `#2` from the Eloquent model (scoped by tenant/site), validates all non-virtual properties against the model, and populates `"model"` with the record's live data and relations. |

---

<a name="scenarios"></a>
## All Schema Scenarios

<a name="scenario-virtual-fields"></a>
### Scenario 1: Virtual / UI-Only Filtering Properties (`"virtual": true`)

Sometimes a form needs a dropdown or helper input that **is not stored in the database table** — for example, the `modules` dropdown on the Role form, which is used solely to filter the `permissions` dropdown (`/dropdown/permissions/name/id?module={{modules}}`), or an `except` field used only during role creation.

Mark any UI-only property with **`"virtual": true`** (or `"filterOnly": true` / `"persist": false`):

```json
"modules": {
  "type": "select",
  "title": "Module",
  "description": "Select a module to filter permissions",
  "virtual": true,
  "widget": {
    "formlyConfig": {
      "type": "select",
      "props": {
        "optionsUrl": "/dropdown/modules/name",
        "placeholder": "Select a module",
        "filter": true
      }
    }
  }
}
```

**How AsasFlow handles `"virtual": true`:**
- **Code Generation (`asasflow:generate-from-schema`)**: `MigrationGenerator` and `ModelGenerator` ignore the property so no database column or `$fillable` entry is created.
- **Edit Mode (`GET /schema?link=core/access/roles&id=2`)**: Strict model validation skips checking the database table for `modules` and leaves `model.modules` at its default value (`null`).

---

<a name="scenario-label-value"></a>
### Scenario 2: Multi-Select & Role Permissions (`label / value` Format on Edit)

Dropdown endpoints like `GET /dropdown/permissions/name/id?module=Core` return options in `{ "label": "...", "value": "..." }` format:

```json
[
  {
    "label": "All Permissions",
    "value": ""
  },
  {
    "label": "View tenants",
    "value": "core.tenancy.tenants.view"
  },
  {
    "label": "Register tenants",
    "value": "core.tenancy.tenants.create"
  }
]
```

#### Automatic `label / value` Population on Edit
When `GET /schema?link=core/access/roles&id=2` is requested, AsasFlow automatically formats `model.permissions` on the `Role` model in the matching **`{ "label": "...", "value": "..." }`** structure so the frontend multi-select component pre-selects the assigned permissions immediately:

```json
{
  "schema": { "...": "..." },
  "model": {
    "name": "Branch Manager",
    "description": "Manages branch users, sites, and roles",
    "modules": null,
    "permissions": [
      {
        "label": "View tenants",
        "value": "core.tenancy.tenants.view"
      },
      {
        "label": "View users",
        "value": "core.access.users.view"
      }
    ]
  },
  "schema_updated_at": 1761574680
}
```

#### Switching Between `label / value` and Flat Array in PHP Code
When working with roles and permissions in controllers or services, both `Role` and `PermissionService` provide an option to return permissions either as `[{label, value}, ...]` or as a flat array/collection:

```php
use Bitsnio\AsasFlow\Facades\Permission;
use Bitsnio\AsasFlow\Foundation\Models\Role;

$role = Role::findOrFail(2);

// 1. On the Role model:
$labelValueArray = $role->getFormattedPermissions(true);
// => [['label' => 'View tenants', 'value' => 'core.tenancy.tenants.view'], ...]

$flatNamesArray = $role->getFormattedPermissions(false);
// => ['core.tenancy.tenants.view', 'core.access.users.view']

// 2. Via the Permission Facade / PermissionService:
$labelValueList = Permission::getRolePermissions($role->id, 'api', true);
$eloquentCollection = Permission::getRolePermissions($role->id, 'api', false);
```

#### Submitting Back to `POST` / `PUT` (Accepts Both Formats Automatically)
Whether the frontend submits `permissions` (or `except`) as an array of `{ "label": "...", "value": "..." }` objects **or** as a flat array of permission name strings `["core.tenancy.tenants.view"]`, `PermissionService` automatically normalizes both formats when creating or updating a role.

---

<a name="scenario-dropdowns"></a>
### Scenario 3: Tenant-Scoped & Cascading Dropdowns (`optionsUrl`)

1. **Tenant-Scoped Dropdown (No `tenant_id` query param needed)**:
   ```json
   "site_id": {
     "type": "integer",
     "title": "Assigned Site",
     "widget": {
       "formlyConfig": {
         "type": "select",
         "props": {
           "optionsUrl": "/dropdown/sites/name/id",
           "placeholder": "Select a site",
           "filter": true
         }
       }
     }
   }
   ```
   `DropdownService` automatically filters `sites` by the logged-in user's `tenant_id`.

2. **Cascading / Dependent Dropdown (`{{parent_field}}`)**:
   ```json
   "customer_location_id": {
     "type": "integer",
     "title": "Service Location",
     "widget": {
       "formlyConfig": {
         "type": "select",
         "props": {
           "optionsUrl": "/dropdown/customer_locations/name/id?customer_id={{customer_id}}",
           "placeholder": "Select service location"
         }
       }
     }
   }
   ```

---

<a name="scenario-relations"></a>
### Scenario 4: Relational Properties (`"relation": true`)

To generate a parent-child (`hasMany` or `hasOne`) table and model from a single schema file, add `"relation": true` to an `array` or `object` property:

```json
"services": {
  "type": "array",
  "title": "Work Order Services",
  "relation": true,
  "items": {
    "type": "object",
    "required": ["service_id", "quantity"],
    "properties": {
      "service_id": { "type": "integer", "title": "Service" },
      "quantity": { "type": "number", "title": "Quantity", "default": 1 }
    }
  }
}
```

- `asasflow:generate-from-schema` generates the child migration (`work_order_services`), child model (`WorkOrderServices`), parent `hasMany` relation, and transactional sync in the controller.
- On Edit (`GET /schema?link=crm/orders/work-orders&id=1`), `MenuService` automatically eager-loads `services` and populates `model.services`.

---

<a name="scenario-package-models"></a>
### Scenario 5: Package-Owned Models (`"generator": { "model": false, "migration": false }`)

For core entities whose Eloquent model and migration live inside the AsasFlow package (`Role`, `Permission`, `Tenant`, `TenantDomain`), disable model and migration generation at the top of the schema file:

```json
{
  "generator": {
    "model": false,
    "migration": false
  },
  "schema": { "...": "..." },
  "model": { "...": "..." }
}
```

`MenuService::getSchemaByLink()` automatically maps these schemas to the package models (`Bitsnio\AsasFlow\Foundation\Models\Role`, `Permission`, `Tenant`, `TenantDomain`).

---

<a name="scenario-action-schemas"></a>
### Scenario 6: Custom Action Schemas (`{resource}.{action}.json`)

When a custom action on a resource in `config/menu.php` requires user input in a dialog or page, set `'schema' => true` on the action:

```php
'actions' => [
    'assignRoles' => [
        'method' => 'POST',
        'permissionLabel' => 'Assign roles to user',
        'icon' => 'pi pi-user-edit',
        'scope' => 'row',
        'confirm' => false,
        'schema' => true,
        'presentation' => 'dialog',
    ],
],
```

- Running `php artisan asasflow:generate-controllers {Module} --schemas-only` creates `Modules/{Module}/schema/users.assign-roles.json`.
- The formatted menu includes `"schema": "core/access/users/assign-roles"` and `"schema_updated_at"` on the action item.
- The frontend fetches the action schema via `GET /schema?link=core/access/users/assign-roles`.

---

<a name="scenario-special-fields"></a>
### Scenario 7: Auto-Generated Codes, Read-Only & Password Fields

- **Password / Write-Only Fields**:
  Any field with `"type": "password"`, `"writeOnly": true`, or `widget.formlyConfig.props.type = "password"` is validated on `POST`/`PUT` but automatically excluded from generated API `JsonResource` responses.
- **Auto-Generated Codes (`code`, `work_order_number`, `invoice_number`)**:
  Configured per module in `Modules/{Module}/config/config.php` under `'codes'`. See [Automatic Code Generation](/{{route}}/{{version}}/how_to_use/code_generation) for the 3 form patterns (Hidden, Read-Only/Disabled, and Optional Manual Override).

---

<a name="scenario-operation-restrictions"></a>
### Scenario 8: Operation-Scoped Field Restrictions (`operations.edit` / `hideOnEdit`)

Sometimes a field should appear when **creating** a record (e.g. `password` on Users) but must be **hidden** or **read-only** when **editing** that record — and equally must not be accepted or overwritten by `PUT`/`PATCH` update requests.

AsasFlow supports operation-scoped restrictions generically for **any** schema using either a top-level `"operations"` block, per-property flags, or both together.

#### Option 1: Top-Level `"operations"` Block (Recommended)

```json
{
  "$id": "https://api.bitsnio.com/schemas/tenant-user-management.json",
  "version": "1.1.0",
  "operations": {
    "edit": {
      "exclude": ["password"],
      "readonly": ["email"]
    },
    "create": {
      "exclude": []
    }
  },
  "schema": {
    "title": "Tenant & User Management Form",
    "type": "object",
    "required": ["firstName", "lastName", "email", "password", "site_id"],
    "properties": {
      "firstName": { "type": "string", "title": "First Name", "maxLength": 100 },
      "lastName": { "type": "string", "title": "Last Name", "maxLength": 100 },
      "email": { "type": "string", "title": "Email Address", "format": "email" },
      "password": { "type": "password", "title": "Password", "minLength": 8 },
      "site_id": { "type": "integer", "title": "Assigned Site" }
    }
  },
  "model": {
    "firstName": "",
    "lastName": "",
    "email": "",
    "password": "",
    "site_id": null
  }
}
```

#### Option 2: Per-Property Shorthand Flags

You can equivalently annotate individual properties (including nested object or array-item properties):

- `"hideOnEdit": true` — excludes the field in `edit` mode
- `"hideOnCreate": true` — excludes the field in `create` mode
- `"readOnlyOnEdit": true` — renders the field with `"readOnly": true` in `edit` mode and strips it from `PUT`/`PATCH` validation
- `"readOnlyOnCreate": true` — renders the field with `"readOnly": true` in `create` mode and strips it from `POST` validation

```json
"password": {
  "type": "password",
  "title": "Password",
  "minLength": 8,
  "hideOnEdit": true
},
"email": {
  "type": "string",
  "title": "Email Address",
  "format": "email",
  "readOnlyOnEdit": true
}
```

#### How AsasFlow Enforces Operation Restrictions End-to-End

1. **Dynamic Form Projection (`GET /schema`)**:
   - **Create mode** (`GET /schema?link=core/access/users`, or explicit `?mode=create`): applies `operations.create` rules.
   - **Edit mode** (`GET /schema?link=core/access/users&id=1`, or explicit `?mode=edit`):
     - Fields in `edit.exclude` (or `hideOnEdit: true`) are removed from `schema.properties`, `schema.required`, and `model`.
     - Fields in `edit.readonly` (or `readOnlyOnEdit: true`) remain in `schema.properties` and `model`, receive `"readOnly": true`, and are removed from `schema.required`.
   - Internal flags (`hideOnEdit`, `readOnlyOnEdit`, etc.) are stripped from the projected JSON Schema response.
   - Any typo in `operations` (referencing a field that does not exist in `schema.properties`) returns HTTP `422`.
2. **Server-Side Validation (`RequestGenerator`)**:
   - When regenerating requests (`php artisan asasflow:generate-from-schema {Module} --only=requests`), `RequestGenerator` detects mode differences and emits separate `PUT`/`PATCH` vs. `POST` validation rules inside `// @asasflow:generated-rules:start ... end`:
     ```php
     if ($this->isMethod('PUT') || $this->isMethod('PATCH')) {
         return [
             'firstName' => ['required', 'string', 'max:100'],
             'lastName' => ['required', 'string', 'max:100'],
             'site_id' => ['required', 'integer'],
         ];
     }

     return [
         'firstName' => ['required', 'string', 'max:100'],
         'lastName' => ['required', 'string', 'max:100'],
         'email' => ['required', 'string', 'email'],
         'password' => ['required', 'string', 'min:8'],
         'site_id' => ['required', 'integer'],
     ];
     ```
   - Because Laravel's `$request->validated()` only returns fields present in `rules()`, `PUT`/`PATCH` requests automatically drop excluded and read-only fields even if a client manually submits them.
3. **Database & Model Generation Unaffected**:
   - `MigrationGenerator` and `ModelGenerator` still inspect the full schema so database columns and `$fillable` attributes remain intact for creation.

---

<a name="scenario-custom-resolvers"></a>
### Scenario 9: Convention-Driven Custom Schema Resolvers (`'resolver' => true`)

By default, when `GET /schema?link=...&id={id}` is called, AsasFlow loads the record from the resource's Eloquent model (`Model::findOrFail($id)`) and maps its attributes directly onto `"model"`.

When an action schema (or resource schema) requires **custom fetching logic** — for example, loading a user's assigned roles formatted as `[{ "label": "...", "value": ... }]` for a multi-select dialog (`users.edit-roles.json`), or aggregating cross-table data — enable **`'resolver' => true`** in `config/menu.php`:

```php
'actions' => [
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
],
```

#### Strict Naming Convention (No Custom Names)

AsasFlow derives the resolver method name automatically on the resource's controller:

| Target in `config/menu.php` | Generated & Invoked Controller Method |
| :--- | :--- |
| Custom action `editRoles` with `'resolver' => true` | `resolveEditRolesSchema(int\|string\|null $id, array $context = []): array` |
| Custom action `lockServices` with `'resolver' => true` | `resolveLockServicesSchema(int\|string\|null $id, array $context = []): array` |
| Resource node with `'resolver' => true` | `resolveSchema(int\|string\|null $id, array $context = []): array` |

#### Auto-Scaffolding & Missing-Resolver Sync

Run `php artisan asasflow:generate-controllers {Module}` (or `--controllers-only`):

- On **new** controllers, AsasFlow creates both the action method (`editRoles`) and its resolver stub (`resolveEditRolesSchema`).
- On **existing** controllers, `ControllerActionSynchronizer` checks for any missing action or resolver methods and appends **only** the missing stubs without modifying existing methods.

#### Implementing the Resolver

```php
public function resolveEditRolesSchema(int|string|null $id, array $context = []): array
{
    $user = Users::withoutSiteScope()->with('roles')->findOrFail($id);

    return [
        'roles' => $user->roles
            ->map(fn ($role): array => [
                'label' => (string) $role->name,
                'value' => $role->id,
            ])
            ->values()
            ->all(),
    ];
}
```

- **Laravel DI Supported**: Resolver methods are invoked through Laravel's container (`app()->call()`), so you may type-hint `Request` or any service alongside `$id` and `$context`.
- **Key Filtering**: AsasFlow populates only keys defined in the schema's `"model"` / `"schema.properties"`, keeping default values for any omitted keys and applying any `operations` mode projections.
- **Modes (`on`)**: `'resolver' => true` runs on `edit` mode (when `id` is provided) by default. To also resolve dynamic defaults on Create (`id` absent), use `'resolver' => ['enabled' => true, 'on' => ['create', 'edit']]`.
- **Errors**: Throwing `ModelNotFoundException` (e.g. `findOrFail($id)`) returns HTTP `404`; forgetting to scaffold the resolver method returns HTTP `422` prompting you to run `asasflow:generate-controllers`.
