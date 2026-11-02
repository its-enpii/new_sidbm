<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Domain\Membership\Models\OrganizationProfile;
use App\Models\User;
use App\Support\UploadsDisk;
use App\Tenancy\Middleware\ResolveTenant;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

/**
 * Regresi SQLSTATE 1364: `organization_profiles.id` bukan auto-increment,
 * jadi upload logo / simpan identitas untuk tenant tanpa profil harus
 * mengisi `id` dari `tenant_sequences` dan tidak mengubahnya saat UPDATE.
 */
final class OrganizationProfileLogoUploadTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);
        $this->rebuildTenantTestDatabases();
        Storage::fake(UploadsDisk::name());

        // Gerbang lisensi fail-closed: rute web tenant butuh lisensi aktif.
        $this->issueActiveLicenseFor();
        $this->admin = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Admin Identitas',
            'email' => 'admin_identitas@example.test',
            'username' => 'admin_identitas',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => true,
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_upload_logo_creates_profile_with_sequence_id(): void
    {
        $this->assertSame(0, DB::connection('tenant')->table('organization_profiles')->count());

        $response = $this->actingAs($this->admin)
            ->post('/settings/logo', ['logo' => $this->fakePng()]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $row = DB::connection('tenant')->table('organization_profiles')
            ->where('tenant_id', $this->testTenant->row_id)
            ->first();

        $this->assertNotNull($row, 'Baris organization_profiles harus tersimpan.');
        $this->assertGreaterThan(0, (int) $row->id);
        $this->assertSame('tenants/'.$this->testTenant->row_id.'/logo.png', (string) $row->logo_path);
        $this->assertTrue(UploadsDisk::disk()->exists((string) $row->logo_path));
        $this->assertSame((string) $this->testTenant->name, (string) $row->legal_name);
        $this->assertNotNull($row->created_at);

        $sequence = DB::connection('tenant')->table('tenant_sequences')
            ->where('tenant_id', $this->testTenant->row_id)
            ->where('sequence_name', 'organization_profiles')
            ->first();
        $this->assertNotNull($sequence);
        $this->assertGreaterThan((int) $row->id, (int) $sequence->next_value);
    }

    public function test_upload_logo_keeps_existing_profile_id(): void
    {
        $existing = $this->createProfile(7, 'Koperasi Lama', 'Asia/Jakarta');

        $response = $this->actingAs($this->admin)
            ->post('/settings/logo', ['logo' => $this->fakePng()]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $row = DB::connection('tenant')->table('organization_profiles')->where('row_id', $existing->row_id)->first();

        $this->assertNotNull($row);
        $this->assertEquals(7, (int) $row->id);
        $this->assertSame('Koperasi Lama', (string) $row->legal_name);
        $this->assertSame('tenants/'.$this->testTenant->row_id.'/logo.png', (string) $row->logo_path);
        $this->assertSame(1, DB::connection('tenant')->table('organization_profiles')->count());
        $this->assertSame(
            $existing->created_at?->toDateTimeString(),
            Carbon::parse($row->created_at)->toDateTimeString(),
        );
    }

    public function test_update_identity_creates_profile_with_sequence_id(): void
    {
        $response = $this->actingAs($this->admin)
            ->put('/settings/identity', $this->identityPayload('Lembaga Baru'));

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $row = DB::connection('tenant')->table('organization_profiles')
            ->where('tenant_id', $this->testTenant->row_id)
            ->first();

        $this->assertNotNull($row);
        $this->assertGreaterThan(0, (int) $row->id);
        $this->assertSame('Lembaga Baru', (string) $row->legal_name);
        $this->assertSame('Asia/Jakarta', (string) $row->timezone);
        $this->assertNotNull($row->created_at);
    }

    public function test_update_identity_updates_fields_and_keeps_id(): void
    {
        $this->issueActiveLicenseFor();
        $existing = $this->createProfile(9, 'Nama Awal', 'Asia/Makassar');
        // Tanpa middleware `web` (di-stub `withoutMiddleware`), `actingAs` saja
        // tidak cukup: guard membaca ulang user dari session id request baru.
        // Tanam sesi login eksplisit supaya user benar-benar terautentikasi.
        // Simulasikan sesi browser yang sedang LOGIN: tanpa middleware `web`
        // (di-stub `withoutMiddleware`), `actingAs` menyuntik user ke guard yang
        // terikat pada REQUEST lama. Request baru membawa sesi kosong sehingga
        // guard me-reload user dari session id yang tak ada -> anonim (401).

        $response = $this->actingAs($this->admin)
            ->put('/settings/identity', $this->identityPayload('Nama Baru'));
        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $row = DB::connection('tenant')->table('organization_profiles')->where('row_id', $existing->row_id)->first();

        $this->assertNotNull($row);
        $this->assertEquals(9, (int) $row->id);
        $this->assertSame('Nama Baru', (string) $row->legal_name);
        $this->assertSame('Asia/Jakarta', (string) $row->timezone);
        $this->assertSame(1, DB::connection('tenant')->table('organization_profiles')->count());
        $this->assertSame(
            $existing->created_at?->toDateTimeString(),
            Carbon::parse($row->created_at)->toDateTimeString(),
        );
    }

    private function createProfile(int $localId, string $legalName, string $timezone): OrganizationProfile
    {
        $profile = new OrganizationProfile([
            'tenant_id' => $this->testTenant->row_id,
            'legal_name' => $legalName,
            'timezone' => $timezone,
        ]);
        $profile->id = $localId;
        $profile->save();

        return $profile->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function identityPayload(string $legalName): array
    {
        return [
            'legal_name' => $legalName,
            'short_name' => 'LB',
            'registration_number' => null,
            'tax_number' => null,
            'address' => 'Jl. Uji No. 1',
            'phone' => '08123456789',
            'email' => 'lembaga@example.test',
            'website' => null,
            'timezone' => 'Asia/Jakarta',
            'operational_start_date' => '2026-01-01',
        ];
    }

    private function fakePng(): UploadedFile
    {
        $temp = tempnam(sys_get_temp_dir(), 'lane1_logo_');
        $image = imagecreatetruecolor(24, 24);
        imagepng($image, $temp);

        return new UploadedFile($temp, 'logo.png', 'image/png', null, true);
    }
}
