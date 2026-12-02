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
