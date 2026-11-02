<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function schema(): Builder
    {
        return Schema::connection((string) config('tenancy.platform_connection', 'platform'));
    }

    public function up(): void
    {
        if (! $this->schema()->hasColumn('database_shards', 'owner_app')) {
            $this->schema()->table('database_shards', function (Blueprint $table): void {
                // Slug aplikasi pemilik shard (mis. `sidbm`, `akubumdes`).
                // Dipakai `TenantResolver` agar satu app TIDAK PERNAH melayani
                // tenant yang duduk di shard milik app lain (skema bisa beda).
                $table->string('owner_app', 50)->nullable()->after('code')->index();
            });
        }

        $this->backfill();
    }

    /**
     * Isi `owner_app` untuk shard yang sudah ada dari konvensi kode/DB:
     * kode `{app}-local` atau database `{app}_shard_*`. Baris yang tidak
     * jelas dibiarkan NULL (tidak dipagari agar tetap kompatibel).
     */
    private function backfill(): void
    {
        $connection = (string) config('tenancy.platform_connection', 'platform');

        foreach (DB::connection($connection)->table('database_shards')->get(['row_id', 'code', 'database_name']) as $shard) {
            $owner = $this->inferOwner((string) $shard->code, (string) $shard->database_name);

            if ($owner === null) {
                continue;
            }

            DB::connection($connection)->table('database_shards')
                ->where('row_id', $shard->row_id)
                ->update(['owner_app' => $owner]);
        }
    }

    private function inferOwner(string $code, string $database): ?string
    {
        foreach ([$code, $database] as $candidate) {
            if ($candidate === '') {
                continue;
            }

            $normalized = strtolower(str_replace('-', '_', $candidate));

            if (str_ends_with($normalized, '_shard_local') || str_contains($normalized, '_shard_')) {
                $app = explode('_shard_', $normalized, 2)[0];
                if ($app !== '') {
                    return $app;
                }
            }

            if (str_ends_with($normalized, '_local')) {
                $app = substr($normalized, 0, -strlen('_local'));
                if ($app !== '') {
                    return $app;
                }
            }
        }

        return null;
    }

    public function down(): void
    {
        if ($this->schema()->hasColumn('database_shards', 'owner_app')) {
            $this->schema()->table('database_shards', function (Blueprint $table): void {
                $table->dropIndex(['owner_app']);
                $table->dropColumn('owner_app');
            });
        }
    }
};
