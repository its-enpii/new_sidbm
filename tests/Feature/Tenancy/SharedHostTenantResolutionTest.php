<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use App\Tenancy\TenantResolver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Beberapa aplikasi (sidbm, akubumdes, …) berbagi satu `company_platform` dan
 * satu host lokal (127.0.0.1), masing-masing punya tenant + shard sendiri.
 * Resolver HARUS memilih tenant yang shard-nya milik aplikasi yang berjalan —
 * kalau tidak, sidbm membaca `akubumdes_shard_local` (skemanya beda) → 500.
 */
final class SharedHostTenantResolutionTest extends TestCase
{
    use IssuesTenantLicense;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:fresh', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);

        config()->set('tenancy.app_slug', 'sidbm');
        config()->set('tenancy.local_tenant', 'local');
    }

    public function test_resolve_by_host_prefers_tenant_owned_by_running_app(): void
    {
        $ownDatabase = (string) config('database.connections.tenant.database');

        // Shard aplikasi LAIN (akubumdes) — jangan sampai terpilih.
        $foreignTenant = $this->makeTenant('local', 'akubumdes_shard_local', 'akubumdes');
        // Shard milik app ini (database endpoint sama dengan koneksi tenant).
        $ownTenant = $this->makeTenant('sidbm-local', $ownDatabase, 'sidbm');

        $resolved = app(TenantResolver::class)->resolveByHost('127.0.0.1');

        $this->assertSame((int) $ownTenant->row_id, (int) $resolved->row_id);
        $this->assertNotSame((int) $foreignTenant->row_id, (int) $resolved->row_id);
    }

    public function test_resolve_by_host_denies_when_only_foreign_shard_matches(): void
    {
        $this->makeTenant('local', 'akubumdes_shard_local', 'akubumdes');

        $this->expectException(AccessDeniedHttpException::class);

        app(TenantResolver::class)->resolveByHost('127.0.0.1');
    }

    public function test_resolve_for_user_denies_user_bound_to_foreign_shard(): void
    {
        // User terikat ke tenant yang duduk di shard aplikasi lain → tolak
        // (403), JANGAN diam-diam melayani shard itu (penyebab 500 asli).
        $foreignTenant = $this->makeTenant('local', 'akubumdes_shard_local', 'akubumdes');

        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $foreignTenant->row_id,
            'name' => 'Shared Dev',
            'email' => 'shared_'.Str::lower(Str::random(6)).'@example.test',
            'username' => 'shared_'.Str::lower(Str::random(8)),
            'password' => 'password',
            'status' => 'active',
        ]);

        TenantMembership::query()->create([
            'tenant_id' => $foreignTenant->row_id,
            'user_id' => $user->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->expectException(AccessDeniedHttpException::class);

        app(TenantResolver::class)->resolveForUser($user);
    }

    public function test_resolve_for_user_allows_user_on_owned_shard(): void
    {
        $ownTenant = $this->makeTenant(
            'sidbm-local',
            (string) config('database.connections.tenant.database'),
            'sidbm',
        );

        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $ownTenant->row_id,
            'name' => 'Dev Sidbm',
            'email' => 'dev_'.Str::lower(Str::random(6)).'@example.test',
            'username' => 'dev_'.Str::lower(Str::random(8)),
            'password' => 'password',
            'status' => 'active',
        ]);

        TenantMembership::query()->create([
            'tenant_id' => $ownTenant->row_id,
            'user_id' => $user->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $resolved = app(TenantResolver::class)->resolveForUser($user);

        $this->assertSame((int) $ownTenant->row_id, (int) $resolved->row_id);
    }

    private function makeTenant(string $code, string $databaseName, string $ownerApp): Tenant
    {
        $shard = DatabaseShard::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => $code,
            'name' => $code.' shard',
            'driver' => (string) config('database.connections.tenant.driver', 'mysql'),
            'host' => (string) config('database.connections.tenant.host', '127.0.0.1'),
            'port' => (int) config('database.connections.tenant.port', 3306),
            'database_name' => $databaseName,
            'credential_reference' => 'test',
            'placement_type' => 'shared',
            'status' => 'active',
            'owner_app' => $ownerApp,
        ]);

        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => $code,
            'name' => $code.' tenant',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
            'metadata' => ['domains' => ['localhost', '127.0.0.1']],
        ]);
        $this->issueActiveLicenseFor($tenant);

        TenantPlacement::query()->create([
            'tenant_id' => $tenant->row_id,
            'shard_id' => $shard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);

        return $tenant->fresh(['placement.shard']);
    }
}
