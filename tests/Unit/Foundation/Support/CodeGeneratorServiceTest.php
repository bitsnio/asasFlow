<?php

declare(strict_types=1);

use Bitsnio\AsasFlow\Features\Tenancy\Services\TenantContext;
use Bitsnio\AsasFlow\Features\Tenancy\Traits\BelongsToTenant;
use Bitsnio\AsasFlow\Foundation\Services\CodeGeneratorService;
use Bitsnio\AsasFlow\Foundation\Support\MenuDefinition;
use Bitsnio\AsasFlow\Foundation\Support\SchemaDefinition;
use Bitsnio\AsasFlow\Generators\Request\RequestGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    CodeGeneratorService::resetMemoryCounters();
    TenantContext::reset();

    Schema::dropIfExists('asasflow_code_sequences');
    Schema::create('asasflow_code_sequences', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id')->default(0)->index();
        $table->string('scope_key', 150);
        $table->string('prefix', 50);
        $table->string('period', 30)->default('all');
        $table->unsignedBigInteger('last_number')->default(0);
        $table->timestamps();
        $table->unique(['tenant_id', 'scope_key', 'period'], 'asasflow_code_seq_unique');
    });

    Schema::dropIfExists('sites');
    Schema::create('sites', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->string('code', 50)->nullable();
        $table->string('name');
        $table->timestamps();
    });

    Schema::dropIfExists('work_orders');
    Schema::create('work_orders', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->unsignedBigInteger('site_id')->nullable();
        $table->string('work_order_number', 100)->nullable();
        $table->string('priority')->default('medium');
        $table->timestamps();
    });

    config([
        'core.codes.sites' => [
            'column' => 'code',
            'prefix' => 'SITE',
            'padding' => 4,
            'include_year' => false,
        ],
        'crm.codes.work_orders' => [
            'column' => 'work_order_number',
            'prefix' => 'WO',
            'padding' => 4,
            'include_year' => true,
        ],
    ]);
});

it('auto-generates tenant-isolated sequential codes, handles deletions safely, and supports manual overrides', function () {
    $siteModel = new class extends Model {
        use BelongsToTenant;

        protected $table = 'sites';
        protected $fillable = ['tenant_id', 'code', 'name'];
    };

    // Tenant 1
    TenantContext::setTenantId(1);
    $s1 = $siteModel->newInstance(['name' => 'Headquarters']);
    $s1->save();

    $s2 = $siteModel->newInstance(['name' => 'North Branch']);
    $s2->save();

    expect($s1->code)->toBe('SITE-0001')
        ->and($s2->code)->toBe('SITE-0002');

    // Delete SITE-0002 and create another -> must get SITE-0003 (deletion-safe)
    $s2->delete();
    $s3 = $siteModel->newInstance(['name' => 'East Branch']);
    $s3->save();

    expect($s3->code)->toBe('SITE-0003');

    // Manual override with higher trailing number -> normalizes uppercase and advances floor
    $sManual = $siteModel->newInstance(['name' => 'Custom Branch', 'code' => 'site-0010']);
    $sManual->save();

    $sNext = $siteModel->newInstance(['name' => 'After Manual Branch']);
    $sNext->save();

    expect($sManual->code)->toBe('SITE-0010')
        ->and($sNext->code)->toBe('SITE-0011');

    // Tenant 2 starts its own independent sequence at SITE-0001
    TenantContext::setTenantId(2);
    $t2Site = $siteModel->newInstance(['name' => 'Tenant 2 HQ']);
    $t2Site->save();

    expect($t2Site->code)->toBe('SITE-0001');
});

it('supports year-prefixed transactional document numbers from module config', function () {
    $woModel = new class extends Model {
        use BelongsToTenant;

        protected $table = 'work_orders';
        protected $fillable = ['tenant_id', 'site_id', 'work_order_number', 'priority'];
    };

    TenantContext::setTenantId(1);
    $year = date('Y');

    $wo1 = $woModel->newInstance(['priority' => 'high']);
    $wo1->save();

    $wo2 = $woModel->newInstance(['priority' => 'low']);
    $wo2->save();

    expect($wo1->work_order_number)->toBe("WO-{$year}-0001")
        ->and($wo2->work_order_number)->toBe("WO-{$year}-0002");
});

it('converts auto-code columns to nullable in RequestGenerator even if marked required in schema', function () {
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

    $schema = new SchemaDefinition([
        'schema' => [
            'type' => 'object',
            'required' => ['name', 'code'],
            'properties' => [
                'name' => ['type' => 'string'],
                'code' => ['type' => 'string', 'maxLength' => 50],
            ],
        ],
    ]);

    $requestGen = app(RequestGenerator::class);
    $reflection = new ReflectionMethod(RequestGenerator::class, 'buildRules');
    $reflection->setAccessible(true);

    $rulesPhp = $reflection->invoke($requestGen, $schema, $siteDef);

    expect($rulesPhp)
        ->toContain("'name' => ['required', 'string']")
        ->toContain("'code' => ['nullable', 'string', 'max:50']");
});
