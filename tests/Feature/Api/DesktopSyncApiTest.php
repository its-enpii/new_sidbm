<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class DesktopSyncApiTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;
    use IssuesTenantLicense;

    private const CLIENT_KEY = 'test-desktop-secret-token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();

        app(DefaultChartOfAccountsProvisioner::class)->ensureDefaults();
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    /* ---------------------------------------------------------------------
     | Opsi A — Desktop client credential (Bearer / X-Desktop-Key / X-API-Key)
     * ------------------------------------------------------------------- */

    public function test_client_credential_can_get_desktop_sync_status_by_tenant_code(): void
    {
        Config::set('services.desktop.api_key', self::CLIENT_KEY);

        $response = $this->withHeader('Authorization', 'Bearer '.self::CLIENT_KEY)
            ->getJson('/api/v1/desktop/sync/tenants/tenant-a/status');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('tenant.code', 'tenant-a')
            ->assertJsonPath('tenant.name', 'Tenant A')
            ->assertJsonStructure([
                'status',
                'server_time',
                'app_name',
                'app_version',
                'tenant' => [
                    'id',
                    'code',
                    'name',
                    'status',
                    'district_code',
                    'regency_code',
                    'regency_name',
                    'province_code',
                    'shard',
                ],
            ]);
    }

    public function test_client_credential_can_export_full_tenant_snapshot(): void
    {
        Config::set('services.desktop.api_key', self::CLIENT_KEY);

        $response = $this->withHeader('X-Desktop-Key', self::CLIENT_KEY)
            ->getJson('/api/v1/desktop/sync/tenants/tenant-a/snapshot');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('format', 'sidbm-desktop-snapshot-v1')
            ->assertJsonPath('type', 'full')
            ->assertJsonPath('tenant.code', 'tenant-a')
            ->assertJsonStructure([
                'status',
                'format',
                'type',
                'generated_at',
                'tenant' => ['id', 'code', 'name', 'status'],
                'meta' => [
                    'total_tables',
                    'total_records',
                    'table_counts',
                    'checksum',
                    'tables_order',
                ],
                'data' => [
                    'tenant_registry',
                    'accounts',
                ],
            ]);

        $json = $response->json();
        $this->assertNotEmpty($json['meta']['checksum']);
        $this->assertSame(64, strlen((string) $json['meta']['checksum']));
        $this->assertGreaterThan(0, $json['meta']['total_tables']);
    }

    public function test_client_credential_can_export_delta_snapshot(): void
    {
        Config::set('services.desktop.api_key', self::CLIENT_KEY);

        $response = $this->withHeader('X-API-Key', self::CLIENT_KEY)
            ->getJson('/api/v1/desktop/sync/tenants/tenant-a/delta?since=2026-01-01T00:00:00Z');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('type', 'delta')
            ->assertJsonPath('tenant.code', 'tenant-a');
    }

    public function test_client_credential_can_push_mutations(): void
    {
        Config::set('services.desktop.api_key', self::CLIENT_KEY);

        $response = $this->withHeader('Authorization', 'Bearer '.self::CLIENT_KEY)
            ->postJson('/api/v1/desktop/sync/tenants/tenant-a/push', [
                'mutations' => [],
            ]);

        // The credential is accepted (auth passed) and the request reaches payload
        // validation; an empty batch is rejected as 422 — crucially NOT 401/403.
        $this->assertContains($response->status(), [200, 422]);
        $this->assertNotContains($response->status(), [401, 403]);
    }

    /* ---------------------------------------------------------------------
     | Regression: access without any credential/session must be rejected
     * ------------------------------------------------------------------- */

    public function test_desktop_sync_rejects_anonymous_access_when_key_not_configured(): void
    {
        // Explicitly empty key (the previous insecure "dev bypass" condition).
        Config::set('services.desktop.api_key', '');

        foreach ([
            '/api/v1/desktop/sync/status?tenant=tenant-a',
            '/api/v1/desktop/sync/tenants/tenant-a/status',
            '/api/v1/desktop/sync/tenants/tenant-a/snapshot',
            '/api/v1/desktop/sync/tenants/tenant-a/delta?since=2026-01-01T00:00:00Z',
        ] as $url) {
            $this->getJson($url)->assertStatus(401)->assertJsonPath('status', 'error');
        }

        $this->postJson('/api/v1/desktop/sync/tenants/tenant-a/push', ['mutations' => []])
            ->assertStatus(401)
            ->assertJsonPath('status', 'error');
    }

    public function test_desktop_sync_rejects_anonymous_access_with_configured_key(): void
    {
        Config::set('services.desktop.api_key', self::CLIENT_KEY);

        $this->getJson('/api/v1/desktop/sync/tenants/tenant-a/status')
            ->assertStatus(401)
            ->assertJsonPath('status', 'error');
    }

    public function test_desktop_sync_rejects_invalid_token(): void
    {
        Config::set('services.desktop.api_key', self::CLIENT_KEY);

        $this->withHeader('Authorization', 'Bearer wrong-token')
            ->getJson('/api/v1/desktop/sync/tenants/tenant-a/status')
            ->assertStatus(401)
            ->assertJsonPath('status', 'error');
    }

    /* ---------------------------------------------------------------------
     | Cross-tenant isolation — client credential scoping
     * ------------------------------------------------------------------- */

    public function test_client_credential_scoped_to_allowlist_cannot_read_other_tenant(): void
    {
        [$tenantB] = $this->createSecondTenant('tenant-b', 'Tenant B');

        Config::set('services.desktop.api_key', self::CLIENT_KEY);
        Config::set('services.desktop.allowed_tenants', 'tenant-a');

        // Allowed tenant -> 200
        $this->withHeader('X-Desktop-Key', self::CLIENT_KEY)
            ->getJson('/api/v1/desktop/sync/tenants/tenant-a/status')
            ->assertOk();

        // Non-allowed tenant -> 403 (never 200 with foreign data)
        $this->withHeader('X-Desktop-Key', self::CLIENT_KEY)
            ->getJson('/api/v1/desktop/sync/tenants/tenant-b/status')
            ->assertStatus(403)
            ->assertJsonMissing(['tenant' => ['code' => $tenantB->code]]);
    }

    /* ---------------------------------------------------------------------
     | Cross-tenant isolation — authenticated user membership (Opsi B)
     * ------------------------------------------------------------------- */

    public function test_authenticated_tenant_member_can_access_own_tenant(): void
    {
        Config::set('services.desktop.api_key', '');

        $user = $this->createMemberUserForTenant($this->testTenant->row_id, 'member-a');

        $this->actingAs($user)
            ->getJson('/api/v1/desktop/sync/tenants/tenant-a/status')
            ->assertOk()
            ->assertJsonPath('tenant.code', 'tenant-a');
    }

    public function test_authenticated_user_cannot_access_foreign_tenant(): void
    {
        Config::set('services.desktop.api_key', '');

        [$tenantB, $shardB] = $this->createSecondTenant('tenant-b', 'Tenant B');
        $user = $this->createMemberUserForTenant($this->testTenant->row_id, 'member-a');

        // Point the tenant context at tenant B so any accidental fallback would be
        // obvious; the explicit ?tenant=tenant-b must still be rejected for the user.
        app(TenantContext::class)->initialize($tenantB, $tenantB->placement, $shardB);

        $this->actingAs($user)
            ->getJson('/api/v1/desktop/sync/tenants/tenant-b/status')
            ->assertStatus(403);
    }

    public function test_superadmin_can_access_any_tenant(): void
    {
        Config::set('services.desktop.api_key', '');

        $this->createSecondTenant('tenant-b', 'Tenant B');

        $superadmin = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Super Admin',
            'email' => 'super@example.test',
            'username' => 'super',
            'password' => bcrypt('password'),
            'status' => 'active',
            'tenant_id' => null,
            'is_superadmin' => true,
        ]);

        $this->actingAs($superadmin)
            ->getJson('/api/v1/desktop/sync/tenants/tenant-b/status')
            ->assertOk()
            ->assertJsonPath('tenant.code', 'tenant-b');
    }

    /* ---------------------------------------------------------------------
     | Validation / not-found (still enforced, but now post-auth)
     * ------------------------------------------------------------------- */

    public function test_delta_endpoint_validates_since_parameter(): void
    {
        Config::set('services.desktop.api_key', self::CLIENT_KEY);

        $this->withHeader('X-Desktop-Key', self::CLIENT_KEY)
            ->getJson('/api/v1/desktop/sync/tenants/tenant-a/delta')
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    public function test_returns_404_for_unknown_tenant(): void
    {
        Config::set('services.desktop.api_key', self::CLIENT_KEY);

        $this->withHeader('X-Desktop-Key', self::CLIENT_KEY)
            ->getJson('/api/v1/desktop/sync/tenants/non-existent-tenant/snapshot')
            ->assertStatus(404)
            ->assertJsonPath('status', 'error');
    }

    /* ---------------------------------------------------------------------
     | Public version-check endpoint must not leak tenant data
     * ------------------------------------------------------------------- */

    public function test_update_check_is_public_and_never_exposes_tenant_data(): void
    {
        Config::set('services.desktop.api_key', self::CLIENT_KEY);

        $response = $this->getJson('/api/v1/desktop/sync/update/check?current_version=0.0.1');

        // update/check is intentionally reachable without a credential so the app
        // can discover required updates, but it must never return tenant data.
        $response->assertOk();
        $this->assertArrayNotHasKey('tenant', $response->json());
        $this->assertArrayNotHasKey('tenant_id', $response->json());
    }

    /* ---------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------- */

    /**
     * @return array{0: Tenant, 1: DatabaseShard}
     */
    private function createSecondTenant(string $code, string $name): array
    {
        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => $code,
            'name' => $name,
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);
        $this->issueActiveLicenseFor($tenant);

        $placement = TenantPlacement::query()->create([
            'tenant_id' => $tenant->row_id,
            'shard_id' => $this->testShard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);

        $tenant->setRelation('placement', $placement->setRelation('shard', $this->testShard));

        return [$tenant, $this->testShard];
    }

    private function createMemberUserForTenant(int $tenantId, string $username): User
    {
        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => ucfirst($username),
            'email' => $username.'@example.test',
            'username' => $username,
            'password' => bcrypt('password'),
            'status' => 'active',
            'tenant_id' => $tenantId,
        ]);

        TenantMembership::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $user->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $user;
    }
}
