<?php

return [
    // Disabled by default so an accidentally copied public/hot can never make
    // an offline/LAN panel load a stale or unreachable development bundle.
    'vite_hmr' => env('ANALYTICS_VITE_HMR', false),
    'settings_admin_emails' => array_values(array_filter(array_map(
        fn (string $email) => mb_strtolower(trim($email)),
        explode(',', env('ANALYTICS_SETTINGS_ADMIN_EMAILS', 'admin@example.com')),
    ))),
    'connection_drivers' => ['pgsql', 'clickhouse'],
    'displays' => ['number', 'bar', 'line', 'area', 'pie', 'doughnut', 'scatter', 'table', 'pivot', 'funnel', 'progress', 'gauge'],
    'operators' => ['eq', 'neq', 'in', 'not_in', 'contains', 'not_contains', 'starts_with', 'ends_with', 'between', 'not_between', 'gt', 'lt', 'gte', 'lte', 'is_null', 'not_null', 'is_empty', 'not_empty'],

    // Basenames apply in every user schema; schema.table restricts one schema.
    // Only existing ordinary/partitioned tables are granted SELECT.
    'reporting' => [
        'role' => env('ANALYTICS_REPORTING_ROLE', 'soar_reporting'),
        'password' => env('ANALYTICS_REPORTING_PASSWORD'),
        'excluded_tables' => [
            'users',
            // 'activity_log',
            // 'chat_history',
            'settings',
            'sessions',
            // 'roles',
            // 'has_permissions',
            // 'resource_guides',
            'cache',
        ],
    ],
    'cache_seconds' => 30,
    'preview_row_limit' => 2000,
    'preview_aggregate_limit' => 10000,
];
