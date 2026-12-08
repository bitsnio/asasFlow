<?php

declare(strict_types=1);

namespace Bitsnio\AsasFlow\Features\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;

class UserScope extends Model
{
    protected $table = 'asasflow_user_scopes';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'scope_type',
        'scope_id',
        'is_primary',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'user_id' => 'integer',
        'scope_id' => 'integer',
        'is_primary' => 'boolean',
    ];
}
