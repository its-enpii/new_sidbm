<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Regresi "Sistem Pinjaman ter-duplikat": halaman Settings hanya boleh
 * menampilkan produk pinjaman milik tenant aktif pada shard bersama.
 */
final class LoanProductsTenantScopeTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $admin;

    private int $otherTenantId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();

        $this->otherTenantId = (int) DB::connection('tenant')->table('tenant_registry')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'code' => 'tenant-b',
            'name' => 'Tenant B',
            'status' => 'active',
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->admin = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Admin Pinjaman',
            'email' => 'admin_pinjaman@example.test',
            'username' => 'admin_pinjaman',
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

    public function test_settings_only_lists_products_of_active_tenant(): void
    {
        $this->seedProducts((int) $this->testTenant->row_id, 100);
        $this->seedProducts($this->otherTenantId, 200);

        $response = $this->actingAs($this->admin)->get('/settings');

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Index')
            ->has('products', 3)
            ->where('products.0.code', 'PL')
            ->where('products.1.code', 'SPP')
            ->where('products.2.code', 'UEP')
        );

        $codes = collect($response->viewData('page')['props']['products'])->pluck('code')->all();
        $this->assertSame(['PL', 'SPP', 'UEP'], $codes);
        $this->assertSame(6, DB::connection('tenant')->table('loan_products')->count());
    }

    public function test_update_lending_system_cannot_touch_other_tenant_products(): void
    {
        $this->seedProducts((int) $this->testTenant->row_id, 100);
        $this->seedProducts($this->otherTenantId, 200);

        $foreign = DB::connection('tenant')->table('loan_products')
            ->where('tenant_id', $this->otherTenantId)
            ->where('code', 'SPP')
            ->first();
        $own = DB::connection('tenant')->table('loan_products')
            ->where('tenant_id', $this->testTenant->row_id)
            ->where('code', 'SPP')
            ->first();

        $this->actingAs($this->admin)->put('/settings/lending-system', [
            'products' => [
                [
                    'row_id' => $own->row_id,
                    'default_interest_rate' => 1.5,
                    'rounding_method' => 'decimal_2',
                    'default_term_months' => 12,
                    'is_active' => true,
                ],
                [
                    'row_id' => $foreign->row_id,
                    'default_interest_rate' => 9.9,
                    'rounding_method' => 'decimal_2',
                    'default_term_months' => 99,
                    'is_active' => false,
                ],
            ],
        ])->assertRedirect();

        $this->assertEqualsWithDelta(1.0, (float) DB::connection('tenant')->table('loan_products')->where('row_id', $foreign->row_id)->value('default_interest_rate'), 0.0001);
        $this->assertEqualsWithDelta(1.5, (float) DB::connection('tenant')->table('loan_products')->where('row_id', $own->row_id)->value('default_interest_rate'), 0.0001);
    }

    private function seedProducts(int $tenantId, int $idBase): void
    {
        foreach (['SPP', 'UEP', 'PL'] as $index => $code) {
            DB::connection('tenant')->table('loan_products')->insert([
                'tenant_id' => $tenantId,
                'id' => $idBase + $index,
                'public_id' => (string) Str::ulid(),
                'code' => $code,
                'name' => 'Pinjaman '.$code.' '.$tenantId,
                'interest_method' => 'flat',
                'default_interest_rate' => 1.0,
                'default_term_months' => 12,
                'borrower_scope' => 'both',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
