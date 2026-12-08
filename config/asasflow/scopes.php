<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Enable Entity Scoping
    |--------------------------------------------------------------------------
    |
    | When enabled, users assigned one or more rows in `asasflow_user_scopes`
    | are automatically restricted to those domain entity IDs across Eloquent
    | models, database dropdowns, create/update guards, and custom reports.
    |
    | Users with NO rows in `asasflow_user_scopes` are unscoped within their
    | tenant (roles & permissions continue to control menu/route access).
    |
    */
    'enabled' => env('ASASFLOW_ENTITY_SCOPES_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Global Entity Scope Definitions
    |--------------------------------------------------------------------------
    |
    | Modules may also register their own scopes in Modules/{Module}/config/config.php
    | under the 'entity_scopes' key. Entries defined here are merged with module
    | declarations (with central config taking precedence on key collision).
    |
    | Example:
    | 'customer' => [
    |     'label' => 'Customer',
    |     'column' => 'customer_id',
    |     'table' => 'customers',
    |     'label_column' => 'name',
    |     'model' => \Modules\Crm\Models\Customers::class,
    | ],
    |
    */
    'scopes' => [],

    /*
    |--------------------------------------------------------------------------
    | Tables Exempt From Entity Scoping
    |--------------------------------------------------------------------------
    |
    | System and tenancy tables that must never be filtered by entity scopes.
    |
    */
    'exempt_tables' => [
        'asasflow_tenants',
        'asasflow_tenant_domains',
        'asasflow_code_sequences',
        'asasflow_user_scopes',
        'asasflow_cache_entries',
        'tenants',
        'tenant_domains',
        'sites',
        'users',
        'roles',
        'permissions',
        'role_has_permissions',
        'model_has_roles',
        'model_has_permissions',
        'module_settings',
        'migrations',
    ],
];
