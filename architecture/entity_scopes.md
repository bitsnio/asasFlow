# Entity Scopes Architecture (`bitsnio/asasflow`)

> Internal architectural reference for AsasFlow contributors and maintainers.
> For developer usage documentation, see [docs/1.0/features/entity_scopes.md](../docs/1.0/features/entity_scopes.md).
> For the underlying tenant & site scoping layer, see [Multi-Tenancy & Multi-Site Architecture](./tenancy.md).

## 1. Design Philosophy: Separation of Authorization & Data Ownership

AsasFlow strictly separates **feature authorization** from **row-level data ownership**:

- **Roles & Permissions (`spatie/laravel-permission`)** control *what* routes, actions, and menus a user can access. Every tenant is free to name roles however they want (e.g., `"Client Portal"`, `"KFC Requester"`, `"Service Partner"`). **Entity Scoping never checks, hardcodes, or branches on role names.**
- **Entity Scopes (`asasflow_user_scopes`)** control *which* domain records a user can see, select in dropdowns, create, update, or include in reports.
  - **0 scope rows** → user is unscoped within their tenant (internal staff / administrators).
  - **1+ scope rows** → user is strictly scoped to those entity IDs across all layers.

---

## 2. Database Schema & Decoupled Storage

Migration: `database/migrations/2026_12_07_000001_create_asasflow_user_scopes_table.php`

```sql
asasflow_user_scopes (
    id          BIGINT UNSIGNED PRIMARY KEY,
    tenant_id   BIGINT UNSIGNED NULL INDEX,
    user_id     BIGINT UNSIGNED NOT NULL INDEX,
    scope_type  VARCHAR(64) NOT NULL INDEX,   -- e.g. 'customer', 'vendor', 'customer_location'
    scope_id    BIGINT UNSIGNED NOT NULL INDEX,
    is_primary  BOOLEAN DEFAULT TRUE,
    created_at  TIMESTAMP,
    updated_at  TIMESTAMP,
    UNIQUE (tenant_id, user_id, scope_type, scope_id),
    INDEX  (user_id, scope_type)
)
```

### Why a Package-Owned Polymorphic Table (Instead of FK Columns on `users`)
1. **Zero coupling to `Core`**: Downstream modules (`Crm`, `Vms`, `FieldOps`, etc.) never require altering the `users` table.
2. **Unified 1-to-1 and Many-to-Many Support**:
   - Multiple users can share one Customer (`customer: 1`).
   - One user can be restricted to a subset of locations (`customer: 1` + `customer_location: 10`).
   - One account rep can span multiple entities (`customer: 1, 2`).
3. **Identical End State Across Provisioning Flows**: Both `Users → Assign Scope` and `Customers/Vendors → Create Portal User` write the exact same rows to `users`, `model_has_roles`, and `asasflow_user_scopes`.

---

## 3. Component Map

| File | Responsibility |
| :--- | :--- |
| `config/asasflow/scopes.php` | Feature toggle (`enabled`), central `scopes` overrides, and `exempt_tables`. |
| `src/Features/Tenancy/Models/UserScope.php` | Eloquent model backing `asasflow_user_scopes`. |
| `src/Features/Tenancy/Traits/HasEntityScopes.php` | User model trait providing `entityScopes()`, `getEntityScopes()`, `assignEntityScopes()`, `syncEntityScopes()`, `clearEntityScopes()`, with per-request memoization. |
| `src/Features/Tenancy/Services/EntityScopeRegistry.php` | Merges `{module}.entity_scopes` + `config('asasflow.scopes.scopes')`; implements unified query scoping (`applyToQueryBuilder`), cross-entity IDOR validation (`assertForeignKeysAllowed`), and `createPortalUser()`. |
| `src/Features/Tenancy/Services/TenantContext.php` | Holds request-scoped entity scope state (`getEntityScopes`, `setEntityScopes`, `withoutEntityScoping`), recursion guards (`$resolvingEntityScopes`, `$resolvingAuthUser`), and reset logic. |
| `src/Features/Tenancy/Traits/BelongsToTenant.php` | Registers independent `'asasflow_entity_scope'` global scope, `creating` auto-fill + FK guard, `updating` FK guard, and `withoutEntityScopes()` escape hatch. |
| `src/AsasFlowServiceProvider.php` | Registers `EntityScopeRegistry` singleton and the global `Illuminate\Database\Query\Builder::macro('applyAsasFlowScopes', ...)`. |
| `src/Foundation/Http/Dropdown/DropdownService.php` | Applies entity scopes to all DB dropdowns and exposes virtual dropdowns `entity_scopes` and `entity_scope_records`. |
| `src/Features/Cache/Services/CacheKeyGenerator.php` | Appends `es:<md5>` of active entity scopes to every cache key to guarantee zero cross-customer/cross-vendor cache bleed. |

