<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Control-plane `applications` — SATU-SATUNYA sumber identitas aplikasi.
 *
 * BUG yang diperbaiki: tabel ini sebelumnya hanya ada karena dibuat manual di
 * `company_platform` (AUTO_INCREMENT=10, 5 baris). Tidak ada migrasi yang
 * membuatnya, sehingga:
 *
 *   - `platform_test.sqlite` (dibangun dari `migrate:fresh`) tidak punya tabel
 *     `applications` -> 57x "no such table: applications" di suite admin;
 *   - `SubscriptionGateService::resolveApplicationId()` meledak dengan
 *     PDOException saat `/api/v1/desktop/sync/status` dipanggil di DB baru.
 *
 * Skema di bawah adalah salinan PERSIS `SHOW CREATE TABLE applications` dari
 * `company_platform` (lihat catatan PK di bawah), sehingga instalasi baru dan
 * DB nyata memakai bentuk yang identik.
 *
 * PK = `id` (BUKAN `row_id`): banyak kode bergantung pada `->value('id')`
 * (SubscriptionGateService) dan `where('id', ...)` serta relasi FK
 * `*_application_id` yang mereferensikan `applications.id`. Tidak boleh diganti.
 *
 * IDEMPOTEN: dijaga `Schema::hasTable()` sehingga aman dijalankan di
 * `company_platform` yang tabelnya sudah ada (tidak diubah, tidak dihapus) dan
 * aman bila migrasi pernah gagal di tengah lalu diulang.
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

        // DB nyata (company_platform) sudah punya tabel ini -> lewati sepenuhnya.
        // JANGAN sentuh/migrate:fresh tabel yang sudah ada beserta datanya.
        if ($schema->hasTable('applications')) {
            return;
        }

        $schema->create('applications', function (Blueprint $table): void {
            // PK eksplisit `id` (kode bergantung pada applications.id).
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->string('slug', 255)->unique();
            $table->string('deployment_key', 60)->nullable();
            $table->string('description', 255)->nullable();
            $table->string('icon_path', 255)->nullable();
            $table->string('base_url', 255)->default('');
            $table->boolean('has_financial_report')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $schema = $this->schema();

        // `applications` adalah control-plane tanpa FK yang menahan, jadi aman
        // di-drop saat rollback.
        $schema->dropIfExists('applications');
    }
};
