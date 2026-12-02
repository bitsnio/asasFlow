<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Foundation\Services;

use Bitsnio\AsasFlow\Features\Tenancy\Services\TenantContext;
use Bitsnio\AsasFlow\Foundation\Contracts\ModuleRepositoryInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class CodeGeneratorService
{
    /**
     * In-memory fallback counters when the sequence table has not been migrated yet (e.g. unit tests).
     *
     * @var array<string, int>
     */
    protected static array $memoryCounters = [];

    /**
     * Apply automatic code generation (or normalize manual override) on an Eloquent model during `creating`.
     */
    public function applyToModel(Model $model): void
    {
        if (!config('asasflow.codes.enabled', true)) {
            return;
        }

        $rule = $this->resolveRuleForModel($model);
        if ($rule === null) {
            return;
        }

        $column = $rule['column'];
        $fillable = $model->getFillable();

        if ($fillable !== [] && !in_array($column, $fillable, true)) {
            return;
        }

        $currentValue = $model->getAttribute($column);
        $hasManualValue = $currentValue !== null && trim((string) $currentValue) !== '';

        $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');
        $tenantId = $model->getAttribute($tenantCol) ?? TenantContext::getTenantId() ?? 0;

        if ($hasManualValue && $rule['allow_manual_override']) {
            $normalized = trim((string) $currentValue);
            if ($rule['uppercase']) {
                $normalized = strtoupper($normalized);
            }

            $model->setAttribute($column, $normalized);
            $this->syncSequenceFloorFromCode($model->getTable(), $rule, $tenantId, $normalized, $model->getConnectionName());

            return;
        }

        $generated = $this->generateNextCode(
            table: $model->getTable(),
            rule: $rule,
            tenantId: $tenantId,
            connectionName: $model->getConnectionName(),
        );

        $model->setAttribute($column, $generated);
    }

    /**
     * Resolve the normalized code generation rule for an Eloquent model instance.
     *
     * @return ?array{column: string, prefix: string, separator: string, padding: int, include_year: bool, uppercase: bool, allow_manual_override: bool}
     */
    public function resolveRuleForModel(Model $model): ?array
    {
        $moduleName = $this->extractModuleNameFromClass($model::class);

        if (property_exists($model, 'codeGenerator')) {
            $ref = new \ReflectionProperty($model, 'codeGenerator');
            $ref->setAccessible(true);
            $propVal = $ref->getValue($model);

            if (is_array($propVal) || is_string($propVal)) {
                return $this->normalizeRule($model->getTable(), $propVal);
            }
        }

        return $this->resolveRuleForTable(
            table: $model->getTable(),
            moduleName: $moduleName,
            fillable: $model->getFillable(),
        );
    }

    /**
     * Resolve only explicitly configured table rules (from module config/config.php or asasflow.codes.tables).
     *
     * @return ?array{column: string, prefix: string, separator: string, padding: int, include_year: bool, uppercase: bool, allow_manual_override: bool}
     */
    public function resolveConfiguredRuleForTable(
        string $table,
        ?string $moduleName = null,
    ): ?array {
        if (!config('asasflow.codes.enabled', true)) {
            return null;
        }

        $hostRule = config("asasflow.codes.tables.{$table}");
        if (is_array($hostRule) || is_string($hostRule)) {
            return $this->normalizeRule($table, $hostRule);
        }

        $moduleRule = $this->findModuleTableRule($table, $moduleName);
        if ($moduleRule !== null) {
            return $this->normalizeRule($table, $moduleRule);
        }

        return null;
    }

    /**
     * Resolve the normalized code generation rule for a database table.
     *
     * Checks:
     * 1. Host override in config("asasflow.codes.tables.{$table}")
     * 2. Module config in config("{$moduleLower}.codes.{$table}") or Modules/{Module}/config/config.php
     * 3. Fallback auto-prefix if 'code' is in $fillable
     *
     * @param  array<int, string>  $fillable
     * @return ?array{column: string, prefix: string, separator: string, padding: int, include_year: bool, uppercase: bool, allow_manual_override: bool}
     */
    public function resolveRuleForTable(
        string $table,
        ?string $moduleName = null,
        array $fillable = [],
    ): ?array {
        if (!config('asasflow.codes.enabled', true)) {
            return null;
        }

        $configured = $this->resolveConfiguredRuleForTable($table, $moduleName);
        if ($configured !== null) {
            return $configured;
        }

        // 3. Automatic convention when the model has 'code' in $fillable
        $defaultColumn = (string) config('asasflow.codes.defaults.column', 'code');
        if (in_array($defaultColumn, $fillable, true)) {
            return $this->normalizeRule($table, [
                'column' => $defaultColumn,
                'prefix' => $this->derivePrefixFromTable($table),
            ]);
        }

        return null;
    }

    /**
     * Generate the next unique sequential code for a table and rule.
     *
     * @param  array{column: string, prefix: string, separator: string, padding: int, include_year: bool, uppercase: bool, allow_manual_override: bool}  $rule
     */
    public function generateNextCode(
        string $table,
        array $rule,
        int|string|null $tenantId = null,
        ?string $connectionName = null,
    ): string {
        $resolvedTenantId = is_numeric($tenantId) ? (int) $tenantId : 0;
        $period = $rule['include_year'] ? date('Y') : 'all';
        $scopeKey = "{$table}:{$rule['column']}";

        $nextNumber = $this->incrementSequence(
            table: $table,
            rule: $rule,
            tenantId: $resolvedTenantId,
            scopeKey: $scopeKey,
            period: $period,
            connectionName: $connectionName,
        );

        $code = $this->formatCode($rule, $nextNumber, $period);

        // Collision safety check against existing rows in the target table
        $maxAttempts = 20;
        $attempt = 0;

        while ($attempt < $maxAttempts && $this->codeExistsInTable($table, $rule['column'], $code, $resolvedTenantId, $connectionName)) {
            $nextNumber = $this->incrementSequence(
                table: $table,
                rule: $rule,
                tenantId: $resolvedTenantId,
                scopeKey: $scopeKey,
                period: $period,
                connectionName: $connectionName,
            );
            $code = $this->formatCode($rule, $nextNumber, $period);
            $attempt++;
        }

        return $code;
    }

    /**
     * Format a code string from rule, sequence number, and period.
     *
     * @param  array{column: string, prefix: string, separator: string, padding: int, include_year: bool, uppercase: bool, allow_manual_override: bool}  $rule
     */
    public function formatCode(array $rule, int $sequenceNumber, ?string $period = null): string
    {
        $period ??= ($rule['include_year'] ? date('Y') : 'all');
        $padded = str_pad((string) $sequenceNumber, max(1, $rule['padding']), '0', STR_PAD_LEFT);

        $segments = [$rule['prefix']];

        if ($rule['include_year']) {
            $segments[] = $period;
        }

        $segments[] = $padded;

        $formatted = implode($rule['separator'], array_filter($segments, fn ($s) => $s !== ''));

        return $rule['uppercase'] ? strtoupper($formatted) : $formatted;
    }

    /**
     * Reset in-memory sequence counters (useful for isolated unit tests).
     */
    public static function resetMemoryCounters(): void
    {
        self::$memoryCounters = [];
    }

    /**
     * Look up a table's code rule in module configurations.
     */
    protected function findModuleTableRule(string $table, ?string $moduleName = null): array|string|null
    {
        if ($moduleName !== null && $moduleName !== '') {
            $lower = strtolower($moduleName);
            $direct = config("{$lower}.codes.{$table}")
                ?? config("modules.{$lower}.codes.{$table}");

            if (is_array($direct) || is_string($direct)) {
                return $direct;
            }
        }

        if (app()->bound(ModuleRepositoryInterface::class)) {
            try {
                /** @var ModuleRepositoryInterface $repository */
                $repository = app(ModuleRepositoryInterface::class);

                foreach ($repository->all() as $module) {
                    $lower = strtolower($module->getName());
                    $rule = config("{$lower}.codes.{$table}")
                        ?? config("modules.{$lower}.codes.{$table}");

                    if (is_array($rule) || is_string($rule)) {
                        return $rule;
                    }

                    $configFile = $module->getPath() . '/config/config.php';
                    if (is_file($configFile)) {
                        $rawConfig = require $configFile;
                        if (is_array($rawConfig) && isset($rawConfig['codes'][$table])) {
                            return $rawConfig['codes'][$table];
                        }
                    }
                }
            } catch (Throwable) {
                // Ignore repository lookup errors in minimal environments
            }
        }

        // Scan loaded config repository for any module defining codes.{table}
        foreach ((array) config()->all() as $topKey => $topVal) {
            if ($topKey === 'asasflow' || !is_array($topVal)) {
                continue;
            }

            if (isset($topVal['codes'][$table]) && (is_array($topVal['codes'][$table]) || is_string($topVal['codes'][$table]))) {
                return $topVal['codes'][$table];
            }

            if ($topKey === 'modules') {
                foreach ($topVal as $modVal) {
                    if (is_array($modVal) && isset($modVal['codes'][$table])) {
                        return $modVal['codes'][$table];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Normalize a table rule array or prefix string with global defaults.
     *
     * @return ?array{column: string, prefix: string, separator: string, padding: int, include_year: bool, uppercase: bool, allow_manual_override: bool}
     */
    protected function normalizeRule(string $table, array|string $rawRule): ?array
    {
        if (is_string($rawRule)) {
            $rawRule = ['prefix' => $rawRule];
        }

        if (($rawRule['enabled'] ?? true) === false) {
            return null;
        }

        $defaults = (array) config('asasflow.codes.defaults', []);
        $column = trim((string) ($rawRule['column'] ?? $defaults['column'] ?? 'code'));

        if ($column === '') {
            return null;
        }

        $prefix = trim((string) ($rawRule['prefix'] ?? $this->derivePrefixFromTable($table)));

        return [
            'column' => $column,
            'prefix' => strtoupper($prefix),
            'separator' => (string) ($rawRule['separator'] ?? $defaults['separator'] ?? '-'),
            'padding' => max(1, (int) ($rawRule['padding'] ?? $defaults['padding'] ?? 4)),
            'include_year' => (bool) ($rawRule['include_year'] ?? $defaults['include_year'] ?? false),
            'uppercase' => (bool) ($rawRule['uppercase'] ?? $defaults['uppercase'] ?? true),
            'allow_manual_override' => (bool) ($rawRule['allow_manual_override'] ?? $defaults['allow_manual_override'] ?? true),
        ];
    }

    /**
     * Derive a clean 3-4 character uppercase prefix from a table name.
     * Example: "sites" => "SITE", "service_categories" => "SCAT", "customers" => "CUST"
     */
    public function derivePrefixFromTable(string $table): string
    {
        $singular = Str::singular($table);
        $words = array_values(array_filter(explode('_', $singular)));

        if (count($words) >= 2) {
            $firstInitial = substr($words[0], 0, 1);
            $secondPart = substr($words[1], 0, 3);

            return strtoupper($firstInitial . $secondPart);
        }

        return strtoupper(substr($singular, 0, 4));
    }

    protected function incrementSequence(
        string $table,
        array $rule,
        int $tenantId,
        string $scopeKey,
        string $period,
        ?string $connectionName = null,
    ): int {
        $sequenceTable = (string) config('asasflow.codes.sequence_table', 'asasflow_code_sequences');
        $connection = DB::connection($connectionName);

        if ($this->hasSequenceTable($connectionName, $sequenceTable)) {
            return (int) $connection->transaction(function () use (
                $connection,
                $sequenceTable,
                $table,
                $rule,
                $tenantId,
                $scopeKey,
                $period,
                $connectionName,
            ): int {
                $row = $connection->table($sequenceTable)
                    ->where('tenant_id', $tenantId)
                    ->where('scope_key', $scopeKey)
                    ->where('period', $period)
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    $initialFloor = $this->detectExistingMaxSequence($table, $rule, $tenantId, $period, $connectionName);
                    $next = $initialFloor + 1;

                    $connection->table($sequenceTable)->insert([
                        'tenant_id' => $tenantId,
                        'scope_key' => $scopeKey,
                        'prefix' => $rule['prefix'],
                        'period' => $period,
                        'last_number' => $next,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    return $next;
                }

                $next = ((int) $row->last_number) + 1;

                $connection->table($sequenceTable)
                    ->where('id', $row->id)
                    ->update([
                        'last_number' => $next,
                        'updated_at' => now(),
                    ]);

                return $next;
            });
        }

        // Fallback when asasflow_code_sequences table is not migrated yet (e.g. unit tests)
        $memKey = "{$tenantId}:{$scopeKey}:{$period}";

        if (!isset(self::$memoryCounters[$memKey])) {
            self::$memoryCounters[$memKey] = $this->detectExistingMaxSequence($table, $rule, $tenantId, $period, $connectionName);
        }

        self::$memoryCounters[$memKey]++;

        return self::$memoryCounters[$memKey];
    }

    protected function syncSequenceFloorFromCode(
        string $table,
        array $rule,
        int|string|null $tenantId,
        string $code,
        ?string $connectionName = null,
    ): void {
        if (!preg_match('/(\d+)$/', $code, $matches)) {
            return;
        }

        $extractedNumber = (int) $matches[1];
        if ($extractedNumber <= 0) {
            return;
        }

        $resolvedTenantId = is_numeric($tenantId) ? (int) $tenantId : 0;
        $period = $rule['include_year'] ? date('Y') : 'all';
        $scopeKey = "{$table}:{$rule['column']}";
        $sequenceTable = (string) config('asasflow.codes.sequence_table', 'asasflow_code_sequences');

        if ($this->hasSequenceTable($connectionName, $sequenceTable)) {
            $connection = DB::connection($connectionName);
            $row = $connection->table($sequenceTable)
                ->where('tenant_id', $resolvedTenantId)
                ->where('scope_key', $scopeKey)
                ->where('period', $period)
                ->first();

            if ($row === null) {
                $connection->table($sequenceTable)->insert([
                    'tenant_id' => $resolvedTenantId,
                    'scope_key' => $scopeKey,
                    'prefix' => $rule['prefix'],
                    'period' => $period,
                    'last_number' => $extractedNumber,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif ((int) $row->last_number < $extractedNumber) {
                $connection->table($sequenceTable)
                    ->where('id', $row->id)
                    ->update([
                        'last_number' => $extractedNumber,
                        'updated_at' => now(),
                    ]);
            }
        }

        $memKey = "{$resolvedTenantId}:{$scopeKey}:{$period}";
        self::$memoryCounters[$memKey] = max(self::$memoryCounters[$memKey] ?? 0, $extractedNumber);
    }

    protected function detectExistingMaxSequence(
        string $table,
        array $rule,
        int $tenantId,
        string $period,
        ?string $connectionName = null,
    ): int {
        try {
            $schema = Schema::connection($connectionName);
            if (!$schema->hasTable($table) || !$schema->hasColumn($table, $rule['column'])) {
                return 0;
            }

            $connection = DB::connection($connectionName);
            $query = $connection->table($table);
            $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');

            if ($tenantId > 0 && $schema->hasColumn($table, $tenantCol)) {
                $query->where($tenantCol, $tenantId);
            }

            $prefixPattern = $rule['include_year']
                ? $rule['prefix'] . $rule['separator'] . $period . $rule['separator']
                : $rule['prefix'] . $rule['separator'];

            $codes = $query->where($rule['column'], 'like', $prefixPattern . '%')
                ->pluck($rule['column']);

            $max = 0;

            foreach ($codes as $existingCode) {
                if (is_string($existingCode) && preg_match('/(\d+)$/', $existingCode, $matches)) {
                    $num = (int) $matches[1];
                    if ($num > $max) {
                        $max = $num;
                    }
                }
            }

            return $max;
        } catch (Throwable) {
            return 0;
        }
    }

    protected function codeExistsInTable(
        string $table,
        string $column,
        string $code,
        int $tenantId,
        ?string $connectionName = null,
    ): bool {
        try {
            $schema = Schema::connection($connectionName);
            if (!$schema->hasTable($table) || !$schema->hasColumn($table, $column)) {
                return false;
            }

            $query = DB::connection($connectionName)->table($table)->where($column, $code);
            $tenantCol = (string) config('asasflow.tenancy.tenant_column', 'tenant_id');

            if ($tenantId > 0 && $schema->hasColumn($table, $tenantCol)) {
                $query->where($tenantCol, $tenantId);
            }

            return $query->exists();
        } catch (Throwable) {
            return false;
        }
    }

    protected function hasSequenceTable(?string $connectionName, string $sequenceTable): bool
    {
        try {
            return Schema::connection($connectionName)->hasTable($sequenceTable);
        } catch (Throwable) {
            return false;
        }
    }

    protected function extractModuleNameFromClass(string $class): ?string
    {
        $modulesNamespace = trim((string) config('asasflow.modules.namespace', 'Modules'), '\\');
        $pattern = '/^' . preg_quote($modulesNamespace, '/') . '\\\\([^\\\\]+)\\\\/';

        if (preg_match($pattern, ltrim($class, '\\'), $matches)) {
            return $matches[1];
        }

        return null;
    }
}
