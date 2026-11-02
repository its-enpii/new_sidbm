<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Add `application_id` to `invoices` and `subscriptions`.
 *
 * BUG yang diperbaiki: `SubscriptionGateService` sudah memfilter tagihan dan
 * langganan per aplikasi (`where('application_id', $applicationId)`) supaya
 * langganan satu aplikasi tidak pernah memblokir tenant aplikasi lain. Namun
 * kolom `application_id` tidak pernah ada di skema platform
 * (lihat `docs/DATABASE_STRUCTURE.md` §16/§18 — "langganan per-aplikasi"),
 * sehingga setiap request yang melewati gate meledak dengan
 *
 *     SQLSTATE[42S22]: Unknown column 'application_id' in 'where clause'
 *
 * dan halaman tenant menjadi 500. Migrasi ini menambahkan kolom yang dimaksud
 * (nullable + index) sebagai SATU arah yang benar dan konsisten, selaras dengan
 * `applications` yang sudah dibuat di `2026_09_24_130000_create_applications_table`.
 *
 * IDEMPOTEN: setiap kolom dijaga `Schema::hasColumn()` sehingga aman dijalankan
 * di `company_platform` yang sebagian kolomnya sudah ada (tidak diubah/dihapus)
 * dan aman bila migrasi diulang. `application_id` mereferensikan `applications.id`
 * (PK = `id`, bukan `row_id`), sama seperti konvensi `*_application_id` lain.
 * Tidak dipasang FK/unique agar baris lama (application_id IS NULL) tetap sah.
 */
return new class extends Migration
{
    private function schema(): Builder
    {
        return Schema::connection((string) config('tenancy.platform_connection', 'platform'));
    }

    public function up(): void
    {
        $schema = $this->schema();

        if ($schema->hasTable('invoices') && ! $schema->hasColumn('invoices', 'application_id')) {
            $schema->table('invoices', function (Blueprint $table): void {
                $table->unsignedBigInteger('application_id')->nullable()->after('tenant_id')->index();
            });
        }

        if ($schema->hasTable('subscriptions') && ! $schema->hasColumn('subscriptions', 'application_id')) {
            $schema->table('subscriptions', function (Blueprint $table): void {
                $table->unsignedBigInteger('application_id')->nullable()->after('tenant_id')->index();
            });
        }
    }

    public function down(): void
    {
        $schema = $this->schema();

        if ($schema->hasColumn('invoices', 'application_id')) {
            $schema->table('invoices', function (Blueprint $table): void {
                $table->dropIndex(['application_id']);
                $table->dropColumn('application_id');
            });
        }

        if ($schema->hasColumn('subscriptions', 'application_id')) {
            $schema->table('subscriptions', function (Blueprint $table): void {
                $table->dropIndex(['application_id']);
                $table->dropColumn('application_id');
            });
        }
    }
};
