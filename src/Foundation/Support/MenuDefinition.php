<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Foundation\Support;

use Illuminate\Support\Str;

class MenuDefinition
{
    public function __construct(
        public readonly string $module,
        public readonly string $name,
        public readonly string $title,
        public readonly array $path,
        public readonly string $type = 'group',
        public readonly array $middleware = [],
        public readonly bool $model = false,
        public readonly array $routes = [],
        public readonly array $permissions = [],
        public readonly ?string $controllerClass = null,
        public readonly ?string $resourceClass = null,
        public readonly ?string $schemaName = null,
        public readonly array $children = [],
        public readonly array $config = [],
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Type
    |--------------------------------------------------------------------------
    */

    public function isGroup(): bool
    {
        return $this->type === 'group';
    }

    public function isResource(): bool
    {
        return $this->type === 'resource';
    }

    public function isAction(): bool
    {
        return $this->type === 'action';
    }

    /*
    |--------------------------------------------------------------------------
    | Generated Components
    |--------------------------------------------------------------------------
    */

    public function hasController(): bool
    {
        return $this->controllerClass !== null;
    }

    public function hasResource(): bool
    {
        return $this->resourceClass !== null;
    }

    /*
    |--------------------------------------------------------------------------
    | Menu / Permission Path
    |--------------------------------------------------------------------------
    */

    public function permissionKey(): string
    {
        return implode(
            '.',
            array_map(
                [Str::class, 'kebab'],
                $this->path
            )
        );
    }

    public function routePath(): string
    {
        $segments = array_map(
            [Str::class, 'kebab'],
            $this->path
        );

        if ($this->isAction()) {
            array_pop($segments);

            $actionPath = $this->actionPath();

            if ($actionPath !== '') {
                $segments[] = $actionPath;
            }
        }

        return implode('/', $segments);
    }

    public function routeSegment(): string
    {
        return $this->isAction()
            ? $this->actionPath()
            : Str::kebab($this->name);
    }

    /*
    |--------------------------------------------------------------------------
    | Action
    |--------------------------------------------------------------------------
    */

    public function actionMethod(): ?string
    {
        if (!$this->isAction()) {
            return null;
        }

        return strtoupper(
            $this->config['method'] ?? 'POST'
        );
    }

    public function actionPath(): string
    {
        if (!$this->isAction()) {
            return Str::kebab($this->name);
        }

        return trim(
            (string) (
                $this->config['path']
                ?? Str::kebab($this->name)
            ),
            '/'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Controller / Resource Namespace
    |--------------------------------------------------------------------------
    */

    public function controllerNamespace(): string
    {
        return $this->relativeNamespace($this->path);
    }

    public function controllerRelativePath(): string
    {
        $namespace = $this->controllerNamespace();

        return ($namespace
            ? str_replace('\\', '/', $namespace) . '/'
            : '')
            . $this->controllerClass;
    }

    public function resourceNamespace(): string
    {
        return $this->relativeNamespace($this->path);
    }

    public function resourceRelativePath(): string
    {
        $namespace = $this->resourceNamespace();

        return ($namespace
            ? str_replace('\\', '/', $namespace) . '/'
            : '')
            . $this->resourceClass;
    }

    /**
     * Build the sub-namespace (and folder path) for generated classes.
     *
     * The first path segment is the module root (e.g. "Core"). Generated
     * classes already live inside the module, so that segment is dropped to
     * avoid a redundant folder like Http/Controllers/Core/Access/...
     */
    protected function relativeNamespace(
        array $segments
    ): string {
        array_shift($segments);

        return implode(
            '\\',
            array_map(
                [Str::class, 'studly'],
                $segments
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Model / Request / Schema
    |--------------------------------------------------------------------------
    */

    public function modelClass(): string
    {
        $model = $this->config['model'] ?? null;

        if (is_array($model)) {
            return $model['class']
                ?? Str::studly($this->name);
        }

        return $this->config['model_name']
            ?? Str::studly($this->name);
    }

    public function schemaName(): string
    {
        return $this->schemaName ?? $this->modelClass();
    }

    public function tableName(): string
    {
        return $this->config['model']['table']
            ?? $this->config['table']
            ?? Str::snake(Str::plural($this->modelClass()));
    }

    public function requestClass(): string
    {
        $request = $this->config['request'] ?? null;

        if (is_array($request)) {
            return $request['class']
                ?? $this->modelClass() . 'Request';
        }

        return $this->config['request_name']
            ?? $this->modelClass() . 'Request';
    }

    /*
    |--------------------------------------------------------------------------
    | CRUD Routes
    |--------------------------------------------------------------------------
    */

    public function routeActions(): array
    {
        if (!empty($this->routes)) {
            return array_values(
                array_unique($this->routes)
            );
        }

        return match ($this->config['routes_type'] ?? 'full') {
            'index', 'list' => ['index'],
            'create', 'store' => ['store'],
            'show' => ['show'],
            'update' => ['update'],
            'delete', 'destroy' => ['destroy'],

            default => [
                'index',
                'store',
                'show',
                'update',
                'destroy',
            ],
        };
    }

    public function parameterName(): string
    {
        return str_replace(
            '-',
            '_',
            Str::singular(Str::kebab($this->name))
        );
    }

    /**
     * Custom actions belonging to this resource.
     *
     * @return array<string, array>
     */
    public function customActions(): array
    {
        $actions = $this->config['actions'] ?? [];

        if (!is_array($actions)) {
            return [];
        }

        return $actions;
    }

    /**
     * HTTP method for a custom action.
     */
    public function customActionMethod(string $name): string
    {
        $action = $this->customActions()[$name] ?? [];

        return strtoupper($action['method'] ?? 'POST');
    }

    /**
     * Human-readable permission label for a custom action.
     */
    public function customActionPermissionLabel(string $name): string
    {
        $action = $this->customActions()[$name] ?? [];

        return $action['permissionLabel']
            ?? Str::headline($name) . ' ' . $this->title;
    }

    /**
     * Build the action permission key without '.execute'.
     *
     * Example:
     * core.access.users.suspend
     */
    public function customActionPermissionKey(string $name): string
    {
        return $this->permissionKey()
            . '.'
            . Str::kebab($name);
    }

    /**
     * Full custom action route path.
     */
    public function customActionRoutePath(string $name): string
    {
        return $this->routePath()
            . '/'
            . Str::kebab($name);
    }

    /**
     * Icon for a custom action (defaults to PrimeIcons 'pi pi-bolt').
     */
    public function customActionIcon(string $name): string
    {
        $action = $this->customActions()[$name] ?? [];
        $icon = $action['icon'] ?? null;

        return is_string($icon) && trim($icon) !== ''
            ? trim($icon)
            : 'pi pi-bolt';
    }

    /**
     * Execution scope for a custom action: 'row' | 'bulk' | 'page' (defaults to 'bulk').
     */
    public function customActionScope(string $name): string
    {
        $action = $this->customActions()[$name] ?? [];
        $scope = strtolower((string) ($action['scope'] ?? 'bulk'));

        return in_array($scope, ['row', 'bulk', 'page'], true)
            ? $scope
            : 'bulk';
    }

    /**
     * Whether the action requires user confirmation before running (defaults to true).
     */
    public function customActionConfirm(string $name): bool
    {
        $action = $this->customActions()[$name] ?? [];

        return (bool) ($action['confirm'] ?? true);
    }

    /**
     * Presentation mode when the action has a schema: 'dialog' | 'page' (defaults to 'dialog').
     */
    public function customActionPresentation(string $name): string
    {
        $action = $this->customActions()[$name] ?? [];
        $presentation = strtolower((string) ($action['presentation'] ?? 'dialog'));

        return in_array($presentation, ['dialog', 'page'], true)
            ? $presentation
            : 'dialog';
    }

    /**
     * Determine whether a custom action is configured to use a schema.
     */
    public function customActionHasSchema(string $name): bool
    {
        $action = $this->customActions()[$name] ?? [];
        $schema = $action['schema'] ?? false;

        if (is_bool($schema)) {
            return $schema;
        }

        if (is_string($schema)) {
            return trim($schema) !== '';
        }

        if (is_array($schema)) {
            return ($schema['enabled'] ?? true) !== false;
        }

        return false;
    }

    /**
     * Schema filename (without .json) for a custom action.
     *
     * Example:
     * resource "users" + action "suspend" => "users.suspend"
     */
    public function customActionSchemaName(string $name): string
    {
        $action = $this->customActions()[$name] ?? [];
        $schema = $action['schema'] ?? null;

        if (is_string($schema) && trim($schema) !== '') {
            return (string) preg_replace('/\.json$/i', '', trim($schema));
        }

        if (is_array($schema) && !empty($schema['name']) && is_string($schema['name'])) {
            return (string) preg_replace('/\.json$/i', '', trim($schema['name']));
        }

        return Str::kebab($this->name) . '.' . Str::kebab($name);
    }

    /**
     * Determine whether this resource has a convention-driven custom schema resolver enabled (`'resolver' => true`).
     */
    public function hasSchemaResolver(): bool
    {
        return $this->parseResolverEnabled($this->config['resolver'] ?? null);
    }

    /**
     * Return the modes ('create', 'edit') in which the resource-level custom schema resolver runs.
     *
     * @return array<int, string>
     */
    public function schemaResolverModes(): array
    {
        return $this->parseResolverModes($this->config['resolver'] ?? null);
    }

    /**
     * Convention controller method name for a resource-level custom schema resolver.
     */
    public function schemaResolverMethod(): string
    {
        return 'resolveSchema';
    }

    /**
     * Determine whether a custom action has a convention-driven schema resolver enabled (`'resolver' => true`).
     */
    public function customActionHasResolver(string $name): bool
    {
        $action = $this->customActions()[$name] ?? [];

        return $this->parseResolverEnabled($action['resolver'] ?? null);
    }

    /**
     * Return the modes ('create', 'edit') in which a custom action's schema resolver runs.
     *
     * @return array<int, string>
     */
    public function customActionResolverModes(string $name): array
    {
        $action = $this->customActions()[$name] ?? [];

        return $this->parseResolverModes($action['resolver'] ?? null);
    }

    /**
     * Convention controller method name derived strictly from the action name.
     *
     * Example:
     * action "editRoles" => "resolveEditRolesSchema"
     */
    public function customActionResolverMethod(string $name): string
    {
        return 'resolve' . Str::studly($name) . 'Schema';
    }

    protected function parseResolverEnabled(mixed $config): bool
    {
        if (is_bool($config)) {
            return $config;
        }

        if (is_array($config)) {
            return ($config['enabled'] ?? true) !== false;
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    protected function parseResolverModes(mixed $config): array
    {
        if (is_array($config) && is_array($config['on'] ?? null)) {
            $modes = [];

            foreach ($config['on'] as $mode) {
                $normalized = strtolower(trim((string) $mode));
                if (in_array($normalized, [SchemaDefinition::MODE_CREATE, SchemaDefinition::MODE_EDIT], true)) {
                    $modes[] = $normalized;
                }
            }

            if ($modes !== []) {
                return array_values(array_unique($modes));
            }
        }

        return [SchemaDefinition::MODE_EDIT];
    }
}