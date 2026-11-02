<?php

declare(strict_types=1);

namespace Tests\Feature\Migration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

/**
 * Migrasi backfill `organization_profiles.id`: mengisi NULL/0 tanpa menabrak
 * `id` tenant yang sama, idempoten, dan aman saat tabel kosong.
 */
final class BackfillOrganizationProfilesIdTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private const MIGRATION = 'database/migrations/shard/2026_10_22_100000_backfill_organization_profiles_id.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->rebuildTenantTestDatabases();
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_backfill_runs_on_empty_table(): void
    {
        $this->assertTrue(Schema::connection('tenant')->hasTable('organization_profiles'));

        $this->runBackfill();
        $this->runBackfill();

        $this->assertSame(0, DB::connection('tenant')->table('organization_profiles')->count());
    }

    public function test_backfill_fills_empty_ids_without_collisions_and_is_idempotent(): void
    {
        $tenantId = (int) $this->testTenant->row_id;
        $otherTenantId = $tenantId + 100;
        $now = now();

        DB::connection('tenant')->table('tenant_registry')->insert([
            'id' => $otherTenantId,
            'public_id' => '01J00000000000000000000002',
            'code' => 'tenant-b',
            'name' => 'Tenant B',
            'status' => 'active',
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::connection('tenant')->table('tenant_sequences')->insert([
            'tenant_id' => $tenantId,
            'sequence_name' => 'organization_profiles',
            'next_value' => 1,
            'updated_at' => $now,
        ]);

        $insert = static function (int $tenant, ?int $id, string $name) use ($now): void {
            DB::connection('tenant')->table('organization_profiles')->insert([
                'tenant_id' => $tenant,
                'id' => $id,
                'legal_name' => $name,
                'timezone' => 'Asia/Jakarta',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        };

        // Fixture: SQLite menolak NULL pada kolom NOT NULL, jadi buat ulang tabel uji
        // dengan `id` nullable agar kondisi legacy (NULL/0) bisa disimulasikan.
        DB::connection('tenant')->statement('PRAGMA foreign_keys = OFF');
        DB::connection('tenant')->statement('CREATE TABLE organization_profiles_backfill_fixture AS SELECT * FROM organization_profiles WHERE 0');
        DB::connection('tenant')->statement('DROP TABLE organization_profiles');
        DB::connection('tenant')->statement('ALTER TABLE organization_profiles_backfill_fixture RENAME TO organization_profiles');
        DB::connection('tenant')->statement('PRAGMA foreign_keys = ON');

        // Tenant A: id=2 sudah dipakai (jangan diubah), id=NULL dan id=0 perlu diisi.
        $insert($tenantId, 2, 'Ada Sudah');
        $insert($tenantId, null, 'Kosong Null');
        $insert($tenantId, 0, 'Kosong Nol');
        // Tenant B: satu baris NULL -> id 1 bebas, tidak terpengaruh tenant A.
        $insert($otherTenantId, null, 'Tenant B');

        $this->runBackfill();

        $idsA = DB::connection('tenant')->table('organization_profiles')
            ->where('tenant_id', $tenantId)
            ->orderBy('row_id')
            ->pluck('id')
            ->map(static fn ($value): int => (int) $value)
            ->all();

        $this->assertSame([2, 1, 3], $idsA);
        $this->assertEquals(1, (int) DB::connection('tenant')->table('organization_profiles')->where('tenant_id', $otherTenantId)->value('id'));
        $this->assertSame('Ada Sudah', (string) DB::connection('tenant')->table('organization_profiles')->where('tenant_id', $tenantId)->where('id', 2)->value('legal_name'));

        $this->assertSame(
            4,
            (int) DB::connection('tenant')->table('tenant_sequences')->where('tenant_id', $tenantId)->where('sequence_name', 'organization_profiles')->value('next_value'),
        );
        $this->assertSame(
            2,
            (int) DB::connection('tenant')->table('tenant_sequences')->where('tenant_id', $otherTenantId)->where('sequence_name', 'organization_profiles')->value('next_value'),
        );

        $snapshot = DB::connection('tenant')->table('organization_profiles')->orderBy('row_id')->get(['row_id', 'id'])->map(static fn ($row): string => $row->row_id.':'.$row->id)->all();

        // Run kedua tidak boleh mengubah apa pun.
        $this->runBackfill();

        $this->assertSame(
            $snapshot,
            DB::connection('tenant')->table('organization_profiles')->orderBy('row_id')->get(['row_id', 'id'])->map(static fn ($row): string => $row->row_id.':'.$row->id)->all(),
        );
        $this->assertSame(
            4,
            (int) DB::connection('tenant')->table('tenant_sequences')->where('tenant_id', $tenantId)->where('sequence_name', 'organization_profiles')->value('next_value'),
        );
    }

    private function runBackfill(): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->up();
    }
}
