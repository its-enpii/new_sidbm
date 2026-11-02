<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantPlacement;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SandboxSqliteTestDatabase;

trait BuildsTenantTestDatabase
{
    use IssuesTenantLicense;

    protected Tenant $testTenant;

    protected DatabaseShard $testShard;

    protected TenantPlacement $testPlacement;

    protected function rebuildTenantTestDatabases(): void
    {
        if (! filter_var(env('RUN_TENANCY_INTEGRATION_TESTS', false), FILTER_VALIDATE_BOOL)) {
            $this->markTestSkipped('Set RUN_TENANCY_INTEGRATION_TESTS=true to run tenancy tests.');
        }

        $platformDb = (string) config('database.connections.platform.database');
        $tenantDb = (string) config('database.connections.tenant.database');
        foreach ([$platformDb, $tenantDb] as $database) {
            if (! is_string($database) || (! str_ends_with($database, '_test') && ! str_contains($database, 'test') && $database !== ':memory:')) {
                throw new \RuntimeException('Integration tests require databases ending with _test or containing test.');
            }
        }

        DB::connection('platform')->disconnect();
        DB::connection('tenant')->disconnect();

        // Lingkungan sandbox: file sqlite test kadang "malformed"/"readonly" setelah run
        // sebelumnya. Reset file test (hanya file *_test.sqlite di database/) lalu buat kosong.
        SandboxSqliteTestDatabase::reset();
        SandboxSqliteTestDatabase::createEmptyIfMissing();

        // Buang file test basi tepat sebelum rebuild: handle yatim dari kelas
        // paralel sebelumnya bisa menulis ke file yang sama dan memicu
        // "disk I/O error". Hanya file test sqlite yang disentuh.
        foreach ([$platformDb, $tenantDb] as $path) {
            if (is_string($path) && str_contains($path, 'test') && str_ends_with($path, '.sqlite') && is_dir(dirname($path))) {
                @unlink($path);
                touch($path);
            }
        }

        Artisan::call('migrate:fresh', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);

        Artisan::call('migrate:fresh', [
            '--database' => 'tenant',
            '--path' => 'database/migrations/shard',
            '--force' => true,
        ]);

        $this->testTenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'tenant-a',
            'name' => 'Tenant A',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);

        $this->testShard = DatabaseShard::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'test-shard',
            'name' => 'Test Shard',
            'driver' => (string) config('database.connections.tenant.driver', 'mysql'),
            'host' => (string) config('database.connections.tenant.host', '127.0.0.1'),
            'port' => (int) config('database.connections.tenant.port', 3306),
            'database_name' => (string) config('database.connections.tenant.database'),
            'credential_reference' => 'test',
            'placement_type' => 'shared',
            'status' => 'active',
        ]);

        $this->testPlacement = TenantPlacement::query()->create([
            'tenant_id' => $this->testTenant->row_id,
            'shard_id' => $this->testShard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);

        DB::connection('tenant')->table('tenant_registry')->insert([
            'id' => $this->testTenant->row_id,
            'public_id' => $this->testTenant->public_id,
            'code' => $this->testTenant->code,
            'name' => $this->testTenant->name,
            'status' => 'active',
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // BRIEF-f17-w4a: gerbang lisensi fail-closed → tenant uji wajib punya
        // lisensi aktif (idempoten, `licenses.tenant_id` UNIQUE). Ditulis ke DB
        // PLATFORM (lihat `IssuesTenantLicense`), bukan DB tenant.
        $this->issueActiveLicenseFor($this->testTenant);

        app(TenantContext::class)->initialize(
            $this->testTenant,
            $this->testPlacement,
            $this->testShard,
        );
    }

    protected function clearTenantTestContext(): void
    {
        app(TenantContext::class)->clear();
    }
}
