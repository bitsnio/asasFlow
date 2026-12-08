<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Features\Tenancy\Traits;

use Bitsnio\AsasFlow\Features\Tenancy\Models\UserScope;
use Bitsnio\AsasFlow\Features\Tenancy\Services\EntityScopeRegistry;
use Bitsnio\AsasFlow\Features\Tenancy\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait HasEntityScopes
{
    /**
     * Request-local memoized map of [scope_type => [scope_id, ...]].
     *
     * @var ?array<string, array<int, int>>
     */
    protected ?array $cachedEntityScopes = null;

    /**
     * Pre-hydrated structured entity scope items for API resources:
     * [['type_label' => 'Customer', 'label' => 'KFC'], ...]
     *
     * @var ?array<int, array{type_label: string, label: string}>
     */
    protected ?array $resolvedEntityScopes = null;

    public function entityScopes(): HasMany
    {
        return $this->hasMany(UserScope::class, 'user_id', $this->getKeyName());
    }

    /**
     * Return all assigned entity scopes grouped by scope_type:
     * e.g. ['customer' => [1], 'customer_location' => [10, 11]].
     *
     * @return array<string, array<int, int>>
     */
    public function getEntityScopes(bool $fresh = false): array
    {
        if (!$fresh && $this->cachedEntityScopes !== null) {
            return $this->cachedEntityScopes;
        }

        if (!$this->exists || !Schema::hasTable('asasflow_user_scopes')) {
            return $this->cachedEntityScopes = [];
        }

        $tenantId = $this->getAttribute('tenant_id') ?? TenantContext::getTenantId();

        $query = UserScope::query()
            ->where('user_id', $this->getKey())
            ->orderByDesc('is_primary')
            ->orderBy('id');

        if ($tenantId !== null) {
            $query->where(function ($sub) use ($tenantId): void {
                $sub->where('tenant_id', $tenantId)->orWhereNull('tenant_id');
            });
        }

        $grouped = [];

        foreach ($query->get(['scope_type', 'scope_id']) as $row) {
            $type = strtolower(trim((string) $row->scope_type));
            $id = (int) $row->scope_id;

            if ($type === '' || $id <= 0) {
                continue;
            }

            $grouped[$type] ??= [];
            if (!in_array($id, $grouped[$type], true)) {
                $grouped[$type][] = $id;
            }
        }

        return $this->cachedEntityScopes = $grouped;
    }

    /**
     * Return all assigned IDs for a given scope type (e.g. 'customer').
     *
     * @return array<int, int>
     */
    public function getEntityScopeIds(string $scopeType): array
    {
        $type = strtolower(trim($scopeType));

        return $this->getEntityScopes()[$type] ?? [];
    }

    /**
     * Return the primary (first) assigned ID for a given scope type, or null.
     */
    public function primaryEntityScopeId(string $scopeType): ?int
    {
        $ids = $this->getEntityScopeIds($scopeType);

        return $ids[0] ?? null;
    }

    /**
     * Check whether this user is scoped to a given entity type (and optionally specific ID).
     */
    public function hasEntityScope(string $scopeType, ?int $scopeId = null): bool
    {
        $ids = $this->getEntityScopeIds($scopeType);

        if ($ids === []) {
            return false;
        }

        if ($scopeId === null) {
            return true;
        }

        return in_array($scopeId, $ids, true);
    }

    /**
     * Assign one or more entity IDs for a given scope type to this user.
     *
     * @param  array<int, int|string>|int|string  $scopeIds
     */
    public function assignEntityScopes(
        string $scopeType,
        array|int|string $scopeIds,
        bool $replace = true
    ): void {
        $type = strtolower(trim($scopeType));
        $ids = array_values(array_unique(array_filter(
            array_map('intval', Arr::wrap($scopeIds)),
            static fn (int $id): bool => $id > 0
        )));

        $tenantId = $this->getAttribute('tenant_id') ?? TenantContext::getTenantId();

        DB::transaction(function () use ($type, $ids, $replace, $tenantId): void {
            if ($replace) {
                UserScope::query()
                    ->where('user_id', $this->getKey())
                    ->where('scope_type', $type)
                    ->delete();
            }

            foreach ($ids as $index => $scopeId) {
                UserScope::query()->updateOrCreate(
                    [
                        'tenant_id' => $tenantId,
                        'user_id' => $this->getKey(),
                        'scope_type' => $type,
                        'scope_id' => $scopeId,
                    ],
                    [
                        'is_primary' => $index === 0,
                    ]
                );
            }
        });

        $this->forgetEntityScopesCache();
    }

    /**
     * Replace all entity scopes on this user from a [scope_type => [scope_id, ...]] map.
     *
     * @param  array<string, array<int, int|string>|int|string>  $scopesByType
     */
    public function syncEntityScopes(array $scopesByType): void
    {
        $tenantId = $this->getAttribute('tenant_id') ?? TenantContext::getTenantId();

        DB::transaction(function () use ($scopesByType, $tenantId): void {
            UserScope::query()
                ->where('user_id', $this->getKey())
                ->delete();

            foreach ($scopesByType as $scopeType => $rawIds) {
                $type = strtolower(trim((string) $scopeType));
                if ($type === '') {
                    continue;
                }

                $ids = array_values(array_unique(array_filter(
                    array_map('intval', Arr::wrap($rawIds)),
                    static fn (int $id): bool => $id > 0
                )));

                foreach ($ids as $index => $scopeId) {
                    UserScope::query()->create([
                        'tenant_id' => $tenantId,
                        'user_id' => $this->getKey(),
                        'scope_type' => $type,
                        'scope_id' => $scopeId,
                        'is_primary' => $index === 0,
                    ]);
                }
            }
        });

        $this->forgetEntityScopesCache();
    }

    /**
     * Remove entity scopes for a specific type, or all entity scopes when $scopeType is null.
     */
    public function clearEntityScopes(?string $scopeType = null): void
    {
        $query = UserScope::query()->where('user_id', $this->getKey());

        if ($scopeType !== null && trim($scopeType) !== '') {
            $query->where('scope_type', strtolower(trim($scopeType)));
        }

        $query->delete();
        $this->forgetEntityScopesCache();
    }

    /**
     * Store pre-hydrated structured entity scopes (populated in batch by EntityScopeRegistry::hydrateUserScopes).
     *
     * @param  array<int, array{type_label: string, label: string}>  $items
     */
    public function setResolvedEntityScopes(array $items): void
    {
        $this->resolvedEntityScopes = array_values($items);
    }

    /**
     * Return structured JSON-ready entity scope objects for API resources (e.g. UsersResource).
     * Uses batch-hydrated labels when available; falls back to resolving labels for this user on demand.
     *
     * @return array<int, array{type_label: string, label: string}>
     */
    public function getFormattedEntityScopes(): array
    {
        if ($this->resolvedEntityScopes !== null) {
            return $this->resolvedEntityScopes;
        }

        app(EntityScopeRegistry::class)->hydrateUserScopes([$this]);

        return $this->resolvedEntityScopes ?? [];
    }

    /**
     * Restrict a Users query to users matching the logged-in user's active entity scopes.
     * Leaves the query untouched for unscoped users (internal staff/admins).
     */
    public function scopeForActiveEntityScopes(Builder $query): Builder
    {
        /** @var EntityScopeRegistry $registry */
        $registry = app(EntityScopeRegistry::class);

        if (!$registry->isEnabled() || TenantContext::isEntityScopingDisabled()) {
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

            $query->whereHas('entityScopes', function (Builder $scopeQuery) use ($scopeType, $scopeIds): void {
                $scopeQuery->where('scope_type', $scopeType)
                    ->whereIn('scope_id', $scopeIds);
            });
        }

        return $query;
    }

    public function forgetEntityScopesCache(): void
    {
        $this->cachedEntityScopes = null;
        $this->resolvedEntityScopes = null;
        TenantContext::clearEntityScopesCache();
    }
}
