<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Foundation\Models;

use Bitsnio\AsasFlow\Features\Tenancy\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Permission\Models\Role as SpatieRole;

class Role extends SpatieRole
{
    use SoftDeletes, BelongsToTenant;

    protected $attributes = [
        'guard_name' => 'api',
        'is_active' => true,
    ];

    protected $fillable = [
        'tenant_id',
        'name',
        'description',
        'guard_name',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Format the role's assigned permissions as either a flat array of permission names
     * or an array of ['label' => ..., 'value' => ...] objects for frontend dropdowns.
     *
     * @return array<int, string|array{label: string, value: string}>
     */
    public function getFormattedPermissions(bool $labelValueFormat = true): array
    {
        $this->loadMissing('permissions');

        if (!$labelValueFormat) {
            return $this->permissions->pluck('name')->values()->all();
        }

        return $this->permissions->map(fn ($permission): array => [
            'label' => (string) ($permission->description ?: $permission->name),
            'value' => (string) $permission->name,
        ])->values()->all();
    }
}
