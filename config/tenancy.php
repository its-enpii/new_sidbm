<?php

declare(strict_types=1);

return [
    'platform_connection' => 'platform',
    'tenant_connection' => 'tenant',

    'route_parameter' => env('TENANCY_ROUTE_PARAMETER', 'tenant'),
    'allow_header' => (bool) env('TENANCY_ALLOW_HEADER', false),
    'header' => env('TENANCY_HEADER', 'X-Tenant-Code'),
    'local_tenant' => env('TENANCY_LOCAL_TENANT', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Local Development Shard Code
    |--------------------------------------------------------------------------
    |
    | Satu-satunya sumber kode shard lokal untuk aplikasi ini, dipakai bootstrap
    | lokal dan diteruskan ke `tenancy:migrate-shards`/`tenancy:sync-registry`.
    | Kode berada di ruang nama aplikasi (`sidbm-local`) agar tidak menabrak
    | UNIQUE `uq_database_shards_endpoint` milik aplikasi lain.
    |
    */
    'local_shard_code' => env('TENANCY_LOCAL_SHARD_CODE', 'sidbm-local'),

    /*
    |--------------------------------------------------------------------------
    | Running Application Slug
    |--------------------------------------------------------------------------
    |
    | Names this deployment, matching `database_shards.owner_app`. When set, a
    | tenant may only be resolved here if its shard is owned by this app. Left
    | empty on the control-plane (admin) so it can manage every owner's tenants.
    |
    */
    // Default KOSONG: scoping shard per-aplikasi hanya aktif bila deployment
    // menyetel APP_SLUG sesuai `applications.slug` miliknya. Test suite tidak
    // menyetelnya, sehingga shard uji (`tenant_test.sqlite`, tanpa owner_app)
    // tetap dilayani; test kepemilikan menyetel slug secara eksplisit.
    'app_slug' => env('APP_SLUG', ''),

    /*
    |--------------------------------------------------------------------------
    | Example Credential Store
    |--------------------------------------------------------------------------
    |
    | Production should replace ConfigShardCredentialProvider with an adapter
    | to a secret manager or encrypted credential store. The JSON object is
    | keyed by database_shards.credential_reference.
    |
    */
    'shard_credentials' => json_decode(
        (string) env('TENANCY_SHARD_CREDENTIALS_JSON', '{}'),
        true,
        flags: JSON_THROW_ON_ERROR,
    ),

    'shard_migration_path' => 'database/migrations/shard',
    'platform_migration_path' => 'database/migrations/platform',
];
