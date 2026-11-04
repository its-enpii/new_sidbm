<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Kategori aplikasi pada control-plane `applications`.
 *
 *   - `business_app`     — Produk SaaS yang dijual/disewa tenant. Memiliki
 *                          paket langganan (`plans`), menghasilkan omset di
 *                          monitor pendapatan, dan lisensinya menentukan akses.
 *   - `platform_service` — Layanan platform internal (`admin`, `holding`,
 *                          `website`). TIDAK PERNAH dijual sebagai paket
 *                          lisensi/invoice, TIDAK muncul di monitor pendapatan,
 *                          dan entitlement-nya OTOMATIS (fasilitas tambahan).
 *
 * Kolom `type` diguard `hasColumn()`/`hasTable()` sehingga migrasi IDEMPOTEN
 * dan aman dijalankan berulang kali (termasuk di DB yang sudah punya kolomnya).
 */
return new class extends Migration
{
    /** Slug yang diklasifikasikan sebagai layanan platform internal. */
    private const PLATFORM_SERVICE_SLUGS = ['admin', 'holding', 'website'];

    private function schema(): Builder
    {
        return Schema::connection((string) config('tenancy.platform_connection', 'platform'));
    }

    public function up(): void
    {
        $schema = $this->schema();

        if (! $schema->hasTable('applications')) {
            return;
        }

        if (! $schema->hasColumn('applications', 'type')) {
            $schema->table('applications', function (Blueprint $table): void {
                $table->string('type', 32)->default('business_app')->after('slug');
            });
        }

        // Backfill: layanan platform internal → `platform_service`.
        // Sisanya (aplikasi baru & baris default) tetap `business_app`.
        $schema->getConnection()
            ->table('applications')
            ->whereIn('slug', self::PLATFORM_SERVICE_SLUGS)
            ->update(['type' => 'platform_service']);
    }

    public function down(): void
    {
        $schema = $this->schema();

        if ($schema->hasTable('applications') && $schema->hasColumn('applications', 'type')) {
            $schema->table('applications', function (Blueprint $table): void {
                $table->dropColumn('type');
            });
        }
    }
};
