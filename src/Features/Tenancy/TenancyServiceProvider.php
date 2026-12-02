<?php

namespace Bitsnio\AsasFlow\Features\Tenancy;

use Bitsnio\AsasFlow\Features\Tenancy\Http\Middleware\InitializeTenancy;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Tenant context is stateless, no singleton needed
    }

    public function boot(): void
    {
        // Register middleware
        $this->app['router']->aliasMiddleware('asasflow.tenancy', InitializeTenancy::class);

        // Auto-apply tenancy to module routes
        $this->autoApplyTenancy();
    }

    protected function autoApplyTenancy(): void
    {
        if (!config('asasflow.tenancy.enabled', false)) {
            return;
        }

        $router = $this->app['router'];

        // Apply to all module routes
        $router->matched(function ($event, $request = null) {
            $route = $event instanceof RouteMatched ? $event->route : $event;

            if (!is_object($route) || !method_exists($route, 'getName')) {
                return;
            }

            $name = $route->getName() ?? '';

            if (str_starts_with($name, 'module.')) {
                $route->middleware('asasflow.tenancy');
            }
        });
    }
}
