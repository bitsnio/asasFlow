<?php

declare(strict_types=1);

use Bitsnio\AsasFlow\Foundation\Support\MenuDefinition;
use Bitsnio\AsasFlow\Foundation\Support\ModuleDefinition;
use Bitsnio\AsasFlow\Foundation\Support\SchemaDefinition;
use Bitsnio\AsasFlow\Generators\Request\RequestGenerator;
use Bitsnio\AsasFlow\Generators\Resource\ResourceGenerator;
use Illuminate\Filesystem\Filesystem;

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/asasflow-req-res-gen-test-' . uniqid();
    mkdir($this->tempDir . '/Core/app/Http/Requests', 0777, true);
    mkdir($this->tempDir . '/Core/app/Http/Resources', 0777, true);

    $this->module = new ModuleDefinition(
        name: 'Core',
        path: $this->tempDir . '/Core',
        namespace: 'Modules\\Core',
    );
});

afterEach(function () {
    if (is_dir($this->tempDir)) {
        (new Filesystem())->deleteDirectory($this->tempDir);
    }
});

it('generates FormRequest with HandlesApiValidation trait and populates validation rules from schema', function () {
    $generator = app(RequestGenerator::class);

    $userDef = new MenuDefinition(
        module: 'Core',
        name: 'users',
        title: 'Users',
        path: ['core', 'access', 'users'],
        type: 'resource',
        model: true,
        controllerClass: 'UsersController',
        resourceClass: 'UsersResource',
    );

    $schema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'format' => 'email'],
                'email_verified_at' => ['type' => ['string', 'null'], 'format' => 'date-time', 'readOnly' => true],
            ],
        ],
    ]);

    // Phase 1: generate initial request file
    $genResults = $generator->generate($this->module, [$userDef]);
    $requestPath = $genResults[0]['full_path'];

    // Phase 2: sync rules from schema
    $syncResult = $generator->syncFromSchema($this->module, $userDef, $schema);
    $content = file_get_contents($requestPath);

    expect($syncResult['action'])->toBe('updated')
        ->and($content)
        ->toContain('use Bitsnio\AsasFlow\Foundation\Http\Traits\HandlesApiValidation;')
        ->toContain('use HandlesApiValidation;')
        ->toContain('// @asasflow:generated-rules:start')
        ->toContain("'firstName' => ['required', 'string', 'max:100']")
        ->toContain("'email' => ['required', 'string', 'email']")
        ->toContain("'email_verified_at' => ['nullable', 'string', 'date']");
});

it('upgrades legacy @asasflow:rules:start marker when syncing existing FormRequest files', function () {
    $generator = app(RequestGenerator::class);

    $roleDef = new MenuDefinition(
        module: 'Core',
        name: 'roles',
        title: 'Roles',
        path: ['core', 'access', 'roles'],
        type: 'resource',
        model: true,
        controllerClass: 'RolesController',
        resourceClass: 'RolesResource',
    );

    $genResults = $generator->generate($this->module, [$roleDef]);
    $requestPath = $genResults[0]['full_path'];

    // Simulate a legacy generated request file with @asasflow:rules:start
    $legacyContent = <<<'PHP'
<?php

namespace Modules\Core\Http\Requests\Core\Access\Roles;

use Illuminate\Foundation\Http\FormRequest;

class RolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // @asasflow:rules:start
        return [];
        // @asasflow:rules:end
    }
}
PHP;
    file_put_contents($requestPath, $legacyContent);

    $schema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['name'],
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 125],
            ],
        ],
    ]);

    $syncResult = $generator->syncFromSchema($this->module, $roleDef, $schema);
    $updatedContent = file_get_contents($requestPath);

    expect($syncResult['action'])->toBe('updated')
        ->and($updatedContent)
        ->toContain('// @asasflow:generated-rules:start')
        ->toContain("'name' => ['required', 'string', 'min:2', 'max:125']");
});

