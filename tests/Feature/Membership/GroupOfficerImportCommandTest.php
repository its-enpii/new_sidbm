<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Models\Tenant\OrganizationUnit;
use App\Tenancy\Services\TenantSequenceService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

/**
 * TTD-6: sidbm:import-group-officers fills group_officers (chair/secretary/treasurer)
 * from a local legacy `kelompok_1` fixture (sqlite file), never the real legacy DB.
 */
final class GroupOfficerImportCommandTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private string $legacyPath;

    private array $originalLegacyConfig;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();

        $this->legacyPath = database_path('legacy_group_officers_test.sqlite');
        @unlink($this->legacyPath);
        touch($this->legacyPath);

        $this->originalLegacyConfig = (array) config('database.connections.legacy');
        config()->set('database.connections.legacy', [
            'driver' => 'sqlite',
            'database' => $this->legacyPath,
            'host' => 'legacy-fixture',
            'username' => 'fixture',
            'password' => '',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('legacy');
        $this->seedFixture();
    }

    protected function tearDown(): void
    {
        config()->set('database.connections.legacy', $this->originalLegacyConfig);
        DB::purge('legacy');
        @unlink($this->legacyPath);
        parent::tearDown();
    }

    public function test_import_creates_officers_and_is_idempotent(): void
    {
        $exit = Artisan::call('sidbm:import-group-officers', ['--tenant' => $this->testTenant->code]);
        $first = Artisan::output();
        self::assertSame(0, $exit, $first);
        self::assertStringContainsString('Officers created: 3', $first);

        // g13 (Kartipah) → officer links the EXISTING member by name (case-insensitive).
        $groupA = DB::connection('tenant')->table('groups')->where('id', 13)->first();
        $chairA = $this->activeOfficer((int) $groupA->row_id, 'chair');
        self::assertNotNull($chairA);
        self::assertSame(
            'Kartipah',
            DB::connection('tenant')->table('people')->where('row_id', (int) $chairA)->value('full_name'),
        );
        $existingKartipah = DB::connection('tenant')->table('members')->where('id', 9001)->value('row_id');
        self::assertSame((int) $existingKartipah, (int) $chairA);
        // Empty legacy secretary/treasurer stays empty (token literal).
        self::assertNull($this->activeOfficer((int) $groupA->row_id, 'secretary'));
        self::assertNull($this->activeOfficer((int) $groupA->row_id, 'treasurer'));

        // g14 (Sumber Rejeki) → name in another group of the same village is reused;
        // the unknown treasurer name creates a minimal person + member.
        $groupB = DB::connection('tenant')->table('groups')->where('id', 14)->first();
        $chairB = $this->activeOfficer((int) $groupB->row_id, 'chair');
        $treasurerB = $this->activeOfficer((int) $groupB->row_id, 'treasurer');
        self::assertSame(9002, (int) DB::connection('tenant')->table('members')->where('row_id', $chairB)->value('id'));
        self::assertNull($this->activeOfficer((int) $groupB->row_id, 'secretary'));
        $personB = DB::connection('tenant')->table('people')->where('row_id', (int) DB::connection('tenant')->table('members')->where('row_id', $treasurerB)->value('person_row_id'))->first();
        self::assertSame('Sumariyem', $personB->full_name);
        self::assertSame($this->unitRowId, (int) DB::connection('tenant')->table('members')->where('row_id', $treasurerB)->value('organization_unit_row_id'));
        // Officer is also a group member.
        self::assertTrue(DB::connection('tenant')->table('group_members')->where('group_row_id', $groupB->row_id)->where('member_row_id', $treasurerB)->exists());

        // Second run: nothing created, nothing duplicated.
        $peopleBefore = DB::connection('tenant')->table('people')->count();
        $exit = Artisan::call('sidbm:import-group-officers', ['--tenant' => (string) $this->testTenant->row_id]);
        $second = Artisan::output();
        self::assertSame(0, $exit, $second);
        self::assertStringContainsString('Officers created: 0', $second);
        self::assertSame(3, DB::connection('tenant')->table('group_officers')->count());
        self::assertSame($peopleBefore, DB::connection('tenant')->table('people')->count());
    }

    public function test_import_fails_without_tenant(): void
    {
        self::assertSame(1, Artisan::call('sidbm:import-group-officers'));
    }

    private function activeOfficer(int $groupRowId, string $position): ?int
    {
        $id = DB::connection('tenant')->table('group_officers')
            ->where('group_row_id', $groupRowId)
            ->where('position', $position)
            ->whereNull('ended_at')
            ->value('member_row_id');

        return $id === null ? null : (int) $id;
    }

    private int $unitRowId;

    private function seedFixture(): void
    {
        // Next: one village + three groups (all in that village).
        $unit = OrganizationUnit::query()->create([
            'id' => 1, 'code' => '3315062001', 'name' => 'Pulokulon', 'type' => 'village', 'is_active' => true,
        ]);
        $this->unitRowId = (int) $unit->row_id;

        $db = DB::connection('tenant');
        $now = now();
        foreach ([
            ['id' => 13, 'code' => 'K13', 'name' => 'Kartipah'],
            ['id' => 14, 'code' => 'K14', 'name' => 'sumber  rejeki'],
            ['id' => 15, 'code' => 'K15', 'name' => 'Tanpa Petugas'],
        ] as $g) {
            $db->table('groups')->insert([
                'tenant_id' => $this->testTenant->row_id,
                'id' => $g['id'],
                'public_id' => (string) Str::ulid(),
                'organization_unit_row_id' => $unit->row_id,
                'code' => $g['code'],
                'name' => $g['name'],
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Existing members used for name matching.
        foreach ([
            ['id' => 9001, 'name' => 'Kartipah', 'number' => 'A-9001'],
            ['id' => 9002, 'name' => 'AHMAD FAUZI', 'number' => 'A-9002'],
        ] as $m) {
            $personRowId = $db->table('people')->insertGetId([
                'tenant_id' => $this->testTenant->row_id,
                'id' => $m['id'],
                'public_id' => (string) Str::ulid(),
                'full_name' => $m['name'],
                'created_at' => $now, 'updated_at' => $now,
            ], 'row_id');
            $db->table('members')->insert([
                'tenant_id' => $this->testTenant->row_id,
                'id' => $m['id'],
                'public_id' => (string) Str::ulid(),
                'person_row_id' => $personRowId,
                'organization_unit_row_id' => $unit->row_id,
                'member_number' => $m['number'],
                'registered_at' => '2024-01-01',
                'status' => 'active',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        // 9001 is in g13, 9002 sits in another group of the same village.
        app(TenantSequenceService::class)->initializeAtLeast('group_members', 3);
        $db->table('group_members')->insert([
            ['tenant_id' => $this->testTenant->row_id, 'id' => 1, 'group_row_id' => (int) $db->table('groups')->where('id', 13)->value('row_id'), 'member_row_id' => (int) $db->table('members')->where('id', 9001)->value('row_id'), 'joined_at' => '2024-01-01', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
            ['tenant_id' => $this->testTenant->row_id, 'id' => 2, 'group_row_id' => (int) $db->table('groups')->where('id', 15)->value('row_id'), 'member_row_id' => (int) $db->table('members')->where('id', 9002)->value('row_id'), 'joined_at' => '2024-01-01', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Legacy fixture: kelompok_1 (+ kelompok_2 with a non-matching village).
        DB::connection('legacy')->statement(
            'CREATE TABLE kelompok_1 (id INTEGER PRIMARY KEY, nama_kelompok TEXT, desa TEXT, kd_kelompok TEXT, ketua TEXT, sekretaris TEXT, bendahara TEXT)'
        );
        DB::connection('legacy')->table('kelompok_1')->insert([
            ['id' => 13, 'nama_kelompok' => 'KARTIPAH', 'desa' => 'pulokulon', 'kd_kelompok' => 'K13', 'ketua' => 'kartipah', 'sekretaris' => null, 'bendahara' => null],
            ['id' => 14, 'nama_kelompok' => 'Sumber Rejeki', 'desa' => '3315062001', 'kd_kelompok' => 'K14', 'ketua' => 'Ahmad Fauzi', 'sekretaris' => '  ', 'bendahara' => 'Sumariyem'],
            ['id' => 15, 'nama_kelompok' => 'Tanpa Petugas', 'desa' => 'Pulokulon', 'kd_kelompok' => 'K15', 'ketua' => null, 'sekretaris' => '-', 'bendahara' => '0'],
            ['id' => 99, 'nama_kelompok' => 'Tidak Ada', 'desa' => 'Pulokulon', 'kd_kelompok' => 'K99', 'ketua' => 'X', 'sekretaris' => null, 'bendahara' => null],
        ]);
        DB::connection('legacy')->statement(
            'CREATE TABLE kelompok_2 (id INTEGER PRIMARY KEY, nama_kelompok TEXT, desa TEXT, kd_kelompok TEXT, ketua TEXT, sekretaris TEXT, bendahara TEXT)'
        );
        DB::connection('legacy')->table('kelompok_2')->insert([
            ['id' => 13, 'nama_kelompok' => 'KARTIPAH', 'desa' => 'Desa Lain', 'kd_kelompok' => 'K13', 'ketua' => 'Kartipah', 'sekretaris' => null, 'bendahara' => null],
        ]);
    }
}
