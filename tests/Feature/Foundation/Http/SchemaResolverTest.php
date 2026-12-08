<?php

declare(strict_types=1);

use Bitsnio\AsasFlow\Facades\Menu;
use Bitsnio\AsasFlow\Foundation\Contracts\ModuleRepositoryInterface;
use Bitsnio\AsasFlow\Foundation\Support\MenuService;
use Bitsnio\AsasFlow\Foundation\Support\ModuleDefinition;
use Bitsnio\AsasFlow\Generators\Menu\MenuBuilder;
use Bitsnio\AsasFlow\Http\Controllers\SchemaController;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

if (!class_exists('Modules\\ResolverDemo\\Models\\Accounts')) {
    eval('
        namespace Modules\\ResolverDemo\\Models;
        class Accounts extends \\Illuminate\\Database\\Eloquent\\Model {
            protected $table = "schema_resolver_accounts";
            protected $fillable = ["name"];
        }
    ');
}

if (!class_exists('Modules\\ResolverDemo\\Http\\Controllers\\Access\\Accounts\\AccountsController')) {
    eval('
        namespace Modules\\ResolverDemo\\Http\\Controllers\\Access\\Accounts;
        use Illuminate\\Database\\Eloquent\\ModelNotFoundException;
        use Illuminate\\Routing\\Controller;
        use Modules\\ResolverDemo\\Models\\Accounts;

        class AccountsController extends Controller
        {
            public function resolveEditRolesSchema(int|string|null $id, array $context = []): array
            {
                if ((int) $id === 999) {
                    throw (new ModelNotFoundException())->setModel(Accounts::class, [$id]);
                }

                return [
                    "roles" => [
                        ["label" => "Admin", "value" => 1],
                        ["label" => "Customer", "value" => 3],
                    ],
                    "extra_ignored_key" => "should-not-leak",
                ];
            }

            public function resolvePrefillDefaultsSchema(int|string|null $id, array $context = []): array
            {
                return [
                    "note" => $id === null ? "create-default-note" : "edit-note-{$id}",
                ];
            }
        }
    ');
}

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/asasflow-schema-resolver-test-' . uniqid();
    mkdir($this->tempDir . '/ResolverDemo/config', 0777, true);
    mkdir($this->tempDir . '/ResolverDemo/schema', 0777, true);

    file_put_contents(
        $this->tempDir . '/ResolverDemo/config/menu.php',
        <<<'PHP'
<?php
return [
    'module' => [
        'name' => 'ResolverDemo',
        'title' => 'Resolver Demo',
        'children' => [
            [
                'name' => 'access',
                'title' => 'Access',
                'children' => [
                    [
                        'name' => 'accounts',
                        'title' => 'Accounts',
                        'type' => 'resource',
                        'model' => true,
                        'schema' => 'Accounts',
                        'actions' => [
                            'editRoles' => [
                                'method' => 'POST',
                                'scope' => 'row',
                                'schema' => true,
                                'resolver' => true,
                            ],
                            'prefillDefaults' => [
                                'method' => 'POST',
                                'scope' => 'page',
                                'schema' => true,
                                'resolver' => [
                                    'enabled' => true,
                                    'on' => ['create', 'edit'],
                                ],
                            ],
                            'missingResolver' => [
                                'method' => 'POST',
                                'scope' => 'row',
                                'schema' => true,
                                'resolver' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
PHP
    );

    file_put_contents(
        $this->tempDir . '/ResolverDemo/schema/Accounts.json',
        json_encode([
            'schema' => [
                'title' => 'Account',
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string'],
                ],
            ],
            'model' => ['name' => ''],
        ], JSON_PRETTY_PRINT)
    );

    file_put_contents(
        $this->tempDir . '/ResolverDemo/schema/accounts.edit-roles.json',
        json_encode([
            'schema' => [
                'title' => 'Assigned role',
                'type' => 'object',
                'properties' => [
                    'roles' => ['type' => 'multi-select', 'title' => 'Roles'],
                ],
            ],
            'model' => ['roles' => []],
        ], JSON_PRETTY_PRINT)
    );

    file_put_contents(
        $this->tempDir . '/ResolverDemo/schema/accounts.prefill-defaults.json',
        json_encode([
            'schema' => [
                'title' => 'Prefill Defaults',
                'type' => 'object',
                'properties' => [
                    'note' => ['type' => 'string', 'title' => 'Note'],
                ],
            ],
            'model' => ['note' => ''],
        ], JSON_PRETTY_PRINT)
    );

    file_put_contents(
        $this->tempDir . '/ResolverDemo/schema/accounts.missing-resolver.json',
        json_encode([
            'schema' => [
                'title' => 'Missing Resolver',
                'type' => 'object',
                'properties' => [
                    'note' => ['type' => 'string'],
                ],
            ],
            'model' => ['note' => ''],
        ], JSON_PRETTY_PRINT)
    );

    Schema::dropIfExists('schema_resolver_accounts');
    Schema::create('schema_resolver_accounts', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    \Modules\ResolverDemo\Models\Accounts::create(['name' => 'Acme Corp']);

    $module = new ModuleDefinition(
        name: 'ResolverDemo',
        path: $this->tempDir . '/ResolverDemo',
        namespace: 'Modules\\ResolverDemo',
    );

    $fakeRepo = new class($module) implements ModuleRepositoryInterface {
        public function __construct(private ModuleDefinition $module) {}

        public function find(string $name): ?ModuleDefinition
        {
            return strtolower($name) === 'resolverdemo' ? $this->module : null;
        }

        public function all(): array
        {
            return ['ResolverDemo' => $this->module];
        }
    };

    $this->app->instance(ModuleRepositoryInterface::class, $fakeRepo);
    $this->app->singleton('asasflow.menu', fn () => new MenuService($fakeRepo, app(MenuBuilder::class)));
    Menu::clearResolvedInstance('asasflow.menu');

    Route::get('schema', [SchemaController::class, 'show'])->name('test.schema.resolver.show');
});

afterEach(function () {
    if (is_dir($this->tempDir)) {
        (new Filesystem())->deleteDirectory($this->tempDir);
    }
});

it('invokes convention action resolver on edit and returns label/value array while dropping extra keys', function () {
    $response = $this->getJson('/schema?link=resolver-demo/access/accounts/edit-roles&id=1');

    $response->assertOk();
    $model = $response->json('data.model');

    expect($model)->toBe([
        'roles' => [
            ['label' => 'Admin', 'value' => 1],
            ['label' => 'Customer', 'value' => 3],
        ],
    ])->and($model)->not->toHaveKey('extra_ignored_key');

    // Without id (create mode), default 'resolver' => true skips resolver and returns defaults
    $createResponse = $this->getJson('/schema?link=resolver-demo/access/accounts/edit-roles');
    $createResponse->assertOk();
    expect($createResponse->json('data.model'))->toBe(['roles' => []]);
});

it('returns 404 when custom resolver throws ModelNotFoundException and 422 when resolver method is missing', function () {
    $notFound = $this->getJson('/schema?link=resolver-demo/access/accounts/edit-roles&id=999');
    $notFound->assertStatus(404);

    $missingMethod = $this->getJson('/schema?link=resolver-demo/access/accounts/missing-resolver&id=1');
    $missingMethod->assertStatus(422);
    expect((string) $missingMethod->json('message'))
        ->toContain('resolveMissingResolverSchema')
        ->toContain('asasflow:generate-controllers ResolverDemo');
});

it('supports opt-in create mode resolution via resolver.on while preserving standard Eloquent lookup on resources without resolver', function () {
    $createPrefill = $this->getJson('/schema?link=resolver-demo/access/accounts/prefill-defaults');
    $createPrefill->assertOk();
    expect($createPrefill->json('data.model'))->toBe(['note' => 'create-default-note']);

    $editPrefill = $this->getJson('/schema?link=resolver-demo/access/accounts/prefill-defaults&id=42');
    $editPrefill->assertOk();
    expect($editPrefill->json('data.model'))->toBe(['note' => 'edit-note-42']);

    // Standard Eloquent resource without 'resolver' => true continues working unchanged
    $standard = $this->getJson('/schema?link=resolver-demo/access/accounts&id=1');
    $standard->assertOk();
    expect($standard->json('data.model'))->toBe(['name' => 'Acme Corp']);
});
