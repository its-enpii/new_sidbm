<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBeneficiary;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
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

final class LoanReturnToTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private Group $group;

    private Member $member;

    private Loan $loan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Petugas Kembali',
            'email' => 'kembali@example.test',
            'username' => 'kembali_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Kembali',
            'type' => 'village',
            'is_active' => true,
        ]);

        $person = Person::query()->create([
            'full_name' => 'Anggota Kembali',
            'national_identity_number' => '3273010203040199',
            'gender' => 'P',
            'phone' => '08123456780',
        ]);

        $this->member = Member::query()->create([
            'person_row_id' => $person->row_id,
            'member_number' => 'M-BACK-1',
            'organization_unit_row_id' => 1,
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);

        $this->group = Group::query()->create([
            'code' => 'KLP-BACK',
            'name' => 'Kelompok Kembali',
            'status' => 'active',
            'organization_unit_row_id' => 1,
        ]);

        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $productId = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');

        $this->loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $productId,
            'sequence_number' => 1,
            'loan_number' => 'PK-BACK-1',
            'proposed_at' => '2026-02-01',
            'disbursed_at' => '2026-02-15',
            'principal_amount' => 3000000,
            'interest_rate' => 1.5,
            'term_months' => 12,
            'installment_method' => 'flat',
            'status' => 'active',
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $this->loan->row_id,
            'group_row_id' => $this->group->row_id,
            'member_row_id' => null,
        ]);

        LoanBeneficiary::query()->create([
            'loan_row_id' => $this->loan->row_id,
            'member_row_id' => $this->member->row_id,
            'allocated_amount' => 1000000,
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_loan_detail_forwards_valid_internal_return_target(): void
    {
        $returnTo = '/master-data/groups/5';

        $this->actingAs($this->user)
            ->get('/lending/loans/'.$this->loan->row_id.'?from='.rawurlencode($returnTo))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Lending/Loans/Show')
                ->where('return_to', $returnTo)
            );
    }

    public function test_loan_detail_rejects_protocol_relative_return_target(): void
    {
        $this->actingAs($this->user)
            ->get('/lending/loans/'.$this->loan->row_id.'?from='.rawurlencode('//evil.example/x'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Lending/Loans/Show')
                ->where('return_to', null)
            );
    }

    public function test_loan_detail_has_null_return_target_without_from(): void
    {
        $this->actingAs($this->user)
            ->get('/lending/loans/'.$this->loan->row_id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Lending/Loans/Show')
                ->where('return_to', null)
            );
    }

    public function test_group_loan_history_links_back_to_group_detail(): void
    {
        $from = '/master-data/groups/'.$this->group->row_id;

        $this->actingAs($this->user)
            ->get('/master-data/groups/'.$this->group->row_id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MasterData/Groups/Show')
                ->has('loans', 1)
                ->where('loans.0.href', '/lending/loans/'.$this->loan->row_id.'?from='.rawurlencode($from))
            );
    }

    public function test_member_loan_history_links_back_to_member_detail(): void
    {
        $from = '/master-data/members/'.$this->member->row_id;

        $this->actingAs($this->user)
            ->get('/master-data/members/'.$this->member->row_id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('MasterData/Members/Show')
                ->has('loans', 1)
                ->where('loans.0.href', '/lending/loans/'.$this->loan->row_id.'?from='.rawurlencode($from))
            );
    }
}
