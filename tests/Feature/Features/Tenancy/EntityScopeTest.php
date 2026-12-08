<?php

declare(strict_types=1);

use Bitsnio\AsasFlow\Features\Tenancy\Services\EntityScopeRegistry;
use Bitsnio\AsasFlow\Features\Tenancy\Services\TenantContext;
use Bitsnio\AsasFlow\Features\Tenancy\Traits\BelongsToTenant;
use Bitsnio\AsasFlow\Features\Tenancy\Traits\HasEntityScopes;
use Bitsnio\AsasFlow\Http\Controllers\DropdownController;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class EntityScopeTestUser extends Authenticatable
{
    use HasEntityScopes;

    protected $table = 'es_users';
    protected $guarded = [];
}

class EntityScopeCustomer extends Model
{
    use BelongsToTenant;

    protected $table = 'es_customers';
    protected $fillable = ['tenant_id', 'name'];
}

class EntityScopeLocation extends Model
{
    use BelongsToTenant;

    protected $table = 'es_customer_locations';
    protected $fillable = ['tenant_id', 'customer_id', 'name'];
}

class EntityScopeWorkOrder extends Model
{
    use BelongsToTenant;

    protected $table = 'es_work_orders';
    protected $fillable = ['tenant_id', 'customer_id', 'customer_location_id', 'vendor_id', 'status', 'title'];
}

