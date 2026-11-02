<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Domain\Billing\Services\SubscriptionGateService;
use App\Domain\Features\Services\FeatureAccessService;
use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Invoice;
use App\Models\Platform\License;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class InvoiceBlockingTest extends TestCase
{
    use IssuesTenantLicense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);

        Artisan::call('migrate:fresh', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);
    }

    public function test_superadmin_can_create_invoice_with_blocks_access_flag(): void
    {
        $superadmin = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Super Admin',
            'email' => 'superadmin@example.test',
            'username' => 'superadmin_block',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => true,
        ]);

        [$tenantUser, $tenant] = $this->createTenantWithUser('block_tenant_1');

        $response = $this->actingAs($superadmin)->post('/admin/invoices', [
            'tenant_id' => $tenant->row_id,
            'purpose' => 'setup',
            'amount' => 500000,
            'currency' => 'IDR',
            'due_at' => now()->addDays(7)->toDateString(),
            'description' => 'Biaya Setup Server & Training',
            'status' => 'issued',
            'blocks_access' => true,
        ]);

        $response->assertRedirect();

        $invoice = Invoice::query()->where('tenant_id', $tenant->row_id)->first();
        $this->assertNotNull($invoice);
        $this->assertTrue((bool) $invoice->blocks_access);
        $this->assertSame('Biaya Setup Server & Training', $invoice->description);
    }

    public function test_superadmin_can_toggle_blocking_option_on_invoice(): void
    {
        $superadmin = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Super Admin',
            'email' => 'superadmin2@example.test',
            'username' => 'superadmin_toggle',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => true,
        ]);

        [$tenantUser, $tenant] = $this->createTenantWithUser('block_tenant_2');

        $invoice = Invoice::query()->create([
            'public_id' => (string) Str::ulid(),
            'number' => 'INV-BLOCK-TOGGLE',
            'tenant_id' => $tenant->row_id,
            'purpose' => 'other',
            'status' => 'issued',
            'amount' => 300000,
            'amount_paid' => 0,
            'currency' => 'IDR',
            'blocks_access' => false,
        ]);

        $this->assertFalse((bool) $invoice->blocks_access);

        // Toggle to true
        $this->actingAs($superadmin)
            ->post("/admin/invoices/{$invoice->row_id}/toggle-blocking")
            ->assertRedirect();

        $invoice->refresh();
        $this->assertTrue((bool) $invoice->blocks_access);

        // Toggle back to false
        $this->actingAs($superadmin)
            ->post("/admin/invoices/{$invoice->row_id}/toggle-blocking")
            ->assertRedirect();

        $invoice->refresh();
        $this->assertFalse((bool) $invoice->blocks_access);
    }

    /**
     * BRIEF-f17-w4a: gerbang rute operasional kini memakai LISENSI, bukan
     * tagihan. Tagihan `blocks_access` tetap tercatat untuk penagihan
     * (SubscriptionGateService) tetapi TIDAK mengunci rute.
     */
    public function test_tenant_with_blocking_invoice_keeps_operational_access_while_licensed(): void
    {
        [$tenantUser, $tenant] = $this->createTenantWithUser('block_tenant_3');
        $this->issueActiveLicenseFor($tenant);

        $invoice = Invoice::query()->create([
            'public_id' => (string) Str::ulid(),
            'number' => 'INV-MUST-PAY',
            'tenant_id' => $tenant->row_id,
            'purpose' => 'support',
            'status' => 'issued',
            'amount' => 750000,
            'amount_paid' => 0,
            'currency' => 'IDR',
            'due_at' => now()->addDays(3)->toDateString(),
            'description' => 'Biaya Maintenance Tahunan',
            'blocks_access' => true,
        ]);

        $this->assertTrue(app(SubscriptionGateService::class)->check((int) $tenant->row_id)['blocked']);

        $this->actingAs($tenantUser)
            ->get('/dashboard')
            ->assertOk();

        // Halaman tagihan tetap dapat dibuka langsung.
        $this->actingAs($tenantUser)
            ->get("/billing/invoices/{$invoice->row_id}")
            ->assertOk();
    }

    public function test_tenant_without_license_receives_403_on_json_operational_requests(): void
    {
        [$tenantUser] = $this->createTenantWithUser('block_tenant_4');

        $response = $this->actingAs($tenantUser)
            ->getJson('/dashboard');

        $response->assertStatus(403);
        $response->assertJson([
            'status' => 'license_inactive',
        ]);
    }

    public function test_tenant_with_blocking_invoice_can_still_access_billing_routes_and_logout(): void
    {
        [$tenantUser, $tenant] = $this->createTenantWithUser('block_tenant_5');
        $this->issueActiveLicenseFor($tenant);

        $invoice = Invoice::query()->create([
            'public_id' => (string) Str::ulid(),
            'number' => 'INV-ALLOWED-BILLING',
            'tenant_id' => $tenant->row_id,
            'purpose' => 'other',
            'status' => 'issued',
            'amount' => 200000,
            'amount_paid' => 0,
            'currency' => 'IDR',
            'blocks_access' => true,
        ]);

        $this->actingAs($tenantUser)
            ->get('/billing/invoices')
            ->assertOk();

        $this->actingAs($tenantUser)
            ->get("/billing/invoices/{$invoice->row_id}")
            ->assertOk();

        $this->actingAs($tenantUser)
            ->get('/profile')
            ->assertOk();

        $this->actingAs($tenantUser)
            ->post('/logout')
            ->assertRedirect();
    }

    public function test_renewing_license_restores_operational_access(): void
    {
        [$tenantUser, $tenant] = $this->createTenantWithUser('block_tenant_6');

        $this->issueActiveLicenseFor($tenant);
        License::query()->update(['is_active' => false]);
        $this->assertFalse(app(FeatureAccessService::class)->resolveLicense((int) $tenant->row_id));

        $this->actingAs($tenantUser)->get('/dashboard')->assertRedirect();

        $this->issueActiveLicenseFor($tenant);

        $this->actingAs($tenantUser)
            ->get('/dashboard')
            ->assertOk();
    }

    public function test_invoice_without_blocks_access_does_not_block_operational_routes(): void
    {
        [$tenantUser, $tenant] = $this->createTenantWithUser('block_tenant_7');
        $this->issueActiveLicenseFor($tenant);

        Invoice::query()->create([
            'public_id' => (string) Str::ulid(),
            'number' => 'INV-NO-BLOCK',
            'tenant_id' => $tenant->row_id,
            'purpose' => 'training',
            'status' => 'issued',
            'amount' => 1000000,
            'amount_paid' => 0,
            'currency' => 'IDR',
            'blocks_access' => false,
        ]);

        $this->actingAs($tenantUser)
            ->get('/dashboard')
            ->assertOk();

        $this->assertFalse(app(SubscriptionGateService::class)->check((int) $tenant->row_id)['blocked']);
    }

    /**
     * @return array{0: User, 1: Tenant}
     */
    private function createTenantWithUser(string $code): array
    {
        $shard = DatabaseShard::query()->firstOrCreate(
            ['code' => 'local'],
            [
                'public_id' => (string) Str::ulid(),
                'name' => 'Local Shard',
                'driver' => (string) config('database.connections.tenant.driver', 'mysql'),
                'host' => 'mysql',
                'port' => 3306,
                'database_name' => (string) config('database.connections.tenant.database'),
                'credential_reference' => 'local',
                'placement_type' => 'shared',
                'status' => 'active',
            ],
        );

        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => $code,
            'name' => strtoupper($code).' Tenant',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
            'metadata' => ['domains' => ['localhost']],
        ]);

        TenantPlacement::query()->create([
            'tenant_id' => $tenant->row_id,
            'shard_id' => $shard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);

        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Invoice Test User',
            'email' => Str::lower((string) Str::ulid()).'@example.test',
            'username' => 'inv_'.Str::lower(Str::random(8)),
            'password' => 'password',
            'status' => 'active',
            'tenant_id' => $tenant->row_id,
        ]);

        TenantMembership::query()->create([
            'tenant_id' => $tenant->row_id,
            'user_id' => $user->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        config(['tenancy.local_tenant' => $code]);

        return [$user, $tenant];
    }
}