---

## 4. Request Execution Pipeline

```mermaid
flowchart TD
    REQ["Authenticated HTTP Request (JWT / Auth Guard)"] --> CTX["TenantContext::getEntityScopes()"]
    CTX -->|"Memoized per request + userId"| MAP["e.g. { customer: [1], customer_location: [10] }"]
    MAP --> G1["Eloquent Models (BelongsToTenant)"]
    MAP --> G2["DropdownService (DB Dropdowns)"]
    MAP --> G3["Custom Reports (DB::table()->applyAsasFlowScopes())"]
    MAP --> G4["CacheKeyGenerator (es:<hash> isolation)"]

    G1 --> Q1["SELECT: whereIn(table.id / table.column, scopeIds)"]
    G1 --> Q2["CREATING: auto-fill single scope FK + assertForeignKeysAllowed()"]
    G1 --> Q3["UPDATING: assertForeignKeysAllowed(dirty)"]
```

### Recursion Protection
Because resolving the authenticated user (`TenantContext::resolveAuthenticatedUser()`) queries the `users` table and loading scopes queries `asasflow_user_scopes`:
1. Both `users` and `asasflow_user_scopes` are in `config('asasflow.scopes.exempt_tables')`.
2. `TenantContext::isEntityScopingDisabled()` returns `true` whenever `$resolvingAuthUser` or `$resolvingEntityScopes` is `true`, eliminating any possibility of infinite query recursion.

### Cross-Entity IDOR Guard (`EntityScopeRegistry::assertForeignKeysAllowed`)
On every `creating` and `updating` event for a scoped user:
1. **Direct scope check**: If the model sets a column matching an active scope (e.g., `customer_id = 2` while user is scoped to `customer => [1]`), a `ValidationException` (`422`) is thrown immediately.
2. **Cascaded parent check**: For any submitted FK whose target table is itself a registered scope (e.g., `customer_location_id = 20` targeting `customer_locations`), AsasFlow checks whether the target table contains any of the user's active scope columns (e.g., `customer_id`) and executes an `EXISTS` query verifying the referenced row belongs to both the active `tenant_id` and active entity scopes (and is not soft-deleted). If not, `ValidationException` (`422`) is thrown.

### Cache Isolation
`CacheKeyGenerator::generate()` includes `es:<md5(normalizedScopes)>` whenever `TenantContext::getEntityScopes()` is non-empty. This isolates both `DropdownTrait` responses and `AutoCacheMiddleware` / `CacheManager` responses between different customers, branches, and vendors even when `key_strategy.include_user` is disabled.

### Independent Escape Hatches
- `Model::withoutEntityScopes()` removes only `'asasflow_entity_scope'`, **preserving `'asasflow_tenant'` (`tenant_id`) isolation**.
- `Model::withoutTenantScopes()` / `withoutTenancy()` removes both `'asasflow_tenant'` and `'asasflow_entity_scope'`.
- `TenantContext::withoutEntityScoping(fn () => ...)` disables entity scoping inside a closure while keeping tenant scoping intact.