beforeEach(function () {
    Cache::store('array')->flush();
    TenantContext::reset();

    config()->set('asasflow.tenancy.enabled', true);
    config()->set('asasflow.tenancy.database_strategy', 'single');
    config()->set('asasflow.tenancy.site_enabled', false);
    config()->set('asasflow.scopes.enabled', true);
    config()->set('asasflow.scopes.scopes', [
        'customer' => [
            'label' => 'Customer',
            'column' => 'customer_id',
            'table' => 'es_customers',
            'label_column' => 'name',
            'model' => EntityScopeCustomer::class,
        ],
        'customer_location' => [
            'label' => 'Customer Location',
            'column' => 'customer_location_id',
            'table' => 'es_customer_locations',
            'label_column' => 'name',
            'parent' => 'customer',
            'model' => EntityScopeLocation::class,
        ],
        'vendor' => [
            'label' => 'Vendor',
            'column' => 'vendor_id',
            'table' => 'es_vendors',
            'label_column' => 'name',
        ],
    ]);

    Schema::dropIfExists('asasflow_user_scopes');
    Schema::create('asasflow_user_scopes', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id')->nullable()->index();
        $table->unsignedBigInteger('user_id')->index();
        $table->string('scope_type', 64)->index();
        $table->unsignedBigInteger('scope_id')->index();
        $table->boolean('is_primary')->default(true);
        $table->timestamps();
    });

    Schema::dropIfExists('es_users');
    Schema::create('es_users', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->string('name');
        $table->string('email');
        $table->string('custom_role_label')->nullable();
        $table->timestamps();
    });

    Schema::dropIfExists('es_customers');
    Schema::create('es_customers', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->string('name');
        $table->timestamps();
    });

    Schema::dropIfExists('es_customer_locations');
    Schema::create('es_customer_locations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->unsignedBigInteger('customer_id');
        $table->string('name');
        $table->timestamps();
    });

    Schema::dropIfExists('es_work_orders');
    Schema::create('es_work_orders', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->unsignedBigInteger('customer_id')->nullable();
        $table->unsignedBigInteger('customer_location_id')->nullable();
        $table->unsignedBigInteger('vendor_id')->nullable();
        $table->string('status')->default('open');
        $table->string('title');
        $table->timestamps();
    });

    // Seed Tenant 1 & Tenant 2 data cleanly with scoping disabled
    TenantContext::withoutScoping(function () {
        DB::table('es_customers')->insert([
            ['id' => 1, 'tenant_id' => 1, 'name' => 'KFC'],
            ['id' => 2, 'tenant_id' => 1, 'name' => 'McDonalds'],
            ['id' => 3, 'tenant_id' => 2, 'name' => 'Other Tenant Corp'],
        ]);

        DB::table('es_customer_locations')->insert([
            ['id' => 10, 'tenant_id' => 1, 'customer_id' => 1, 'name' => 'KFC Mall Branch'],
            ['id' => 11, 'tenant_id' => 1, 'customer_id' => 1, 'name' => 'KFC Airport Branch'],
            ['id' => 20, 'tenant_id' => 1, 'customer_id' => 2, 'name' => 'McD Downtown'],
            ['id' => 30, 'tenant_id' => 2, 'customer_id' => 3, 'name' => 'Other Tenant Site'],
        ]);

        DB::table('es_work_orders')->insert([
            ['id' => 101, 'tenant_id' => 1, 'customer_id' => 1, 'customer_location_id' => 10, 'vendor_id' => 17, 'status' => 'open', 'title' => 'KFC Mall AC'],
            ['id' => 102, 'tenant_id' => 1, 'customer_id' => 1, 'customer_location_id' => 11, 'vendor_id' => 18, 'status' => 'closed', 'title' => 'KFC Airport Plumbing'],
            ['id' => 201, 'tenant_id' => 1, 'customer_id' => 2, 'customer_location_id' => 20, 'vendor_id' => 17, 'status' => 'open', 'title' => 'McD Fryer'],
            ['id' => 301, 'tenant_id' => 2, 'customer_id' => 3, 'customer_location_id' => 30, 'vendor_id' => 17, 'status' => 'open', 'title' => 'Tenant 2 Order'],
        ]);
    });

    $this->staffUser = EntityScopeTestUser::create(['tenant_id' => 1, 'name' => 'Staff', 'email' => 'staff@t1.test', 'custom_role_label' => 'Ops Team']);
    $this->kfcHqUser = EntityScopeTestUser::create(['tenant_id' => 1, 'name' => 'KFC HQ', 'email' => 'hq@kfc.test', 'custom_role_label' => 'Client Requester']);
    $this->kfcMallUser = EntityScopeTestUser::create(['tenant_id' => 1, 'name' => 'KFC Mall', 'email' => 'mall@kfc.test', 'custom_role_label' => 'Branch Manager']);
    $this->mcdUser = EntityScopeTestUser::create(['tenant_id' => 1, 'name' => 'McD HQ', 'email' => 'hq@mcd.test', 'custom_role_label' => 'Partner']);
    $this->vendorUser = EntityScopeTestUser::create(['tenant_id' => 1, 'name' => 'Vendor 17', 'email' => 'v17@vendor.test', 'custom_role_label' => 'Service Provider']);

    $this->kfcHqUser->assignEntityScopes('customer', 1);
    $this->kfcMallUser->syncEntityScopes(['customer' => [1], 'customer_location' => [10]]);
    $this->mcdUser->assignEntityScopes('customer', 2);
    $this->vendorUser->assignEntityScopes('vendor', 17);

    TenantContext::setTenantId(1);

    Route::get('dropdown/{table}/{label?}/{value?}', DropdownController::class)->name('test.es.dropdown');
});

afterEach(function () {
    TenantContext::reset();
});