it('prepends id, includes only schema-defined fields, and excludes password/writeOnly fields in ResourceGenerator', function () {
    $generator = app(ResourceGenerator::class);

    $userDef = new MenuDefinition(
        module: 'Core',
        name: 'users',
        title: 'Users',
        path: ['core', 'access', 'users'],
        type: 'resource',
        model: true,
        controllerClass: 'UsersController',
        resourceClass: 'UsersResource',
    );

    $schema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'properties' => [
                'firstName' => ['type' => 'string'],
                'email' => ['type' => 'string'],
                'password' => [
                    'type' => 'string',
                    'widget' => [
                        'formlyConfig' => [
                            'templateOptions' => ['type' => 'password'],
                        ],
                    ],
                ],
                'secretPin' => [
                    'type' => 'string',
                    'writeOnly' => true,
                ],
            ],
        ],
    ]);

    $generator->generate($this->module, [$userDef]);
    $syncResult = $generator->syncFromSchema($this->module, $userDef, $schema);
    $content = file_get_contents($syncResult['path']);

    expect($syncResult['action'])->toBe('updated')
        ->and($content)
        ->toContain("        return [\n        // @asasflow:generated-fields:start")
        ->toContain("'id' => \$this->id,")
        ->toContain("'firstName' => \$this->firstName,")
        ->toContain("'email' => \$this->email,")
        ->toContain("        // @asasflow:generated-fields:end\n        ];")
        ->not->toContain("'tenant_id'")
        ->not->toContain("'site_id'")
        ->not->toContain("'password'")
        ->not->toContain("'secretPin'");

    // Developer adds a custom field after // @asasflow:generated-fields:end inside return [...]
    $customized = str_replace(
        "        // @asasflow:generated-fields:end\n        ];",
        "        // @asasflow:generated-fields:end\n            'site' => \$this->site?->name,\n        ];",
        $content,
    );
    file_put_contents($syncResult['path'], $customized);

    // Re-sync with an added schema field and verify custom field is preserved
    $updatedSchema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'properties' => [
                'firstName' => ['type' => 'string'],
                'lastName' => ['type' => 'string'],
                'email' => ['type' => 'string'],
            ],
        ],
    ]);

    $secondSync = $generator->syncFromSchema($this->module, $userDef, $updatedSchema);
    $resyncedContent = file_get_contents($secondSync['path']);

    expect($secondSync['action'])->toBe('updated')
        ->and($resyncedContent)
        ->toContain("'lastName' => \$this->lastName,")
        ->toContain("'site' => \$this->site?->name,");
});

it('upgrades legacy outer-wrapped generated-fields block in ResourceGenerator', function () {
    $generator = app(ResourceGenerator::class);

    $siteDef = new MenuDefinition(
        module: 'Core',
        name: 'sites',
        title: 'Sites',
        path: ['core', 'tenancy', 'sites'],
        type: 'resource',
        model: true,
        controllerClass: 'SitesController',
        resourceClass: 'SitesResource',
    );

    $genResults = $generator->generate($this->module, [$siteDef]);
    $resourcePath = $genResults[0]['full_path'];

    // Simulate a legacy resource where `return [...]` was inside the markers
    $legacy = <<<'PHP'
<?php

namespace Modules\Core\Http\Resources\Tenancy\Sites;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SitesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // @asasflow:generated-fields:start
        return [
            'id' => $this->id,
            'name' => $this->name,
        ];
        // @asasflow:generated-fields:end
    }
}
PHP;
    file_put_contents($resourcePath, $legacy);

    $schema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'code' => ['type' => 'string'],
            ],
        ],
    ]);

    $syncResult = $generator->syncFromSchema($this->module, $siteDef, $schema);
    $upgraded = file_get_contents($resourcePath);

    expect($syncResult['action'])->toBe('updated')
        ->and($upgraded)
        ->toContain("        return [\n        // @asasflow:generated-fields:start")
        ->toContain("'id' => \$this->id,")
        ->toContain("'name' => \$this->name,")
        ->toContain("'code' => \$this->code,")
        ->toContain("        // @asasflow:generated-fields:end\n        ];");
});

it('generates separate PUT/PATCH and POST validation rules when schema declares operation restrictions', function () {
    $generator = app(RequestGenerator::class);

    $userDef = new MenuDefinition(
        module: 'Core',
        name: 'users',
        title: 'Users',
        path: ['core', 'access', 'users'],
        type: 'resource',
        model: true,
        controllerClass: 'UsersController',
        resourceClass: 'UsersResource',
    );

    $schema = new SchemaDefinition([
        'operations' => [
            'edit' => [
                'exclude' => ['password'],
                'readonly' => ['email'],
            ],
        ],
        'schema' => [
            'type' => 'object',
            'required' => ['firstName', 'email', 'password'],
            'properties' => [
                'firstName' => ['type' => 'string', 'maxLength' => 100],
                'email' => ['type' => 'string', 'format' => 'email'],
                'password' => ['type' => 'password', 'minLength' => 8],
            ],
        ],
    ]);

    $genResults = $generator->generate($this->module, [$userDef]);
    $requestPath = $genResults[0]['full_path'];

    $syncResult = $generator->syncFromSchema($this->module, $userDef, $schema);
    $content = file_get_contents($requestPath);

    expect($syncResult['action'])->toBe('updated')
        ->and($content)
        ->toContain("if (\$this->isMethod('PUT') || \$this->isMethod('PATCH')) {")
        ->toContain("'password' => ['required', 'string', 'min:8']");

    // Verify PUT/PATCH branch excludes password & email while POST branch includes them
    preg_match("/if \\(\\\$this->isMethod\\('PUT'\\) \\|\\| \\\$this->isMethod\\('PATCH'\\)\\) \\{(.*?)\\}/s", $content, $putBranch);
    expect($putBranch[1] ?? '')
        ->toContain("'firstName' => ['required', 'string', 'max:100']")
        ->not->toContain("'password'")
        ->not->toContain("'email'");
});
