<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Console\Commands\Database;

use Bitsnio\AsasFlow\Features\Tenancy\Models\Tenant;
use Bitsnio\AsasFlow\Features\Tenancy\Services\TenantContext;
use Bitsnio\AsasFlow\Foundation\Contracts\ModuleRepositoryInterface;
use Bitsnio\AsasFlow\Foundation\Support\ModuleDefinition;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

class SeedCommand extends Command
{
    protected $signature = 'asasflow:seed
                            {module? : The module to seed (omit to seed all modules)}
                            {--class= : The class name of the root seeder}
                            {--tenant= : Target tenant ID or slug to seed data into}
                            {--database= : The database connection to use}
                            {--force : Force the operation in production}';

    protected $description = 'Run database seeders for the specified module or all enabled modules.';

    protected $aliases = [
        'asasflow:module:seed',
        'asasflow:db:seed',
    ];

    public function handle(ModuleRepositoryInterface $modules): int
    {
        $tenantInitializedHere = false;

        try {
            $tenantOption = $this->option('tenant');

            if ($tenantOption !== null && trim((string) $tenantOption) !== '') {
                $tenant = $this->resolveTargetTenant(trim((string) $tenantOption));

                if (! $tenant) {
                    $this->error("Tenant [{$tenantOption}] not found.");

                    return self::FAILURE;
                }

                TenantContext::setTenant($tenant);
                $tenantInitializedHere = true;
                $this->components->info("Targeting tenant [#{$tenant->getKey()} — {$tenant->getAttribute('name')} ({$tenant->getAttribute('slug')})]");
            }

            $moduleName = $this->argument('module');

            if ($moduleName !== null && trim((string) $moduleName) !== '') {
                $module = $modules->find(trim((string) $moduleName));

                if (! $module) {
                    $this->error("Module [{$moduleName}] does not exist.");

                    return self::FAILURE;
                }

                return $this->seedModule($module) ? self::SUCCESS : self::FAILURE;
            }

            $all = $this->orderModulesForSeeding($modules->all());

            if (empty($all)) {
                $this->warn('No AsasFlow modules found to seed.');

                return self::SUCCESS;
            }

            $hasFailure = false;

            foreach ($all as $module) {
                if (! $this->seedModule($module)) {
                    $hasFailure = true;
                }
            }

            return $hasFailure ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            if ($this->getOutput()->isVerbose()) {
                $this->line($e->getTraceAsString());
            }

            return self::FAILURE;
        } finally {
            if ($tenantInitializedHere) {
                TenantContext::reset();
            }
        }
    }

    protected function resolveTargetTenant(string $identifier): ?Model
    {
        $tenantModel = (string) config('asasflow.tenancy.tenant_model', Tenant::class);

        if (! class_exists($tenantModel)) {
            $tenantModel = Tenant::class;
        }

        $query = $tenantModel::query();

        if (ctype_digit($identifier)) {
            return $query->where('id', (int) $identifier)->first();
        }

        return $query->where('slug', $identifier)
            ->orWhere('domain', $identifier)
            ->first();
    }

    /**
     * Order modules so foundational modules (Core, Vms, Crm, FieldOps, Receivables, Payables)
     * always seed in dependency-safe order when running `asasflow:seed` without a module argument.
     *
     * @param  array<string, ModuleDefinition>  $modules
     * @return array<int, ModuleDefinition>
     */
    protected function orderModulesForSeeding(array $modules): array
    {
        $priority = [
            'core' => 10,
            'vms' => 20,
            'crm' => 30,
            'fieldops' => 40,
            'receivables' => 50,
            'payables' => 60,
        ];

        $list = array_values($modules);

        usort($list, static function (ModuleDefinition $a, ModuleDefinition $b) use ($priority): int {
            $pa = $priority[strtolower($a->getName())] ?? 100;
            $pb = $priority[strtolower($b->getName())] ?? 100;

            return $pa <=> $pb ?: strcmp($a->getName(), $b->getName());
        });

        return $list;
    }

    protected function seedModule(ModuleDefinition $module): bool
    {
        $this->components->info("Seeding module [{$module->getName()}]...");

        $seeders = $this->resolveSeeders($module);

        if (empty($seeders)) {
            $this->components->warn("Module [{$module->getName()}] has no seeders found.");

            return true;
        }

        $allSuccessful = true;

        foreach ($seeders as $seederClass) {
            $params = ['--class' => $seederClass];

            if ($database = $this->option('database')) {
                $params['--database'] = $database;
            }

            if ($this->option('force')) {
                $params['--force'] = true;
            }

            $exitCode = $this->call('db:seed', $params);

            if ($exitCode !== self::SUCCESS) {
                $this->components->error("Failed seeding [{$seederClass}] in module [{$module->getName()}].");
                $allSuccessful = false;
            } else {
                $this->components->info("Seeded [{$seederClass}] successfully.");
            }
        }

        return $allSuccessful;
    }

    /**
     * @return array<int, string>
     */
    protected function resolveSeeders(ModuleDefinition $module): array
    {
        if ($classOption = $this->option('class')) {
            $trimmed = trim((string) $classOption);

            if (class_exists($trimmed)) {
                return [$trimmed];
            }

            $namespaced = $module->namespace . '\\Database\\Seeders\\' . Str::studly($trimmed);

            if (class_exists($namespaced)) {
                return [$namespaced];
            }

            return [$trimmed];
        }

        $masterName = Str::studly($module->getName()) . 'DatabaseSeeder';
        $masterClass = $module->namespace . '\\Database\\Seeders\\' . $masterName;

        if (class_exists($masterClass)) {
            return [$masterClass];
        }

        $defaultClass = $module->namespace . '\\Database\\Seeders\\DatabaseSeeder';

        if (class_exists($defaultClass)) {
            return [$defaultClass];
        }

        // Scan the module's database/seeders directory for *Seeder.php files
        $seederDir = $module->getPath() . '/database/seeders';

        if (! is_dir($seederDir)) {
            return [];
        }

        $seeders = [];
        $files = glob($seederDir . '/*Seeder.php') ?: [];

        foreach ($files as $file) {
            $basename = basename($file, '.php');
            $fqcn = $module->namespace . '\\Database\\Seeders\\' . $basename;

            if (class_exists($fqcn)) {
                $seeders[] = $fqcn;
            }
        }

        return $seeders;
    }
}