it('scopes Eloquent queries and reports automatically for customer, branch, and vendor users without role coupling', function () {
    // 1. Unscoped staff user sees all Tenant 1 records
    $this->actingAs($this->staffUser);
    TenantContext::clearAuthenticatedUserCache();

    expect(EntityScopeCustomer::pluck('id')->all())->toBe([1, 2])
        ->and(EntityScopeLocation::pluck('id')->all())->toBe([10, 11, 20])
        ->and(EntityScopeWorkOrder::pluck('id')->all())->toBe([101, 102, 201]);

    // 2. KFC HQ user sees ONLY KFC customer, locations, and work orders
    $this->actingAs($this->kfcHqUser);
    TenantContext::clearAuthenticatedUserCache();

    expect(EntityScopeCustomer::pluck('id')->all())->toBe([1])
        ->and(EntityScopeLocation::pluck('id')->all())->toBe([10, 11])
        ->and(EntityScopeWorkOrder::pluck('id')->all())->toBe([101, 102]);

    // Custom DB::table() JOIN report automatically adopts tenant + entity scopes via applyAsasFlowScopes()
    $report = DB::table('es_work_orders as wo')
        ->join('es_customer_locations as cl', 'cl.id', '=', 'wo.customer_location_id')
        ->applyAsasFlowScopes('es_work_orders', 'wo')
        ->selectRaw('cl.name as location, COUNT(*) as total')
        ->groupBy('cl.name')
        ->orderBy('cl.name')
        ->get();

    expect($report->pluck('location')->all())->toBe(['KFC Airport Branch', 'KFC Mall Branch'])
        ->and($report->sum('total'))->toBe(2);

    // 3. KFC Mall branch user sees ONLY location 10 and work order 101
    $this->actingAs($this->kfcMallUser);
    TenantContext::clearAuthenticatedUserCache();

    expect(EntityScopeLocation::pluck('id')->all())->toBe([10])
        ->and(EntityScopeWorkOrder::pluck('id')->all())->toBe([101]);

    // 4. Vendor 17 user querying the exact same WorkOrder model sees ONLY vendor 17 orders in Tenant 1
    $this->actingAs($this->vendorUser);
    TenantContext::clearAuthenticatedUserCache();

    expect(EntityScopeWorkOrder::pluck('id')->all())->toBe([101, 201]);

    // 5. withoutEntityScopes() bypasses entity scoping while preserving tenant_id isolation
    expect(EntityScopeWorkOrder::withoutEntityScopes()->pluck('id')->all())->toBe([101, 102, 201]);
});

it('auto-populates customer_id on create and rejects cross-customer location or customer_id tampering', function () {
    $this->actingAs($this->kfcHqUser);
    TenantContext::clearAuthenticatedUserCache();

    // Valid creation: customer_id is auto-filled from scope, location 10 belongs to KFC (#1)
    $order = EntityScopeWorkOrder::create([
        'customer_location_id' => 10,
        'title' => 'New KFC Mall Repair',
    ]);

    expect($order->customer_id)->toBe(1)
        ->and($order->customer_location_id)->toBe(10);

    // Cross-customer location tampering (location 20 belongs to McDonalds #2) -> rejected!
    expect(fn () => EntityScopeWorkOrder::create([
        'customer_location_id' => 20,
        'title' => 'Tampered Location',
    ]))->toThrow(ValidationException::class);

    // Direct customer_id tampering (customer 2) -> rejected!
    expect(fn () => EntityScopeWorkOrder::create([
        'customer_id' => 2,
        'customer_location_id' => 20,
        'title' => 'Tampered Customer',
    ]))->toThrow(ValidationException::class);

    // Updating an existing KFC order to McDonalds location 20 -> rejected!
    expect(fn () => $order->update(['customer_location_id' => 20]))
        ->toThrow(ValidationException::class);

    // Branch user (scoped to location 10) cannot raise order for KFC Airport (location 11)
    $this->actingAs($this->kfcMallUser);
    TenantContext::clearAuthenticatedUserCache();

    expect(fn () => EntityScopeWorkOrder::create([
        'customer_location_id' => 11,
        'title' => 'Wrong Branch',
    ]))->toThrow(ValidationException::class);
});

