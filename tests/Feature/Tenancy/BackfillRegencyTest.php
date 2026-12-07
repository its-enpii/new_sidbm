<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantPlacement;
use Illuminate\Support\Str;
use Tests\Support\RegencyShardTestCase;

final class BackfillRegencyTest extends RegencyShardTestCase
{
    public function test_backfill_derives_codes_and_names_without_renaming_and_is_idempotent(): void
    {
        $dbm = $this->shard('dbm');
        $local = $this->shard('local');
        $grobogan = $this->shard('old_grobogan', '33.15');
        $this->place($dbm, 'unlocated', null);
        $magelangTenant = $this->place($dbm, 'demo', '330819');
        $legacyTenant = $this->place($dbm, 'legacy', '330801', '33.08');
        $otherTenant = $this->place($grobogan, 'other', '331501', '33.15');
        $localTenant = $this->place($local, 'local', null);

        $this->artisan('tenancy:backfill-regency', ['--force' => true])
            ->expectsOutputToContain('tenants_updated=3 shards_updated=2')
            ->assertSuccessful();

        foreach ([$magelangTenant, $legacyTenant] as $tenant) {
            $this->assertSame('33', $tenant->fresh()->province_code);
            $this->assertSame('3308', $tenant->fresh()->regency_code);
            $this->assertSame('JAWA TENGAH', $tenant->fresh()->province_name);
            $this->assertSame('KABUPATEN MAGELANG', $tenant->fresh()->regency_name);
        }
        $this->assertSame('33', $otherTenant->fresh()->province_code);
        $this->assertSame('3315', $otherTenant->fresh()->regency_code);
        $this->assertSame('3308', $dbm->fresh()->regency_code);
        $this->assertSame('KABUPATEN MAGELANG', $dbm->fresh()->regency_name);
        $this->assertSame('33', $dbm->fresh()->province_code);
        $this->assertSame('JAWA TENGAH', $dbm->fresh()->province_name);
        $this->assertSame('dbm', $dbm->fresh()->code);
        $this->assertSame('sidbm_shard_dbm', $dbm->fresh()->database_name);
        $this->assertSame('3315', $grobogan->fresh()->regency_code);
        $this->assertSame('KAB. GROBOGAN', $grobogan->fresh()->regency_name);
        $this->assertNull($local->fresh()->regency_code);
        $this->assertNull($localTenant->fresh()->regency_code);
        $this->assertSame('sidbm_shard_local', $local->fresh()->database_name);
        $snapshot = $dbm->fresh()->getAttributes();

        $this->travel(2)->seconds();
        $this->artisan('tenancy:backfill-regency', ['--force' => true])
            ->expectsOutputToContain('tenants_updated=0 shards_updated=0')
            ->assertSuccessful();
        $this->assertSame($snapshot, $dbm->fresh()->getAttributes());
        $this->assertSame(0, $this->databases->calls);
    }

    public function test_backfill_fills_missing_names_for_tenants_with_existing_codes_and_is_idempotent(): void
    {
        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(), 'code' => 'named-later', 'name' => 'named-later',
            'status' => 'active', 'district_code' => '330819', 'province_code' => '33',
            'regency_code' => '3308',
        ]);

        $this->artisan('tenancy:backfill-regency', ['--force' => true])
            ->expectsOutputToContain('tenants_updated=1 shards_updated=0')
            ->assertSuccessful();

        $tenant->refresh();
        $this->assertSame('33', $tenant->province_code);
        $this->assertSame('3308', $tenant->regency_code);
        $this->assertSame('JAWA TENGAH', $tenant->province_name);
        $this->assertSame('KABUPATEN MAGELANG', $tenant->regency_name);
        $snapshot = $tenant->getAttributes();

        $this->travel(2)->seconds();
        $this->artisan('tenancy:backfill-regency', ['--force' => true])
            ->expectsOutputToContain('tenants_updated=0 shards_updated=0')
            ->assertSuccessful();
        $this->assertSame($snapshot, $tenant->fresh()->getAttributes());
        $this->assertSame(0, $this->databases->calls);
    }

    public function test_empty_shards_and_invalid_districts_remain_unmodified(): void
    {
        foreach (['local', 'dbm', 'default'] as $code) {
            $shard = $this->shard($code);
            $this->place($shard, $code.'-tenant', $code === 'dbm' ? '3308a1' : null);
        }

        $this->artisan('tenancy:backfill-regency', ['--force' => true])
            ->expectsOutputToContain('tenants_updated=0 shards_updated=0')
            ->assertSuccessful();

        foreach (DatabaseShard::query()->get() as $shard) {
            $this->assertNull($shard->regency_code);
            $this->assertNull($shard->province_code);
            $this->assertSame('sidbm_shard_'.$shard->code, $shard->database_name);
        }
        $this->assertSame(0, Tenant::query()->whereNotNull('regency_code')->count());
        $this->assertSame(0, $this->databases->calls);
    }

    private function shard(string $code, ?string $regency = null): DatabaseShard
    {
        return DatabaseShard::query()->create([
            'public_id' => (string) Str::ulid(), 'code' => $code, 'name' => $code,
            'owner_app' => 'sidbm', 'host' => 'shard.test', 'port' => 3307,
            'database_name' => 'sidbm_shard_'.$code, 'credential_reference' => 'legacy',
            'status' => 'active', 'regency_code' => $regency,
        ]);
    }

    private function place(DatabaseShard $shard, string $code, ?string $district, ?string $regency = null): Tenant
    {
        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(), 'code' => $code, 'name' => $code,
            'status' => 'active', 'district_code' => $district, 'regency_code' => $regency,
        ]);
        TenantPlacement::query()->create([
            'tenant_id' => $tenant->row_id, 'shard_id' => $shard->row_id,
            'status' => 'active', 'placed_at' => now(),
        ]);

        return $tenant;
    }
}
