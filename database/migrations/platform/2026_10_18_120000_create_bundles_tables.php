<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * BRIEF-f17-w3 — salinan migrasi control-plane `bundles`/`tenant_bundles`
 * (pemilik: admin, `2026_10_17_120000_create_bundles_tables.php`) agar repo
 * konsumen dapat membaca bundle add-on (`ai`, `whatsapp_gateway`).
 *
 * - `bundles`       : katalog add-on. `kind = 'whatsapp'` membawa kuota
 *                     (`quota_limit` + `quota_period`); `kind = 'ai'` hanya
 *                     on/off (tanpa baris kuota).
 * - `tenant_bundles`: aktivasi bundle untuk tenant + aplikasi (riwayat).
 * - `invoices.bundle_id`: tautan opsional invoice -> bundle (nullable).
 *
 * IDEMPOTEN: dijaga `Schema::hasTable()` / `hasColumn()` sehingga aman di DB
 * produksi yang tabelnya SUDAH dibuat admin (no-op), maupun di subset suite
 * test yang tidak memuat migrasi admin.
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

        if (! $schema->hasTable('bundles')) {
            $schema->create('bundles', function (Blueprint $table): void {
                $table->bigIncrements('row_id');

                // Aplikasi pemilik bundle (null = berlaku lintas aplikasi).
                $table->unsignedBigInteger('application_id')->nullable()->index();

                $table->string('code', 50)->unique();
                $table->string('name', 150);

                // 'ai' (on/off) | 'whatsapp' (kuota).
                $table->enum('kind', ['ai', 'whatsapp']);

                // Hanya diisi untuk kind = 'whatsapp'.
                $table->unsignedInteger('quota_limit')->nullable();
                $table->enum('quota_period', ['daily', 'weekly', 'monthly'])->nullable();

                $table->decimal('price_amount', 19, 2)->default(0);
                $table->char('currency', 3)->default('IDR');
                $table->unsignedInteger('validity_days')->default(30);
                $table->boolean('is_active')->default(true);

                $table->timestamps();
            });
        }

        if (! $schema->hasTable('tenant_bundles')) {
            $schema->create('tenant_bundles', function (Blueprint $table): void {
                $table->bigIncrements('row_id');

                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('application_id');
                $table->unsignedBigInteger('bundle_id');

                $table->dateTime('starts_at');
                $table->dateTime('ends_at');

                $table->enum('status', ['active', 'expired', 'revoked'])->default('active');

                $table->timestamps();

                $table->index(['tenant_id', 'application_id'], 'tenant_bundles_tenant_application_index');
                $table->index('bundle_id');
                $table->index('status');
            });
        }

        if ($schema->hasTable('invoices') && ! $schema->hasColumn('invoices', 'bundle_id')) {
            $schema->table('invoices', function (Blueprint $table): void {
                $table->unsignedBigInteger('bundle_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        // Tabel dimiliki admin (control-plane). Repo konsumen tidak menghapus.
    }
};
