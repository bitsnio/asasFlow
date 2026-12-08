<?php

declare(strict_types=1);

use Bitsnio\AsasFlow\Facades\Menu;
use Bitsnio\AsasFlow\Foundation\Contracts\ModuleRepositoryInterface;
use Bitsnio\AsasFlow\Foundation\Support\MenuService;
use Bitsnio\AsasFlow\Foundation\Support\ModuleDefinition;
use Bitsnio\AsasFlow\Generators\Menu\MenuBuilder;
use Bitsnio\AsasFlow\Http\Controllers\SchemaController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

if (!class_exists('Modules\\Demo\\Models\\Members')) {
    eval('
        namespace Modules\\Demo\\Models;
        class Members extends \\Illuminate\\Database\\Eloquent\\Model {
            protected $table = "schema_mode_members";
            protected $fillable = ["firstName", "email", "password", "status"];
            protected $hidden = ["password"];
        }
    ');
}

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/asasflow-schema-mode-test-' . uniqid();
    mkdir($this->tempDir . '/Demo/config', 0777, true);
    mkdir($this->tempDir . '/Demo/schema', 0777, true);

    file_put_contents(
        $this->tempDir . '/Demo/config/menu.php',
        <<<'PHP'
<?php
return [
    'module' => [
        'name' => 'Demo',
        'title' => 'Demo',
        'children' => [
            [
                'name' => 'access',
                'title' => 'Access',
                'children' => [
                    [
                        'name' => 'members',
                        'title' => 'Members',
                        'type' => 'resource',
                        'model' => true,
                        'schema' => 'Members',
                    ],
                    [
                        'name' => 'broken',
                        'title' => 'Broken',
                        'type' => 'resource',
                        'model' => true,
                        'schema' => 'Broken',
                    ],
                ],
            ],
        ],
    ],
];
PHP
    );

    file_put_contents(
        $this->tempDir . '/Demo/schema/Members.json',
        json_encode([
            'operations' => [
                'edit' => [
                    'exclude' => ['password'],
                    'readonly' => ['email'],
                ],
                'create' => [
                    'exclude' => ['status'],
                ],
            ],
            'schema' => [
                'title' => 'Members',
                'type' => 'object',
                'required' => ['firstName', 'email', 'password', 'status'],
                'properties' => [
                    'firstName' => ['type' => 'string', 'title' => 'First Name'],
                    'email' => ['type' => 'string', 'title' => 'Email', 'format' => 'email'],
                    'password' => ['type' => 'password', 'title' => 'Password', 'minLength' => 8],
                    'status' => ['type' => 'string', 'title' => 'Status'],
                ],
            ],
            'model' => [
                'firstName' => '',
                'email' => '',
                'password' => '',
                'status' => 'active',
            ],
        ], JSON_PRETTY_PRINT)
    );

    file_put_contents(
        $this->tempDir . '/Demo/schema/Broken.json',
        json_encode([
            'operations' => [
                'edit' => [
                    'exclude' => ['passwrd'],
                ],
            ],
            'schema' => [
                'title' => 'Broken',
                'type' => 'object',
                'properties' => [
                    'firstName' => ['type' => 'string'],
                    'password' => ['type' => 'password'],
                ],
            ],
            'model' => [
                'firstName' => '',
                'password' => '',
            ],
        ], JSON_PRETTY_PRINT)
    );

    Schema::dropIfExists('schema_mode_members');
    Schema::create('schema_mode_members', function (Blueprint $table) {
        $table->id();
        $table->string('firstName');
        $table->string('email');
        $table->string('password');
        $table->string('status')->default('active');
        $table->timestamps();
    });

    \Modules\Demo\Models\Members::create([
        'firstName' => 'Alice',
        'email' => 'alice@example.com',
        'password' => 'hashed-secret',
        'status' => 'active',
    ]);

    $demoModule = new ModuleDefinition(
        name: 'Demo',
        path: $this->tempDir . '/Demo',
        namespace: 'Modules\\Demo',
    );

    $fakeRepo = new class($demoModule) implements ModuleRepositoryInterface {
        public function __construct(private ModuleDefinition $module) {}

        public function find(string $name): ?ModuleDefinition
        {
            return strtolower($name) === 'demo' ? $this->module : null;
        }

        public function all(): array
        {
            return ['Demo' => $this->module];
        }
    };

    $this->app->instance(ModuleRepositoryInterface::class, $fakeRepo);
    $this->app->singleton('asasflow.menu', fn () => new MenuService($fakeRepo, app(MenuBuilder::class)));
    Menu::clearResolvedInstance('asasflow.menu');

    Route::get('schema', [SchemaController::class, 'show'])->name('test.schema.show');
});

afterEach(function () {
    if (is_dir($this->tempDir)) {
        (new Filesystem())->deleteDirectory($this->tempDir);
    }
});

it('serves create-projected schema when id is absent and edit-projected schema when id is provided', function () {
    // Create mode
    $createResponse = $this->getJson('/schema?link=demo/access/members');

    $createResponse->assertOk();
    $createData = $createResponse->json('data');

    expect($createData['schema']['properties'])->toHaveKeys(['firstName', 'email', 'password'])
        ->and($createData['schema']['properties'])->not->toHaveKey('status')
        ->and($createData['schema']['required'])->toBe(['firstName', 'email', 'password'])
        ->and($createData['model'])->toHaveKeys(['firstName', 'email', 'password'])
        ->and($createData['model'])->not->toHaveKey('status');

    // Edit mode
    $editResponse = $this->getJson('/schema?link=demo/access/members&id=1');

    $editResponse->assertOk();
    $editData = $editResponse->json('data');

    expect($editData['schema']['properties'])->toHaveKeys(['firstName', 'email', 'status'])
        ->and($editData['schema']['properties'])->not->toHaveKey('password')
        ->and($editData['schema']['properties']['email']['readOnly'])->toBeTrue()
        ->and($editData['schema']['required'])->toBe(['firstName', 'status'])
        ->and($editData['model'])->toBe([
            'firstName' => 'Alice',
            'email' => 'alice@example.com',
            'status' => 'active',
        ]);
});

it('supports explicit mode query parameter overrides and rejects invalid modes with 422', function () {
    // Explicit mode=edit without id
    $editWithoutId = $this->getJson('/schema?link=demo/access/members&mode=edit');
    $editWithoutId->assertOk();

    expect($editWithoutId->json('data.schema.properties'))->not->toHaveKey('password')
        ->and($editWithoutId->json('data.schema.properties.email.readOnly'))->toBeTrue()
        ->and($editWithoutId->json('data.model'))->not->toHaveKey('password');

    // Explicit mode=create with id (clone workflow)
    $createWithId = $this->getJson('/schema?link=demo/access/members&id=1&mode=create');
    $createWithId->assertOk();

    expect($createWithId->json('data.schema.properties'))->toHaveKey('password')
        ->and($createWithId->json('data.schema.properties'))->not->toHaveKey('status')
        ->and($createWithId->json('data.model.firstName'))->toBe('Alice')
        ->and($createWithId->json('data.model'))->toHaveKey('password');

    // Invalid mode
    $invalidMode = $this->getJson('/schema?link=demo/access/members&mode=archive');
    $invalidMode->assertStatus(422);
});

it('returns 422 when operations references an unknown schema field', function () {
    $response = $this->getJson('/schema?link=demo/access/broken');

    $response->assertStatus(422)
        ->assertJsonPath('success', false);

    expect((string) $response->json('message'))->toContain('edit.exclude: passwrd');
});
