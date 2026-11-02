<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Domain\Membership\Services\MemberService;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\TenantGroupMasterDataProvisioner;
use App\Tenancy\Services\TenantVillageProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class VillageProvisioningTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private TenantVillageProvisioner $provisioner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        // Force the deterministic sample-village path (no live regional API / cache).
        config()->set('services.regional_api.base_url', 'http://127.0.0.1:1');
        Cache::flush();
        $this->testTenant->forceFill(['district_code' => '320102'])->save();
        $this->provisioner = app(TenantVillageProvisioner::class);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_provisioning_creates_active_villages_with_district_scoped_codes(): void
    {
        $ensured = $this->provisioner->provision($this->testTenant, 5);

        self::assertSame(5, $ensured);

        $villages = OrganizationUnit::query()->villages()->orderBy('code')->get();

        self::assertCount(5, $villages);
        foreach ($villages->values() as $index => $village) {
            self::assertTrue((bool) $village->is_active);
            self::assertSame('village', $village->type);
            self::assertNull($village->parent_row_id);
            self::assertStringStartsWith('320102', (string) $village->code);
            self::assertSame(
                '320102'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT),
                (string) $village->code,
            );
            self::assertNotNull($village->village_naming_id);
        }

        // Local ids come from tenant_sequences, starting at 1 and unique.
        self::assertSame(range(1, 5), $villages->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_provisioning_is_idempotent(): void
    {
        $this->provisioner->provision($this->testTenant, 5);
        $first = DB::connection('tenant')->table('organization_units')
            ->where('tenant_id', $this->testTenant->row_id)->pluck('row_id')->all();

        $this->provisioner->provision($this->testTenant, 5);

        $second = DB::connection('tenant')->table('organization_units')
            ->where('tenant_id', $this->testTenant->row_id)->pluck('row_id')->all();

        self::assertCount(5, $second);
        self::assertEqualsCanonicalizing($first, $second);
    }

    public function test_provisioning_defaults_to_one_village_without_district(): void
    {
        $this->testTenant->forceFill(['district_code' => null])->save();

        $ensured = $this->provisioner->provision($this->testTenant, 1);

        self::assertSame(1, $ensured);
        self::assertSame(1, OrganizationUnit::query()->villages()->count());
        self::assertTrue((bool) OrganizationUnit::query()->villages()->firstOrFail()->is_active);
    }

    public function test_provisioned_village_enables_group_creation(): void
    {
        $this->provisioner->provision($this->testTenant, 5);
        $village = OrganizationUnit::query()->villages()->orderBy('code')->firstOrFail();

        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);
        $user = User::query()->create([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $this->testTenant->row_id,
            'name' => 'Village User', 'email' => 'village@example.test', 'username' => 'village_user',
            'password' => 'password', 'status' => 'active',
        ]);
        app(TenantGroupMasterDataProvisioner::class)->ensureDefaults();

        $service = app(MemberService::class);
        $memberRowIds = [];
        foreach (range(1, 3) as $number) {
            $memberRowIds[] = $service->create([
                'nik' => sprintf('327301020304%04d', $number),
                'name' => "Anggota Desa {$number}",
                'gender' => 'L',
                'address' => 'Jalan Desa',
                'village_id' => $village->row_id,
                'registered_at' => '2026-07-19',
                'status' => 'active',
                'has_guarantor' => false,
                'has_business' => false,
            ], (int) $user->row_id)->row_id;
        }

        $this->actingAs($user)->post('/master-data/groups', [
            'village_id' => $village->row_id,
            'business_type_id' => DB::connection('tenant')->table('business_types')->value('row_id'),
            'activity_type_id' => DB::connection('tenant')->table('activity_types')->value('row_id'),
            'group_level_id' => DB::connection('tenant')->table('group_levels')->value('row_id'),
            'group_function_id' => DB::connection('tenant')->table('group_functions')->value('row_id'),
            'name' => 'Kelompok Makmur',
            'address' => 'Jalan Desa',
            'phone' => '081234567890',
            'established_at' => '2020-01-02',
            'status' => 'active',
            'member_ids' => $memberRowIds,
            'chair_id' => $memberRowIds[0],
            'secretary_id' => $memberRowIds[1],
            'treasurer_id' => $memberRowIds[2],
        ])->assertRedirect('/master-data/groups')->assertSessionHasNoErrors();

        self::assertSame(1, DB::connection('tenant')->table('groups')->count());
    }
}
