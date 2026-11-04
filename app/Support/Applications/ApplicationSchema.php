<?php

declare(strict_types=1);

namespace App\Support\Applications;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Helper skema multi-aplikasi (versi app konsumen).
 *
 * Kontrol-plane (`applications`, `tenant_applications`) dan kolom
 * `application_id` pada tabel billing hidup di database platform produksi.
 * Beberapa lingkungan (mis. suite test yang hanya memuat subset migrasi) tidak
 * memiliki tabel/kolom tersebut, sehingga penulisan harus bersifat adaptif:
 * "pindahkan, jangan potong" — jangan sampai fitur lama gagal hanya karena
 * kolom per-aplikasi belum ada.
 *
 * Semua akses memakai QUERY BUILDER (bukan model `Application`/`TenantApplication`)
 * karena app konsumen tidak memuat model-model tersebut.
 * Semua pemeriksaan di-cache per request agar tidak menembak information_schema
 * berulang kali.
 */
final class ApplicationSchema
{
    /** Kategori aplikasi: produk SaaS yang dijual/disewa tenant. */
    public const TYPE_BUSINESS_APP = 'business_app';

    /** Kategori aplikasi: layanan platform internal (admin/holding/website). */
    public const TYPE_PLATFORM_SERVICE = 'platform_service';

    /**
     * Slug layanan platform internal. Dipakai sebagai fallback defensif bila
     * kolom `type` belum ada (subset skema lama).
     *
     * @var list<string>
     */
    public const PLATFORM_SERVICE_SLUGS = ['admin', 'holding', 'website'];

    /** @var array<string, bool> */
    private static array $tableColumnCache = [];

    private static ?bool $applicationsTableExists = null;

    /**
     * Apakah tabel `applications` tersedia di koneksi platform.
     */
    public static function hasApplicationsTable(): bool
    {
        if (self::$applicationsTableExists !== null) {
            return self::$applicationsTableExists;
        }

        try {
            self::$applicationsTableExists = Schema::connection(self::connection())->hasTable('applications');
        } catch (Throwable) {
            self::$applicationsTableExists = false;
        }

        return self::$applicationsTableExists;
    }

    /**
     * Apakah tabel $table punya kolom `application_id` yang WAJIB-DIISI
     * (NOT NULL) — dan kontrol-plane tersedia.
     *
     * PENTING: keberadaan kolom saja tidak cukup. Kolom `application_id` bisa
     * ada tetapi NULLABLE (skema lama / subset migrasi). Pada lingkungan
     * warisan itu penulis billing harus MENULIS TANPA `application_id`
     * ("pindahkan, jangan potong") dan `resolveApplicationId()` tidak boleh
     * dipanggil sama sekali. Karena itu hasilnya `true` HANYA bila kolomnya
     * NOT NULL.
     */
    public static function supportsApplicationId(string $table): bool
    {
        $key = $table;

        if (array_key_exists($key, self::$tableColumnCache)) {
            return self::$tableColumnCache[$key];
        }

        $supported = false;

        if (self::hasApplicationsTable()) {
            $schema = Schema::connection(self::connection());

            try {
                if (method_exists($schema, 'getColumns')) {
                    // Laravel 11/12: periksa NULL-ability secara eksplisit.
                    // Bila API kolom tak terduga, fallback ke perilaku lama
                    // (cukup keberadaan kolom) supaya tidak regresi.
                    $columns = $schema->getColumns($table);

                    if (is_array($columns)) {
                        $supported = self::columnIsRequired($columns, 'application_id');
                    } else {
                        $supported = $schema->hasColumn($table, 'application_id');
                    }
                } else {
                    // Laravel lama tanpa getColumns(): perilaku sebelumnya.
                    $supported = $schema->hasColumn($table, 'application_id');
                }
            } catch (Throwable) {
                $supported = false;
            }
        }

        return self::$tableColumnCache[$key] = $supported;
    }

    /**
     * Apakah daftar kolom (format `Schema::getColumns()`) memuat $column dan
     * kolom itu NOT NULL. Struktur tidak dikenal (mis. `nullable` absen)
     * dianggap "tidak wajib" → kembalikan false, memilih perilaku aman:
     * tulis tanpa `application_id` alih-alih memaksa `resolveApplicationId()`.
     *
     * @param  array<int, mixed>  $columns
     */
    private static function columnIsRequired(array $columns, string $column): bool
    {
        foreach ($columns as $definition) {
            if (! is_array($definition)) {
                continue;
            }

            $name = $definition['name'] ?? null;

            if (is_string($name) && strcasecmp($name, $column) === 0) {
                return ($definition['nullable'] ?? true) === false;
            }
        }

        return false;
    }

    /**
     * Apakah kolom `applications.type` tersedia (migrasi telah berjalan).
     */
    public static function hasApplicationTypeColumn(): bool
    {
        if (! self::hasApplicationsTable()) {
            return false;
        }

        $key = 'applications.type';

        if (array_key_exists($key, self::$tableColumnCache)) {
            return self::$tableColumnCache[$key];
        }

        try {
            $has = Schema::connection(self::connection())->hasColumn('applications', 'type');
        } catch (Throwable) {
            $has = false;
        }

        return self::$tableColumnCache[$key] = $has;
    }

