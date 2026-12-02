<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Features\Tenancy\Services;

use Bitsnio\AsasFlow\Features\Tenancy\Models\Tenant;
use Bitsnio\AsasFlow\Features\Tenancy\Models\TenantDomain;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use RuntimeException;
use Throwable;

class TenantContext
{
    protected static ?Model $currentTenant = null;
    protected static int|string|null $currentTenantId = null;
    protected static int|string|null $currentSiteId = null;
    protected static bool $initialized = false;
    protected static ?string $originalPrefix = null;
    protected static bool $scopingDisabled = false;
    protected static bool $siteScopingDisabled = false;
    protected static bool $resolvingAuthUser = false;
    protected static mixed $cachedAuthUser = null;
    protected static ?int $cachedRequestId = null;

    /**
     * Initialize tenant (and optional site) from request.
     */
    public static function initialize(?string $identifier = null): ?Model
    {
        if (self::$initialized && !$identifier) {
            return self::$currentTenant;
        }

        $tenant = self::resolveTenant($identifier);

        if ($tenant) {
            self::setTenant($tenant);
            self::resolveAndSetSite();
        }

        self::$initialized = true;

        return $tenant;
    }

    /**
     * Resolve tenant from various sources.
     */
    public static function resolveTenant(?string $identifier = null): ?Model
    {
        if ($identifier) {
            return self::findTenant($identifier);
        }

        if ($header = request()->header('X-Tenant-ID')) {
            return self::findTenant($header);
        }

        if ($slug = request()->header('X-Tenant-Slug')) {
            return self::findTenant($slug);
        }

        $domain = request()->getHost();
        $ttl = (int) config('asasflow.tenancy.cache_resolution_ttl', 3600);

        return Cache::remember("asasflow:tenant:domain:{$domain}", $ttl, function () use ($domain) {
            $domainRecord = TenantDomain::where('domain', $domain)
                ->where('is_verified', true)
                ->with('tenant')
                ->first();

            return $domainRecord?->tenant;
        });
    }

    /**
     * Resolve site ID from request header or authenticated user.
     */
    public static function resolveAndSetSite(): void
    {
        if (!config('asasflow.tenancy.site_enabled', true)) {
            return;
        }

        $siteId = request()->header('X-Site-ID')
            ?? request()->input('site_id')
            ?? auth()->user()?->site_id
            ?? null;

        if ($siteId !== null && $siteId !== '') {
            self::setSiteId($siteId);
        }
    }

    /**
     * Find tenant by ID or slug using configured tenant model.
     */
    public static function findTenant(string $identifier): ?Model
    {
        $modelClass = config('asasflow.tenancy.tenant_model', Tenant::class);
        $ttl = (int) config('asasflow.tenancy.cache_resolution_ttl', 3600);

        return Cache::remember("asasflow:tenant:id:{$identifier}", $ttl, function () use ($modelClass, $identifier) {
            return $modelClass::query()
                ->where('is_active', true)
                ->where(function ($query) use ($identifier) {
                    $query->where('slug', $identifier)
                        ->orWhere('id', $identifier);
                })
                ->first();
        });
    }

    /**
     * Set current tenant.
     */
    public static function setTenant(Model $tenant): void
    {
        self::$currentTenant = $tenant;
        self::$currentTenantId = $tenant->getKey();

        if (self::$originalPrefix === null) {
            self::$originalPrefix = (string) config('cache.prefix');
        }

        Config::set('cache.prefix', "t{$tenant->getKey()}_" . self::$originalPrefix);

        if (config('asasflow.tenancy.database_strategy') === 'separate') {
            self::switchDatabase($tenant);
        }

        app()->instance('current.tenant', $tenant);
        app()->instance($tenant::class, $tenant);
    }

    public static function setTenantId(int|string|null $tenantId): void
    {
        self::$currentTenantId = $tenantId;
    }

    public static function setSiteId(int|string|null $siteId): void
    {
        self::$currentSiteId = $siteId;
    }

    public static function getCurrentTenant(): ?Model
    {
        return self::$currentTenant ?? (app()->bound('current.tenant') ? app('current.tenant') : null);
    }

    public static function getTenantId(): int|string|null
    {
        if (self::$currentTenantId !== null) {
            return self::$currentTenantId;
        }

        $explicit = self::getCurrentTenant()?->getKey();
        if ($explicit !== null) {
            return $explicit;
        }

        $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');
        $user = self::resolveAuthenticatedUser();

        if ($user instanceof Model) {
            $userTenantId = $user->getAttribute($tenantCol);
            if ($userTenantId !== null && $userTenantId !== '') {
                return $userTenantId;
            }
        } elseif (is_object($user) && isset($user->{$tenantCol}) && $user->{$tenantCol} !== '') {
            return $user->{$tenantCol};
        }

        return null;
    }

    public static function getSiteId(): int|string|null
    {
        if (self::$currentSiteId !== null) {
            return self::$currentSiteId;
        }

        $siteCol = (string) config('asasflow.tenancy.site_column', 'site_id');
        $user = self::resolveAuthenticatedUser();

        if ($user instanceof Model) {
            $userSiteId = $user->getAttribute($siteCol);
            if ($userSiteId !== null && $userSiteId !== '') {
                return $userSiteId;
            }
        } elseif (is_object($user) && isset($user->{$siteCol}) && $user->{$siteCol} !== '') {
            return $user->{$siteCol};
        }

        return null;
    }

