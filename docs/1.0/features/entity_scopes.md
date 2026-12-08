# Entity Scopes (Customer, Vendor & Portal Users)

---

- [Overview](#overview)
- [Quick Setup](#setup)
    - [1. Run Migrations](#setup-migrate)
    - [2. Add `HasEntityScopes` to Your User Model](#setup-trait)
    - [3. Register Entity Scopes in Your Modules](#setup-register)
- [Assigning Scopes to Users](#assigning)
    - [Option A: Assign Scope to an Existing User](#assign-existing)
    - [Option B: Create a Portal User Directly From an Entity](#create-portal-user)
    - [Programmatic API (`HasEntityScopes`)](#programmatic-api)
- [Automatic Behavior Once Logged In](#automatic-behavior)
    - [Eloquent Queries & Models](#auto-eloquent)
    - [Dropdowns (`GET /dropdown/...`)](#auto-dropdowns)
    - [Create Auto-Fill & Cross-Entity Protection](#auto-create-guard)
    - [Reports & Custom `DB::table()` Queries](#auto-reports)
    - [Displaying & Scoping Entity Scopes in `UsersController::index()`](#users-index)
- [Built-In Virtual Scope Dropdowns](#virtual-dropdowns)
- [Escape Hatches](#escape-hatches)

<a name="overview"></a>
## Overview

**Entity Scopes** let you restrict any user to one or more specific domain entities — such as a **Customer**, a **Customer Location**, a **Vendor / Service Provider**, or any custom entity in your modules — without modifying the `users` table or coupling roles to entity names.

- **Roles & Permissions** control *which menus, routes, and actions* a user can access (every tenant can name roles freely).
- **Entity Scopes** control *which records* a user can view, pick in dropdowns, create, update, or report on.
- Users with **no assigned entity scopes** are unscoped within their tenant (internal staff / admins). Users with **one or more entity scopes** are automatically restricted on every authenticated request.

---

<a name="setup"></a>
## Quick Setup

<a name="setup-migrate"></a>
### 1. Run Migrations

AsasFlow ships the `asasflow_user_scopes` migration automatically:

```bash
php artisan migrate
```

<a name="setup-trait"></a>
### 2. Add `HasEntityScopes` to Your User Model

```php
use Bitsnio\AsasFlow\Features\Tenancy\Traits\BelongsToTenant;
use Bitsnio\AsasFlow\Features\Tenancy\Traits\HasEntityScopes;

class Users extends Authenticatable implements JWTSubject
{
    use SoftDeletes, Notifiable, HasRoles, BelongsToTenant, HasEntityScopes;
}
```

Optionally expose `'scopes' => $user->getEntityScopes()` in your login response's `user_info` payload so your frontend knows which entities the logged-in user represents.

<a name="setup-register"></a>
### 3. Register Entity Scopes in Your Modules

Declare each module's scopeable entities in `Modules/{Module}/config/config.php` under `'entity_scopes'` (or centrally in `config/asasflow/scopes.php`):

```php
// Modules/Crm/config/config.php
return [
    'entity_scopes' => [
        'customer' => [
            'label' => 'Customer',
            'column' => 'customer_id',
            'table' => 'customers',
            'label_column' => 'name',
            'model' => \Modules\Crm\Models\Customers::class,
        ],
        'customer_location' => [
            'label' => 'Customer Location',
            'column' => 'customer_location_id',
            'table' => 'customer_locations',
            'label_column' => 'name',
            'parent' => 'customer',
            'model' => \Modules\Crm\Models\CustomerLocations::class,
        ],
    ],
];
```

```php
// Modules/Vms/config/config.php
return [
    'entity_scopes' => [
        'vendor' => [
            'label' => 'Vendor / Service Provider',
            'column' => 'vendor_id',
            'table' => 'vendors',
            'label_column' => 'name',
            'model' => \Modules\Vms\Models\Vendors::class,
        ],
    ],
];
```

---

<a name="assigning"></a>
## Assigning Scopes to Users

Both workflows below produce the **exact same database records** (`users`, Spatie roles, and `asasflow_user_scopes`) and identical runtime behavior.

<a name="assign-existing"></a>
### Option A: Assign Scope to an Existing User

1. Create a user in `Users` and assign any tenant-defined role(s).
2. Assign one or more entity scopes to that user (e.g. `customer => [1]`, or `customer => [1]` + `customer_location => [10]` for a branch-only user):

```php
$user->assignEntityScopes('customer', 1);

// Or assign multiple scope types at once (e.g. Customer + specific Branch Location)
$user->syncEntityScopes([
    'customer' => [1],
    'customer_location' => [10],
]);
```

<a name="create-portal-user"></a>
### Option B: Create a Portal User Directly From an Entity

Use `EntityScopeRegistry::createPortalUser()` inside a controller action (e.g., `Customers → Create Portal User` or `Vendors → Create Portal User`) to create the user, assign the admin-selected tenant role(s), and bind the entity scope in one transaction:

```php
use Bitsnio\AsasFlow\Features\Tenancy\Services\EntityScopeRegistry;

$user = app(EntityScopeRegistry::class)->createPortalUser(
    scopeType: 'customer',
    scopeId: $customer->id,
    userData: [
        'firstName' => $request->input('firstName'),
        'lastName' => $request->input('lastName'),
        'email' => $request->input('email'),
        'password' => $request->input('password'),
        'site_id' => $request->input('site_id'),
    ],
    roles: $request->input('roles', []),
);
```

<a name="programmatic-api"></a>
### Programmatic API (`HasEntityScopes`)

| Method | Description |
| :--- | :--- |
| `$user->getEntityScopes()` | Returns `['customer' => [1], ...]` for the user. |
| `$user->getEntityScopeIds('customer')` | Returns `[1]` (empty array if unscoped). |
| `$user->primaryEntityScopeId('customer')` | Returns primary ID (`1`) or `null`. |
| `$user->hasEntityScope('customer', 1)` | Checks whether the user is bound to the given scope (and optional ID). |
| `$user->assignEntityScopes('customer', [1, 2], true)` | Assigns/replaces IDs for one scope type. |
| `$user->syncEntityScopes(['customer' => [1]])` | Replaces all scopes on the user. |
| `$user->clearEntityScopes(?string $type = null)` | Clears one scope type or all scopes (returning the user to unscoped staff status). |

---

<a name="automatic-behavior"></a>
## Automatic Behavior Once Logged In

<a name="auto-eloquent"></a>
### Eloquent Queries & Models

Every model using `BelongsToTenant` automatically applies active entity scopes:

- **Customer user (`customer => [1]`)**:
  - `Customers::all()` → `WHERE id IN (1)`
  - `CustomerLocations::all()` → `WHERE customer_id IN (1)`
  - `WorkOrders::all()` → `WHERE customer_id IN (1)`
- **Branch user (`customer => [1], customer_location => [10]`)**:
  - `CustomerLocations::all()` → `WHERE customer_id IN (1) AND id IN (10)`
  - `WorkOrders::all()` → `WHERE customer_id IN (1) AND customer_location_id IN (10)`
- **Vendor user (`vendor => [17]`)**:
  - `WorkOrders::all()` → `WHERE vendor_id IN (17)`
  - `VendorContracts::all()` → `WHERE vendor_id IN (17)`

<a name="auto-dropdowns"></a>
### Dropdowns (`GET /dropdown/...`)

No frontend changes are needed. Calling `GET /dropdown/customer_locations/name/id` as a Customer user automatically filters to `WHERE tenant_id = ? AND customer_id IN (?)` and isolates cached dropdown responses per entity scope.

<a name="auto-create-guard"></a>
### Create Auto-Fill & Cross-Entity Protection

When a scoped user creates or updates a record:

1. **Auto-Fill**: If the user has a single ID for a scope column (e.g. `customer_id = 1`) and the submitted value is blank, AsasFlow fills `customer_id = 1` automatically.
2. **Ownership Guard**: If the user submits a `customer_id` outside their scope — or a child foreign key such as `customer_location_id` belonging to a different customer — AsasFlow rejects the request with HTTP `422` (`ValidationException`).

<a name="auto-reports"></a>
### Reports & Custom `DB::table()` Queries

- **Eloquent reports** (`WorkOrders::selectRaw(...)->groupBy(...)->get()`) adopt entity scopes automatically.
- **Raw `DB::table()` / custom JOIN reports** adopt tenant, site, and all active entity scopes with one method call — `->applyAsasFlowScopes()`:

```php
// Auto-detects table name from ->from
$summary = DB::table('work_orders')
    ->applyAsasFlowScopes()
    ->selectRaw('status, COUNT(*) as total')
    ->groupBy('status')
    ->get();

// With table aliases & JOINs
$byLocation = DB::table('work_orders as wo')
    ->join('customer_locations as cl', 'cl.id', '=', 'wo.customer_location_id')
    ->applyAsasFlowScopes('work_orders', 'wo')
    ->selectRaw('cl.name as location, COUNT(*) as total')
    ->groupBy('cl.name')
    ->get();
```

<a name="users-index"></a>
### Displaying & Scoping Entity Scopes in `UsersController::index()`

Use `->forActiveEntityScopes()` and `EntityScopeRegistry::hydrateUserScopes($items)` in `UsersController` so each user's assigned scopes are returned as structured JSON with **zero N+1 queries**, and scoped portal users only see users sharing their own scope:

```php
use Bitsnio\AsasFlow\Features\Tenancy\Services\EntityScopeRegistry;

public function index()
{
    $items = $this->paginateQuery(
        Users::with(['site', 'entityScopes'])
            ->withoutSiteScope()
            ->forActiveEntityScopes(),
        15
    );

    app(EntityScopeRegistry::class)->hydrateUserScopes($items);

    return $this->paginatedResponse(
        UsersResource::collection($items),
        'Users retrieved successfully.'
    );
}
```

In `UsersResource::toArray()` (placed below `// @asasflow:generated-fields:end` so schema regeneration preserves it):

```php
return [
// @asasflow:generated-fields:start
    'id' => $this->id,
    'firstName' => $this->firstName,
    'lastName' => $this->lastName,
    'email' => $this->email,
    'site_id' => $this->site_id,
// @asasflow:generated-fields:end
    'site' => $this->site?->name,
    'entity_scopes' => $this->getFormattedEntityScopes(),
];
```

Example JSON payload per user:

```json
{
  "id": 3,
  "firstName": "Customer",
  "lastName": "Test",
  "email": "customer@123.dom",
  "site_id": 3,
  "site": "Site 3",
  "entity_scopes": [
    {
      "type_label": "Customer",
      "label": "KFC"
    }
  ]
}
```

---

<a name="virtual-dropdowns"></a>
## Built-In Virtual Scope Dropdowns

AsasFlow provides two virtual dropdown endpoints for building generic scope-assignment forms (such as `Users → Assign Scope`):

| Endpoint | Returns |
| :--- | :--- |
| `GET /dropdown/entity_scopes/label/value` | All registered scope types (`[{"label": "Customer", "value": "customer"}, ...]`). |
| `GET /dropdown/entity_scope_records/label/value?scope_type=customer` | Tenant-scoped records for the selected `scope_type` (`[{"label": "KFC", "value": 1}, ...]`). |

---

<a name="escape-hatches"></a>
## Escape Hatches

When a service, seeder, or background job intentionally needs to bypass entity scoping while **preserving** tenant isolation:

```php
// 1. Per-query Eloquent escape hatch (keeps tenant_id scope active)
$allTenantOrders = WorkOrders::withoutEntityScopes()->get();

// 2. Scoped closure (keeps tenant_id scope active)
TenantContext::withoutEntityScoping(function () {
    // Runs without entity scopes
});

// 3. Explicit override (useful in queued jobs, CLI commands, or tests)
TenantContext::setEntityScopes(['customer' => [1]]);
```
