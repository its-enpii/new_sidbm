<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lepaskan tabrakan data lama pada `tenant_registry` di shard.
 *
 * `tenancy:sync-registry` menyalin tenant platform ke shard dengan
 * `id = tenants.row_id` (docs/DATABASE_STRUCTURE.md §12). Pada shard lama
 * (mis. sidbm_shard_local) sudah ada baris "yatim" hasil impor massal lama
 * yang membuat sinkronisasi gagal karena indeks unik:
 *
 *   - id=3 memakai code='local' — sama dengan code tenant platform yang akan
 *     disalin (id=1);
 *   - baris lain memakai `district_code` '320101' yang bukan kode desa 6 digit
 *     dan menduplikasi baris sah lain di kolom ber-indeks unik yang sama.
 *
 * Migration ini TIDAK menghapus satu baris pun. Baris lama yang bertabrakan
 * hanya diberi penanda: `district_code` dilepas (NULL tidak melanggar indeks
 * unik) dan `code` yang bertabrakan diarsipkan menjadi `legacy-{id}`. Dengan
 * begitu data lama tetap utuh untuk investigasi, sementara sinkronisasi
 * platform→shard dapat berjalan.
 *
 * Idempoten: seluruh langkah dijaga oleh kondisi, jadi aman dijalankan ulang.
 */
return new class extends Migration
{
    private const TABLE = 'tenant_registry';

    /** Kode desa resmi adalah 6 digit; isian lain pada kolom ini dianggap sisa data lama. */
    private const DISTRICT_CODE_PATTERN = '/^[0-9]{6}$/';

    /** Prefix penanda baris registry lama yang tidak lagi memakai code platform. */
    private const LEGACY_CODE_PREFIX = 'legacy-';

    private function schema(): Builder
    {
        return Schema::connection((string) config('tenancy.tenant_connection', 'tenant'));
    }

    private function tenantConnection(): ConnectionInterface
    {
        return DB::connection((string) config('tenancy.tenant_connection', 'tenant'));
    }

    public function up(): void
    {
        $schema = $this->schema();

        if (! $schema->hasTable(self::TABLE)) {
            return;
        }

        $this->releaseDuplicateDistrictCodes($schema);
        $this->archiveConflictingCodes($schema);
    }

    public function down(): void
    {
        // Perbaikan data lama ini tidak dibalik: nilai aslinya tidak disimpan dan
        // mengembalikannya hanya akan menghidupkan lagi kegagalan sinkronisasi.
    }

    /**
     * Kosongkan `district_code` pada baris yang isinya (a) tidak berbentuk kode
     * desa 6 digit, atau (b) menduplikasi baris lain persis pada kolom yang
     * ber-indeks unik. NULL bebas dari indeks unik sehingga penyediaan tenant
     * (provisioning) berikutnya tidak lagi tersandung.
     */
    private function releaseDuplicateDistrictCodes(Builder $schema): void
    {
        if (! $schema->hasColumn(self::TABLE, 'district_code')) {
            return;
        }

        $connection = $this->tenantConnection();

        $duplicateCodes = $connection->table(self::TABLE)
            ->select('district_code')
            ->whereNotNull('district_code')
            ->groupBy('district_code')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('district_code');

        foreach ($duplicateCodes as $code) {
            $keepId = $connection->table(self::TABLE)
                ->where('district_code', $code)
                ->orderBy('id')
                ->value('id');

            $connection->table(self::TABLE)
                ->where('district_code', $code)
                ->where('id', '!=', (int) $keepId)
                ->update(['district_code' => null, 'updated_at' => now()]);
        }

        $districtCodes = $connection->table(self::TABLE)
            ->whereNotNull('district_code')
            ->pluck('district_code');

        foreach ($districtCodes as $code) {
            if (preg_match(self::DISTRICT_CODE_PATTERN, (string) $code) === 1) {
                continue;
            }

            $connection->table(self::TABLE)
                ->where('district_code', $code)
                ->update(['district_code' => null, 'updated_at' => now()]);
        }
    }

    /**
     * Arsipkan `code` baris lama yang akan bertabrakan dengan code tenant platform.
     * Sebuah baris diarsipkan hanya bila code-nya juga dipakai baris platform
     * (id = tenants.row_id). Baris yang sudah sesuai tidak disentuh.
     */
    private function archiveConflictingCodes(Builder $schema): void
    {
        if (! $schema->hasColumn(self::TABLE, 'code')) {
            return;
        }

        $platformTenants = DB::connection((string) config('tenancy.platform_connection', 'platform'))
            ->table('tenants')
            ->select(['row_id', 'code'])
            ->get();

        $platformIds = $platformTenants
            ->map(fn ($tenant): int => (int) $tenant->row_id)
            ->all();

        $connection = $this->tenantConnection();

        foreach ($platformTenants as $tenant) {
            $code = (string) $tenant->code;

            $legacyIds = $connection->table(self::TABLE)
                ->where('code', $code)
                ->when($platformIds !== [], fn ($query) => $query->whereNotIn('id', $platformIds))
                ->pluck('id');

            foreach ($legacyIds as $legacyId) {
                $connection->table(self::TABLE)
                    ->where('id', (int) $legacyId)
                    ->update([
                        'code' => self::LEGACY_CODE_PREFIX.$legacyId,
                        'updated_at' => now(),
                    ]);
            }
        }
    }
};