    /**
     * Safely resolve the authenticated user with re-entrancy protection
     * so querying the Users model during JWT authentication never recurses.
     */
    public static function resolveAuthenticatedUser(): mixed
    {
        if (self::$resolvingAuthUser) {
            return null;
        }

        self::$resolvingAuthUser = true;

        try {
            if (function_exists('auth')) {
                foreach (['api', null] as $guard) {
                    try {
                        $guardInstance = auth($guard);
                        if (method_exists($guardInstance, 'hasUser') && $guardInstance->hasUser()) {
                            return $guardInstance->user();
                        }
                    } catch (Throwable) {
                        // Guard may not be defined in minimal test environments
                    }
                }
            }

            $requestId = app()->bound('request') ? spl_object_id(app('request')) : null;

            if ($requestId !== null && self::$cachedRequestId === $requestId && self::$cachedAuthUser !== null) {
                return self::$cachedAuthUser ?: null;
            }

            $user = null;

            if (function_exists('auth')) {
                foreach (['api', null] as $guard) {
                    try {
                        $user = auth($guard)->user();
                        if ($user !== null) {
                            break;
                        }
                    } catch (Throwable) {
                        // Ignore unconfigured guard
                    }
                }
            }

            if ($user === null && class_exists(JWTAuth::class) && app()->bound('request')) {
                try {
                    $request = app('request');
                    if (method_exists($request, 'bearerToken') && $request->bearerToken()) {
                        $user = JWTAuth::parseToken()->authenticate() ?: null;
                    }
                } catch (Throwable) {
                    $user = null;
                }
            }

            if ($requestId !== null) {
                self::$cachedRequestId = $requestId;
                self::$cachedAuthUser = $user ?: false;
            }

            return $user;
        } finally {
            self::$resolvingAuthUser = false;
        }
    }

    public static function clearAuthenticatedUserCache(): void
    {
        self::$cachedAuthUser = null;
        self::$cachedRequestId = null;
    }

    public static function isResolvingAuthUser(): bool
    {
        return self::$resolvingAuthUser;
    }

    public static function isScopingDisabled(): bool
    {
        return self::$scopingDisabled || self::$resolvingAuthUser;
    }

    public static function isSiteScopingDisabled(): bool
    {
        return self::$siteScopingDisabled || self::$scopingDisabled || self::$resolvingAuthUser;
    }

    /**
     * Execute a callback with both tenant and site scoping temporarily disabled.
     */
    public static function withoutScoping(callable $callback): mixed
    {
        $previous = self::$scopingDisabled;
        self::$scopingDisabled = true;

        try {
            return $callback();
        } finally {
            self::$scopingDisabled = $previous;
        }
    }

    /**
     * Execute a callback with site scoping temporarily disabled (keeping tenant scoping active).
     */
    public static function withoutSiteScoping(callable $callback): mixed
    {
        $previous = self::$siteScopingDisabled;
        self::$siteScopingDisabled = true;

        try {
            return $callback();
        } finally {
            self::$siteScopingDisabled = $previous;
        }
    }

    public static function getTenantSlug(): ?string
    {
        return self::getCurrentTenant()?->getAttribute('slug');
    }

    public static function isTenantInitialized(): bool
    {
        return self::$currentTenant !== null;
    }

    public static function reset(): void
    {
        self::$currentTenant = null;
        self::$currentTenantId = null;
        self::$currentSiteId = null;
        self::$initialized = false;
        self::$scopingDisabled = false;
        self::$siteScopingDisabled = false;
        self::$cachedAuthUser = null;
        self::$cachedRequestId = null;

        if (app()->bound('current.tenant')) {
            app()->forgetInstance('current.tenant');
        }

        if (self::$originalPrefix !== null) {
            Config::set('cache.prefix', self::$originalPrefix);
        }

        if (config('asasflow.tenancy.database_strategy') === 'separate') {
            Config::set('database.default', config('asasflow.tenancy.central_connection', 'mysql'));
            DB::purge('tenant');
        }
    }

    public static function runForTenant(Model|string $tenant, callable $callback, int|string|null $siteId = null): mixed
    {
        $previousTenant = self::$currentTenant;
        $previousSiteId = self::$currentSiteId;

        if (is_string($tenant)) {
            $resolved = self::findTenant($tenant);
            if (!$resolved) {
                throw new RuntimeException("Tenant not found: {$tenant}");
            }
            $tenant = $resolved;
        }

        try {
            self::setTenant($tenant);
            if ($siteId !== null) {
                self::setSiteId($siteId);
            }

            return $callback();
        } finally {
            if ($previousTenant) {
                self::setTenant($previousTenant);
                self::setSiteId($previousSiteId);
            } else {
                self::reset();
            }
        }
    }

    protected static function switchDatabase(Model $tenant): void
    {
        $connection = config('asasflow.tenancy.tenant_connection', 'tenant');
        $dbName = method_exists($tenant, 'getDatabaseName')
            ? $tenant->getDatabaseName()
            : ($tenant->getAttribute('database') ?? "tenant_{$tenant->getAttribute('slug')}");

        Config::set("database.connections.{$connection}.database", $dbName);

        DB::purge($connection);
        DB::reconnect($connection);

        Config::set('database.default', $connection);
    }
}
