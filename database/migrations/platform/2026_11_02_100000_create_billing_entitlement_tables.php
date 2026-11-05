<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Billing umum: produk lisensi per aplikasi, lisensi per tenant+aplikasi,
 * bundle dengan kind eksplisit (AI / kuota pesan / instance WhatsApp),
 * item invoice, dan ledger event entitlement per item (idempoten).
 *
 * IDEMPOTEN: setiap tabel/kolom/indeks dijaga `hasTable()`/`hasColumn()`/
 * `hasIndex()` sehingga aman di DB produksi yang sebagian objeknya sudah ada
 * dan aman bila migrasi diulang.
 */
return new class extends Migration
{
    private function schema(): Builder
    {
        return Schema::connection((string) config('tenancy.platform_connection', 'platform'));
    }

    private function dropIndexIfExists(string $table, string $name): void
    {
        if ($this->schema()->hasIndex($table, $name)) {
            $this->schema()->table($table, fn (Blueprint $t) => $t->dropIndex($name));
        }
    }

    /**
     * MySQL menolak DROP INDEX untuk index unik yang menopang FK (error 1553).
     * Bila `licenses.tenant_id` sendiri menopang FK ke tabel lain (mis.
     * `tenants`) dengan index penopang `licenses_tenant_id_unique`, pasang dulu
     * index non-unique `licenses_tenant_id_index` pada (tenant_id) sebagai
     * penopang alternatif, lalu drop index unik lama. FK tidak di-drop/diubah.
     */
    private function dropTenantOnlyUniqueBackedByForeignKeys(Builder $schema, Connection $connection): void
    {
        $replacementIndex = 'licenses_tenant_id_index';
        $hasReplacement = collect($schema->getIndexes('licenses'))
            ->contains(fn (array $i): bool => ($i['name'] ?? null) === $replacementIndex
                || (! ($i['unique'] ?? false) && ($i['columns'] ?? []) === ['tenant_id']));

        // MySQL: FK yang index penopangnya unique tenant-only harus dipindah ke
        // index non-unique dulu. Driver lain (SQLite) tidak membatasi drop index.
        $fkNeedsReplacement = $connection->getDriverName() === 'mysql'
            ? $this->licensesTenantIdForeignKeyExists($connection)
            : false;

        if ($fkNeedsReplacement && ! $hasReplacement) {
            $schema->table('licenses', function (Blueprint $table) use ($replacementIndex): void {
                $table->index(['tenant_id'], $replacementIndex);
            });
        }

        // Nama index unik tenant-only bisa berbeda antar lingkungan; drop nama
        // yang benar-benar ada (MySQL: DROP INDEX).
        $tenantOnlyUnique = collect($schema->getIndexes('licenses'))->first(fn (array $i): bool => ($i['unique'] ?? false)
            && ($i['columns'] ?? []) === ['tenant_id']);
        if ($tenantOnlyUnique !== null) {
            $schema->table('licenses', fn (Blueprint $table) => $table->dropUnique((string) $tenantOnlyUnique['name']));
        }
    }

    /**
     * FK pada `licenses.tenant_id` yang merujuk tabel lain; index unik
     * tenant-only (`licenses_tenant_id_unique`) menopangnya.
     */
    private function licensesTenantIdForeignKeyExists(Connection $connection): bool
    {
        try {
            return $connection->table('information_schema.KEY_COLUMN_USAGE')
                ->where('TABLE_SCHEMA', $connection->getDatabaseName())
                ->where('TABLE_NAME', 'licenses')
                ->where('COLUMN_NAME', 'tenant_id')
                ->whereNotNull('REFERENCED_TABLE_NAME')
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    public function up(): void
    {
        $schema = $this->schema();

        // 1. Produk lisensi per aplikasi (harga & kapasitas bawaan).
        if (! $schema->hasTable('license_products')) {
            $schema->create('license_products', function (Blueprint $table): void {
                $table->bigIncrements('row_id');
                $table->unsignedBigInteger('application_id')->nullable()->index();
                $table->string('code', 50)->unique();
                $table->string('name', 150);
                $table->decimal('initial_fee', 19, 2)->default(0);
                $table->decimal('monthly_renewal_price', 19, 2)->default(0);
                $table->decimal('annual_renewal_price', 19, 2)->default(0);
                $table->unsignedInteger('base_whatsapp_message_quota')->default(0);
                $table->unsignedInteger('base_whatsapp_instance_limit')->default(0);
                $table->char('currency', 3)->default('IDR');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        // 2. Licenses: tenant + aplikasi, produk, siklus tagihan, mulai.
        if ($schema->hasTable('licenses')) {
            if (! $schema->hasColumn('licenses', 'application_id')) {
                $schema->table('licenses', function (Blueprint $table): void {
                    $table->unsignedBigInteger('application_id')->nullable();
                });
            }

            if (! $schema->hasColumn('licenses', 'product_id')) {
                $schema->table('licenses', function (Blueprint $table): void {
                    $table->unsignedBigInteger('product_id')->nullable()->index();
                    $table->string('billing_cycle', 20)->nullable();
                    $table->dateTime('started_at')->nullable();
                });
            }

            // secret_hash lama NOT NULL → lisensi yang diterbitkan via billing
            // tidak memerlukan secret (diisi otomatis bila null).
            $schema->table('licenses', function (Blueprint $table): void {
                $table->string('secret_hash', 255)->nullable()->change();
            });

            $connection = $schema->getConnection();
            $this->dropTenantOnlyUniqueBackedByForeignKeys($schema, $connection);

            $this->ensureOneLicensePerTenantApplication();

            // Backfill: aplikasi lisensi lama dari invoice/tenant jika memungkinkan.
            DB::connection((string) config('tenancy.platform_connection', 'platform'))
                ->table('licenses')
                ->whereNull('application_id')
                ->orderBy('row_id')
                ->get(['row_id'])
                ->each(function ($row): void {
                    DB::connection((string) config('tenancy.platform_connection', 'platform'))
                        ->table('licenses')
                        ->where('row_id', $row->row_id)
                        ->update(['started_at' => now()]);
                });
        }

        // 3. Bundles: kind eksplisit + siklus + kapasitas terpisah.
        if ($schema->hasTable('bundles')) {
            if (! $schema->hasColumn('bundles', 'billing_cycle')) {
                $schema->table('bundles', function (Blueprint $table): void {
                    $table->string('billing_cycle', 20)->default('monthly');
                    $table->unsignedInteger('message_quota')->nullable();
                    $table->unsignedInteger('instance_limit')->nullable();
                });
            }

            $this->relaxBundleKind();
            $this->normalizeBundleKinds();
        }

        if ($schema->hasTable('tenant_bundles') && ! $schema->hasColumn('tenant_bundles', 'quantity')) {
            $schema->table('tenant_bundles', function (Blueprint $table): void {
                $table->unsignedInteger('quantity')->default(1);
            });
        }

        // 4. Item invoice.
        if (! $schema->hasTable('invoice_items')) {
            $schema->create('invoice_items', function (Blueprint $table): void {
                $table->bigIncrements('row_id');
                $table->char('public_id', 26)->unique();
                $table->unsignedBigInteger('invoice_id');
                $table->unsignedBigInteger('tenant_id');
                $table->string('type', 40)->index();
                $table->string('description', 255);
                $table->decimal('quantity', 12, 2)->default(1);
                $table->string('unit', 30)->default('unit');
                $table->decimal('unit_price', 19, 2)->default(0);
                $table->decimal('subtotal', 19, 2)->default(0);
                $table->unsignedBigInteger('application_id')->nullable()->index();
                $table->unsignedBigInteger('license_id')->nullable()->index();
                $table->unsignedBigInteger('bundle_id')->nullable()->index();
                $table->string('billing_cycle', 20)->nullable();
                $table->dateTime('period_start')->nullable();
                $table->dateTime('period_end')->nullable();
                $table->json('metadata')->nullable();
                $table->string('fulfillment_status', 30)->default('pending')->index();
                $table->dateTime('fulfilled_at')->nullable();
                $table->timestamps();

                $table->index(['invoice_id', 'type']);
            });
        }

        // 5. Ledger event entitlement per item (idempoten).
        if (! $schema->hasTable('invoice_entitlement_events')) {
            $schema->create('invoice_entitlement_events', function (Blueprint $table): void {
                $table->bigIncrements('row_id');
                $table->char('public_id', 26)->unique();
                $table->unsignedBigInteger('invoice_id');
                $table->unsignedBigInteger('invoice_item_id');
                $table->string('event', 40);
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->unique('invoice_item_id', 'invoice_entitlement_events_item_unique');
                $table->index('invoice_id', 'invoice_entitlement_events_invoice_index');
            });
        }
    }

    /**
     * Invarian: maksimal SATU lisensi per `(tenant_id, application_id)` untuk
     * application_id non-null. `row_id` tidak ikut kunci.
     *
     * - NULL application_id (baris legacy) dibiarkan: partial unique index
     *   PostgreSQL hanya menegakkan baris non-null.
     * - SQLite: ekspresi `COALESCE(application_id, 'null:' || row_id)` membuat
     *   baris legacy unik satu sama lain tanpa menyentuh aplikasi/row_id.
     * - Duplikat lama tidak dihapus/diubah diam-diam: migrasi melempar
     *   RuntimeException berisi daftar grup sehingga operator memutuskan.
     */
    private function ensureOneLicensePerTenantApplication(): void
    {
        $schema = $this->schema();
        $name = 'licenses_tenant_application_unique';
        $connection = (string) config('tenancy.platform_connection', 'platform');

        if ($schema->hasIndex('licenses', $name) || $schema->hasIndex('licenses', ['tenant_id', 'application_id'])) {
            return;
        }

        $this->dropIndexIfExists('licenses', 'licenses_tenant_application_row_unique');
        $this->dropIndexIfExists('licenses', 'licenses_tenant_application_index');

        $duplicates = DB::connection($connection)->table('licenses')
            ->whereNotNull('application_id')
            ->select(['tenant_id', 'application_id'])
            ->groupBy(['tenant_id', 'application_id'])
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Lisensi duplikat per tenant+aplikasi; bersihkan manual sebelum migrasi: '.$duplicates->toJson()
            );
        }

        $sqlite = $connection === 'sqlite' || $schema->getConnection()->getDriverName() === 'sqlite';

        $schema->table('licenses', function (Blueprint $table) use ($sqlite, $name): void {
            if ($sqlite) {
                $table->unique([DB::raw("(COALESCE(application_id, 'null:' || row_id))"), 'tenant_id'], $name);
            } else {
                $table->unique(['tenant_id', 'application_id'], $name);
            }
        });

        if (! $schema->hasIndex('licenses', 'licenses_tenant_application_index')) {
            $schema->table('licenses', function (Blueprint $table): void {
                $table->index(['tenant_id', 'application_id'], 'licenses_tenant_application_index');
            });
        }
    }

    /** `kind` string (bukan enum lama ai|whatsapp) agar kind add-on baru sah. */
    private function relaxBundleKind(): void
    {
        // `kind` = string(30) (bukan enum `ai|whatsapp`) agar kind add-on baru
        // (@see Bundle::KINDS) sah. `change()` me-rebuild tabel di SQLite.
        $this->schema()->table('bundles', function (Blueprint $table): void {
            $table->string('kind', 30)->change();
        });
    }

    private function normalizeBundleKinds(): void
    {
        $connection = (string) config('tenancy.platform_connection', 'platform');

        foreach (DB::connection($connection)->table('bundles')->get(['row_id', 'kind']) as $bundle) {
            if ((string) $bundle->kind === 'whatsapp') {
                DB::connection($connection)->table('bundles')
                    ->where('row_id', $bundle->row_id)
                    ->update([
                        'kind' => 'whatsapp_messages',
                        'message_quota' => DB::raw('COALESCE(message_quota, quota_limit)'),
                    ]);
            }
        }
    }

    public function down(): void
    {
        $schema = $this->schema();

        $schema->dropIfExists('invoice_entitlement_events');
        $schema->dropIfExists('invoice_items');

        if ($schema->hasTable('tenant_bundles') && $schema->hasColumn('tenant_bundles', 'quantity')) {
            $schema->table('tenant_bundles', fn (Blueprint $t) => $t->dropColumn('quantity'));
        }

        if ($schema->hasTable('bundles') && $schema->hasColumn('bundles', 'billing_cycle')) {
            $schema->table('bundles', fn (Blueprint $t) => $t->dropColumn(['billing_cycle', 'message_quota', 'instance_limit']));
        }

        $schema->dropIfExists('license_products');
    }
};