it('automatically scopes database dropdowns by entity scope with isolated cache keys and serves virtual scope dropdowns', function () {
    // 1. KFC HQ user sees only KFC locations
    $this->actingAs($this->kfcHqUser);
    TenantContext::clearAuthenticatedUserCache();

    $kfcDropdown = $this->getJson('/dropdown/es_customer_locations/name/id');
    $kfcDropdown->assertOk();
    expect($kfcDropdown->json('data'))->toBe([
        ['label' => 'KFC Mall Branch', 'value' => 10],
        ['label' => 'KFC Airport Branch', 'value' => 11],
    ]);

    // 2. McDonalds user hitting the exact same endpoint receives ONLY McDonalds locations (no cache bleed)
    $this->actingAs($this->mcdUser);
    TenantContext::clearAuthenticatedUserCache();

    $mcdDropdown = $this->getJson('/dropdown/es_customer_locations/name/id');
    $mcdDropdown->assertOk();
    expect($mcdDropdown->json('data'))->toBe([
        ['label' => 'McD Downtown', 'value' => 20],
    ]);

    // 3. KFC Mall branch user sees ONLY KFC Mall Branch
    $this->actingAs($this->kfcMallUser);
    TenantContext::clearAuthenticatedUserCache();

    $mallDropdown = $this->getJson('/dropdown/es_customer_locations/name/id');
    $mallDropdown->assertOk();
    expect($mallDropdown->json('data'))->toBe([
        ['label' => 'KFC Mall Branch', 'value' => 10],
    ]);

    // 4. Staff user sees virtual entity_scopes & entity_scope_records dropdowns
    $this->actingAs($this->staffUser);
    TenantContext::clearAuthenticatedUserCache();

    $typesResponse = $this->getJson('/dropdown/entity_scopes/label/value');
    $typesResponse->assertOk();
    expect($typesResponse->json('data'))->toBe([
        ['label' => 'Customer', 'value' => 'customer'],
        ['label' => 'Customer Location', 'value' => 'customer_location'],
        ['label' => 'Vendor', 'value' => 'vendor'],
    ]);

    $recordsResponse = $this->getJson('/dropdown/entity_scope_records/label/value?scope_type=customer');
    $recordsResponse->assertOk();
    expect($recordsResponse->json('data'))->toBe([
        ['label' => 'KFC', 'value' => 1],
        ['label' => 'McDonalds', 'value' => 2],
    ]);

    $invalidType = $this->getJson('/dropdown/entity_scope_records/label/value?scope_type=nonexistent');
    $invalidType->assertStatus(422);
});

it('batch-hydrates structured entity_scopes JSON for users index without N+1 queries and scopes users via forActiveEntityScopes', function () {
    // 1. Unscoped staff sees all users with resolved JSON entity_scopes
    $this->actingAs($this->staffUser);
    TenantContext::clearAuthenticatedUserCache();

    $allUsers = EntityScopeTestUser::with('entityScopes')
        ->forActiveEntityScopes()
        ->orderBy('id')
        ->get();

    expect($allUsers)->toHaveCount(5);

    DB::enableQueryLog();
    DB::flushQueryLog();
    app(EntityScopeRegistry::class)->hydrateUserScopes($allUsers);
    $queryLog = DB::getQueryLog();
    DB::disableQueryLog();

    $byEmail = $allUsers->keyBy('email');

    expect($byEmail['staff@t1.test']->getFormattedEntityScopes())->toBe([])
        ->and($byEmail['hq@kfc.test']->getFormattedEntityScopes())->toBe([
            [
                'type_label' => 'Customer',
                'label' => 'KFC',
            ],
        ])
        ->and($byEmail['mall@kfc.test']->getFormattedEntityScopes())->toBe([
            [
                'type_label' => 'Customer',
                'label' => 'KFC',
            ],
            [
                'type_label' => 'Customer Location',
                'label' => 'KFC Mall Branch',
            ],
        ])
        ->and($byEmail['hq@mcd.test']->getFormattedEntityScopes())->toBe([
            [
                'type_label' => 'Customer',
                'label' => 'McDonalds',
            ],
        ]);

    // Exactly 2 batched data SELECTs (es_customers + es_customer_locations; zero per-user N+1 queries)
    $dataSelectQueries = array_filter(
        $queryLog,
        static function (array $entry): bool {
            $q = strtolower(trim((string) ($entry['query'] ?? '')));

            return str_starts_with($q, 'select')
                && (str_contains($q, 'from "es_') || str_contains($q, 'from `es_') || str_contains($q, 'from es_'));
        }
    );
    expect(count($dataSelectQueries))->toBe(2);

    // 2. Scoped KFC HQ user calling forActiveEntityScopes() only sees KFC users
    $this->actingAs($this->kfcHqUser);
    TenantContext::clearAuthenticatedUserCache();

    $kfcUsers = EntityScopeTestUser::forActiveEntityScopes()->orderBy('id')->pluck('email')->all();
    expect($kfcUsers)->toBe(['hq@kfc.test', 'mall@kfc.test']);

    // 3. Scoped KFC Mall branch user only sees users matching BOTH customer=1 AND customer_location=10
    $this->actingAs($this->kfcMallUser);
    TenantContext::clearAuthenticatedUserCache();

    $mallUsers = EntityScopeTestUser::forActiveEntityScopes()->orderBy('id')->pluck('email')->all();
    expect($mallUsers)->toBe(['mall@kfc.test']);
});
