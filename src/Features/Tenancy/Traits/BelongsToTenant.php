<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Features\Tenancy\Traits;

use Bitsnio\AsasFlow\Features\Tenancy\Services\EntityScopeRegistry;
use Bitsnio\AsasFlow\Features\Tenancy\Services\TenantContext;
use Bitsnio\AsasFlow\Foundation\Services\CodeGeneratorService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        // 1. Automatically scope all SELECT/UPDATE/DELETE queries by tenant_id (and site_id if present)
        static::addGlobalScope('asasflow_tenant', function (Builder $builder): void {
            if (!self::shouldApplySingleDbTenancy() || TenantContext::isScopingDisabled()) {
                return;
            }

            $model = $builder->getModel();
            $table = $model->getTable();
            $fillable = $model->getFillable();

            if (
                self::isTableTenantExempt($table)
                || (property_exists($model, 'disableTenantScope') && $model->disableTenantScope)
            ) {
                return;
            }

            $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');
            $tenantId = TenantContext::getTenantId();

            if ($tenantId !== null && in_array($tenantCol, $fillable, true)) {
                $builder->where("{$table}.{$tenantCol}", $tenantId);
            }

            $siteCol = (string) config('asasflow.tenancy.site_column', 'site_id');

            if (
                config('asasflow.tenancy.site_enabled', true)
                && !TenantContext::isSiteScopingDisabled()
                && !self::isTableSiteExempt($table)
                && !(property_exists($model, 'disableSiteScope') && $model->disableSiteScope)
                && in_array($siteCol, $fillable, true)
            ) {
                $siteId = TenantContext::getSiteId();
                if ($siteId !== null) {
                    $builder->where("{$table}.{$siteCol}", $siteId);
                }
            }
        });

        // 1b. Automatically scope queries by active entity scopes (e.g. customer_id, vendor_id, customer_location_id)
        static::addGlobalScope('asasflow_entity_scope', function (Builder $builder): void {
            /** @var EntityScopeRegistry $registry */
            $registry = app(EntityScopeRegistry::class);

            if (!$registry->isEnabled() || TenantContext::isEntityScopingDisabled()) {
                return;
            }

            $model = $builder->getModel();
            $table = $model->getTable();
            $fillable = $model->getFillable();

            if (
                $registry->isTableExempt($table)
                || (property_exists($model, 'disableEntityScope') && $model->disableEntityScope)
            ) {
                return;
            }

            $activeScopes = TenantContext::getEntityScopes();
            if ($activeScopes === []) {
                return;
            }

            foreach ($activeScopes as $scopeType => $scopeIds) {
                if ($scopeIds === []) {
                    continue;
                }

                $scope = $registry->get((string) $scopeType);
                if ($scope === null) {
                    continue;
                }

                if ($table === $scope['table']) {
                    $builder->whereIn("{$table}.{$model->getKeyName()}", $scopeIds);
                } elseif (in_array($scope['column'], $fillable, true)) {
                    $builder->whereIn("{$table}.{$scope['column']}", $scopeIds);
                }
            }
        });

        // 2. Automatically set tenant_id, site_id, entity scopes, and created_by when creating a new record
        static::creating(function (Model $model): void {
            if (config('asasflow.tenancy.database_strategy', 'single') !== 'single') {
                return;
            }

            $table = $model->getTable();
            $fillable = $model->getFillable();

            if (
                self::isTableTenantExempt($table)
                || (property_exists($model, 'disableTenantScope') && $model->disableTenantScope)
            ) {
                return;
            }

            $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');
            if (
                in_array($tenantCol, $fillable, true)
                && ($model->getAttribute($tenantCol) === null || $model->getAttribute($tenantCol) === '')
            ) {
                $tenantId = TenantContext::getTenantId()
                    ?? (app()->bound('request') ? (request()->input($tenantCol) ?? request()->header('X-Tenant-ID')) : null)
                    ?? 1;

                $model->setAttribute($tenantCol, $tenantId);
            }

            $siteCol = (string) config('asasflow.tenancy.site_column', 'site_id');
            if (
                config('asasflow.tenancy.site_enabled', true)
                && !self::isTableSiteExempt($table)
                && !(property_exists($model, 'disableSiteScope') && $model->disableSiteScope)
                && in_array($siteCol, $fillable, true)
                && ($model->getAttribute($siteCol) === null || $model->getAttribute($siteCol) === '')
            ) {
                $siteId = TenantContext::getSiteId()
                    ?? (app()->bound('request') ? (request()->input($siteCol) ?? request()->header('X-Site-ID')) : null);

                if ($siteId !== null && $siteId !== '') {
                    $model->setAttribute($siteCol, $siteId);
                }
            }

            if (
                in_array('created_by', $fillable, true)
                && ($model->getAttribute('created_by') === null || $model->getAttribute('created_by') === '')
            ) {
                $user = TenantContext::resolveAuthenticatedUser();
                $userId = $user instanceof Model ? $user->getKey() : ($user->id ?? null);

                if ($userId !== null && $userId !== '') {
                    $model->setAttribute('created_by', $userId);
                }
            }

            /** @var EntityScopeRegistry $registry */
            $registry = app(EntityScopeRegistry::class);
            if (
                $registry->isEnabled()
                && !TenantContext::isEntityScopingDisabled()
                && !$registry->isTableExempt($table)
                && !(property_exists($model, 'disableEntityScope') && $model->disableEntityScope)
            ) {
                $activeScopes = TenantContext::getEntityScopes();
                if ($activeScopes !== []) {
                    foreach ($activeScopes as $scopeType => $scopeIds) {
                        $scope = $registry->get((string) $scopeType);
                        if ($scope === null || !in_array($scope['column'], $fillable, true)) {
                            continue;
                        }

                        $currentVal = $model->getAttribute($scope['column']);
                        if (($currentVal === null || $currentVal === '') && count($scopeIds) === 1) {
                            $model->setAttribute($scope['column'], $scopeIds[0]);
                        }
                    }

                    $registry->assertForeignKeysAllowed($model->getAttributes(), $activeScopes);
                }
            }

            app(CodeGeneratorService::class)->applyToModel($model);
        });

        // 3. Guard against cross-entity foreign key tampering on updates
        static::updating(function (Model $model): void {
            /** @var EntityScopeRegistry $registry */
            $registry = app(EntityScopeRegistry::class);
            $table = $model->getTable();

            if (
                !$registry->isEnabled()
                || TenantContext::isEntityScopingDisabled()
                || $registry->isTableExempt($table)
                || (property_exists($model, 'disableEntityScope') && $model->disableEntityScope)
            ) {
                return;
            }

            $activeScopes = TenantContext::getEntityScopes();
            if ($activeScopes === []) {
                return;
            }

            $registry->assertForeignKeysAllowed($model->getDirty(), $activeScopes);
        });
    }

    /**
     * Remove tenant_id, site_id, and entity global scopes from the query.
     */
    public function scopeWithoutTenantScopes(Builder $query): Builder
    {
        return $query->withoutGlobalScopes(['asasflow_tenant', 'asasflow_entity_scope']);
    }

    /**
     * Alias for scopeWithoutTenantScopes().
     */
    public function scopeWithoutTenancy(Builder $query): Builder
    {
        return $query->withoutGlobalScopes(['asasflow_tenant', 'asasflow_entity_scope']);
    }

    /**
     * Remove entity scopes (customer_id, vendor_id, etc.) while preserving tenant_id scoping.
     */
    public function scopeWithoutEntityScopes(Builder $query): Builder
    {
        return $query->withoutGlobalScope('asasflow_entity_scope');
    }

    /**
     * Remove the site_id scope while preserving the tenant_id scope.
     */
    public function scopeWithoutSiteScope(Builder $query): Builder
    {
        $model = $query->getModel();
        $table = $model->getTable();
        $fillable = $model->getFillable();
        $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');
        $tenantId = TenantContext::getTenantId();

        $query->withoutGlobalScope('asasflow_tenant');

        if (
            self::shouldApplySingleDbTenancy()
            && !TenantContext::isScopingDisabled()
            && !self::isTableTenantExempt($table)
            && !(property_exists($model, 'disableTenantScope') && $model->disableTenantScope)
            && $tenantId !== null
            && in_array($tenantCol, $fillable, true)
        ) {
            $query->where("{$table}.{$tenantCol}", $tenantId);
        }

        return $query;
    }

    /**
     * Alias for scopeWithoutSiteScope() — applies only tenant_id without site_id.
     */
    public function scopeTenantScopeOnly(Builder $query): Builder
    {
        return $this->scopeWithoutSiteScope($query);
    }

    /**
     * Legacy alias for scopeTenantScopeOnly().
     */
    public function scopeCompanyScopeOnly(Builder $query): Builder
    {
        return $this->scopeWithoutSiteScope($query);
    }

    /**
     * Scope query to a specific tenant_id (bypassing the default global scope).
     */
    public function scopeForTenant(Builder $query, int|string $tenantId): Builder
    {
        $model = $query->getModel();
        $table = $model->getTable();
        $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');

        return $query->withoutGlobalScope('asasflow_tenant')
            ->where("{$table}.{$tenantCol}", $tenantId);
    }

    /**
     * Legacy alias for scopeForTenant().
     */
    public function scopeForCompany(Builder $query, int|string $companyId): Builder
    {
        return $this->scopeForTenant($query, $companyId);
    }

    /**
     * Scope query to a specific site_id within the current tenant.
     */
    public function scopeForSite(Builder $query, int|string $siteId): Builder
    {
        $model = $query->getModel();
        $table = $model->getTable();
        $siteCol = (string) config('asasflow.tenancy.site_column', 'site_id');

        return $this->scopeWithoutSiteScope($query)
            ->where("{$table}.{$siteCol}", $siteId);
    }

    /**
     * Legacy alias for scopeForSite().
     */
    public function scopeForLocation(Builder $query, int|string $locationId): Builder
    {
        return $this->scopeForSite($query, $locationId);
    }

    public static function getAuthenticatedUser(): mixed
    {
        return TenantContext::resolveAuthenticatedUser();
    }

    protected static function shouldApplySingleDbTenancy(): bool
    {
        return (bool) config('asasflow.tenancy.enabled', true)
            && config('asasflow.tenancy.database_strategy', 'single') === 'single';
    }

    protected static function isTableTenantExempt(string $table): bool
    {
        $exempt = config('asasflow.tenancy.exempt_tables', [
            'asasflow_tenants',
            'asasflow_tenant_domains',
            'tenants',
            'tenant_domains',
        ]);

        return in_array($table, $exempt, true);
    }

    protected static function isTableSiteExempt(string $table): bool
    {
        $exempt = config('asasflow.tenancy.site_exempt_tables', ['sites', 'roles']);

        return in_array($table, $exempt, true);
    }
}
