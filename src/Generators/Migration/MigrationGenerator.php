<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Generators\Migration;

use Bitsnio\AsasFlow\Foundation\Contracts\SchemaArtifactGeneratorInterface;
use Bitsnio\AsasFlow\Foundation\Support\FileHandler;
use Bitsnio\AsasFlow\Foundation\Support\MenuDefinition;
use Bitsnio\AsasFlow\Foundation\Support\SchemaDefinition;
use Bitsnio\AsasFlow\Foundation\Support\StubRenderer;
use Bitsnio\AsasFlow\Foundation\Support\GeneratedBlock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class MigrationGenerator implements SchemaArtifactGeneratorInterface
{
    protected const IGNORED_COLUMNS = [
        'id',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    public function __construct(
        protected FileHandler $files,
        protected StubRenderer $stubs,
    ) {}

    public function key(): string
    {
        return 'migrations';
    }

    public function syncFromSchema(
        $module,
        MenuDefinition $definition,
        SchemaDefinition $schema,
        array $options = [],
    ): array {
        $migrationPath = $module->migrationsPath();
        $this->files->ensureDirectoryExists($migrationPath);

        $table = $definition->tableName();
        $force = (bool) ($options['force'] ?? false);
        $baseTimestamp = time();

        $parentColumns = $this->resolveAllColumns($table, $definition, $schema);
        $parentResult = $this->syncTableMigration(
            migrationPath: $migrationPath,
            table: $table,
            columns: $parentColumns,
            force: $force,
            timestamp: $baseTimestamp,
        );

        $relations = $schema->relations($table, $definition->modelClass());
        if ($relations === []) {
            return $parentResult;
        }

        $children = [];
        $offset = 1;

        foreach ($relations as $relation) {
            $childTable = $relation['table'];
            $childColumns = $this->resolveChildColumns(
                childTable: $childTable,
                definition: $definition,
                relation: $relation,
            );

            $children[] = $this->syncTableMigration(
                migrationPath: $migrationPath,
                table: $childTable,
                columns: $childColumns,
                force: $force,
                timestamp: $baseTimestamp + $offset,
            );
            $offset++;
        }

        $parentResult['children'] = $children;

        return $parentResult;
    }

    /**
     * Synchronize a single table's create or alter migration from resolved column metadata.
     *
     * @param  array<string, array<string, mixed>>  $columns
     * @return array{action: string, path: string}
     */
    protected function syncTableMigration(
        string $migrationPath,
        string $table,
        array $columns,
        bool $force,
        int $timestamp,
    ): array {
        $existingCreateFile = $this->findCreateMigration($migrationPath, $table);

        // 1. No create migration exists yet -> create a fresh create migration from stub
        if (!$existingCreateFile) {
            $path = rtrim($migrationPath, '/')
                . '/'
                . date('Y_m_d_His', $timestamp)
                . '_create_'
                . $table
                . '_table.php';

            $class = 'Create' . Str::studly($table) . 'Table';

            $this->files->writeFile(
                $path,
                $this->buildCreateContentFromColumns($class, $table, $columns),
                true,
            );

            return [
                'action' => 'created',
                'path' => $path,
            ];
        }

        // 2. When --force is passed on an existing create migration:
        //    - If @asasflow:columns markers exist, update ONLY the managed columns block
        //      so custom columns, unique constraints, and indexes outside the markers are preserved.
        //    - Otherwise regenerate the entire file from stub.
        if ($force) {
            $document = $this->files->read($existingCreateFile);

            if (GeneratedBlock::has($document, 'columns')) {
                $this->files->updateGeneratedBlock(
                    $existingCreateFile,
                    'columns',
                    $this->buildColumnsFromArray($columns),
                );

                return [
                    'action' => 'updated-generated-columns (forced)',
                    'path' => $existingCreateFile,
                ];
            }

            $class = 'Create' . Str::studly($table) . 'Table';

            $this->files->writeFile(
                $existingCreateFile,
                $this->buildCreateContentFromColumns($class, $table, $columns),
                true,
            );

            return [
                'action' => 'regenerated',
                'path' => $existingCreateFile,
            ];
        }

        // 3. If the create migration exists and has NOT been executed in the DB yet,
        //    update its @asasflow:columns block in-place.
        if (!$this->isMigrationExecuted($existingCreateFile, $table)) {
            $document = $this->files->read($existingCreateFile);

            if (!GeneratedBlock::has($document, 'columns')) {
                return [
                    'action' => 'skipped-no-marker',
                    'path' => $existingCreateFile,
                ];
            }

            $this->files->updateGeneratedBlock(
                $existingCreateFile,
                'columns',
                $this->buildColumnsFromArray($columns),
            );

            return [
                'action' => 'updated-generated-columns',
                'path' => $existingCreateFile,
            ];
        }

        // 4. The create migration HAS already been run!
        //    Check for new columns missing in the live DB table AND detect any removed/modified
        //    columns inside the create migration's @asasflow:columns block.
        $missingColumns = $this->findMissingColumnsForTable($table, $columns);
        $drift = $this->detectGeneratedBlockDrift($existingCreateFile, $columns);
        $driftSummary = $this->formatDriftSummary($drift);

        if (empty($missingColumns)) {
            if ($driftSummary !== null) {
                return [
                    'action' => "skipped (already executed; schema drift — {$driftSummary}. Re-run with --force to sync @asasflow:columns in-place for migrate:fresh)",
                    'path' => $existingCreateFile,
                ];
            }

            return [
                'action' => 'skipped (up-to-date)',
                'path' => $existingCreateFile,
            ];
        }

        // Reuse an un-run alter migration for this table if one is already pending,
        // otherwise create a new timestamped add_columns_to_{table}_table.php migration.
        $pendingAlterFile = $this->findPendingAlterMigration($migrationPath, $table);

        $alterPath = $pendingAlterFile ?? rtrim($migrationPath, '/')
            . '/'
            . date('Y_m_d_His', $timestamp)
            . '_add_columns_to_'
            . $table
            . '_table.php';

        $this->files->writeFile(
            $alterPath,
            $this->buildAlterContent($table, $missingColumns),
            true,
        );

        $addedNames = implode(', ', array_keys($missingColumns));
        $action = ($pendingAlterFile ? 'updated-alter-migration' : 'created-alter-migration')
            . " (added: {$addedNames})";

        if ($driftSummary !== null) {
            $action .= "; create migration drift — {$driftSummary} (re-run with --force to sync @asasflow:columns)";
        }

        return [
            'action' => $action,
            'path' => $alterPath,
        ];
    }

    /**
     * Builds the full column metadata list, prepending tenant_id and site_id
     * when single-database tenancy is configured.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function resolveAllColumns(
        string $table,
        MenuDefinition $definition,
        SchemaDefinition $schema,
    ): array {
        $columns = [];

        foreach ($this->tenancyColumns($table, $definition) as $name => $meta) {
            $columns[$name] = $meta;
        }

        foreach ($schema->migrationColumns() as $name => $column) {
            if (in_array($name, self::IGNORED_COLUMNS, true)) {
                continue;
            }

            // Do not overwrite tenancy columns if they were already prepended
            if (isset($columns[$name])) {
                continue;
            }

            $columns[$name] = $column;
        }

        $codeRule = app(\Bitsnio\AsasFlow\Foundation\Services\CodeGeneratorService::class)
            ->resolveConfiguredRuleForTable($table, $definition->module);

        if ($codeRule !== null && !isset($columns[$codeRule['column']])) {
            $columns[$codeRule['column']] = [
                'name' => $codeRule['column'],
                'type' => 'string',
                'nullable' => true,
                'default' => null,
                'enum' => null,
                'format' => null,
                'maxLength' => 100,
            ];
        }

        return $columns;
    }

    /**
     * Resolve columns for a child relation table (tenancy + parent foreign key + child schema columns).
     *
     * @param  array<string, mixed>  $relation
     * @return array<string, array<string, mixed>>
     */
    protected function resolveChildColumns(
        string $childTable,
        MenuDefinition $definition,
        array $relation,
    ): array {
        $columns = [];

        foreach ($this->tenancyColumns($childTable, $definition) as $name => $meta) {
            $columns[$name] = $meta;
        }

        $foreignKey = (string) $relation['foreign_key'];
        $columns[$foreignKey] = [
            'name' => $foreignKey,
            'type' => 'foreignId',
            'constrained' => (string) $relation['parent_table'],
            'on_delete' => 'cascade',
            'nullable' => false,
        ];

        /** @var SchemaDefinition $childSchema */
        $childSchema = $relation['schema'];

        foreach ($childSchema->migrationColumns() as $name => $column) {
            if (in_array($name, self::IGNORED_COLUMNS, true)) {
                continue;
            }

            if (isset($columns[$name])) {
                continue;
            }

            $columns[$name] = $column;
        }

        $codeRule = app(\Bitsnio\AsasFlow\Foundation\Services\CodeGeneratorService::class)
            ->resolveConfiguredRuleForTable($childTable, $definition->module);

        if ($codeRule !== null && !isset($columns[$codeRule['column']])) {
            $columns[$codeRule['column']] = [
                'name' => $codeRule['column'],
                'type' => 'string',
                'nullable' => true,
                'default' => null,
                'enum' => null,
                'format' => null,
                'maxLength' => 100,
            ];
        }

        return $columns;
    }

    /**
     * Determines if tenant_id and site_id should be injected for this table.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function tenancyColumns(string $table, MenuDefinition $definition): array
    {
        if (config('asasflow.tenancy.database_strategy', 'single') !== 'single') {
            return [];
        }

        // Allow per-menu override: `'tenancy' => false` in menu.php
        if (($definition->config['tenancy'] ?? true) === false) {
            return [];
        }

        $exemptTables = config('asasflow.tenancy.exempt_tables', [
            'tenants',
            'tenant_domains',
            'migrations',
        ]);

        if (in_array($table, $exemptTables, true)) {
            return [];
        }

        $columns = [];
        $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');

        $columns[$tenantCol] = [
            'name' => $tenantCol,
            'type' => 'foreignId',
            'nullable' => false,
            'index' => true,
        ];

        $siteEnabled = (bool) config('asasflow.tenancy.site_enabled', true);
        $siteExemptTables = config('asasflow.tenancy.site_exempt_tables', ['sites']);

        if (
            $siteEnabled
            && !in_array($table, $siteExemptTables, true)
            && ($definition->config['site'] ?? true) !== false
        ) {
            $siteCol = (string) config('asasflow.tenancy.site_column', 'site_id');

            $columns[$siteCol] = [
                'name' => $siteCol,
                'type' => 'foreignId',
                'nullable' => (bool) config('asasflow.tenancy.site_nullable', true),
                'index' => true,
            ];
        }

        return $columns;
    }

    /**
     * Checks whether a migration file has already been executed in the database.
     */
    protected function isMigrationExecuted(string $filePath, string $table): bool
    {
        $migrationName = pathinfo($filePath, PATHINFO_FILENAME);

        try {
            $migrationsTable = config('database.migrations', 'migrations');
            if (is_array($migrationsTable)) {
                $migrationsTable = $migrationsTable['table'] ?? 'migrations';
            }

            // If Laravel's migration history exists, trust the recorded
            // status of this specific migration.
            if (Schema::hasTable($migrationsTable)) {
                return DB::table($migrationsTable)
                    ->where('migration', $migrationName)
                    ->exists();
            }

            // Fallback only when migration history is unavailable.
            return Schema::hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Compares expected schema columns against live database columns (and already-executed alter migrations).
     *
     * @return array<string, array<string, mixed>>
     */
    protected function findMissingDatabaseColumns(
        string $table,
        MenuDefinition $definition,
        SchemaDefinition $schema,
    ): array {
        $allColumns = $this->resolveAllColumns($table, $definition, $schema);

        return $this->findMissingColumnsForTable($table, $allColumns);
    }

    /**
     * @param  array<string, array<string, mixed>>  $allColumns
     * @return array<string, array<string, mixed>>
     */
    protected function findMissingColumnsForTable(string $table, array $allColumns): array
    {
        try {
            if (!Schema::hasTable($table)) {
                return [];
            }

            $existingColumns = array_map(
                'strtolower',
                Schema::getColumnListing($table),
            );
        } catch (Throwable) {
            return [];
        }

        $missing = [];

        foreach ($allColumns as $name => $columnMeta) {
            if (!in_array(strtolower($name), $existingColumns, true)) {
                $missing[$name] = $columnMeta;
            }
        }

        return $missing;
    }

    protected function findCreateMigration(string $directory, string $table): ?string
    {
        if (!$this->files->exists($directory)) {
            return null;
        }

        $matches = glob($directory . '/*_create_' . $table . '_table.php');

        return !empty($matches) ? $matches[0] : null;
    }

    /**
     * Finds any *_add_columns_to_{table}_table.php migration that has NOT been run yet.
     */
    protected function findPendingAlterMigration(string $directory, string $table): ?string
    {
        if (!$this->files->exists($directory)) {
            return null;
        }

        $matches = glob($directory . '/*_add_columns_to_' . $table . '_table.php') ?: [];

        foreach (array_reverse($matches) as $file) {
            if (!$this->isAlterMigrationRecorded($file)) {
                return $file;
            }
        }

        return null;
    }

    protected function isAlterMigrationRecorded(string $filePath): bool
    {
        $migrationName = pathinfo($filePath, PATHINFO_FILENAME);

        try {
            $migrationsTable = config('database.migrations', 'migrations');
            if (is_array($migrationsTable)) {
                $migrationsTable = $migrationsTable['table'] ?? 'migrations';
            }

            if (!Schema::hasTable($migrationsTable)) {
                return false;
            }

            return DB::table($migrationsTable)
                ->where('migration', $migrationName)
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    protected function buildCreateContent(
        string $class,
        string $table,
        MenuDefinition $definition,
        SchemaDefinition $schema,
    ): string {
        return $this->buildCreateContentFromColumns(
            $class,
            $table,
            $this->resolveAllColumns($table, $definition, $schema),
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $columns
     */
    protected function buildCreateContentFromColumns(
        string $class,
        string $table,
        array $columns,
    ): string {
        return $this->stubs->renderFile(
            'create-migration.stub',
            [
                'class' => $class,
                'table' => $table,
                'columns' => $this->buildColumnsFromArray($columns),
            ],
        );
    }

    protected function buildColumns(
        string $table,
        MenuDefinition $definition,
        SchemaDefinition $schema,
    ): string {
        return $this->buildColumnsFromArray(
            $this->resolveAllColumns($table, $definition, $schema)
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $columns
     */
    protected function buildColumnsFromArray(array $columns): string
    {
        $lines = [];

        foreach ($columns as $column) {
            $line = $this->column($column);

            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode(
            PHP_EOL,
            array_map(
                static fn(string $line): string => '            ' . $line,
                $lines,
            ),
        );
    }

    /**
     * Detects columns inside the create migration's `@asasflow:columns` block
     * that were removed or modified in the current schema definition.
     *
     * @param  array<string, array<string, mixed>>  $expectedColumns
     * @return array{removed: array<int, string>, modified: array<int, string>}
     */
    protected function detectGeneratedBlockDrift(string $createFilePath, array $expectedColumns): array
    {
        $document = $this->files->read($createFilePath);
        $currentColumns = $this->extractGeneratedColumnDefinitions($document);

        if ($currentColumns === []) {
            return ['removed' => [], 'modified' => []];
        }

        $expectedByLower = [];

        foreach ($expectedColumns as $name => $columnMeta) {
            $rendered = trim($this->column($columnMeta));
            if ($rendered === '') {
                continue;
            }

            $expectedByLower[strtolower((string) $name)] = [
                'name' => (string) $name,
                'line' => $rendered,
            ];
        }

        $removed = [];
        $modified = [];

        foreach ($currentColumns as $lowerName => $existing) {
            if (!isset($expectedByLower[$lowerName])) {
                $removed[] = $existing['name'];

                continue;
            }

            if ($existing['line'] !== $expectedByLower[$lowerName]['line']) {
                $modified[] = $existing['name'];
            }
        }

        return [
            'removed' => $removed,
            'modified' => $modified,
        ];
    }

    /**
     * Extracts column names and Blueprint lines from inside `// @asasflow:columns:start..end`.
     *
     * @return array<string, array{name: string, line: string}>
     */
    protected function extractGeneratedColumnDefinitions(string $document): array
    {
        $block = GeneratedBlock::extract($document, 'columns');

        if ($block === null || trim($block) === '') {
            return [];
        }

        $definitions = [];

        foreach (preg_split('/\r?\n/', $block) ?: [] as $rawLine) {
            $trimmed = trim($rawLine);

            if ($trimmed === '' || str_starts_with($trimmed, '//')) {
                continue;
            }

            if (preg_match('/^\$table->[a-zA-Z_][a-zA-Z0-9_]*\(\s*[\'"]([^\'"]+)[\'"]/', $trimmed, $matches) === 1) {
                $colName = $matches[1];
                $definitions[strtolower($colName)] = [
                    'name' => $colName,
                    'line' => $trimmed,
                ];
            }
        }

        return $definitions;
    }

    /**
     * Formats drift metadata into a concise human-readable summary, or null when in sync.
     *
     * @param  array{removed: array<int, string>, modified: array<int, string>}  $drift
     */
    protected function formatDriftSummary(array $drift): ?string
    {
        $parts = [];

        if (!empty($drift['removed'])) {
            $parts[] = 'removed: ' . implode(', ', $drift['removed']);
        }

        if (!empty($drift['modified'])) {
            $parts[] = 'modified: ' . implode(', ', $drift['modified']);
        }

        return $parts === [] ? null : implode('; ', $parts);
    }

    /**
     * Builds the content for an incremental `Schema::table` alter migration.
     *
     * Each column addition and rollback drop is guarded with `Schema::hasColumn`
     * so re-running `migrate:fresh` after syncing the create migration never fails
     * with duplicate-column or missing-column errors.
     *
     * @param  array<string, array<string, mixed>>  $missingColumns
     */
    protected function buildAlterContent(string $table, array $missingColumns): string
    {
        $quotedTable = var_export($table, true);
        $upLines = [];
        $downLines = [];

        foreach ($missingColumns as $name => $column) {
            $line = $this->column($column);

            if ($line !== '') {
                $quotedCol = var_export($name, true);
                $upLines[] = "            if (!Schema::hasColumn({$quotedTable}, {$quotedCol})) {"
                    . PHP_EOL . '                ' . $line
                    . PHP_EOL . '            }';
                $downLines[] = "            if (Schema::hasColumn({$quotedTable}, {$quotedCol})) {"
                    . PHP_EOL . "                \$table->dropColumn({$quotedCol});"
                    . PHP_EOL . '            }';
            }
        }

        return $this->stubs->renderFile(
            'update-migration.stub',
            [
                'table' => $table,
                'up_columns' => implode(PHP_EOL, $upLines),
                'down_columns' => implode(PHP_EOL, $downLines),
            ],
        );
    }

    protected function column(array $column): string
    {
        $name = $column['name'];
        $type = $column['type'];

        if (in_array($name, self::IGNORED_COLUMNS, true)) {
            return '';
        }

        $quotedName = var_export($name, true);

        $line = match ($type) {
            'foreignId' => "\$table->foreignId({$quotedName})",
            'integer' => "\$table->integer({$quotedName})",
            'number' => "\$table->decimal({$quotedName}, 18, 4)",
            'boolean' => "\$table->boolean({$quotedName})",
            'array', 'object' => "\$table->{$this->jsonColumnMethod()}({$quotedName})",
            default => $this->stringColumn($quotedName, $column),
        };

        if ($column['nullable'] ?? false) {
            $line .= '->nullable()';
        }

        if (!empty($column['constrained'])) {
            $constrainedTable = var_export((string) $column['constrained'], true);
            $line .= "->constrained({$constrainedTable})";

            if (($column['on_delete'] ?? null) === 'cascade') {
                $line .= '->cascadeOnDelete()';
            }
        }

        if (array_key_exists('default', $column) && $column['default'] !== null) {
            $line .= '->default(' . var_export($column['default'], true) . ')';
        }

        if ($column['unique'] ?? false) {
            $line .= '->unique()';
        } elseif ($column['index'] ?? false) {
            $line .= '->index()';
        }

        return $line . ';';
    }

    protected function jsonColumnMethod(): string
    {
        try {
            $driver = DB::connection()->getDriverName();
        } catch (Throwable) {
            $driver = 'mysql';
        }

        return match ($driver) {
            'pgsql' => 'jsonb',
            default => 'json',
        };
    }

    protected function stringColumn(
        string $quotedName,
        array $column,
    ): string {
        return match ($column['format'] ?? null) {
            'date' => "\$table->date({$quotedName})",
            'date-time' => "\$table->dateTime({$quotedName})",
            'uuid' => "\$table->uuid({$quotedName})",
            default => "\$table->string({$quotedName}, " .
                (int) ($column['maxLength'] ?? 255) . ")",
        };
    }
}
