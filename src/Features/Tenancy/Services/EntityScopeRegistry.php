<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Features\Tenancy\Services;

use Bitsnio\AsasFlow\Facades\Permission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class EntityScopeRegistry
{
    public function isEnabled(): bool
    {
        return (bool) config('asasflow.scopes.enabled', true);
    }

    /**
     * Return all registered entity scopes discovered from module configs (`{module}.entity_scopes`)
     * merged with central `config('asasflow.scopes.scopes')`.
     *
     * @return array<string, array{
     *     type: string,
     *     label: string,
     *     column: string,
     *     table: string,
     *     label_column: string,
     *     parent: ?string,
     *     model: ?string
     * }>
     */
    public function all(): array
    {
        $rawScopes = [];

        foreach ((array) config()->all() as $key => $value) {
            if ($key === 'asasflow' || !is_array($value)) {
                continue;
            }

            if (is_array($value['entity_scopes'] ?? null)) {
                foreach ($value['entity_scopes'] as $scopeKey => $scopeConfig) {
                    if (is_array($scopeConfig)) {
                        $rawScopes[strtolower(trim((string) $scopeKey))] = $scopeConfig;
                    }
                }
            }
        }

        $centralScopes = (array) config('asasflow.scopes.scopes', []);
        foreach ($centralScopes as $scopeKey => $scopeConfig) {
            if (is_array($scopeConfig)) {
                $rawScopes[strtolower(trim((string) $scopeKey))] = $scopeConfig;
            }
        }

        $normalized = [];

        foreach ($rawScopes as $type => $config) {
            if ($type === '') {
                continue;
            }

            $parent = isset($config['parent']) && is_string($config['parent']) && trim($config['parent']) !== ''
                ? strtolower(trim($config['parent']))
                : null;

            $normalized[$type] = [
                'type' => $type,
                'label' => (string) ($config['label'] ?? Str::headline($type)),
                'column' => (string) ($config['column'] ?? ($type . '_id')),
                'table' => (string) ($config['table'] ?? Str::plural($type)),
                'label_column' => (string) ($config['label_column'] ?? 'name'),
                'parent' => $parent,
                'model' => isset($config['model']) && is_string($config['model']) ? $config['model'] : null,
            ];
        }

        return $normalized;
    }

    /**
     * @return ?array{type: string, label: string, column: string, table: string, label_column: string, parent: ?string, model: ?string}
     */
    public function get(string $type): ?array
    {
        $key = strtolower(trim($type));

        return $this->all()[$key] ?? null;
    }

    /**
     * @return ?array{type: string, label: string, column: string, table: string, label_column: string, parent: ?string, model: ?string}
     */
    public function forColumn(string $column): ?array
    {
        foreach ($this->all() as $scope) {
            if ($scope['column'] === $column) {
                return $scope;
            }
        }

        return null;
    }

    /**
     * @return ?array{type: string, label: string, column: string, table: string, label_column: string, parent: ?string, model: ?string}
     */
    public function forTable(string $table): ?array
    {
        foreach ($this->all() as $scope) {
            if ($scope['table'] === $table) {
                return $scope;
            }
        }

        return null;
    }

    public function isTableExempt(string $table): bool
    {
        $exempt = (array) config('asasflow.scopes.exempt_tables', [
            'asasflow_tenants',
            'asasflow_tenant_domains',
            'asasflow_code_sequences',
            'asasflow_user_scopes',
            'asasflow_cache_entries',
            'tenants',
            'tenant_domains',
            'sites',
            'users',
            'roles',
            'permissions',
            'role_has_permissions',
            'model_has_roles',
            'model_has_permissions',
            'module_settings',
            'migrations',
        ]);

        return in_array($table, $exempt, true);
    }

    /**
     * Apply tenant, site, and active entity scopes to any Laravel Query Builder instance
     * (used by DropdownService and custom DB::table()->applyAsasFlowScopes() reports).
     */
    public function applyToQueryBuilder(
        QueryBuilder $query,
        ?string $table = null,
        ?string $alias = null,
        bool $includeTenancy = true,
        ?array $tableColumns = null
    ): QueryBuilder {
        [$resolvedTable, $resolvedAlias] = $this->resolveTableAndAlias($query, $table, $alias);

        if ($resolvedTable === '') {
            return $query;
        }

        $columns = $tableColumns ?? (Schema::hasTable($resolvedTable) ? Schema::getColumnListing($resolvedTable) : []);
        if ($columns === []) {
            return $query;
        }

        $prefix = $resolvedAlias !== '' ? $resolvedAlias : $resolvedTable;

        if (
            $includeTenancy
            && (bool) config('asasflow.tenancy.enabled', true)
            && config('asasflow.tenancy.database_strategy', 'single') === 'single'
            && !TenantContext::isScopingDisabled()
        ) {
            $tenantExempt = (array) config('asasflow.tenancy.exempt_tables', [
                'asasflow_tenants',
                'asasflow_tenant_domains',
                'tenants',
                'tenant_domains',
            ]);

            if (!in_array($resolvedTable, $tenantExempt, true)) {
                $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');
                $tenantId = TenantContext::getTenantId();

                if ($tenantId !== null && in_array($tenantCol, $columns, true)) {
                    $query->where("{$prefix}.{$tenantCol}", $tenantId);
                }

                $siteCol = (string) config('asasflow.tenancy.site_column', 'site_id');
                $siteExempt = (array) config('asasflow.tenancy.site_exempt_tables', ['sites', 'roles']);

                if (
                    config('asasflow.tenancy.site_enabled', true)
                    && !TenantContext::isSiteScopingDisabled()
                    && !in_array($resolvedTable, $siteExempt, true)
                    && in_array($siteCol, $columns, true)
                ) {
                    $siteId = TenantContext::getSiteId();
                    if ($siteId !== null) {
                        $query->where("{$prefix}.{$siteCol}", $siteId);
                    }
                }
            }
        }

        if (
            !$this->isEnabled()
            || TenantContext::isEntityScopingDisabled()
            || $this->isTableExempt($resolvedTable)
        ) {
            return $query;
        }

        $activeScopes = TenantContext::getEntityScopes();
        if ($activeScopes === []) {
            return $query;
        }

        foreach ($activeScopes as $scopeType => $scopeIds) {
            if ($scopeIds === []) {
                continue;
            }

            $scope = $this->get((string) $scopeType);
            if ($scope === null) {
                continue;
            }

            if ($resolvedTable === $scope['table'] && in_array('id', $columns, true)) {
                $query->whereIn("{$prefix}.id", $scopeIds);
            } elseif (in_array($scope['column'], $columns, true)) {
                $query->whereIn("{$prefix}.{$scope['column']}", $scopeIds);
            }
        }

        return $query;
    }

    /**
     * Verify that any submitted foreign-key attributes targeting registered scoped entities
     * belong to the active user's entity scopes (prevents cross-customer/cross-vendor IDOR).
     *
     * @param  array<string, mixed>  $attributes
     * @param  ?array<string, array<int, int>>  $activeScopes
     */
    public function assertForeignKeysAllowed(array $attributes, ?array $activeScopes = null): void
    {
        if (!$this->isEnabled() || TenantContext::isEntityScopingDisabled()) {
            return;
        }

        $activeScopes ??= TenantContext::getEntityScopes();
        if ($activeScopes === []) {
            return;
        }

        $registered = $this->all();
        $errors = [];

        foreach ($registered as $scope) {
            $column = $scope['column'];

            if (
                !array_key_exists($column, $attributes)
                || $attributes[$column] === null
                || $attributes[$column] === ''
            ) {
                continue;
            }

            $value = (int) $attributes[$column];

            // 1. Direct scope ownership check (e.g. customer_id must be in user's assigned customer IDs)
            if (isset($activeScopes[$scope['type']]) && $activeScopes[$scope['type']] !== []) {
                if (!in_array($value, $activeScopes[$scope['type']], true)) {
                    $errors[$column] = ["The selected {$column} is outside your assigned {$scope['label']} scope."];
                    continue;
                }
            }

            // 2. Cascaded ownership check (e.g. customer_location_id must belong to user's assigned customer_id)
            $targetTable = $scope['table'];
            if ($this->isTableExempt($targetTable) || !Schema::hasTable($targetTable)) {
                continue;
            }

            $targetColumns = Schema::getColumnListing($targetTable);
            $applicableScopes = [];

            foreach ($activeScopes as $activeType => $activeIds) {
                if ($activeIds === [] || $activeType === $scope['type']) {
                    continue;
                }

                $activeDef = $registered[$activeType] ?? null;
                if ($activeDef !== null && in_array($activeDef['column'], $targetColumns, true)) {
                    $applicableScopes[$activeDef['column']] = $activeIds;
                }
            }

            if ($applicableScopes === []) {
                continue;
            }

            $checkQuery = DB::table($targetTable)->where('id', $value);

            if (in_array('deleted_at', $targetColumns, true)) {
                $checkQuery->whereNull('deleted_at');
            }

            $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');
            $tenantId = TenantContext::getTenantId();
            if ($tenantId !== null && in_array($tenantCol, $targetColumns, true)) {
                $checkQuery->where($tenantCol, $tenantId);
            }

            foreach ($applicableScopes as $fkColumn => $allowedIds) {
                $checkQuery->whereIn($fkColumn, $allowedIds);
            }

            if (!$checkQuery->exists()) {
                $errors[$column] = ["The selected {$column} does not belong to your assigned scope."];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Convenience helper to create a portal user, assign tenant-chosen role(s), and bind an entity scope
     * inside a single transaction (zero hardcoded role names).
     *
     * @param  array<string, mixed>  $userData
     * @param  array<int, int|string|array<string, mixed>>|string|int  $roles
     */
    public function createPortalUser(
        string $scopeType,
        int|string $scopeId,
        array $userData,
        array|string|int $roles = [],
        ?string $userModelClass = null
    ): Model {
        $scope = $this->get($scopeType);
        if ($scope === null) {
            throw new InvalidArgumentException("Entity scope [{$scopeType}] is not registered.");
        }

        $modelClass = $userModelClass
            ?? config('auth.providers.users.model', 'Modules\\Core\\Models\\Users');

        if (!is_string($modelClass) || !class_exists($modelClass)) {
            throw new InvalidArgumentException("User model class [{$modelClass}] does not exist.");
        }

        return DB::transaction(function () use ($modelClass, $userData, $roles, $scope, $scopeId): Model {
            /** @var Model $user */
            $user = $modelClass::create($userData);

            $normalizedRoles = $this->normalizeRoleValues($roles);
            if ($normalizedRoles !== []) {
                Permission::assignRoleToUsers($normalizedRoles, [$user->getKey()], true);
            }

            if (method_exists($user, 'assignEntityScopes')) {
                $user->assignEntityScopes($scope['type'], (int) $scopeId, true);
            }

            return $user;
        });
    }

    /**
     * Batch-hydrate resolved human-readable entity scope payloads onto a page/collection of users
     * in 1 query per unique scope_type (zero N+1 queries).
     *
     * @param  iterable<int, mixed>|Model|\Illuminate\Contracts\Pagination\Paginator  $users
     */
    public function hydrateUserScopes(iterable|Model $users): void
    {
        $items = [];

        if ($users instanceof Model) {
            $items = [$users];
        } elseif ($users instanceof \Illuminate\Contracts\Pagination\Paginator) {
            $items = $users->items();
        } else {
            foreach ($users as $user) {
                $items[] = $user;
            }
        }

        $eligibleUsers = array_values(array_filter(
            $items,
            static fn ($u): bool => $u instanceof Model && method_exists($u, 'setResolvedEntityScopes')
        ));

        if ($eligibleUsers === []) {
            return;
        }

        $hasTable = Schema::hasTable('asasflow_user_scopes');
        if (!$hasTable) {
            foreach ($eligibleUsers as $user) {
                $user->setResolvedEntityScopes([]);
            }

            return;
        }

        // Collect scope rows per user (using eager-loaded relation when present, or batch-loading if missing)
        $usersNeedingLoad = [];
        foreach ($eligibleUsers as $user) {
            if (!$user->relationLoaded('entityScopes') && $user->exists) {
                $usersNeedingLoad[] = $user;
            }
        }

        if ($usersNeedingLoad !== []) {
            $userIds = array_values(array_unique(array_map(
                static fn (Model $u) => $u->getKey(),
                $usersNeedingLoad
            )));

            $groupedRows = \Bitsnio\AsasFlow\Features\Tenancy\Models\UserScope::query()
                ->whereIn('user_id', $userIds)
                ->orderByDesc('is_primary')
                ->orderBy('id')
                ->get()
                ->groupBy('user_id');

            foreach ($usersNeedingLoad as $user) {
                $user->setRelation('entityScopes', $groupedRows->get($user->getKey(), collect()));
            }
        }

        // Gather all unique (scope_type => [scope_id, ...]) across the page
        $idsByType = [];
        foreach ($eligibleUsers as $user) {
            $rows = $user->relationLoaded('entityScopes') ? $user->getRelation('entityScopes') : collect();
            foreach ($rows as $row) {
                $type = strtolower(trim((string) ($row->scope_type ?? '')));
                $scopeId = (int) ($row->scope_id ?? 0);
                if ($type !== '' && $scopeId > 0) {
                    $idsByType[$type][$scopeId] = $scopeId;
                }
            }
        }

        // Batch-fetch labels: 1 query per unique scope_type
        $registered = $this->all();
        $labelsByType = [];

        foreach ($idsByType as $type => $idMap) {
            $def = $registered[$type] ?? null;
            if ($def === null || !Schema::hasTable($def['table'])) {
                continue;
            }

            $labelCol = $def['label_column'];
            $tableColumns = Schema::getColumnListing($def['table']);

            if (!in_array($labelCol, $tableColumns, true)) {
                continue;
            }

            $rows = DB::table($def['table'])
                ->whereIn('id', array_values($idMap))
                ->get(['id', $labelCol]);

            foreach ($rows as $row) {
                $labelsByType[$type][(int) $row->id] = (string) ($row->{$labelCol} ?? $row->id);
            }
        }

        // Attach structured payload onto each user model
        foreach ($eligibleUsers as $user) {
            $rows = $user->relationLoaded('entityScopes') ? $user->getRelation('entityScopes') : collect();
            $formatted = [];

            foreach ($rows as $row) {
                $type = strtolower(trim((string) ($row->scope_type ?? '')));
                $scopeId = (int) ($row->scope_id ?? 0);

                if ($type === '' || $scopeId <= 0) {
                    continue;
                }

                $def = $registered[$type] ?? null;

                $formatted[] = [
                    'type_label' => (string) ($def['label'] ?? Str::headline($type)),
                    'label' => $labelsByType[$type][$scopeId] ?? (string) $scopeId,
                ];
            }

            $user->setResolvedEntityScopes($formatted);
        }
    }

    /**
     * @param  array<int, mixed>|string|int  $roles
     * @return array<int, int|string>
     */
    protected function normalizeRoleValues(array|string|int $roles): array
    {
        $items = is_array($roles) ? $roles : [$roles];
        $normalized = [];

        foreach ($items as $item) {
            if (is_array($item) && array_key_exists('value', $item)) {
                $item = $item['value'];
            }

            if (is_int($item) || (is_string($item) && trim($item) !== '')) {
                $normalized[] = is_numeric($item) ? (int) $item : trim((string) $item);
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @return array{0: string, 1: string} [table, alias]
     */
    protected function resolveTableAndAlias(QueryBuilder $query, ?string $table, ?string $alias): array
    {
        $rawTable = $table ?? (is_string($query->from) ? $query->from : '');
        $rawTable = trim($rawTable);

        if ($rawTable === '') {
            return ['', ''];
        }

        if ($alias !== null && trim($alias) !== '') {
            return [$rawTable, trim($alias)];
        }

        if (preg_match('/^([^\s]+)\s+as\s+([^\s]+)$/i', $rawTable, $matches) === 1) {
            return [$matches[1], $matches[2]];
        }

        if (preg_match('/^([^\s]+)\s+([^\s]+)$/', $rawTable, $matches) === 1) {
            return [$matches[1], $matches[2]];
        }

        return [$rawTable, $rawTable];
    }
}
