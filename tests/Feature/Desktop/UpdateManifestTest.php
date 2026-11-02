<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use App\Domain\Desktop\Services\UpdateManifestService;
use App\Models\Platform\Invoice;
use App\Models\Platform\Tenant;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\AuthenticatesDesktopClient;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class UpdateManifestTest extends TestCase
{
    use AuthenticatesDesktopClient;
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->configureDesktopClientKey();
        $this->tenant = $this->testTenant;

        config([
            'desktop-update.latest_version' => '1.2.0',
            'desktop-update.min_version' => '1.1.0',
            'desktop-update.download_url' => 'https://github.com/its-enpii/new_sidbm/releases/latest/download/SIDBM-Setup.exe',
            'desktop-update.release_notes_url' => 'https://github.com/its-enpii/new_sidbm/releases/latest',
            'desktop-update.sha512' => 'test-sha512',
        ]);
    }

    public function test_update_check_reports_available_update_and_manifest(): void
    {

        $this->getJson('/api/v1/desktop/sync/update/check?platform=win&current_version=1.1.0')
            ->assertOk()
            ->assertJson([
                'update_available' => true,
                'latest_version' => '1.2.0',
                'current_version' => '1.1.0',
                'min_supported_version' => '1.1.0',
                'force_update' => false,
                'download_url' => 'https://github.com/its-enpii/new_sidbm/releases/latest/download/SIDBM-Setup.exe',
                'release_notes_url' => 'https://github.com/its-enpii/new_sidbm/releases/latest',
                'sha512' => 'test-sha512',
                'subscription' => [
                    'blocked' => false,
                ],
            ]);
    }

    public function test_update_check_detects_force_update_for_outdated_minimum(): void
    {

        $this->getJson('/api/v1/desktop/sync/update/check?current_version=1.0.0')
            ->assertOk()
            ->assertJsonPath('update_available', true)
            ->assertJsonPath('force_update', true);
    }

    public function test_update_check_reports_no_update_when_current_is_latest(): void
    {

        $this->getJson('/api/v1/desktop/sync/update/check?current_version=1.2.0')
            ->assertOk()
            ->assertJsonPath('update_available', false)
            ->assertJsonPath('force_update', false);
    }

    public function test_sync_status_contains_configured_server_version_and_update_summary(): void
    {
        config(['desktop-update.server_version' => '2.3.4']);

        $this->getDesktopJson('/api/v1/desktop/sync/tenants/tenant-a/status?current_version=1.0.0')
            ->assertOk()
            ->assertJsonPath('app_version', '2.3.4')
            ->assertJsonPath('update.update_available', true)
            ->assertJsonPath('update.latest_version', '1.2.0')
            ->assertJsonPath('update.force_update', true);
    }

    public function test_desktop_push_rejects_old_client_with_header(): void
    {
        DB::connection('tenant')->table('business_types')->insert([
            'id' => 11,
            'tenant_id' => 1,
            'code' => 'OUTDATED',
            'name' => 'Old Client',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeaders(['X-App-Version' => '1.0.0'] + $this->desktopClientHeaders())
            ->postJson('/api/v1/desktop/sync/tenants/tenant-a/push', [
                'mutations' => [
                    [
                        'mutation_uuid' => (string) Str::uuid(),
                        'table_name' => 'business_types',
                        'operation' => 'update',
                        'row_public_id' => 11,
                        'payload' => ['id' => 11, 'name' => 'Blocked Client'],
                        'client_updated_at' => '2026-09-02T10:00:00Z',
                    ],
                ],
                'last_pulled_at' => null,
            ])
            ->assertStatus(426)
            ->assertJsonPath('code', 'CLIENT_OUTDATED')
            ->assertJsonPath('min_supported_version', '1.1.0');

        $this->assertDatabaseHas('business_types', [
            'id' => 11,
            'name' => 'Old Client',
        ], 'tenant');
    }

    public function test_desktop_push_runs_normally_without_version_header(): void
    {
        $mutation = [
            'mutation_uuid' => (string) Str::uuid(),
            'table_name' => 'business_types',
            'operation' => 'update',
            'row_public_id' => 11,
            'payload' => ['id' => 11],
            'client_updated_at' => '2026-09-02T10:00:00Z',
        ];

        $this->postDesktopJson('/api/v1/desktop/sync/tenants/tenant-a/push', [
            'mutations' => [$mutation],
        ])->assertOk();
    }

    public function test_public_update_check_never_leaks_tenant_subscription_state(): void
    {
        // Lisensi tenant dicabut → status tenant terblokir...
        $this->issueActiveLicenseFor()->forceFill(['is_active' => false])->save();

        // ...tetapi endpoint *publik* update/check tidak boleh membocorkannya,
        // bahkan bila pemanggil menyebut tenant secara eksplisit.
        $response = $this->getJson('/api/v1/desktop/sync/update/check?current_version=1.2.0&tenant=tenant-a');

        $response->assertOk()
            ->assertJsonPath('subscription.blocked', false)
            ->assertJsonPath('subscription.reason', null)
            ->assertJsonPath('subscription.invoice_number', null);

        $this->assertArrayNotHasKey('tenant', $response->json());
        $this->assertArrayNotHasKey('tenant_id', $response->json());

        // Gerbang lisensi tenant hanya tersedia di endpoint status ber-otorisasi.
        $this->getDesktopJson('/api/v1/desktop/sync/tenants/tenant-a/status?current_version=1.2.0')
            ->assertOk()
            ->assertJsonPath('subscription.blocked', true)
            ->assertJsonPath('subscription.reason', 'license_inactive')
            ->assertJsonPath('subscription.invoice_number', null);
    }

    public function test_desktop_sync_status_requires_credential(): void
    {
        config()->set('services.desktop.api_key', '');

        $this->getJson('/api/v1/desktop/sync/tenants/tenant-a/status')
            ->assertStatus(401)
            ->assertJsonPath('status', 'error');
    }

    public function test_manifest_service_normalizes_and_compares_versions(): void
    {
        $manifest = app(UpdateManifestService::class)->manifest(' v1.1.0 ');

        $this->assertSame('1.1.0', $manifest['current_version']);
        $this->assertTrue($manifest['update_available']);
        $this->assertFalse($manifest['force_update']);
    }

    private function createInvoice(array $attributes): void
    {
        Invoice::query()->create(array_merge([
            'public_id' => (string) Str::ulid(),
            'number' => 'INV-UPDATE',
            'tenant_id' => $this->tenant->row_id,
            'purpose' => 'support',
            'status' => 'issued',
            'amount' => 500000,
            'amount_paid' => 0,
            'currency' => 'IDR',
            'blocks_access' => false,
        ], $attributes));
    }
}
