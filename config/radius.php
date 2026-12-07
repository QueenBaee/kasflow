<?php

return [
    /*
    |--------------------------------------------------------------------------
    | FreeRADIUS Database Connection
    |--------------------------------------------------------------------------
    |
    | Separate database connection for FreeRADIUS tables (radcheck, radreply,
    | radusergroup, radgroupcheck, radgroupreply, radacct).
    |
    */
    'connection' => env('RADIUS_DB_CONNECTION', 'radius'),

    /*
    |--------------------------------------------------------------------------
    | Service & Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | - service_type: pppoe (selected for this integration)
    | - auth_attribute: Cleartext-Password (stored encrypted in kasflow DB)
    | - isolation_mode: 'reject' sets Auth-Type := Reject in radcheck
    |
    */
    'service_type' => env('RADIUS_SERVICE_TYPE', 'pppoe'),
    'auth_attribute' => env('RADIUS_AUTH_ATTRIBUTE', 'Cleartext-Password'),
    'isolation_mode' => env('RADIUS_ISOLATION_MODE', 'reject'),
    'suspended_group' => env('RADIUS_SUSPENDED_GROUP', 'suspended'),

    /*
    |--------------------------------------------------------------------------
    | Billing & Lifecycle Policy
    |--------------------------------------------------------------------------
    |
    | - grace_period_days: 0 days (langsung suspend setelah melewati jatuh tempo)
    | - retention_days: Assumption: 90 days before closed customer RADIUS rows
    |   can be purged via queue.
    | - default_interim_interval: Acct-Interim-Interval in seconds (default 300s)
    |
    */
    'grace_period_days' => (int) env('RADIUS_GRACE_PERIOD_DAYS', 0),
    'retention_days' => (int) env('RADIUS_RETENTION_DAYS', 90),
    'default_interim_interval' => (int) env('RADIUS_INTERIM_INTERVAL', 300),

    /*
    |--------------------------------------------------------------------------
    | Queue & Sync Settings
    |--------------------------------------------------------------------------
    */
    'queue' => env('RADIUS_SYNC_QUEUE', 'default'),
    'max_sync_attempts' => (int) env('RADIUS_MAX_SYNC_ATTEMPTS', 5),

    /*
    |--------------------------------------------------------------------------
    | MikroTik CoA / Disconnect-Request (RFC 5176)
    |--------------------------------------------------------------------------
    */
    'coa' => [
        'enabled' => (bool) env('RADIUS_COA_ENABLED', true),
        'host' => env('MIKROTIK_COA_HOST', '127.0.0.1'),
        'port' => (int) env('MIKROTIK_COA_PORT', 3799),
        'secret' => env('MIKROTIK_COA_SECRET', ''),
        'nas_ip' => env('MIKROTIK_NAS_IP', null),
        'timeout' => (int) env('MIKROTIK_COA_TIMEOUT', 5),
        'retries' => (int) env('MIKROTIK_COA_RETRIES', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | FreeRADIUS Table Names (Existing External Schema - Do Not Migrate)
    |--------------------------------------------------------------------------
    */
    'tables' => [
        'radcheck' => env('RADIUS_TABLE_RADCHECK', 'radcheck'),
        'radreply' => env('RADIUS_TABLE_RADREPLY', 'radreply'),
        'radusergroup' => env('RADIUS_TABLE_RADUSERGROUP', 'radusergroup'),
        'radgroupcheck' => env('RADIUS_TABLE_RADGROUPCHECK', 'radgroupcheck'),
        'radgroupreply' => env('RADIUS_TABLE_RADGROUPREPLY', 'radgroupreply'),
        'radacct' => env('RADIUS_TABLE_RADACCT', 'radacct'),
    ],

    /*
    |--------------------------------------------------------------------------
    | CONTOH PAKET ILUSTRATIF (BUKAN PAKET NYATA)
    |--------------------------------------------------------------------------
    |
    | Daftar ini HANYA contoh ilustrasi dari dokumen arsitektur dan dipakai
    | oleh InternetPackageSeeder sebagai template awal. Ubah atau ganti
    | dengan paket asli milik layanan sebelum produksi.
    |
    */
    'example_packages' => [
        [
            'name' => '[Contoh] Hemat 5 Mbps',
            'slug' => 'contoh-hemat-5m',
            'radius_group_name' => 'contoh-paket-5m',
            'rate_limit' => '5M/5M',
            'price' => 100000,
            'billing_cycle' => 'monthly',
            'billing_period_days' => 30,
            'acct_interim_interval' => 300,
            'is_example' => true,
        ],
        [
            'name' => '[Contoh] Standar 10 Mbps',
            'slug' => 'contoh-standar-10m',
            'radius_group_name' => 'contoh-paket-10m',
            'rate_limit' => '10M/10M',
            'price' => 150000,
            'billing_cycle' => 'monthly',
            'billing_period_days' => 30,
            'acct_interim_interval' => 300,
            'is_example' => true,
        ],
        [
            'name' => '[Contoh] Cepat 20 Mbps',
            'slug' => 'contoh-cepat-20m',
            'radius_group_name' => 'contoh-paket-20m',
            'rate_limit' => '20M/20M',
            'price' => 250000,
            'billing_cycle' => 'monthly',
            'billing_period_days' => 30,
            'acct_interim_interval' => 300,
            'is_example' => true,
        ],
    ],
];
