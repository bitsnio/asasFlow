<?php

declare(strict_types=1);

use Bitsnio\AsasFlow\Foundation\Support\MenuDefinition;
use Bitsnio\AsasFlow\Foundation\Support\ModuleDefinition;
use Bitsnio\AsasFlow\Foundation\Support\SchemaDefinition;
use Bitsnio\AsasFlow\Generators\Migration\MigrationGenerator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/asasflow-migration-gen-test-' . uniqid();
    mkdir($this->tempDir, 0777, true);
});

afterEach(function () {
    Schema::dropIfExists('mg_users');
    if (Schema::hasTable('migrations')) {
        DB::table('migrations')->where('migration', 'like', '%_mg_users_%')->delete();
    }

    if (is_dir($this->tempDir)) {
        (new Filesystem())->deleteDirectory($this->tempDir);
    }
});

function makeMigrationTestModule(string $baseDir, string $name = 'Core'): ModuleDefinition
{
    $modulePath = $baseDir . '/' . $name;
    mkdir($modulePath . '/database/migrations', 0777, true);
    mkdir($modulePath . '/schema', 0777, true);

    return new ModuleDefinition(
        name: $name,
        path: $modulePath,
        namespace: "Modules\\{$name}",
    );
}

function makeMigrationTestDefinition(string $table = 'mg_users'): MenuDefinition
{
    return new MenuDefinition(
        module: 'Core',
        name: str_replace('_', '-', $table),
        title: 'Users',
        path: ['core', 'access', str_replace('_', '-', $table)],
        type: 'resource',
        model: true,
        controllerClass: 'MgUsersController',
        resourceClass: 'MgUsersResource',
        config: [
            'table' => $table,
            'tenancy' => true,
            'site' => true,
        ],
    );
}

function ensureMigrationsTableExists(): void
{
    if (!Schema::hasTable('migrations')) {
        Schema::create('migrations', function (Blueprint $table) {
            $table->increments('id');
            $table->string('migration');
            $table->integer('batch');
        });
    }
}

it('updates @asasflow:columns in-place for un-executed migrations while preserving custom columns, indexes, and 12-space indentation', function () {
    $module = makeMigrationTestModule($this->tempDir);
    $definition = makeMigrationTestDefinition();

    $initialSchema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email', 'role_id'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'maxLength' => 255],
                'role_id' => ['type' => 'string', 'maxLength' => 255],
            ],
        ],
    ]);

    $generator = app(MigrationGenerator::class);
    $first = $generator->syncFromSchema($module, $definition, $initialSchema);

    expect($first['action'])->toBe('created');

    // Developer adds a custom column and a composite unique index outside @asasflow:columns
    $existing = file_get_contents($first['path']);
    $customized = str_replace(
        "            \$table->timestamps();",
        "            \$table->dateTime('email_verified_at')->nullable();\n            \$table->timestamps();\n            \$table->unique(['tenant_id', 'email'], 'mg_users_tenant_email_unique');",
        $existing,
    );
    file_put_contents($first['path'], $customized);

    // Schema removes role_id
    $updatedSchema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'maxLength' => 255],
            ],
        ],
    ]);

    $second = $generator->syncFromSchema($module, $definition, $updatedSchema);
    $contents = file_get_contents($second['path']);

    expect($second['action'])->toBe('updated-generated-columns')
        ->and($contents)->not->toContain("'role_id'")
        ->and($contents)->toContain("            // @asasflow:columns:start\n")
        ->and($contents)->toContain("\n            // @asasflow:columns:end\n")
        ->and($contents)->toContain("\$table->dateTime('email_verified_at')->nullable();")
        ->and($contents)->toContain("\$table->unique(['tenant_id', 'email'], 'mg_users_tenant_email_unique');");
});

it('reports schema drift instead of silently skipping when a column is removed or modified after create migration was executed', function () {
    ensureMigrationsTableExists();

    $module = makeMigrationTestModule($this->tempDir);
    $definition = makeMigrationTestDefinition();
    $generator = app(MigrationGenerator::class);

    $initialSchema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email', 'role_id'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 255],
                'email' => ['type' => 'string', 'maxLength' => 255],
                'role_id' => ['type' => 'string', 'maxLength' => 255],
            ],
        ],
    ]);

    $created = $generator->syncFromSchema($module, $definition, $initialSchema);
    $migrationName = pathinfo($created['path'], PATHINFO_FILENAME);

    // Simulate executed migration + live DB table
    DB::table('migrations')->insert(['migration' => $migrationName, 'batch' => 1]);
    Schema::create('mg_users', function (Blueprint $table) {
        $table->id();
        $table->foreignId('tenant_id')->index();
        $table->foreignId('site_id')->nullable()->index();
        $table->string('firstName', 255);
        $table->string('email', 255);
        $table->string('role_id', 255);
        $table->timestamps();
    });

    // Remove role_id and narrow firstName maxLength from 255 -> 100
    $driftedSchema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'maxLength' => 255],
            ],
        ],
    ]);

    $result = $generator->syncFromSchema($module, $definition, $driftedSchema);

    expect($result['action'])
        ->toContain('already executed')
        ->toContain('removed: role_id')
        ->toContain('modified: firstName')
        ->toContain('--force');
});

