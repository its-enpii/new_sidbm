<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Membership\Models\Group;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class LoanShowPrintPanelTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private Group $group;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Petugas Cetak',
            'email' => 'cetak@example.test',
            'username' => 'cetak_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Cetak',
            'type' => 'village',
            'is_active' => true,
        ]);

        $this->group = Group::query()->create([
            'code' => 'KLP-CETAK',
            'name' => 'Kelompok Cetak',
            'status' => 'active',
            'organization_unit_row_id' => 1,
        ]);

        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $this->productId = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_print_column_is_only_rendered_for_post_schedule_loan_statuses(): void
    {
        $active = $this->createLoan('active');
        $proposed = $this->createLoan('proposed');

        $this->actingAs($this->user)
            ->get('/lending/loans/'.$active->row_id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Lending/Loans/Show')
                ->where('loan.status', 'active')
            );

        $this->actingAs($this->user)
            ->get('/lending/loans/'.$proposed->row_id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Lending/Loans/Show')
                ->where('loan.status', 'proposed')
            );

        $source = (string) file_get_contents(resource_path('js/Pages/Lending/Loans/Show.vue'));

        self::assertStringContainsString("v-if=\"['active', 'disbursed', 'completed', 'written_off', 'rescheduled'].includes(status)\"", $source);
        self::assertStringContainsString('lg:grid-cols-[minmax(0,1fr)_320px]', $source);
        self::assertStringContainsString('v-if="canPrintDocument && availableDocuments.length > 0"', $source);
        self::assertStringContainsString('v-for="doc in availableDocuments"', $source);
        self::assertStringNotContainsString("key: 'documents'", $source);
        self::assertStringNotContainsString("activeTab === 'documents'", $source);
    }

    private function createLoan(string $status): Loan
    {
        $loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $this->productId,
            'sequence_number' => 1,
            'loan_number' => 'PK-CETAK-'.strtoupper($status),
            'proposed_at' => '2026-02-01',
            'disbursed_at' => $status === 'active' ? '2026-02-15' : null,
            'principal_amount' => 3000000,
            'interest_rate' => 1.5,
            'term_months' => 12,
            'installment_method' => 'flat',
            'status' => $status,
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $loan->row_id,
            'group_row_id' => $this->group->row_id,
            'member_row_id' => null,
        ]);

        return $loan;
    }
}
