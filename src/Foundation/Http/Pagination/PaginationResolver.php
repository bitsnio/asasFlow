<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Foundation\Http\Pagination;

use Carbon\Carbon;
use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilderContract;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilderContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

class PaginationResolver
{
    public function paginate(
        EloquentBuilderContract|QueryBuilderContract|Relation $query,
        ?int $defaultPerPage = null,
        bool $allowUnpaginated = false,
        ?Request $request = null,
    ): LengthAwarePaginator|Collection {
        $request ??= $this->currentRequest();

        $this->applyQueryModifiers($query, $request);

        if ($this->shouldReturnUnpaginated($request, $allowUnpaginated)) {
            $maxUnpaginated = $this->maxUnpaginatedLimit();

            return $query->limit($maxUnpaginated)->get();
        }

        $perPage = $this->resolvePerPage($request, $defaultPerPage);
        $page = $this->resolvePage($request);

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Apply dynamic filters, global search, and sorting from the request to the query.
     */
    public function applyQueryModifiers(
        EloquentBuilderContract|QueryBuilderContract|Relation $query,
        ?Request $request = null,
    ): void {
        $request ??= $this->currentRequest();

        $this->applyFilters($query, $request);
        $this->applySearch($query, $request);
        $this->applySorting($query, $request);
    }

    /**
     * Apply structured filters from ?filters=[{"column":"is_active","operator":"boolean_equal","value":true}].
     * Also supports legacy format [{"is_active":true,"operator":"="}].
     */
    public function applyFilters(
        EloquentBuilderContract|QueryBuilderContract|Relation $query,
        Request $request,
    ): void {
        $rawFilters = $request->query('filters', $request->input('filters'));

        if ($rawFilters === null || $rawFilters === '') {
            return;
        }

        if (is_string($rawFilters)) {
            $decoded = json_decode($rawFilters, true);
            $filters = (json_last_error() === JSON_ERROR_NONE && is_array($decoded))
                ? $decoded
                : [];
        } elseif (is_array($rawFilters)) {
            $filters = $rawFilters;
        } else {
            return;
        }

        if ($filters === []) {
            return;
        }

        $model = $this->extractModel($query);

        foreach ($filters as $filter) {
            if (!is_array($filter) || empty($filter['operator'])) {
                continue;
            }

            $operator = strtolower(trim((string) $filter['operator']));
            [$column, $value] = $this->extractFilterColumnAndValue($filter);

            if ($column === null || $column === '') {
                continue;
            }

            if ($model !== null && !$this->isColumnAllowed($model, $column)) {
                continue;
            }

            if (str_contains($column, '.')) {
                $this->applyRelationshipFilter($query, $column, $operator, $value);
            } elseif (str_contains($column, '::') || str_contains($column, '->')) {
                $normalizedJsonCol = str_replace('->', '::', $column);
                $this->applyJsonFilter($query, $normalizedJsonCol, $operator, $value, $model);
            } else {
                $qualified = $this->qualifyColumn($model, $column);
                $this->applyColumnFilter($query, $qualified, $operator, $value, $model, $column);
            }
        }
    }

    /**
     * Apply global search from ?search=term across searchable model columns.
     */
    public function applySearch(
        EloquentBuilderContract|QueryBuilderContract|Relation $query,
        Request $request,
    ): void {
        $rawSearch = $request->query('search', $request->input('search'));

        if (!is_string($rawSearch) && !is_numeric($rawSearch)) {
            return;
        }

        $search = trim((string) $rawSearch);
        if ($search === '') {
            return;
        }

        $model = $this->extractModel($query);
        if ($model === null) {
            return;
        }

        $searchableColumns = $this->resolveSearchableColumns($model);
        if ($searchableColumns === []) {
            return;
        }

        $likeOp = $this->likeOperator($model);

        $query->where(function ($subQuery) use ($searchableColumns, $search, $likeOp, $model): void {
            foreach ($searchableColumns as $col) {
                $qualified = $this->qualifyColumn($model, $col);
                $subQuery->orWhere($qualified, $likeOp, "%{$search}%");
            }
        });
    }

    /**
     * Apply sorting from ?sort=name&direction=asc (or legacy ?sort_by=name&sort_order=asc).
     */
    public function applySorting(
        EloquentBuilderContract|QueryBuilderContract|Relation $query,
        Request $request,
    ): void {
        $rawSort = $request->query('sort', $request->query('sort_by'));

        if (!is_string($rawSort) || trim($rawSort) === '') {
            return;
        }

        $sortColumn = trim($rawSort);
        $rawDirection = $request->query('direction', $request->query('sort_order', 'asc'));
        $direction = is_string($rawDirection) && in_array(strtolower(trim($rawDirection)), ['asc', 'desc'], true)
            ? strtolower(trim($rawDirection))
            : 'asc';

        $model = $this->extractModel($query);

        if ($model !== null && !$this->isColumnAllowed($model, $sortColumn)) {
            return;
        }

        if (!str_contains($sortColumn, '.') && !str_contains($sortColumn, '::')) {
            $query->orderBy($this->qualifyColumn($model, $sortColumn), $direction);
        }
    }

    /**
     * Extract [column, value] supporting both {"column":"is_active","operator":"...","value":true}
     * and legacy {"is_active":true,"operator":"..."}.
     *
     * @return array{0: ?string, 1: mixed}
     */
    protected function extractFilterColumnAndValue(array $filter): array
    {
        if (isset($filter['column']) && is_string($filter['column'])) {
            return [trim($filter['column']), $filter['value'] ?? null];
        }

        if (isset($filter['field']) && is_string($filter['field'])) {
            return [trim($filter['field']), $filter['value'] ?? null];
        }

        foreach ($filter as $key => $val) {
            if ($key !== 'operator' && is_string($key)) {
                return [trim($key), $val];
            }
        }

        return [null, null];
    }

    protected function applyColumnFilter(
        mixed $query,
        string $qualifiedColumn,
        string $operator,
        mixed $value,
        ?Model $model = null,
        ?string $rawColumn = null,
    ): void {
        $likeOp = $this->likeOperator($model);
        $notLikeOp = $likeOp === 'ilike' ? 'not ilike' : 'not like';

        switch ($operator) {
            case 'boolean_equal':
            case 'boolean_not_equal':
                $boolVal = $this->parseBoolean($value);
                if ($boolVal !== null) {
                    $sqlOp = $operator === 'boolean_equal' ? '=' : '!=';
                    $query->where($qualifiedColumn, $sqlOp, $boolVal);
                }
                break;

            case '=':
            case 'equal':
            case 'equals':
                if ($value !== null && $value !== '') {
                    if ($this->isBooleanCast($model, $rawColumn) && ($boolVal = $this->parseBoolean($value)) !== null) {
                        $query->where($qualifiedColumn, '=', $boolVal);
                    } elseif ($this->isStrictDateString($value)) {
                        $query->whereDate($qualifiedColumn, '=', (string) $value);
                    } else {
                        $query->where($qualifiedColumn, '=', $value);
                    }
                }
                break;

            case '!=':
            case '<>':
            case 'not_equal':
            case 'not_equals':
                if ($value !== null && $value !== '') {
                    if ($this->isBooleanCast($model, $rawColumn) && ($boolVal = $this->parseBoolean($value)) !== null) {
                        $query->where($qualifiedColumn, '!=', $boolVal);
                    } elseif ($this->isStrictDateString($value)) {
                        $query->whereDate($qualifiedColumn, '!=', (string) $value);
                    } else {
                        $query->where($qualifiedColumn, '!=', $value);
                    }
                }
                break;

            case 'date_equal':
                if ($value !== null && $value !== '' && $this->isValidDate($value)) {
                    $query->whereDate($qualifiedColumn, '=', (string) $value);
                }
                break;

            case 'date_not_equal':
                if ($value !== null && $value !== '' && $this->isValidDate($value)) {
                    $query->whereDate($qualifiedColumn, '!=', (string) $value);
                }
                break;

            case '>':
            case 'gt':
                if ($value !== null && $value !== '') {
                    $query->where($qualifiedColumn, '>', $value);
                }
                break;

            case '<':
            case 'lt':
                if ($value !== null && $value !== '') {
                    $query->where($qualifiedColumn, '<', $value);
                }
                break;

            case '>=':
            case 'gte':
                if ($value !== null && $value !== '') {
                    $query->where($qualifiedColumn, '>=', $value);
                }
                break;

            case '<=':
            case 'lte':
                if ($value !== null && $value !== '') {
                    $query->where($qualifiedColumn, '<=', $value);
                }
                break;

            case 'contains':
            case 'like':
                if ($value !== null && $value !== '') {
                    $query->where($qualifiedColumn, $likeOp, '%' . $value . '%');
                }
                break;

            case 'not_contains':
            case 'not_like':
                if ($value !== null && $value !== '') {
                    $query->where($qualifiedColumn, $notLikeOp, '%' . $value . '%');
                }
                break;

            case 'starts_with':
                if ($value !== null && $value !== '') {
                    $query->where($qualifiedColumn, $likeOp, $value . '%');
                }
                break;

            case 'ends_with':
                if ($value !== null && $value !== '') {
                    $query->where($qualifiedColumn, $likeOp, '%' . $value);
                }
                break;

            case 'in':
                $list = is_array($value) ? $value : (is_string($value) && $value !== '' ? array_map('trim', explode(',', $value)) : []);
                $list = array_values(array_filter($list, fn ($item) => $item !== null && $item !== ''));
                if ($list !== []) {
                    $query->whereIn($qualifiedColumn, $list);
                }
                break;

            case 'not_in':
                $list = is_array($value) ? $value : (is_string($value) && $value !== '' ? array_map('trim', explode(',', $value)) : []);
                $list = array_values(array_filter($list, fn ($item) => $item !== null && $item !== ''));
                if ($list !== []) {
                    $query->whereNotIn($qualifiedColumn, $list);
                }
                break;

            case 'between':
                if (is_array($value) && count($value) === 2 && $value[0] !== null && $value[0] !== '' && $value[1] !== null && $value[1] !== '') {
                    [$v1, $v2] = array_values($value);
                    if (is_numeric($v1) && is_numeric($v2)) {
                        $query->whereBetween($qualifiedColumn, [$v1, $v2]);
                    } elseif ($this->isValidDate($v1) && $this->isValidDate($v2)) {
                        $d1 = Carbon::parse((string) $v1);
                        $d2 = Carbon::parse((string) $v2);
                        if ($d1->isSameDay($d2)) {
                            $query->whereDate($qualifiedColumn, '=', $d1->toDateString());
                        } else {
                            $query->whereBetween($qualifiedColumn, [$d1->startOfDay(), $d2->endOfDay()]);
                        }
                    } else {
                        $query->whereBetween($qualifiedColumn, [$v1, $v2]);
                    }
                }
                break;

            case 'null':
            case 'is_null':
                $query->whereNull($qualifiedColumn);
                break;

            case 'not_null':
            case 'is_not_null':
                $query->whereNotNull($qualifiedColumn);
                break;
        }
    }

    protected function applyRelationshipFilter(
        mixed $query,
        string $relationColumn,
        string $operator,
        mixed $value,
    ): void {
        [$relation, $column] = explode('.', $relationColumn, 2);

        $query->whereHas($relation, function ($relQuery) use ($column, $operator, $value): void {
            $relatedModel = $this->extractModel($relQuery);
            $qualified = $this->qualifyColumn($relatedModel, $column);
            $this->applyColumnFilter($relQuery, $qualified, $operator, $value, $relatedModel, $column);
        });
    }

    protected function applyJsonFilter(
        mixed $query,
        string $jsonColumn,
        string $operator,
        mixed $value,
        ?Model $model = null,
    ): void {
        $parts = explode('::', $jsonColumn);
        $column = array_shift($parts);

        if (!$column || $parts === []) {
            return;
        }

        $arrowColumn = $this->qualifyColumn($model, $column) . '->' . implode('->', $parts);
        $this->applyColumnFilter($query, $arrowColumn, $operator, $value, $model, $column);
    }

    protected function isColumnAllowed(Model $model, string $column): bool
    {
        if (str_contains($column, '::') || str_contains($column, '->')) {
            $normalized = str_replace('->', '::', $column);
            $baseCol = explode('::', $normalized)[0];

            return $this->isDirectColumnAllowed($model, $baseCol);
        }

        if (str_contains($column, '.')) {
            [$relation, $relCol] = explode('.', $column, 2);

            if (!method_exists($model, $relation)) {
                return false;
            }

            try {
                $relationInstance = $model->{$relation}();
                if ($relationInstance instanceof Relation) {
                    return $this->isColumnAllowed($relationInstance->getRelated(), $relCol);
                }
            } catch (Throwable) {
                return false;
            }

            return false;
        }

        return $this->isDirectColumnAllowed($model, $column);
    }

    protected function isDirectColumnAllowed(Model $model, string $column): bool
    {
        if (in_array($column, $model->getFillable(), true)) {
            return true;
        }

        if (in_array($column, ['created_at', 'updated_at', 'deleted_at'], true)) {
            return true;
        }

        return $column === $model->getKeyName();
    }

    /**
     * @return array<int, string>
     */
    protected function resolveSearchableColumns(Model $model): array
    {
        if (method_exists($model, 'getSearchableColumns')) {
            $custom = $model->getSearchableColumns();
            if (is_array($custom) && $custom !== []) {
                return array_values($custom);
            }
        }

        $excluded = [
            'password',
            'remember_token',
            (string) config('asasflow.tenancy.tenant_column', 'tenant_id'),
            (string) config('asasflow.tenancy.site_column', 'site_id'),
        ];

        $casts = $model->getCasts();
        $nonTextCastPrefixes = [
            'bool',
            'boolean',
            'int',
            'integer',
            'real',
            'float',
            'double',
            'decimal',
            'date',
            'datetime',
            'immutable_date',
            'immutable_datetime',
            'timestamp',
            'array',
            'json',
            'object',
            'collection',
        ];

        $searchable = [];

        foreach ($model->getFillable() as $col) {
            if (in_array($col, $excluded, true) || str_ends_with($col, '_id')) {
                continue;
            }

            $cast = strtolower((string) ($casts[$col] ?? ''));
            $isNonText = false;

            foreach ($nonTextCastPrefixes as $prefix) {
                if ($cast === $prefix || str_starts_with($cast, $prefix . ':')) {
                    $isNonText = true;
                    break;
                }
            }

            if (!$isNonText) {
                $searchable[] = $col;
            }
        }

        return $searchable;
    }

    protected function extractModel(mixed $query): ?Model
    {
        if (is_object($query) && method_exists($query, 'getModel')) {
            $model = $query->getModel();

            return $model instanceof Model ? $model : null;
        }

        return null;
    }

    protected function qualifyColumn(?Model $model, string $column): string
    {
        if ($model === null || str_contains($column, '.')) {
            return $column;
        }

        return $model->getTable() . '.' . $column;
    }

    protected function likeOperator(?Model $model): string
    {
        try {
            $driver = $model?->getConnection()->getDriverName()
                ?? config('database.connections.' . config('database.default') . '.driver');

            return $driver === 'pgsql' ? 'ilike' : 'like';
        } catch (Throwable) {
            return 'like';
        }
    }

    protected function parseBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    protected function isBooleanCast(?Model $model, ?string $column): bool
    {
        if ($model === null || $column === null) {
            return false;
        }

        $cast = strtolower((string) ($model->getCasts()[$column] ?? ''));

        return in_array($cast, ['bool', 'boolean'], true);
    }

    protected function isStrictDateString(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1;
    }

    protected function isValidDate(mixed $value): bool
    {
        if (!is_string($value) && !is_numeric($value)) {
            return false;
        }

        try {
            Carbon::parse((string) $value);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function resolvePerPage(?Request $request = null, ?int $defaultPerPage = null): int
    {
        $request ??= $this->currentRequest();
        $default = $this->normalizePositiveInt($defaultPerPage, $this->defaultPerPage());
        $max = $this->maxPerPage();

        $rawPerPage = $request->query('per_page');

        if ($rawPerPage === null || $rawPerPage === '') {
            return min($default, $max);
        }

        if (is_bool($rawPerPage) || is_array($rawPerPage)) {
            return min($default, $max);
        }

        $validated = filter_var($rawPerPage, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($validated === false) {
            return min($default, $max);
        }

        return min((int) $validated, $max);
    }

    public function resolvePage(?Request $request = null): int
    {
        $request ??= $this->currentRequest();
        $rawPage = $request->query('page');

        if ($rawPage === null || is_bool($rawPage) || is_array($rawPage)) {
            return 1;
        }

        $validated = filter_var($rawPage, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($validated === false) {
            return 1;
        }

        return (int) $validated;
    }

    public function shouldReturnUnpaginated(?Request $request = null, bool $allowUnpaginated = false): bool
    {
        $request ??= $this->currentRequest();
        $configAllowed = (bool) config(
            'asasflow.generators.controller.features.pagination.allow_unpaginated',
            false,
        );

        if (!$allowUnpaginated && !$configAllowed) {
            return false;
        }

        $paginateParam = $request->query('paginate');

        if ($paginateParam === null || is_array($paginateParam)) {
            return false;
        }

        return filter_var($paginateParam, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false;
    }

    public function extractMeta(LengthAwarePaginator|Paginator|Collection|array $items): array
    {
        if ($items instanceof LengthAwarePaginator) {
            return [
                'current_page' => $items->currentPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
                'last_page' => $items->lastPage(),
                'from' => $items->firstItem(),
                'to' => $items->lastItem(),
                'has_more_pages' => $items->hasMorePages(),
            ];
        }

        if ($items instanceof Paginator) {
            return [
                'current_page' => $items->currentPage(),
                'per_page' => $items->perPage(),
                'total' => null,
                'last_page' => null,
                'from' => $items->firstItem(),
                'to' => $items->lastItem(),
                'has_more_pages' => $items->hasMorePages(),
            ];
        }

        $count = $items instanceof Collection ? $items->count() : count($items);

        return [
            'current_page' => 1,
            'per_page' => $count,
            'total' => $count,
            'last_page' => 1,
            'from' => $count > 0 ? 1 : null,
            'to' => $count > 0 ? $count : null,
            'has_more_pages' => false,
        ];
    }

    protected function defaultPerPage(): int
    {
        return $this->normalizePositiveInt(
            config('asasflow.generators.controller.features.pagination.per_page', 15),
            15,
        );
    }

    protected function maxPerPage(): int
    {
        return $this->normalizePositiveInt(
            config('asasflow.generators.controller.features.pagination.max_per_page', 100),
            100,
        );
    }

    protected function maxUnpaginatedLimit(): int
    {
        return $this->normalizePositiveInt(
            config('asasflow.generators.controller.features.pagination.max_unpaginated', 500),
            500,
        );
    }

    protected function normalizePositiveInt(mixed $value, int $fallback): int
    {
        if ($value === null || is_bool($value) || is_array($value)) {
            return $fallback;
        }

        $validated = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        return $validated !== false ? (int) $validated : $fallback;
    }

    protected function currentRequest(): Request
    {
        return app()->bound('request') ? app('request') : Request::create('/');
    }
}
