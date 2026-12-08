# Database Seeders & Factories

AsasFlow provides first-class commands to scaffold and execute database seeders and Eloquent factories isolated within your application modules, with full support for single-database multi-tenancy (`tenant_id` / `site_id`) and menu-driven roles & permissions.

---

- [Architecture & Conventions](#architecture)
- [Creating Seeders (`asasflow:make-seeder`)](#creating-seeders)
- [Creating Factories (`asasflow:make-factory`)](#creating-factories)
- [Writing Tenant-Scoped Factories](#tenant-scoped-factories)
- [Seeding Multi-Module Roles & Demo Users](#seeding-roles)
- [Running Seeders (`asasflow:seed`)](#running-seeders)
- [Best Practices](#best-practices)

---

<a name="architecture"></a>
## Architecture & Conventions

Each module owns its database seeders and factories under standard PSR-4 directories:

```
Modules/
├── Core/
│   └── database/
│       ├── factories/
│       │   ├── SitesFactory.php              # Namespace: Modules\Core\Database\Factories
│       │   └── UsersFactory.php
│       └── seeders/
│           ├── CoreDatabaseSeeder.php        # Master Seeder (auto-detected by asasflow:seed Core)
│           ├── InitialCoreSeeder.php         # Tenant, HQ Site, Super Admin
│           ├── CoreRolesSeeder.php           # Multi-module Roles, Permissions & Demo Users
│           └── CoreSampleDataSeeder.php      # Sample Sites & Staff Users via Factories
└── Vms/
    └── database/
        ├── factories/
        │   ├── ServiceCategoriesFactory.php  # Namespace: Modules\Vms\Database\Factories
        │   ├── ServicesFactory.php
        │   ├── VendorsFactory.php
        │   └── VendorContractsFactory.php
        └── seeders/
            ├── VmsDatabaseSeeder.php         # Master Seeder (auto-detected by asasflow:seed Vms)
            └── VmsSampleDataSeeder.php       # Interconnected Sample VMS Data
```

### Autoloading
Ensure your module's `composer.json` registers the database namespaces (added automatically by `asasflow:make-module`):

```json
{
    "autoload": {
        "psr-4": {
            "Modules\\Vms\\": "app/",
            "Modules\\Vms\\Database\\Factories\\": "database/factories/",
            "Modules\\Vms\\Database\\Seeders\\": "database/seeders/"
        }
    }
}
```

---

<a name="creating-seeders"></a>
## Creating Seeders: `asasflow:make-seeder`

Use the `asasflow:make-seeder` command (alias: `asasflow:make-seed`) to generate a new seeder class in a module:

```bash
php artisan asasflow:make-seeder [Name] [Module] [options]
```

### Examples

#### 1. Standard Seeder
Creates `Modules/Vms/database/seeders/VmsSampleDataSeeder.php`:

```bash
php artisan asasflow:make-seeder VmsSampleData Vms
```

Generated code:
```php
<?php

declare(strict_types=1);

namespace Modules\Vms\Database\Seeders;

use Illuminate\Database\Seeder;

class VmsSampleDataSeeder extends Seeder
{
    public function run(): void
    {
        //
    }
}
```

#### 2. Master Database Seeder (`--master`)
Creates a module-level root seeder (`Modules/Vms/database/seeders/VmsDatabaseSeeder.php`) that `asasflow:seed Vms` automatically discovers and executes:

```bash
php artisan asasflow:make-seeder Vms Vms --master
```

#### 3. Overwriting Existing Seeders (`--force`)
```bash
php artisan asasflow:make-seeder VmsSampleData Vms --force
```

> {info} **Interactive Selection:** If you omit the module name in an interactive shell, AsasFlow prompts you to select from available modules.

---

<a name="creating-factories"></a>
## Creating Factories: `asasflow:make-factory`

Use `asasflow:make-factory` to scaffold an Eloquent model factory inside the target module:

```bash
php artisan asasflow:make-factory [Name] [Module] [options]
```

### Examples

#### 1. Auto-Derived Model
If `--model` is omitted, AsasFlow automatically derives the model from the factory name (e.g. `VendorsFactory` -> `Modules\Vms\Models\Vendors`):

```bash
php artisan asasflow:make-factory Vendors Vms
```

Generated `Modules/Vms/database/factories/VendorsFactory.php`:
```php
<?php

declare(strict_types=1);

namespace Modules\Vms\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Vms\Models\Vendors;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\Modules\Vms\Models\Vendors>
 */
class VendorsFactory extends Factory
{
    protected $model = Vendors::class;

    public function definition(): array
    {
        return [
            //
        ];
    }
}
```

#### 2. Explicit Model Option (`--model`)
Specify a model name in the same module or a fully qualified class name:

```bash
# Model in same module (Modules\Vms\Models\ServiceCategories)
php artisan asasflow:make-factory ServiceCategoriesFactory Vms --model=ServiceCategories

# Fully qualified class name
php artisan asasflow:make-factory UserFactory Core --model="Modules\Core\Models\Users"
```

---

<a name="tenant-scoped-factories"></a>
## Writing Tenant-Scoped Factories & Seeders

Because AsasFlow models use the `BelongsToTenant` trait, follow two conventions so your factories and seeders work reliably both in CLI seeding and automated tests:

### 1. Add a `forTenant()` State Helper on Factories
```php
class ServiceCategoriesFactory extends Factory
{
    protected $model = ServiceCategories::class;

    public function definition(): array
    {
        return [
            'tenant_id'   => 1,
            'site_id'     => 1,
            'name'        => $this->faker->unique()->words(2, true) . ' Services',
            'code'        => strtoupper($this->faker->unique()->bothify('CAT-####')),
            'description' => $this->faker->sentence(12),
            'is_active'   => true,
        ];
    }

    public function forTenant(int $tenantId, ?int $siteId = null): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $tenantId,
            'site_id'   => $siteId,
        ]);
    }
}
```

### 2. Set & Reset `TenantContext` Inside Seeders
Always set `TenantContext::setTenant($tenant)` (and `TenantContext::setSiteId($site->id)` when applicable) inside your seeder, and reset it in a `finally` block. Invoke factories directly via `FactoryClass::new()` so seeders remain decoupled from `HasFactory` even if models are regenerated with `--force`:

```php
use Bitsnio\AsasFlow\Features\Tenancy\Models\Tenant;
use Bitsnio\AsasFlow\Features\Tenancy\Services\TenantContext;
use Modules\Vms\Database\Factories\ServiceCategoriesFactory;
use Modules\Vms\Models\ServiceCategories;

try {
    $tenant = Tenant::where('slug', 'primary')->firstOrFail();
    TenantContext::setTenant($tenant);

    // Idempotent check before creating via factory
    $category = ServiceCategories::withoutTenantScopes()
        ->where('tenant_id', $tenant->id)
        ->where('code', 'CAT-0001')
        ->first()
        ?? ServiceCategoriesFactory::new()
            ->forTenant($tenant->id, $siteId)
            ->create([
                'code' => 'CAT-0001',
                'name' => 'HVAC Systems',
            ]);
} finally {
    TenantContext::reset();
}
```

---

<a name="seeding-roles"></a>
## Seeding Multi-Module Roles & Demo Users

A recommended pattern in your `Core` module is a dedicated `CoreRolesSeeder` that syncs permissions across **all discovered modules** and creates role personas (such as `super-admin`, `admin`, `customer`, `vendor`, `fieldops`, `accounts-payable`, `accounts-receivable`, `crm-manager`, `vms-manager`) along with 1 sample login user per role:

```php
use Bitsnio\AsasFlow\Facades\Permission;
use Bitsnio\AsasFlow\Foundation\Models\Role;

// 1. Sync every permission from every module's config/menu.php
Permission::syncPermissions();

$allPermissions = array_values(array_unique(
    array_column(Permission::getAllPermissions(null, false), 'name')
));

// 2. Example: Tenant Admin role (all module features except creating/managing central tenants)
$tenantAdminPermissions = array_values(array_diff($allPermissions, [
    'core.tenancy.tenants.create',
    'core.tenancy.tenants.delete',
    'core.tenancy.tenants.activate',
    'core.tenancy.tenants.suspend',
]));

// 3. Upsert role safely (handles soft-deleted or legacy NULL tenant_id rows)
$role = Role::withoutTenantScopes()
    ->withTrashed()
    ->where('name', 'admin')
    ->where('guard_name', 'api')
    ->first();

if ($role) {
    if ($role->trashed()) {
        $role->restore();
    }
    $role->update([
        'tenant_id'   => $tenant->id,
        'description' => 'Tenant Administrator with full access except central tenant management.',
        'is_active'   => true,
    ]);
} else {
    $role = Role::create([
        'tenant_id'   => $tenant->id,
        'name'        => 'admin',
        'guard_name'  => 'api',
        'description' => 'Tenant Administrator with full access except central tenant management.',
        'is_active'   => true,
    ]);
}

// 4. Sync permissions and assign role to sample user
Permission::assignPermissionsToRole($role->id, $tenantAdminPermissions, true, 'api');
Permission::assignRoleToUsers($role->id, $adminUser->id, true, 'api');
```

---

<a name="running-seeders"></a>
## Running Seeders: `asasflow:seed`

Use `asasflow:seed` (aliases: `asasflow:module:seed`, `asasflow:db:seed`) to execute seeders for a specific module or across all modules.

### Examples

#### 1. Seed a Specific Module
Auto-detects the module's master seeder (`{Module}DatabaseSeeder`, `DatabaseSeeder`, or all seeders under `database/seeders`):

```bash
php artisan asasflow:seed Core
php artisan asasflow:seed Vms
```

#### 2. Seed a Specific Seeder Class
```bash
php artisan asasflow:seed Core --class=CoreRolesSeeder
php artisan asasflow:seed Vms --class=VmsSampleDataSeeder
```

#### 3. Seed All Enabled Modules
Run seeders across all discovered modules in one command:

```bash
php artisan asasflow:seed
```

#### 4. Target a Specific Tenant (`--tenant=<id|slug>`)
Seed all modules (or a single module/seeder) strictly into a specific tenant — ideal when keeping Tenant #1 clean for production while seeding a full end-to-end workflow dataset into a dedicated test tenant:

```bash
# Production bootstrap (super-admin + first tenant + roles only, zero sample data)
php artisan asasflow:seed Core --class=InitialCoreSeeder --force
php artisan asasflow:seed Core --class=CoreRolesSeeder --force

# Seed all modules into a specific test tenant by ID or slug
php artisan asasflow:seed --tenant=2
php artisan asasflow:seed --tenant=test-org

# Seed a single module into a specific tenant
php artisan asasflow:seed Crm --tenant=2
```

#### 5. Additional Options
```bash
# Specify database connection
php artisan asasflow:seed Core --database=tenant_pgsql

# Force execution in production environments
php artisan asasflow:seed Core --force
```

---

<a name="best-practices"></a>
## Best Practices

1. **Orchestrate Child Seeders in `{Module}DatabaseSeeder`**:
   Keep each concern in its own seeder (`InitialCoreSeeder`, `CoreRolesSeeder`, `CoreSampleDataSeeder`) and invoke them in dependency order inside `{Module}DatabaseSeeder`:
   ```php
   namespace Modules\Core\Database\Seeders;

   use Illuminate\Database\Seeder;

   class CoreDatabaseSeeder extends Seeder
   {
       public function run(): void
       {
           $this->call([
               InitialCoreSeeder::class,
               CoreRolesSeeder::class,
               CoreSampleDataSeeder::class,
           ]);
       }
   }
   ```
2. **Make Every Seeder Idempotent**:
   Always look up deterministic sample records by unique business keys (`slug`, `code`, `email`, `contract_number`) before inserting so running `php artisan asasflow:seed` multiple times never duplicates rows or triggers unique constraint violations.
3. **Use `withoutTenantScopes()` for Existence Checks**:
   When checking whether a record already exists inside a seeder, pair `withoutTenantScopes()` with an explicit `->where('tenant_id', $tenant->id)` so site-level scoping never hides an existing record from another branch.
4. **Re-generate Composer Autoload When Needed**:
   After scaffolding new modules or seeders/factories, run `composer dump-autoload` if PHP does not resolve the new classes automatically.
