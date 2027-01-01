<?php

return [
    'enabled' => true,

    'runtime_mode' => env('HAVE_TRANSACTIONS_RUNTIME_MODE', 'sync'),

    'metadata_cache_enabled' => (bool) env('HAVE_TRANSACTIONS_METADATA_CACHE_ENABLED', true),

    'metadata_cache_ttl_seconds' => (int) env('HAVE_TRANSACTIONS_METADATA_CACHE_TTL_SECONDS', 600),

    'metadata_cache_prefix' => env('HAVE_TRANSACTIONS_METADATA_CACHE_PREFIX', 'have_transactions'),

    'runtime_debug_log' => (bool) env('HAVE_TRANSACTIONS_RUNTIME_DEBUG_LOG', false),

    'async_replay_enabled' => (bool) env('HAVE_TRANSACTIONS_ASYNC_REPLAY_ENABLED', false),

    'enforce_delete_guard' => true,

    'tracked_tables' => [
        'accounts',
        'approval_instance_steps',
        'approval_schemes',
        'attributes',
        'branches',
        'categories',
        'customers',
        'dashboards',
        'files',
        'formating_series',
        'general_ledgers',
        'item_alternatives',
        'item_variants',
        'items',
        'payment_methods',
        'payment_schedules',
        'payment_term_templates',
        'payment_terms',
        'preferences',
        'print_templates',
        'roles',
        'stock_ledger_entries',
        'suppliers',
        'taxes',
        'units',
        'users',
        'warehouses',
        'number_cards',
        'charts',
    ],

    'excluded_source_tables' => [
        'commands',
        'logs',
        'taggables',
        'fileables',
        'model_connections',
    ],

    // Induk => tabel anak miliknya sendiri: baris ini bukan transaksi atas induknya (INV-5).
    'excluded_child_relations' => [
        'items'        => ['item_variants', 'item_units', 'item_attributes', 'item_default_taxes'],
        // Baris nilai dan barcode milik varian bukan pemakaian varian (INV-18).
        'item_variants' => ['item_variant_attributes', 'item_barcodes'],
        'roles'        => ['role_permissions'],
        'number_cards' => ['number_card_assignables'],
        'charts'       => ['chart_assignables'],
    ],

    // Rujukan nyata yang tabelnya tidak punya foreign key: tabel anak => [kolom => tabel induk].
    'extra_references' => [
        'user_role'       => ['role_id' => 'roles'],
        'branches'        => ['shipping_country_id' => 'countries', 'billing_country_id' => 'countries'],
        'payment_entries' => ['base_currency_code' => 'currencies'],
    ],

    'excluded_target_tables' => [
        'files',
        'users',
    ],

    'excluded_morph_relations' => [
        'loggable',
        'taggable',
        'fileable',
        'model',
        'reference',
        // Cabang alamat milik pelanggan/pemasok, bukan transaksi (V-24, T-CRUD-1).
        'branchable',
    ],

    'excluded_submitable_statuses' => [
        'canceled',
        'rejected',
    ],
];
