# Multi-Tenancy & Multi-Site Architecture (`bitsnio/asasflow`)

> Internal architectural reference for AsasFlow contributors and maintainers.
> For the complementary row-level portal scoping layer, see [Entity Scopes Architecture](./entity_scopes.md).

## 1. Overview & Supported Strategies

AsasFlow supports two multi-tenancy strategies configured in `config/asasflow/tenancy.php` (`asasflow.tenancy.database_strategy`):

1. **`single` (Default — Single-Database Multi-Tenancy + Optional Multi-Site)**:
   - Shared database tables carrying `tenant_id` (required) and optional `site_id` (nullable) columns.
   - Automatic query scoping and attribute injection via the `BelongsToTenant` Eloquent trait, `TenantContext`, `DropdownService`, and the `DB::table()->applyAsasFlowScopes()` macro.
2. **`separate` (Multi-Database Multi-Tenancy)**:
   - Landlord/central database stores `asasflow_tenants` and `asasflow_tenant_domains`.
   - `TenantContext::setTenant()` dynamically reconfigures the `tenant` database connection (`database.connections.tenant.database`), purges/reconnects the connection, and switches `database.default`.

---

## 2. Core Components

| File | Responsibility |
| :--- | :--- |
| `config/asasflow/tenancy.php` | Central tenancy config: `enabled`, `database_strategy`, `site_enabled`, column names (`tenant_id`, `site_id`), `exempt_tables`, `site_exempt_tables`, `central_domains`, `central_routes`, `tenant_model`, connection names, and cache TTL. |
| `src/Features/Tenancy/TenancyServiceProvider.php` | Registers `asasflow.tenancy` middleware alias (`InitializeTenancy`) and attaches it to `module.*` routes via `RouteMatched` when `asasflow.tenancy.enabled` is true. |
| `src/Features/Tenancy/Http/Middleware/InitializeTenancy.php` | Skips central routes/domains, initializes the current tenant via `TenantContext::initialize()`, attaches `tenant` & `tenant_id` to `$request->attributes`, and returns `404` if unresolved/inactive. |
| `src/Features/Tenancy/Models/Tenant.php` | Package landlord model (`asasflow_tenants`) with `slug`, `name`, `domain`, `database`, `settings`, `is_active`, `plan`, `domains()` relation, and `getDatabaseName()`. |
| `src/Features/Tenancy/Models/TenantDomain.php` | Verified domain mapping model (`asasflow_tenant_domains`) linking hostnames to tenants. |
| `src/Features/Tenancy/Services/TenantContext.php` | Request-scoped static context holding active `Tenant`, `tenant_id`, `site_id`, entity scopes, re-entrancy guards, cache prefix isolation, and `runForTenant()` / `withoutScoping()` / `withoutSiteScoping()` helpers. |
| `src/Features/Tenancy/Traits/BelongsToTenant.php` | Eloquent trait registering global scopes (`asasflow_tenant` & `asasflow_entity_scope`), `creating`/`updating` lifecycle hooks, and query escape hatches. |
| `src/Features/Tenancy/Contracts/TenantAware.php` | Marker contract for tenant-aware services/components. |

---

## 3. Tenant & Site Resolution Lifecycle

```mermaid
flowchart TD
    REQ["Incoming API Request"] --> MW{"InitializeTenancy Middleware"}
    MW -->|"Central route/domain"| SKIP["Skip tenant switch (landlord)"]
    MW -->|"Tenant route"| RES["TenantContext::resolveTenant()"]
    RES -->|"1. Explicit identifier"| FIND["findTenant() (cached)"]
    RES -->|"2. X-Tenant-ID header"| FIND
    RES -->|"3. X-Tenant-Slug header"| FIND
    RES -->|"4. Host domain lookup"| DOM["TenantDomain (verified, cached)"]
    FIND --> SET["TenantContext::setTenant()"]
    DOM --> SET
    SET --> PREFIX["Prefix cache key: t{id}_{originalPrefix}"]
    SET --> DB{"Strategy == separate?"}
    DB -->|"Yes"| SWITCH["Switch DB connection to tenant DB"]
    DB -->|"No (single)"| SITE["TenantContext::resolveAndSetSite()"]
    SITE --> AUTH["Fallback on demand: getTenantId() / getSiteId() from authenticated JWT user"]
```

### Tenant ID Resolution Precedence (`TenantContext::getTenantId()`)
1. Explicit static `$currentTenantId` (set via `setTenant()` or `setTenantId()`).
2. Bound `current.tenant` model key from the container.
3. Authenticated user's `tenant_id` attribute resolved safely via `TenantContext::resolveAuthenticatedUser()` (checks `auth('api')`, default `auth()`, then `JWTAuth::parseToken()->authenticate()`).

### Site ID Resolution Precedence (`TenantContext::getSiteId()`)
1. Explicit static `$currentSiteId` (set via `setSiteId()` or `InitializeTenancy::resolveAndSetSite()` from `X-Site-ID` header → `site_id` input → `auth()->user()->site_id`).
2. Authenticated user's `site_id` attribute via `TenantContext::resolveAuthenticatedUser()`.

