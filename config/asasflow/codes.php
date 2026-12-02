<?php

return [
    // Enable automatic code & document number generation across modules
    'enabled' => env('ASASFLOW_CODES_ENABLED', true),

    // Sequence counter table name
    'sequence_table' => 'asasflow_code_sequences',

    // Global defaults applied to module code rules in Modules/{Module}/config/config.php
    'defaults' => [
        'column' => 'code',
        'separator' => '-',
        'padding' => 4,
        'include_year' => false,
        'uppercase' => true,
        'allow_manual_override' => true,
    ],

    // Optional host-level overrides keyed by table name
    'tables' => [],
];
