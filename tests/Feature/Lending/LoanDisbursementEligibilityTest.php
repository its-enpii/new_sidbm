<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Domain\Access\Services\PermissionChecker;
use App\Domain\Accounting\Models\Account;
use App\Domain\Lending\Exceptions\LoanEligibilityException;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBeneficiary;
use App\Domain\Lending\Models\LoanInstallmentTracking;
use App\Domain\Lending\Services\LoanService;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\GroupMember;
use App\Domain\Membership\Models\GroupOfficer;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class LoanDisbursementEligibilityTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private Group $group;

    private Member $chair;

    private Member $secretary;

    private Member $treasurer;

    /** @var Member[] */
    private array $beneficiaries = [];

    private Account $disbursementAccount;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Petugas Pencairan',
            'email' => 'disbursement-eligibility@example.test',
            'username' => 'disbursement_eligibility_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Induk',
            'type' => 'village',
            'is_active' => true,
        ]);

        $this->group = Group::query()->create([
            'code' => 'KLP-GATE',
            'name' => 'Kelompok Gate Pencairan',
            'status' => 'active',
            'organization_unit_row_id' => 1,
        ]);

        $this->chair = $this->createMember('Budi Ketua', '3273010203041001', 'KET-GATE');
        $this->secretary = $this->createMember('Siti Sekretaris', '3273010203041002', 'SEK-GATE');
        $this->treasurer = $this->createMember('Andi Bendahara', '3273010203041003', 'BEN-GATE');
        $this->beneficiaries = [
            $this->createMember('Dewi Pemanfaat', '3273010203041004', 'ANG-GATE1'),
            $this->createMember('Eka Pemanfaat', '3273010203041005', 'ANG-GATE2'),
            $this->createMember('Fajar Pemanfaat', '3273010203041006', 'ANG-GATE3'),
        ];

        GroupOfficer::query()->create(['group_row_id' => $this->group->row_id, 'member_row_id' => $this->chair->row_id, 'position' => 'chair', 'started_at' => '2026-01-01']);
        GroupOfficer::query()->create(['group_row_id' => $this->group->row_id, 'member_row_id' => $this->secretary->row_id, 'position' => 'secretary', 'started_at' => '2026-01-01']);
        GroupOfficer::query()->create(['group_row_id' => $this->group->row_id, 'member_row_id' => $this->treasurer->row_id, 'position' => 'treasurer', 'started_at' => '2026-01-01']);

        foreach ([$this->chair, $this->secretary, $this->treasurer, ...$this->beneficiaries] as $member) {
            GroupMember::query()->create([
                'group_row_id' => $this->group->row_id,
                'member_row_id' => $member->row_id,
                'joined_at' => '2026-01-01',
                'status' => 'active',
            ]);
        }

        app(DefaultChartOfAccountsProvisioner::class)->ensureDefaults();
        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $this->productId = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');

        $this->disbursementAccount = Account::query()->create([
            'code' => '1.1.01',
            'name' => 'Kas Pencairan',
            'account_type' => 'asset',
            'normal_balance' => 'D',
            'level' => 3,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $this->ensureReceivableAccounts();
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_disburse_blocked_when_beneficiary_has_open_loan(): void
    {
        $first = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($first);

        $second = $this->waitingLoan([$this->beneficiaries[0]]);
        $beneficiaryCount = LoanBeneficiary::query()->where('loan_row_id', $second->row_id)->count();

        try {
            $this->disburse($second);
            self::fail('Pencairan seharusnya ditolak.');
        } catch (LoanEligibilityException $exception) {
            self::assertSame(LoanEligibilityException::MEMBER_HAS_OPEN_LOAN, $exception->reasonCode());
            self::assertNotEmpty($exception->blockers());
            self::assertSame('member', $exception->blockers()[0]['type']);
        }

        self::assertSame('waiting', $second->fresh()->status);
        self::assertSame($beneficiaryCount, LoanBeneficiary::query()->where('loan_row_id', $second->row_id)->count());
    }

    public function test_disburse_allowed_after_other_loan_completed(): void
    {
        $first = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($first);
        $first->update(['status' => 'completed', 'completed_at' => now()->toDateString()]);

        $second = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($second);

        self::assertSame('active', $second->fresh()->status);
    }

    public function test_disburse_blocked_when_group_has_open_loan(): void
    {
        $first = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($first);

        $second = $this->waitingLoan([$this->beneficiaries[1]]);

        try {
            $this->disburse($second);
            self::fail('Pencairan seharusnya ditolak oleh kewajiban kelompok.');
        } catch (LoanEligibilityException $exception) {
            self::assertSame(LoanEligibilityException::GROUP_HAS_OPEN_LOAN, $exception->reasonCode());
            self::assertSame('group', $exception->blockers()[0]['type']);
            self::assertContains($this->group->name, $exception->blockers()[0]['group_names']);
        }

        self::assertSame('waiting', $second->fresh()->status);
    }

    public function test_completed_and_written_off_loans_do_not_block(): void
    {
        $completed = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($completed);
        $completed->update(['status' => 'completed', 'completed_at' => now()->toDateString()]);

        $writtenOff = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($writtenOff);
        $writtenOff->update(['status' => 'written_off', 'completed_at' => now()->toDateString()]);

        $second = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($second);

        self::assertSame('active', $second->fresh()->status);
    }

    public function test_settled_beneficiary_on_open_loan_does_not_block(): void
    {
        $first = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($first);

        $beneficiary = LoanBeneficiary::query()
            ->where('loan_row_id', $first->row_id)
            ->where('member_row_id', $this->beneficiaries[0]->row_id)
            ->firstOrFail();

        LoanInstallmentTracking::query()->create([
            'loan_row_id' => $first->row_id,
            'installment_number' => 0,
            'member_row_id' => $beneficiary->member_row_id,
            'principal_paid' => $beneficiary->allocated_amount,
            'interest_paid' => 0,
            'penalty_paid' => 0,
            'journal_entry_row_id' => null,
            'recorded_at' => now(),
        ]);

        $second = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($second);

        self::assertSame('active', $second->fresh()->status);
    }

    public function test_eligibility_endpoint_reports_blockers(): void
    {
        $first = $this->waitingLoan([$this->beneficiaries[0]]);
        $this->disburse($first);

        $second = $this->waitingLoan([$this->beneficiaries[0]]);

        $response = $this->actingAs($this->user)
            ->getJson('/lending/loans/'.$second->row_id.'/disbursement-eligibility')
            ->assertOk()
            ->assertJson([
                'blocked' => true,
            ]);

        $blockers = $response->json('blockers');
        self::assertNotEmpty($blockers);
        self::assertContains((int) $first->row_id, collect($blockers)->flatMap(fn (array $blocker) => $blocker['loans'] ?? [])->pluck('row_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_eligibility_endpoint_requires_disbursement_permission(): void
    {
        $loan = $this->waitingLoan([$this->beneficiaries[0]]);

        $viewer = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Viewer Pencairan',
            'email' => 'viewer-disbursement@example.test',
            'username' => 'viewer_disbursement_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        $checker = app(PermissionChecker::class);
        $checker->ensureSystemRoles();
        $checker->assignRole($viewer, 'viewer');

        $this->actingAs($viewer)
            ->getJson('/lending/loans/'.$loan->row_id.'/disbursement-eligibility')
            ->assertForbidden();
    }

    /**
     * @param  Member[]  $beneficiaries
     */
    private function waitingLoan(array $beneficiaries): Loan
    {
        $loan = app(LoanService::class)->createProposal([
            'loan_product_id' => $this->productId,
            'group_id' => $this->group->row_id,
            'proposed_at' => '2026-07-20',
            'principal_amount' => 6000000,
            'service_rate_total' => 9.0,
            'term_months' => 6,
            'installment_method' => 'flat',
            'principal_frequency' => 'monthly',
            'interest_frequency' => 'monthly',
            'chair_id' => $this->chair->row_id,
            'secretary_id' => $this->secretary->row_id,
            'treasurer_id' => $this->treasurer->row_id,
            'beneficiary_ids' => array_map(fn (Member $member): int => (int) $member->row_id, $beneficiaries),
        ], (int) $this->user->row_id);

        app(LoanService::class)->verify($loan, [
            'verified_at' => '2026-07-20',
            'verification_amount' => $loan->principal_amount,
            'verification_notes' => 'Verifikasi OK.',
        ], (int) $this->user->row_id);

        $loan->refresh();
        $allocations = $loan->beneficiaries->map(fn (LoanBeneficiary $beneficiary): array => [
            'member_row_id' => $beneficiary->member_row_id,
            'allocated_amount' => round(((float) $loan->principal_amount) / $loan->beneficiaries->count(), 2),
        ])->all();

        app(LoanService::class)->approve($loan, [
            'approved_at' => '2026-07-21',
            'planned_disbursed_at' => '2026-07-25',
            'allocated_principal' => 6000000,
            'beneficiaries' => $allocations,
        ], (int) $this->user->row_id);

        return $loan->fresh(['beneficiaries', 'product']);
    }

    private function disburse(Loan $loan): Loan
    {
        return app(LoanService::class)->disburse($loan, [
            'disbursed_at' => now()->toDateString(),
            'disbursement_account_row_id' => $this->disbursementAccount->row_id,
            'disbursement_notes' => 'Pencairan uji gate.',
        ], (int) $this->user->row_id);
    }

    private function ensureReceivableAccounts(): void
    {
        foreach ([
            ['code' => '1.1.03.01', 'name' => 'Piutang SPP'],
            ['code' => '1.1.04.01', 'name' => 'Cadangan Kerugian SPP'],
        ] as $row) {
            Account::query()->firstOrCreate(
                ['code' => $row['code']],
                [
                    'name' => $row['name'],
                    'account_type' => 'asset',
                    'normal_balance' => 'D',
                    'level' => 4,
                    'is_postable' => true,
                    'is_active' => true,
                ],
            );
        }
    }

    private function createMember(string $name, string $nik, string $memberNumber): Member
    {
        $person = Person::query()->create([
            'national_identity_number' => $nik,
            'full_name' => $name,
            'gender' => 'L',
        ]);

        return Member::query()->create([
            'person_row_id' => $person->row_id,
            'organization_unit_row_id' => 1,
            'member_number' => $memberNumber,
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);
    }
}