    /**
     * Daftar aplikasi aktif yang merupakan PRODUK SAAS (`business_app`) —
     * untuk dropdown paket lisensi/invoice. Layanan platform internal (admin,
     * holding, website) tidak boleh ditawarkan sebagai produk berbayar.
     *
     * Fallback defensif: bila kolom `type` belum ada (subset skema lama),
     * kembalikan seluruh aplikasi aktif agar fitur lama tetap jalan.
     *
     * @return list<array{id: int, name: string, slug: string, type: string, base_url: string}>
     */
    public static function activeBusinessApplications(): array
    {
        if (! self::hasApplicationsTable()) {
            return [];
        }

        try {
            $query = DB::connection(self::connection())
                ->table('applications')
                ->where('is_active', true);

            if (self::hasApplicationTypeColumn()) {
                $query->where('type', self::TYPE_BUSINESS_APP);
            }

            $rows = $query->orderBy('name')->get(['id', 'name', 'slug', 'base_url']);
        } catch (Throwable) {
            return [];
        }

        $hasType = self::hasApplicationTypeColumn();

        return array_values(array_map(fn ($row): array => [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'slug' => (string) $row->slug,
            'type' => $hasType ? (string) ($row->type ?? self::TYPE_BUSINESS_APP) : self::TYPE_BUSINESS_APP,
            'base_url' => (string) ($row->base_url ?? ''),
        ], $rows->all()));
    }

    /**
     * Apakah `$applicationId` adalah layanan platform internal (slug
     * `admin`/`holding`/`website` atau kolom `type = platform_service`).
     * Defensif: false bila kontrol-plane tidak tersedia / baris tidak ada.
     */
    public static function isPlatformServiceApplicationId(?int $applicationId): bool
    {
        if ($applicationId === null || ! self::hasApplicationsTable()) {
            return false;
        }

        try {
            $row = DB::connection(self::connection())
                ->table('applications')
                ->where('id', $applicationId)
                ->first(['slug', 'type']);
        } catch (Throwable) {
            return false;
        }

        if ($row === null) {
            return false;
        }

        $slug = (string) $row->slug;

        if (in_array($slug, self::PLATFORM_SERVICE_SLUGS, true)) {
            return true;
        }

        return self::hasApplicationTypeColumn()
            && (string) ($row->type ?? '') === self::TYPE_PLATFORM_SERVICE;
    }

    /**
     * `applications.id` untuk slug $slug (aktif maupun tidak). Null bila
     * kontrol-plane absen atau slug tidak terdaftar.
     */
    public static function applicationIdForSlug(string $slug): ?int
    {
        if ($slug === '' || ! self::hasApplicationsTable()) {
            return null;
        }

        try {
            $id = DB::connection(self::connection())
                ->table('applications')
                ->where('slug', $slug)
                ->value('id');
        } catch (Throwable) {
            return null;
        }

        return $id !== null ? (int) $id : null;
    }

    /**
     * `applications.id` untuk deployment ini, dicocokkan lewat
     * `config('billing.application_slug')`. Null bila kontrol-plane absen atau
     * slug tidak terdaftar.
     */
    public static function representationIdForCurrentApp(): ?int
    {
        if (! self::hasApplicationsTable()) {
            return null;
        }

        $slug = config('billing.application_slug');
        if (! is_string($slug) || $slug === '') {
            return null;
        }

        try {
            $id = DB::connection(self::connection())
                ->table('applications')
                ->where('slug', $slug)
                ->value('id');
        } catch (Throwable) {
            return null;
        }

        return $id !== null ? (int) $id : null;
    }

    /**
     * Apakah tabel `tenant_applications` tersedia (punya kolom `tenant_id`).
     */
    public static function hasTenantApplicationsTable(): bool
    {
        // `Schema::hasTable()` (dengan cache) HARUS diperiksa lebih dulu:
        // memberi `hasApplicationsTable()` peluang mengisi cache-nya sendiri
        // sebelum `hasColumn()` memicu cache negatif pada tabel yang belum ada.
        if (! self::hasApplicationsTable()) {
            return false;
        }

        try {
            return Schema::connection(self::connection())
                ->hasColumn('tenant_applications', 'tenant_id');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * `applications.id` dari `tenant_applications` (pemetaan tenant ↔ aplikasi).
     * Utamakan baris aktif (`is_active` menurun), lalu `application_id` menaik.
     * Null bila tabel/kolom tidak tersedia atau tenant tanpa pemetaan.
     */
    public static function tenantApplicationId(int $tenantRowId): ?int
    {
        if (! self::hasTenantApplicationsTable() || ! self::supportsApplicationId('tenant_applications')) {
            return null;
        }

        try {
            $id = DB::connection(self::connection())
                ->table('tenant_applications')
                ->where('tenant_id', $tenantRowId)
                ->orderByDesc('is_active')
                ->orderBy('application_id')
                ->value('application_id');
        } catch (Throwable) {
            return null;
        }

        return $id !== null ? (int) $id : null;
    }

    public static function connection(): string
    {
        return (string) config('tenancy.platform_connection', 'platform');
    }

    /** Untuk pengujian: reset cache statis. */
    public static function flush(): void
    {
        self::$tableColumnCache = [];
        self::$applicationsTableExists = null;

    }
}
