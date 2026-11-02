<?php

declare(strict_types=1);

namespace Tests\Feature\Village;

use App\Models\Tenant\OrganizationUnit;
use App\Models\Tenant\VillageNaming;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

/**
 * TTD-5: sidbm:import-village-heads fills organization_units.village_head_name
 * from a local legacy `desa` fixture (sqlite file), never the real legacy DB.
 */
final class VillageHeadImportCommandTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private string $legacyPath;

    private array $originalLegacyConfig;

    private bool $contextInitialized = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->contextInitialized = true;

        if (getenv('VH_DEBUG')) {
            $ids = OrganizationUnit::query()->pluck('tenant_id', 'name')->all();
            fwrite(STDERR, 'DEBUG units='.json_encode($ids).' ctx='.app(TenantContext::class)->id()."\n");
        }

        if (getenv('VH_DEBUG')) {
            fwrite(STDERR, 'D1 units='.OrganizationUnit::query()->count().' tenant_id='.$this->testTenant->row_id."\n");
        }
        $this->legacyPath = database_path('legacy_village_head_test.sqlite');
        @unlink($this->legacyPath);
        touch($this->legacyPath);

        // LegacyConnection asserts host/database/username are configured; the
        // sqlite fixture ignores host/user but the guard still requires them.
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

        if (getenv('VH_DEBUG')) {
            fwrite(STDERR, 'D2 legacydriver='.config('database.connections.legacy.driver')."\n");
        }
        DB::connection('legacy')->statement(
            'CREATE TABLE desa (id INTEGER PRIMARY KEY, nama_desa TEXT, kades TEXT, sebutan INTEGER, kd_kec TEXT)'
        );
        DB::connection('legacy')->table('desa')->insert([
            ['id' => 1, 'nama_desa' => 'Pulokulon', 'kades' => 'PURWADI', 'sebutan' => 1, 'kd_kec' => '33.15.06'],
            ['id' => 2, 'nama_desa' => 'Mlowokarangtalun', 'kades' => 'WAHYU HUDIYONO, SE', 'sebutan' => 4, 'kd_kec' => '33.15.06'],
            ['id' => 3, 'nama_desa' => 'Randurejo', 'kades' => 'DANIEL MARTIKNYO, SP.', 'sebutan' => 1, 'kd_kec' => '33.15.06'],
            ['id' => 4, 'nama_desa' => 'Pojok', 'kades' => 'NURKAYATI', 'sebutan' => 1, 'kd_kec' => '99.99.99'],
        ]);

        if (getenv('VH_DEBUG')) {
            fwrite(STDERR, "D3\n");
        }
        OrganizationUnit::query()->create([
            'id' => 1, 'code' => '3315062001', 'name' => 'Pulokulon', 'type' => 'village', 'is_active' => true,
        ]);
        OrganizationUnit::query()->create([
            'id' => 2, 'code' => '3315062002', 'name' => 'mlowokarangtalun', 'type' => 'village', 'is_active' => true,
        ]);
        OrganizationUnit::query()->create([
            'id' => 3, 'code' => '3315062003', 'name' => 'Tuko', 'type' => 'village', 'is_active' => true,
        ]);
        // Wrong kecamatan → must never be imported.
        OrganizationUnit::query()->create([
            'id' => 4, 'code' => '9999992004', 'name' => 'Pojok', 'type' => 'village', 'is_active' => true,
        ]);
        OrganizationUnit::query()->create([
            'id' => 5, 'code' => '331506KEL', 'name' => 'Kelompok Tani', 'type' => 'group', 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        config()->set('database.connections.legacy', $this->originalLegacyConfig);
        DB::purge('legacy');

        if (! $this->contextInitialized) {
            app(TenantContext::class)->clear();
        }
        @unlink($this->legacyPath);
        parent::tearDown();
    }

    public function test_import_fills_village_head_and_sebutan(): void
    {
        $exit = Artisan::call('sidbm:import-village-heads', ['--tenant' => $this->testTenant->code]);
        if (getenv('VH_DEBUG')) {
            fwrite(STDERR, 'OUT['.Artisan::output()."]\n");
        }

        self::assertSame(0, $exit, Artisan::output());

        $pulokulon = OrganizationUnit::query()->where('code', '3315062001')->firstOrFail();
        self::assertSame('PURWADI', $pulokulon->village_head_name);
        self::assertSame(
            'Kepala Desa',
            VillageNaming::query()->whereKey($pulokulon->village_naming_id)->value('village_head_name'),
        );

        // Case-insensitive match + sebutan=4 → Kepala Dusun.
        $mlowo = OrganizationUnit::query()->where('code', '3315062002')->firstOrFail();
        self::assertSame('WAHYU HUDIYONO, SE', $mlowo->village_head_name);
        self::assertSame(
            'Kepala Dusun',
            VillageNaming::query()->whereKey($mlowo->village_naming_id)->value('village_head_name'),
        );

        // Unmatched village + wrong-kecamatan village stay NULL.
        self::assertNull(OrganizationUnit::query()->where('code', '3315062003')->value('village_head_name'));
        self::assertNull(OrganizationUnit::query()->where('code', '9999992004')->value('village_head_name'));
        // Non-village units are never touched.
        self::assertNull(OrganizationUnit::query()->where('code', '331506KEL')->value('village_head_name'));
    }

    public function test_import_is_idempotent(): void
    {
        Artisan::call('sidbm:import-village-heads', ['--tenant' => (string) $this->testTenant->row_id]);
        $firstOutput = Artisan::output();
        $namings = VillageNaming::query()->count();

        $exit = Artisan::call('sidbm:import-village-heads', ['--tenant' => (string) $this->testTenant->row_id]);
        $secondOutput = Artisan::output();

        self::assertSame(0, $exit);
        self::assertStringContainsString('Updated: 2', $firstOutput);
        self::assertStringContainsString('Updated: 0', $secondOutput);
        self::assertSame($namings, VillageNaming::query()->count());
        self::assertSame(2, OrganizationUnit::query()->whereNotNull('village_head_name')->count());
    }
}
