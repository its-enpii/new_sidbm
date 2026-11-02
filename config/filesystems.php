<?php

declare(strict_types=1);

return [
    'default' => env('FILESYSTEM_DISK', 'local'),

    // Portabilitas unggahan (logo, foto KTP, tanda tangan, dst.). Default
    // `public` (volume lokal) — perilaku lama tidak berubah. Operator dapat
    // memindahkan SEMUA unggahan ke object storage dengan UPLOADS_DISK=s3
    // atau UPLOADS_DISK=enstorage tanpa mengubah kode. URL publik di-resolve
    // lewat App\Support\UploadsDisk agar benar untuk disk lokal maupun S3/EnStorage.
    'uploads_disk' => env('UPLOADS_DISK', 'public'),

    'disks' => [
        // Alias disk unggahan. MENUNJUK ke disk yang dipilih `UPLOADS_DISK`
        // (default `public`): driver/root/bucket/endpoint dibaca dari env yang
        // sama dengan disk tujuan, bukan root/URL baru. `serve` selalu false
        // karena URL `/storage` sudah dilayani disk `public` (Laravel menolak
        // dua disk ter-serve dengan URL sama); URL unggahan di-resolve lewat
        // App\Support\UploadsDisk. `filesystems.uploads_disk` tetap sumber kebenaran.
        'uploads' => match ((string) env('UPLOADS_DISK', 'public')) {
            'enstorage' => [
                'driver' => 's3',
                'key' => env('ENSTORAGE_KEY', env('AWS_ACCESS_KEY_ID')),
                'secret' => env('ENSTORAGE_SECRET', env('AWS_SECRET_ACCESS_KEY')),
                'region' => env('ENSTORAGE_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
                'bucket' => env('ENSTORAGE_BUCKET', env('AWS_BUCKET', 'public')),
                'url' => env('ENSTORAGE_URL', env('AWS_URL')),
                'endpoint' => env('ENSTORAGE_ENDPOINT', env('AWS_ENDPOINT', 'https://enstorage.enpiistudio.com/api/v1/s3')),
                'use_path_style_endpoint' => env('ENSTORAGE_USE_PATH_STYLE_ENDPOINT', true),
                'visibility' => 'public',
                'http' => [
                    'headers' => [
                        'X-API-Key' => env('ENSTORAGE_KEY', env('AWS_ACCESS_KEY_ID')),
                    ],
                ],
                'serve' => false,
                'throw' => true,
                'report' => false,
            ],
            's3' => [
                'driver' => 's3',
                'key' => env('AWS_ACCESS_KEY_ID'),
                'secret' => env('AWS_SECRET_ACCESS_KEY'),
                'region' => env('AWS_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
                'bucket' => env('AWS_BUCKET'),
                'endpoint' => env('AWS_ENDPOINT'),
                'url' => env('AWS_URL'),
                'use_path_style_endpoint' => (bool) env('AWS_USE_PATH_STYLE_ENDPOINT', false),
                'visibility' => 'public',
                'serve' => false,
                'throw' => false,
                'report' => false,
            ],
            'local' => [
                'driver' => 'local',
                'root' => storage_path('app/private'),
                'serve' => false,
                'throw' => false,
                'report' => false,
            ],
            default => [
                'driver' => 'local',
                'root' => storage_path('app/public'),
                'url' => env('APP_URL', 'http://localhost').'/storage',
                'visibility' => 'public',
                'serve' => false,
                'throw' => false,
                'report' => false,
            ],
        },

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],
        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL', 'http://localhost').'/storage',
            'visibility' => 'public',
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        // Disk cloud OPSIONAL (ekosistem enstorage). Hanya terpakai bila
        // `UPLOADS_DISK=enstorage` dan env di bawah terisi; tidak ada nilai
        // rahasia di file ini.
        'enstorage' => [
            'driver' => 's3',
            'key' => env('ENSTORAGE_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('ENSTORAGE_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('ENSTORAGE_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
            'bucket' => env('ENSTORAGE_BUCKET', env('AWS_BUCKET', 'public')),
            'url' => env('ENSTORAGE_URL', env('AWS_URL')),
            'endpoint' => env('ENSTORAGE_ENDPOINT', env('AWS_ENDPOINT', 'https://enstorage.enpiistudio.com/api/v1/s3')),
            'use_path_style_endpoint' => env('ENSTORAGE_USE_PATH_STYLE_ENDPOINT', true),
            'http' => [
                'headers' => [
                    'X-API-Key' => env('ENSTORAGE_KEY', env('AWS_ACCESS_KEY_ID')),
                ],
            ],
            'serve' => false,
            'throw' => true,
        ],

        // Disk S3-compatible (AWS S3, MinIO, enstorage.enpiistudio.com, dsb.).
        // Default TIDAK memakai disk ini; aktifkan lewat UPLOADS_DISK=s3
        // atau rujuk eksplisit Storage::disk('s3'). Butuh paket
        // league/flysystem-aws-s3-v3 (composer require league/flysystem-aws-s3-v3
        // "^3.0" aws/aws-sdk-php "^3.0") bila disk benar-benar dipakai.
        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
            'bucket' => env('AWS_BUCKET'),
            'endpoint' => env('AWS_ENDPOINT'),
            'url' => env('AWS_URL'),
            'use_path_style_endpoint' => (bool) env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],
    ],
    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
];