it('updates ONLY @asasflow:columns when --force is passed on an already-executed create migration, preserving custom code outside markers', function () {
    ensureMigrationsTableExists();

    $module = makeMigrationTestModule($this->tempDir);
    $definition = makeMigrationTestDefinition();
    $generator = app(MigrationGenerator::class);

    $initialSchema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email', 'role_id'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'maxLength' => 255],
                'role_id' => ['type' => 'string', 'maxLength' => 255],
            ],
        ],
    ]);

    $created = $generator->syncFromSchema($module, $definition, $initialSchema);
    $migrationName = pathinfo($created['path'], PATHINFO_FILENAME);

    // Add custom column + unique constraint outside @asasflow:columns
    $existing = file_get_contents($created['path']);
    $customized = str_replace(
        "            \$table->timestamps();",
        "            \$table->dateTime('email_verified_at')->nullable();\n            \$table->timestamps();\n            \$table->unique(['tenant_id', 'email'], 'mg_users_tenant_email_unique');",
        $existing,
    );
    file_put_contents($created['path'], $customized);

    // Mark migration as executed in DB
    DB::table('migrations')->insert(['migration' => $migrationName, 'batch' => 1]);
    Schema::create('mg_users', function (Blueprint $table) {
        $table->id();
        $table->foreignId('tenant_id')->index();
        $table->foreignId('site_id')->nullable()->index();
        $table->string('firstName', 100);
        $table->string('email', 255);
        $table->string('role_id', 255);
        $table->dateTime('email_verified_at')->nullable();
        $table->timestamps();
    });

    // Remove role_id and run with --force
    $updatedSchema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'maxLength' => 255],
            ],
        ],
    ]);

    $forced = $generator->syncFromSchema($module, $definition, $updatedSchema, ['force' => true]);
    $contents = file_get_contents($forced['path']);

    expect($forced['action'])->toBe('updated-generated-columns (forced)')
        ->and($contents)->not->toContain("'role_id'")
        ->and($contents)->toContain("\$table->string('firstName', 100);")
        ->and($contents)->toContain("\$table->dateTime('email_verified_at')->nullable();")
        ->and($contents)->toContain("\$table->unique(['tenant_id', 'email'], 'mg_users_tenant_email_unique');");
});

it('creates a Schema::hasColumn-guarded alter migration when new columns are added after create migration was executed', function () {
    ensureMigrationsTableExists();

    $module = makeMigrationTestModule($this->tempDir);
    $definition = makeMigrationTestDefinition();
    $generator = app(MigrationGenerator::class);

    $initialSchema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'maxLength' => 255],
            ],
        ],
    ]);

    $created = $generator->syncFromSchema($module, $definition, $initialSchema);
    $migrationName = pathinfo($created['path'], PATHINFO_FILENAME);

    DB::table('migrations')->insert(['migration' => $migrationName, 'batch' => 1]);
    Schema::create('mg_users', function (Blueprint $table) {
        $table->id();
        $table->foreignId('tenant_id')->index();
        $table->foreignId('site_id')->nullable()->index();
        $table->string('firstName', 100);
        $table->string('email', 255);
        $table->timestamps();
    });

    // Add a new nullable phone column
    $extendedSchema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'maxLength' => 255],
                'phone' => ['type' => 'string', 'maxLength' => 30],
            ],
        ],
    ]);

    $alter = $generator->syncFromSchema($module, $definition, $extendedSchema);
    $alterContents = file_get_contents($alter['path']);

    expect($alter['action'])->toBe('created-alter-migration (added: phone)')
        ->and($alterContents)->toContain("if (!Schema::hasColumn('mg_users', 'phone'))")
        ->and($alterContents)->toContain("\$table->string('phone', 30)->nullable();")
        ->and($alterContents)->toContain("if (Schema::hasColumn('mg_users', 'phone'))")
        ->and($alterContents)->toContain("\$table->dropColumn('phone');");
});
