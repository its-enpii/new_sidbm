<?php

declare(strict_types=1);

namespace Tests\Feature\Budgeting;

use App\Domain\Accounting\Models\Account;
use App\Domain\Budgeting\Models\BudgetLine;
use App\Domain\Budgeting\Services\BudgetService;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Brief #41 — E-Budgeting menulis 0 baris tanpa pesan error.
 *
 * Akar: frontend memakai `form.put()` ke route `Route::post('/{year}/{month}')`
 * sehingga Laravel mengembalikan 405 Method Not Allowed dan `BudgetController@save`
 * tak pernah dijalankan (0 baris di `budget_lines`). Tes di bawah WAJIB gagal
 * sebelum perbaikan (PUT 405) dan lulus sesudah (PUT diterima).
 */
final class BudgetingTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private Account $revenue;

    private Account $expense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Bendahara',
            'email' => 'bendahara@example.test',
            'username' => 'bendahara',
            'password' => 'password',
            'status' => 'active',
        ]);

        $this->revenue = Account::query()->create([
            'code' => '4.1.02.01',
            'name' => 'Pendapatan Dividen',
            'account_type' => 'revenue',
            'normal_balance' => 'C',
            'level' => 3,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $this->expense = Account::query()->create([
            'code' => '5.1.02.01',
            'name' => 'Beban Operasional',
            'account_type' => 'expense',
            'normal_balance' => 'D',
            'level' => 3,
            'is_postable' => true,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_put_saves_budget_month_lines(): void
    {
        $response = $this->actingAs($this->user)->put('/budgeting/2026/9', [
            'amounts' => [
                (string) $this->revenue->row_id => 1234567,
                (string) $this->expense->row_id => '',
            ],
        ]);

        $response->assertRedirect('/budgeting?year=2026&month=9');

        $this->assertSame(1, BudgetLine::query()->count());
        $line = BudgetLine::query()->firstOrFail();
        $this->assertSame((int) $this->revenue->row_id, (int) $line->account_row_id);
        $this->assertEqualsWithDelta(1234567.0, (float) $line->amount, 0.001);
        $this->assertSame(9, (int) $line->fiscal_month);
        $this->assertSame((int) $this->testTenant->row_id, (int) $line->tenant_id);
    }

    public function test_post_also_saves_budget_month_lines(): void
    {
        // POST tetap didukung agar klien lama / bundle yang belum di-rebuild tetap jalan.
        $this->actingAs($this->user)->post('/budgeting/2026/9', [
            'amounts' => [(string) $this->revenue->row_id => 500000],
        ])->assertRedirect();

        $this->assertSame(1, BudgetLine::query()->count());
    }

    public function test_month_sheet_reloads_saved_value(): void
    {
        $this->actingAs($this->user)->put('/budgeting/2026/9', [
            'amounts' => [(string) $this->revenue->row_id => 1234567],
        ]);

        $this->actingAs($this->user)
            ->get('/budgeting?year=2026&month=9')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Budgeting/Index')
                ->where('sheet.groups.0.accounts.0.amount', 1234567)
            );
    }

    public function test_second_save_replaces_previous_month_lines(): void
    {
        $this->actingAs($this->user)->put('/budgeting/2026/9', [
            'amounts' => [
                (string) $this->revenue->row_id => 1000,
                (string) $this->expense->row_id => 2000,
            ],
        ]);
        $this->assertSame(2, BudgetLine::query()->count());

        $this->actingAs($this->user)->put('/budgeting/2026/9', [
            'amounts' => [
                (string) $this->revenue->row_id => 7000,
                (string) $this->expense->row_id => '',
            ],
        ]);

        $this->assertSame(1, BudgetLine::query()->count());
        $this->assertEqualsWithDelta(7000.0, (float) BudgetLine::query()->firstOrFail()->amount, 0.001);
    }

    public function test_values_but_zero_rows_saved_is_a_visible_error(): void
    {
        // Nominal berisi, tetapi key akun BUKAN milik tenant aktif -> tanpa rail
        // ini controller akan menyapa "disimpan (0 akun)" (sukses palsu).
        $foreignAccount = Account::query()->create([
            'code' => '4.9.99.99',
            'name' => 'Akun Asing',
            'account_type' => 'revenue',
            'normal_balance' => 'C',
            'level' => 3,
            'is_postable' => false, // bukan akun budgetable -> dibuang
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user)->from('/budgeting?year=2026&month=9')->put('/budgeting/2026/9', [
            'amounts' => [(string) $foreignAccount->row_id => 1234567],
        ]);

        $response->assertSessionHas('error');
        $response->assertSessionHasNoErrors(); // bukan validasi, tapi guard bisnis
        $this->assertSame(0, BudgetLine::query()->count());
    }

    public function test_zero_rows_with_only_empty_values_is_allowed(): void
    {
        // Mengosongkan seluruh input = sah; tidak boleh dianggap error.
        $this->actingAs($this->user)->put('/budgeting/2026/9', [
            'amounts' => [
                (string) $this->revenue->row_id => '',
                (string) $this->expense->row_id => '',
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, BudgetLine::query()->count());
    }

    public function test_budget_lines_are_isolated_between_tenants(): void
    {
        $this->actingAs($this->user)->put('/budgeting/2026/9', [
            'amounts' => [(string) $this->revenue->row_id => 1234567],
        ]);
        $this->assertSame(1, BudgetLine::query()->count());

        // Tenant B: tenant lain di shard yang sama, akun asing milik tenant B.
        $tenantB = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'tenant-b',
            'name' => 'Tenant B',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);
        $this->issueActiveLicenseFor($tenantB);
        DB::connection('tenant')->table('tenant_registry')->insert([
            'id' => $tenantB->row_id,
            'public_id' => $tenantB->public_id,
            'code' => $tenantB->code,
            'name' => $tenantB->name,
            'status' => 'active',
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $placementB = TenantPlacement::query()->create([
            'tenant_id' => $tenantB->row_id,
            'shard_id' => $this->testShard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);

        app(TenantContext::class)->initialize($tenantB, $placementB, $this->testShard);

        // Tenant B belum punya baris anggaran apa pun.
        $this->assertSame(0, BudgetLine::query()->count());

        // Budget tahun yang di-ensure untuk tenant B bukan milik tenant A.
        $budgetB = app(BudgetService::class)->ensureForYear(2026);
        $this->assertSame((int) $tenantB->row_id, (int) $budgetB->tenant_id);
        $this->assertNotSame(1, (int) $budgetB->row_id);

        app(TenantContext::class)->initialize($this->testTenant, $this->testPlacement, $this->testShard);
        $budgetA = app(BudgetService::class)->ensureForYear(2026);
        $this->assertSame((int) $this->testTenant->row_id, (int) $budgetA->tenant_id);
        $this->assertSame(1, BudgetLine::query()->count());
    }
}