### Re-Entrancy & Infinite Recursion Protection
Authenticating a JWT token queries the `users` table (`Users` uses `BelongsToTenant`). Without protection, `BelongsToTenant` would call `TenantContext::getTenantId()` → `resolveAuthenticatedUser()` → query `users` → infinite loop.

`TenantContext` prevents this with:
- `protected static bool $resolvingAuthUser = false;` (set in `try/finally` inside `resolveAuthenticatedUser()`).
- `isScopingDisabled()` and `isSiteScopingDisabled()` both return `true` while `$resolvingAuthUser === true`.
- Per-request memoization (`$cachedRequestId` via `spl_object_id(app('request'))` + `$cachedAuthUser`) so JWT parsing runs at most once per HTTP request.

---

## 4. `BelongsToTenant` Global Scopes & Lifecycle Hooks

When a model uses `BelongsToTenant` in `single` strategy mode:

### Global Scope `'asasflow_tenant'` (SELECT / UPDATE / DELETE)
1. Skips if tenancy disabled, `TenantContext::isScopingDisabled()`, table is in `tenancy.exempt_tables`, or model defines `public bool $disableTenantScope = true;`.
2. If `$tenantId !== null` and `tenant_id` is in `$model->getFillable()`:
   - Adds `WHERE {table}.tenant_id = $tenantId`.
3. If `site_enabled` is true, `!TenantContext::isSiteScopingDisabled()`, table is not in `site_exempt_tables`, model does not define `public bool $disableSiteScope = true;`, and `site_id` is in `$model->getFillable()`:
   - If `$siteId !== null`: adds `WHERE {table}.site_id = $siteId`.

### Model-Level Opt-Out vs. Table-Level Exemption
- **`site_exempt_tables`** (`config/asasflow/tenancy.php`, e.g. `sites`, `roles`):
  - Generators (`MigrationGenerator`, `ModelGenerator`) **do NOT create** a `site_id` column or `$fillable` entry, AND `BelongsToTenant` skips site scoping.
- **`public bool $disableSiteScope = true;` on a Model** (e.g. `Modules\Core\Models\Users`):
  - Table **retains** its `site_id` column (so records can be assigned to a site), while `BelongsToTenant` skips automatic `WHERE site_id = ?` filtering so tenant admins can manage records across all sites within their tenant.

### `creating` Hook Auto-Population
On `Model::creating`:
1. Auto-fills `tenant_id` (from `TenantContext`, request input/header, or fallback `1`).
2. Auto-fills `site_id` (if enabled, not exempt, and `$disableSiteScope` is not true).
3. Auto-fills `created_by` from the authenticated user's primary key (if `created_by` is in `$fillable`).
4. Auto-fills single entity scopes and runs cross-entity foreign-key guard (see [Entity Scopes Architecture](./entity_scopes.md)).
5. Invokes `CodeGeneratorService::applyToModel($model)` to assign sequential tenant-isolated codes.

### Query & Context Escape Hatches

| Escape Hatch | Removes `tenant_id`? | Removes `site_id`? | Removes Entity Scopes? |
| :--- | :---: | :---: | :---: |
| `Model::withoutSiteScope()` / `tenantScopeOnly()` | No (preserved) | **Yes** | No (preserved) |
| `Model::withoutEntityScopes()` | No (preserved) | No (preserved) | **Yes** |
| `Model::withoutTenantScopes()` / `withoutTenancy()` | **Yes** | **Yes** | **Yes** |
| `Model::forTenant($id)` | Replaces with `$id` | **Yes** | No (preserved) |
| `Model::forSite($siteId)` | No (preserved) | Replaces with `$siteId` | No (preserved) |
| `TenantContext::withoutSiteScoping($cb)` | No | **Yes** | No |
| `TenantContext::withoutEntityScoping($cb)` | No | No | **Yes** |
| `TenantContext::withoutScoping($cb)` | **Yes** | **Yes** | **Yes** |

---

## 5. Cross-Layer Integration

### Generators (`MigrationGenerator` & `ModelGenerator`)
- Automatically inject `tenant_id` (and nullable `site_id`, unless `site => false` in `menu.php` or table is in `site_exempt_tables`) into generated migrations and `$fillable` blocks.
- Automatically attach `use BelongsToTenant;` to generated module models.

### Dropdowns & Raw Query Builder Reports
- `DropdownService::applyTenantScope()` scopes database dropdowns by `tenant_id` (unless exempt).
- `DB::table(...)->applyAsasFlowScopes($table, $alias)` applies `tenant_id`, `site_id`, and all active entity scopes consistently to custom SQL/JOIN reports via `EntityScopeRegistry::applyToQueryBuilder()`.

### Cache Isolation
- `TenantContext::setTenant()` prefixes Laravel's `cache.prefix` with `t{tenant_id}_`.
- `DropdownTrait` / `CacheManager` / `CacheKeyGenerator` isolate cached responses per user and active entity scopes (`es:<hash>`).

### Queue / Console / Test Execution
- Use `TenantContext::runForTenant($tenant, fn () => ..., $siteId)` to safely execute jobs or CLI commands under a specific tenant and restore prior state in `finally`.
- Always call `TenantContext::reset()` in test `beforeEach()` / `afterEach()` hooks to clear static state between test cases.
