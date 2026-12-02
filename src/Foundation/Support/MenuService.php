<?php

namespace Bitsnio\AsasFlow\Foundation\Support;

use Bitsnio\AsasFlow\Foundation\Contracts\ModuleRepositoryInterface;
use Bitsnio\AsasFlow\Generators\Menu\MenuBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class MenuService
{
    protected string $cacheKey = 'asasflow_menu_permissions';
    protected int $cacheDuration = 3600;

    public function __construct(
        protected ModuleRepositoryInterface $repository,
        protected MenuBuilder $builder,
    ) {}

    /**
     * Return MenuDefinition[] for one module or all modules.
     */
    public function getDefinitions(
        ?string $moduleName = null
    ): array {
        $modules = $moduleName
            ? [$this->repository->find($moduleName)]
            : $this->repository->all();

        $definitions = [];

        foreach ($modules as $module) {
            if (!$module) {
                continue;
            }

            $menuPath = $module->getPath()
                . '/config/menu.php';

            if (!is_file($menuPath)) {
                continue;
            }

            $menu = require $menuPath;

            if (!is_array($menu)) {
                continue;
            }

            foreach ($this->builder->build($menu) as $definition) {
                $definitions[] = $definition;
            }
        }

        return $definitions;
    }

    /**
     * Return menu definitions filtered by user permissions.
     *
     * Groups remain visible when at least one child
     * remains visible.
     */
    public function getMenus(
        ?string $moduleName = null,
        bool $filterByUserPermissions = false,
        $user = null,
    ): array {
        $definitions = $this->getDefinitions(
            $moduleName
        );

        if (!$filterByUserPermissions) {
            return $definitions;
        }

        $user ??= $this->authenticatedUser();

        if (!$user) {
            return [];
        }

        return $this->filterDefinitions(
            $definitions,
            $user
        );
    }

    /**
     * Get formatted menu items for frontend navigation and metadata.
     */
    public function getFormattedMenu(
        ?string $moduleName = null,
        bool $filterByUserPermissions = false,
        bool $onlyVisible = false,
        $user = null,
    ): array {
        $user ??= ($filterByUserPermissions ? $this->authenticatedUser() : null);
        $cacheKey = $this->buildCacheKey(
            $moduleName,
            $filterByUserPermissions,
            $onlyVisible,
            $user
        );

        return Cache::remember($cacheKey, $this->cacheDuration, function () use (
            $moduleName,
            $filterByUserPermissions,
            $onlyVisible,
            $user
        ) {
            $definitions = $this->getMenus(
                $moduleName,
                $filterByUserPermissions,
                $user
            );

            $menus = [];

            foreach ($definitions as $definition) {
                $formatted = $this->formatDefinition(
                    $definition,
                    $filterByUserPermissions,
                    $onlyVisible,
                    $user
                );

                if ($formatted !== null) {
                    $menus[] = $formatted;
                }
            }

            usort($menus, fn(array $a, array $b) => ($a['order'] <=> $b['order']));

            return $menus;
        });
    }

    protected function formatDefinition(
        MenuDefinition $definition,
        bool $filterByUserPermissions,
        bool $onlyVisible,
        $user = null,
    ): ?array {
        $hidden = (bool) ($definition->config['hidden'] ?? false);

        if ($onlyVisible && $hidden) {
            return null;
        }

        $defaultIcon = $definition->isGroup() ? 'folder-outline' : 'file-text-outline';
        $rawIcon = $definition->config['icon'] ?? null;
        $icon = is_string($rawIcon) && trim($rawIcon) !== ''
            ? trim($rawIcon)
            : $defaultIcon;

        $item = [
            'name' => $definition->name,
            'title' => $definition->title,
            'type' => $definition->type,
            'icon' => $icon,
            'order' => $definition->config['order'] ?? 999,
            'home' => (bool) ($definition->config['home'] ?? false),
            'expanded' => (bool) ($definition->config['expanded'] ?? false),
            'hidden' => $hidden,
            'model' => $definition->model,
        ];

        if ($definition->isGroup()) {
            $children = [];

            foreach ($definition->children as $child) {
                $formattedChild = $this->formatDefinition(
                    $child,
                    $filterByUserPermissions,
                    $onlyVisible,
                    $user
                );

                if ($formattedChild !== null) {
                    $children[] = $formattedChild;
                }
            }

            if (empty($children)) {
                return null;
            }

            usort($children, fn(array $a, array $b) => ($a['order'] <=> $b['order']));
            $item['children'] = $children;

            return $item;
        }

        $schemaMeta = $this->resolveSchemaMetadata($definition);

        $item['link'] = $definition->routePath();
        $item['permission'] = $this->viewPermission($definition);
        $item['schema'] = $schemaMeta['schema'];
        $item['schema_updated_at'] = $schemaMeta['schema_updated_at'];

        if ($definition->isResource()) {
            $actions = [];

            foreach ($definition->customActions() as $actionName => $actionConfig) {
                $actionHidden = (bool) ($actionConfig['hidden'] ?? false);
                if ($onlyVisible && $actionHidden) {
                    continue;
                }

                $actionNameStr = (string) $actionName;
                $permissionKey = $definition->customActionPermissionKey($actionNameStr);
                if ($filterByUserPermissions && !$this->userCan($user, $permissionKey)) {
                    continue;
                }

                $actionSchemaMeta = $this->resolveActionSchemaMetadata($definition, $actionNameStr);

                $actions[] = [
                    'name' => $actionNameStr,
                    'title' => $actionConfig['title'] ?? $definition->customActionPermissionLabel($actionNameStr),
                    'method' => $definition->customActionMethod($actionNameStr),
                    'link' => $definition->customActionRoutePath($actionNameStr),
                    'permission' => $permissionKey,
                    'icon' => $definition->customActionIcon($actionNameStr),
                    'order' => $actionConfig['order'] ?? 999,
                    'hidden' => $actionHidden,
                    'scope' => $definition->customActionScope($actionNameStr),
                    'confirm' => $definition->customActionConfirm($actionNameStr),
                    'schema' => $actionSchemaMeta['schema'],
                    'schema_updated_at' => $actionSchemaMeta['schema_updated_at'],
                    'presentation' => $definition->customActionPresentation($actionNameStr),
                ];
            }

            usort($actions, fn(array $a, array $b) => ($a['order'] <=> $b['order']));
            $item['actions'] = $actions;
        }

        return $item;
    }

    protected function filterDefinitions(
        array $definitions,
        $user
    ): array {
        $result = [];

        foreach ($definitions as $definition) {
            $children = $this->filterDefinitions(
                $definition->children,
                $user
            );

            if ($definition->isGroup()) {
                if (empty($children)) {
                    continue;
                }

                $result[] = new MenuDefinition(
                    module: $definition->module,
                    name: $definition->name,
                    title: $definition->title,
                    path: $definition->path,
                    type: $definition->type,
                    middleware: $definition->middleware,
                    model: $definition->model,
                    routes: $definition->routes,
                    permissions: $definition->permissions,
                    controllerClass: $definition->controllerClass,
                    resourceClass: $definition->resourceClass,
                    schemaName: $definition->schemaName,
                    children: $children,
                    config: $definition->config,
                );

                continue;
            }

            $permission = $this->viewPermission(
                $definition
            );

            if (
                $permission &&
                $this->userCan($user, $permission)
            ) {
                $result[] = $definition;
            }
        }

        return $result;
    }

    protected function userCan($user, string $permission): bool
    {
        if (!$user) {
            return false;
        }

        if (($user->role_id ?? null) === 'super-admin') {
            return true;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('super-admin')) {
            return true;
        }

        return method_exists($user, 'can') && $user->can($permission);
    }

    protected function viewPermission(
        MenuDefinition $definition
    ): ?string {
        return $definition->permissionKey()
            . '.view';
    }

    protected function buildCacheKey(
        ?string $moduleName,
        bool $filterByPermissions,
        bool $onlyVisible,
        $user = null
    ): string {
        $key = $this->cacheKey . '_formatted';

        if ($moduleName) {
            $key .= '_' . strtolower($moduleName);
        }

        if ($filterByPermissions) {
            $userId = $user?->id ?? ($this->authenticatedUser()?->id ?? 'guest');
            $key .= '_user_' . $userId;
        }

        if (!$onlyVisible) {
            $key .= '_all';
        }

        $stateHash = $this->getFilesStateHash($moduleName);
        if ($stateHash !== '') {
            $key .= '_' . $stateHash;
        }

        return $key;
    }

    public function clearCache($user = null): void
    {
        $user ??= $this->authenticatedUser();

        $allStateHash = $this->getFilesStateHash(null);
        $cacheKeys = [
            $this->cacheKey . '_formatted',
            $this->cacheKey . '_formatted_all',
        ];

        if ($allStateHash !== '') {
            $cacheKeys[] = $this->cacheKey . '_formatted_' . $allStateHash;
            $cacheKeys[] = $this->cacheKey . '_formatted_all_' . $allStateHash;
        }

        $modules = $this->repository->all();

        foreach ($modules as $module) {
            $rawName = $module->getName();
            $moduleName = strtolower($rawName);
            $moduleHash = $this->getFilesStateHash($rawName);

            $cacheKeys[] = $this->cacheKey . '_formatted_' . $moduleName;
            $cacheKeys[] = $this->cacheKey . '_formatted_' . $moduleName . '_all';

            if ($moduleHash !== '') {
                $cacheKeys[] = $this->cacheKey . '_formatted_' . $moduleName . '_' . $moduleHash;
                $cacheKeys[] = $this->cacheKey . '_formatted_' . $moduleName . '_all_' . $moduleHash;
            }
        }

        foreach ($cacheKeys as $key) {
            Cache::forget($key);
        }

        if ($user && isset($user->id)) {
            $this->clearUserMenuCache($user->id);
        }
    }

    public function clearUserMenuCache(array|int|string $userIds): void
    {
        $userIds = is_array($userIds) ? $userIds : [$userIds];

        if (empty($userIds)) {
            return;
        }

        $allStateHash = $this->getFilesStateHash(null);
        $modules = $this->repository->all();

        foreach ($userIds as $userId) {
            if ($userId === null || $userId === '') {
                continue;
            }

            $cacheKeys = [
                $this->cacheKey . '_formatted_user_' . $userId,
                $this->cacheKey . '_formatted_user_' . $userId . '_all',
            ];

            if ($allStateHash !== '') {
                $cacheKeys[] = $this->cacheKey . '_formatted_user_' . $userId . '_' . $allStateHash;
                $cacheKeys[] = $this->cacheKey . '_formatted_user_' . $userId . '_all_' . $allStateHash;
            }

            foreach ($modules as $module) {
                $rawName = $module->getName();
                $moduleName = strtolower($rawName);
                $moduleHash = $this->getFilesStateHash($rawName);

                $cacheKeys[] = $this->cacheKey . '_formatted_' . $moduleName . '_user_' . $userId;
                $cacheKeys[] = $this->cacheKey . '_formatted_' . $moduleName . '_user_' . $userId . '_all';

                if ($moduleHash !== '') {
                    $cacheKeys[] = $this->cacheKey . '_formatted_' . $moduleName . '_user_' . $userId . '_' . $moduleHash;
                    $cacheKeys[] = $this->cacheKey . '_formatted_' . $moduleName . '_user_' . $userId . '_all_' . $moduleHash;
                }
            }

            foreach ($cacheKeys as $key) {
                Cache::forget($key);
            }
        }
    }

    protected function authenticatedUser()
    {
        try {
            return JWTAuth::parseToken()
                ->authenticate();
        } catch (\Throwable) {
            return null;
        }
    }

    public function allModules(): array
    {
        $modules = $this->repository->all();

        $names = [];

        foreach ($modules as $module) {
            $names[] = $module->getName();
        }

        return $names;
    }

    /**
     * Resolve and load a module JSON schema file using a menu link (e.g. "core/access/users").
     * When $id is provided, fetches the record and populates the schema model with its data.
     */
    public function getSchemaByLink(
        string $link,
        int|string|null $id = null
    ): array {
        $normalized = $this->normalizeLink($link);

        if ($normalized === '') {
            throw new InvalidArgumentException('Menu link is required to resolve schema.');
        }

        $target = $this->findTargetByLink(
            $this->getDefinitions(),
            $normalized
        );

        $definition = $target['definition'] ?? null;
        $actionName = $target['action'] ?? null;
        $schemaPath = null;

        if ($definition !== null) {
            $module = $this->repository->find($definition->module);
            $modelName = $definition->modelClass();

            if ($module) {
                if ($actionName !== null) {
                    $schemaPath = $this->resolveActionSchemaFilePath($module, $definition, $actionName);
                } else {
                    $schemaName = $definition->schemaName();
                    $schemaPath = $module->getPath() . '/schema/' . $schemaName . '.json';
                }
            }
        } else {
            $segments = array_values(array_filter(explode('/', $normalized)));

            if (count($segments) < 2) {
                throw new InvalidArgumentException("Invalid menu link [{$link}]. Expected format like 'core/access/users'.");
            }

            $module = $this->repository->find($segments[0]);
            $lastSegment = (string) end($segments);
            $schemaName = Str::studly($lastSegment);
            $modelName = $schemaName;

            if ($module) {
                $baseSchemaDir = $module->getPath() . '/schema/';

                if (str_contains($lastSegment, '.') && is_file($baseSchemaDir . $lastSegment . '.json')) {
                    $schemaPath = $baseSchemaDir . $lastSegment . '.json';
                    $dotParts = explode('.', $lastSegment);
                    $modelName = Str::studly((string) $dotParts[0]);
                } elseif (count($segments) >= 3) {
                    $resourceSeg = Str::kebab((string) $segments[count($segments) - 2]);
                    $actionSeg = Str::kebab($lastSegment);
                    $candidateActionPath = $baseSchemaDir . $resourceSeg . '.' . $actionSeg . '.json';

                    if (is_file($candidateActionPath)) {
                        $schemaPath = $candidateActionPath;
                        $modelName = Str::studly($resourceSeg);
                    }
                }

                $schemaPath ??= $baseSchemaDir . $schemaName . '.json';
            }
        }

        if (!$module || $schemaPath === null) {
            throw new InvalidArgumentException("Module not found for menu link [{$link}].");
        }

        $schemaDef = SchemaDefinition::fromFile($schemaPath);
        $this->validateSchemaStructure($schemaDef, $schemaPath);
        $modelData = $schemaDef->modelDefaults();

        $id = $this->normalizeSchemaRecordId($id);

        if ($id !== null) {
            $usePackageModel = !$schemaDef->shouldGenerate('models')
                || ($definition !== null && !$definition->model);

            $modelClass = $this->resolveModelClass($module->getName(), $modelName, $usePackageModel);

            if (!$modelClass) {
                throw new InvalidArgumentException(
                    "Model class [{$modelName}] not found in module [{$module->getName()}] to load record [{$id}]."
                );
            }

            /** @var \Illuminate\Database\Eloquent\Model $modelInstance */
            $modelInstance = new $modelClass();
            $query = $modelClass::query();
            $relationNames = $schemaDef->relationNames();

            if ($relationNames !== []) {
                $query->with($relationNames);
            }

            if ($modelInstance->getKeyType() === 'int' && !ctype_digit((string) $id)) {
                if (in_array('name', $modelInstance->getFillable(), true)) {
                    $record = $query->where('name', (string) $id)->firstOrFail();
                } else {
                    throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())
                        ->setModel($modelClass, [$id]);
                }
            } else {
                $record = $query->findOrFail($id);
            }

            $schemaPropertyKeys = array_keys($schemaDef->properties());
            $recordData = $this->extractAndValidateRecordData(
                $record,
                $schemaDef,
                $schemaPath
            );

            $modelData = $this->populateModelFromRecord(
                $modelData,
                $recordData,
                $schemaPropertyKeys
            );
        }

        return [
            'schema' => $schemaDef->schema(),
            'model' => $modelData,
            'schema_updated_at' => $this->getFileTimestamp($schemaPath),
        ];
    }

    /**
     * Resolve schema name and last modification timestamp for a menu definition.
     *
     * @return array{schema: ?string, schema_updated_at: ?int}
     */
    protected function resolveSchemaMetadata(MenuDefinition $definition): array
    {
        $module = $this->repository->find($definition->module);
        if (!$module) {
            return [
                'schema' => $definition->schemaName,
                'schema_updated_at' => null,
            ];
        }

        $schemaName = $definition->schemaName();
        $schemaPath = $module->getPath() . '/schema/' . $schemaName . '.json';
        $timestamp = $this->getFileTimestamp($schemaPath);

        if ($timestamp !== null) {
            return [
                'schema' => $schemaName,
                'schema_updated_at' => $timestamp,
            ];
        }

        return [
            'schema' => $definition->schemaName,
            'schema_updated_at' => null,
        ];
    }

    /**
     * Resolve schema link and last modification timestamp for a custom action on a resource.
     *
     * When the action has a schema configured or present on disk, 'schema' returns the
     * action route link (e.g. "core/access/users/suspend") so the frontend can fetch it
     * via GET /schema?link=core/access/users/suspend; otherwise 'schema' is null.
     *
     * @return array{schema: ?string, schema_updated_at: ?int}
     */
    protected function resolveActionSchemaMetadata(
        MenuDefinition $definition,
        string $actionName
    ): array {
        $module = $this->repository->find($definition->module);
        $hasConfiguredSchema = $definition->customActionHasSchema($actionName);

        if (!$module) {
            return [
                'schema' => $hasConfiguredSchema ? $definition->customActionRoutePath($actionName) : null,
                'schema_updated_at' => null,
            ];
        }

        $schemaPath = $this->resolveActionSchemaFilePath($module, $definition, $actionName);
        $timestamp = $this->getFileTimestamp($schemaPath);

        if ($timestamp !== null || $hasConfiguredSchema) {
            return [
                'schema' => $definition->customActionRoutePath($actionName),
                'schema_updated_at' => $timestamp,
            ];
        }

        return [
            'schema' => null,
            'schema_updated_at' => null,
        ];
    }

    /**
     * Resolve the on-disk JSON file path for a resource's custom action schema.
     */
    protected function resolveActionSchemaFilePath(
        $module,
        MenuDefinition $definition,
        string $actionName
    ): string {
        $schemaDir = $module->getPath() . '/schema/';
        $primaryName = $definition->customActionSchemaName($actionName);
        $primaryPath = $schemaDir . $primaryName . '.json';

        if (is_file($primaryPath)) {
            return $primaryPath;
        }

        $fallbacks = [
            $definition->name . '.' . $actionName,
            Str::kebab($definition->name) . '.' . $actionName,
            $definition->schemaName() . '.' . $actionName,
            $definition->schemaName() . '.' . Str::kebab($actionName),
            $definition->schemaName() . '.' . Str::studly($actionName),
        ];

        foreach ($fallbacks as $candidate) {
            $candidatePath = $schemaDir . $candidate . '.json';
            if (is_file($candidatePath)) {
                return $candidatePath;
            }
        }

        return $primaryPath;
    }

    /**
     * Compute a short state hash from module config/menu.php and schema/*.json modification times
     * so cached menus automatically invalidate when menu or schema files are modified.
     */
    protected function getFilesStateHash(?string $moduleName = null): string
    {
        $modules = $moduleName
            ? [$this->repository->find($moduleName)]
            : $this->repository->all();

        $parts = [];

        foreach ($modules as $module) {
            if (!$module) {
                continue;
            }

            $basePath = $module->getPath();
            $menuPath = $basePath . '/config/menu.php';
            $menuMtime = $this->getFileTimestamp($menuPath);

            if ($menuMtime !== null) {
                $parts[] = $menuPath . ':' . $menuMtime;
            }

            $schemaDir = $basePath . '/schema';
            if (is_dir($schemaDir)) {
                $schemaFiles = glob($schemaDir . '/*.json') ?: [];
                sort($schemaFiles);

                foreach ($schemaFiles as $schemaFile) {
                    $schemaMtime = $this->getFileTimestamp($schemaFile);
                    if ($schemaMtime !== null) {
                        $parts[] = $schemaFile . ':' . $schemaMtime;
                    }
                }
            }
        }

        if (empty($parts)) {
            return '';
        }

        return substr(md5(implode('|', $parts)), 0, 12);
    }

    protected function getFileTimestamp(string $path): ?int
    {
        clearstatcache(true, $path);

        if (!is_file($path)) {
            return null;
        }

        $mtime = @filemtime($path);

        return $mtime !== false ? (int) $mtime : null;
    }

    protected function resolveModelClass(
        string $moduleName,
        string $modelName,
        bool $preferPackageModel = false
    ): ?string {
        if (class_exists($modelName)) {
            return $modelName;
        }

        $tenantModel = (string) config(
            'asasflow.tenancy.tenant_model',
            \Bitsnio\AsasFlow\Features\Tenancy\Models\Tenant::class
        );

        $coreMap = [
            'Roles' => \Bitsnio\AsasFlow\Foundation\Models\Role::class,
            'Role' => \Bitsnio\AsasFlow\Foundation\Models\Role::class,
            'Permissions' => \Bitsnio\AsasFlow\Foundation\Models\Permission::class,
            'Permission' => \Bitsnio\AsasFlow\Foundation\Models\Permission::class,
            'Tenants' => $tenantModel,
            'Tenant' => $tenantModel,
            'TenantDomains' => \Bitsnio\AsasFlow\Features\Tenancy\Models\TenantDomain::class,
            'TenantDomain' => \Bitsnio\AsasFlow\Features\Tenancy\Models\TenantDomain::class,
        ];

        if ($preferPackageModel && isset($coreMap[$modelName]) && class_exists($coreMap[$modelName])) {
            return $coreMap[$modelName];
        }

        $namespace = rtrim((string) config('asasflow.modules.namespace', 'Modules'), '\\');
        $fqcn = "{$namespace}\\{$moduleName}\\Models\\{$modelName}";

        if (class_exists($fqcn)) {
            return $fqcn;
        }

        return $coreMap[$modelName] ?? null;
    }

    /**
     * Validate that a schema file's 'schema.properties' and 'model' sections are in sync.
     */
    protected function validateSchemaStructure(
        SchemaDefinition $schemaDef,
        string $schemaPath
    ): void {
        $original = $schemaDef->originalDocument();

        // Only enforce 'model' parity when the file uses the AsasFlow { "schema": ..., "model": ... } wrapper
        if (!array_key_exists('schema', $original) && !array_key_exists('model', $original)) {
            return;
        }

        $schemaFile = basename($schemaPath);
        $propertyKeys = array_keys($schemaDef->properties());

        if ($propertyKeys === []) {
            return;
        }

        if (!array_key_exists('model', $original) || !is_array($original['model'])) {
            throw new InvalidArgumentException(
                "Invalid schema [{$schemaFile}]: 'model' section is missing or not an object."
            );
        }

        $modelKeys = array_keys($schemaDef->modelDefaults());
        $missingInModel = array_values(array_diff($propertyKeys, $modelKeys));
        $extraInModel = array_values(array_diff($modelKeys, $propertyKeys));

        $errors = [];

        if ($missingInModel !== []) {
            $errors[] = "properties [" . implode(', ', $missingInModel) . "] are missing from the 'model' section";
        }

        if ($extraInModel !== []) {
            $errors[] = "'model' contains keys [" . implode(', ', $extraInModel) . "] not defined in 'schema.properties'";
        }

        if ($errors !== []) {
            throw new InvalidArgumentException(
                "Schema mismatch in [{$schemaFile}]: " . implode('; ', $errors) . '.'
            );
        }
    }

    /**
     * Validate that all non-virtual schema properties exist on the target Eloquent model
     * (as attributes, fillable columns, or relations) and return the record data array.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $record
     * @return array<string, mixed>
     */
    protected function extractAndValidateRecordData(
        $record,
        SchemaDefinition $schemaDef,
        string $schemaPath
    ): array {
        $schemaFile = basename($schemaPath);
        $attributes = array_keys($record->getAttributes());
        $fillable = $record->getFillable();
        $knownColumns = array_values(array_unique(array_merge($attributes, $fillable)));

        $unknownKeys = [];

        foreach ($schemaDef->properties() as $key => $property) {
            $key = (string) $key;
            $propertyConfig = is_array($property) ? $property : [];

            if ($schemaDef->isVirtualProperty($propertyConfig)) {
                continue;
            }

            $isColumn = in_array($key, $knownColumns, true);
            $isRelation = method_exists($record, $key);

            if (!$isColumn && !$isRelation) {
                $unknownKeys[] = $key;
                continue;
            }

            if ($isRelation && !$isColumn && !$record->relationLoaded($key)) {
                try {
                    $rel = $record->{$key}();
                    if ($rel instanceof \Illuminate\Database\Eloquent\Relations\Relation) {
                        $record->load($key);
                    }
                } catch (\Throwable) {
                    // Not an Eloquent relation method
                }
            }
        }

        if ($unknownKeys !== []) {
            throw new InvalidArgumentException(
                "Schema mismatch in [{$schemaFile}]: property ["
                . implode(', ', $unknownKeys)
                . '] does not exist on model ['
                . $record::class
                . ']. Available model attributes: ['
                . implode(', ', $knownColumns)
                . '].'
            );
        }

        $data = $record->toArray();

        if ($record instanceof \Bitsnio\AsasFlow\Foundation\Models\Role && $record->relationLoaded('permissions')) {
            $data['permissions'] = $record->getFormattedPermissions(true);
        } elseif ($record instanceof \Spatie\Permission\Contracts\Role && $record->relationLoaded('permissions')) {
            $data['permissions'] = $record->permissions->map(fn ($permission): array => [
                'label' => (string) ($permission->description ?: $permission->name),
                'value' => (string) $permission->name,
            ])->values()->all();
        }

        return $data;
    }

    protected function populateModelFromRecord(
        array $modelTemplate,
        array $recordData,
        array $schemaPropertyKeys = []
    ): array {
        if (empty($modelTemplate) && !empty($schemaPropertyKeys)) {
            $populated = [];
            foreach ($schemaPropertyKeys as $key) {
                $populated[$key] = $recordData[$key] ?? null;
            }
            return $populated;
        }

        $filledModel = [];

        foreach ($modelTemplate as $key => $defaultValue) {
            if (is_array($defaultValue)) {
                if (empty($defaultValue) && isset($recordData[$key])) {
                    $filledModel[$key] = $recordData[$key];
                    continue;
                }

                $sourceData = array_key_exists($key, $recordData) && is_array($recordData[$key])
                    ? $recordData[$key]
                    : [];

                $filledModel[$key] = $this->populateModelFromRecord($defaultValue, $sourceData);
            } else {
                $filledModel[$key] = array_key_exists($key, $recordData)
                    ? $recordData[$key]
                    : $defaultValue;
            }
        }

        return $filledModel;
    }

    /**
     * Find a matching MenuDefinition (and optional custom action name) by menu/action link.
     *
     * @return ?array{definition: MenuDefinition, action: ?string}
     */
    protected function findTargetByLink(
        array $definitions,
        string $normalizedLink
    ): ?array {
        foreach ($definitions as $definition) {
            if (!$definition->isGroup() && $definition->routePath() === $normalizedLink) {
                return [
                    'definition' => $definition,
                    'action' => null,
                ];
            }

            if ($definition->isResource()) {
                foreach (array_keys($definition->customActions()) as $actionName) {
                    $actionNameStr = (string) $actionName;
                    $actionRoute = $definition->customActionRoutePath($actionNameStr);
                    $actionSchemaName = $definition->customActionSchemaName($actionNameStr);
                    $modulePrefixedSchema = strtolower($definition->module) . '/' . $actionSchemaName;
                    $dotRoute = $definition->routePath() . '.' . Str::kebab($actionNameStr);

                    if (
                        $normalizedLink === $actionRoute
                        || $normalizedLink === $actionSchemaName
                        || $normalizedLink === $modulePrefixedSchema
                        || $normalizedLink === $dotRoute
                    ) {
                        return [
                            'definition' => $definition,
                            'action' => $actionNameStr,
                        ];
                    }
                }
            }

            if (!empty($definition->children)) {
                $found = $this->findTargetByLink($definition->children, $normalizedLink);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    protected function findDefinitionByLink(
        array $definitions,
        string $normalizedLink
    ): ?MenuDefinition {
        $target = $this->findTargetByLink($definitions, $normalizedLink);

        return $target['definition'] ?? null;
    }

    protected function normalizeLink(string $link): string
    {
        $normalized = trim($link, '/');

        if (Str::startsWith($normalized, 'api/')) {
            $normalized = substr($normalized, 4);
        }

        return trim($normalized, '/');
    }

    /**
     * Normalize incoming schema record IDs so literal 'null', 'undefined', empty strings,
     * or unresolved '{{variable}}' placeholders are treated as null (Create mode).
     */
    protected function normalizeSchemaRecordId(int|string|null $id): int|string|null
    {
        if ($id === null) {
            return null;
        }

        if (is_int($id)) {
            return $id;
        }

        $trimmed = trim($id);

        if (
            $trimmed === ''
            || in_array(strtolower($trimmed), ['null', 'undefined', 'nan', 'false'], true)
            || preg_match('/^\{\{.*\}\}$/', $trimmed) === 1
        ) {
            return null;
        }

        return ctype_digit($trimmed) ? (int) $trimmed : $trimmed;
    }
}
