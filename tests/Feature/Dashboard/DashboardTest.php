<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Lending\Models\LoanBeneficiary;
use App\Domain\Lending\Models\LoanInstallment;
use App\Domain\Lending\Models\LoanProduct;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\GroupMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class DashboardTest extends TestCase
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

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_authenticated_member_can_view_empty_dashboard(): void
    {
        $user = $this->createTenantMember();

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->has('legacy_cards', 4)
                ->where('legacy_cards.0.label', 'Pemanfaat')
                ->where('legacy_cards.0.value', 0)
                ->where('legacy_cards.1.label', 'Proposal Pinjaman')
                ->where('legacy_cards.1.value', 0)
                ->where('legacy_cards.2.label', 'Jatuh Tempo')
                ->where('legacy_cards.2.value', 0)
                ->where('legacy_cards.3.label', 'Pinjaman Tidak Layak')
                ->where('legacy_cards.3.value', 0)
                ->where('legacy_cards.2.meta.1.value', null)
                ->where('legacy_cards.2.meta.1.format', 'text')
                ->where('legacy_cards.2.meta.1.tone', 'warning-soft')
                ->has('installment_today.breakdown', 6)
                ->where('installment_today.breakdown.0.key', 'spp_pokok')
                ->where('installment_today.breakdown.1.key', 'spp_jasa')
                ->has('installment_today.detail.rows', 3)
                ->where('installment_today.total', 0)
                ->where('installment_today.detail.rows.0.label', 'Angsuran')
                ->where('installment_today.detail.rows.1.label', 'Pencairan')
                ->where('installment_today.detail.rows.2.label', 'Total')
                ->where('installment_today.breakdown.0.amount', 0)
                ->where('installment_today.breakdown.1.amount', 0)
                ->where('installment_today.detail.rows.2.spp', 0)
                ->where('installment_today.detail.rows.2.uep', 0)
                ->where('installment_today.detail.rows.2.pl', 0)
                ->has('kpi_details')
                ->where('kpi_details.pemanfaat.kelompok.total', 0)
                ->has('kpi_details.pemanfaat.kelompok.rows', 0)
                ->where('kpi_details.pinjaman.proposal.total', 0)
                ->has('kpi_details.pinjaman.proposal.rows', 0)
                ->where('kpi_details.jatuh_tempo.hari_ini.total', 0)
                ->has('kpi_details.jatuh_tempo.hari_ini.rows', 0)
                ->where('tagihan_due_date', now()->toDateString())
                ->has('income_expense_trend', 12)
                ->where('recent_journals', [])
                ->where('counts.members', 0)
                ->where('counts.groups', 0)
                ->where('counts.active_loans', 0)
                ->missing('auth.user.password')
                ->missing('auth.user.remember_token')
                ->missing('pipeline')
                ->missing('pipeline_modal')
                ->missing('pipeline_modal_key')
                ->missing('cards')
                ->missing('upcoming_due'));
    }

    public function test_dashboard_contract_keeps_legacy_detail_envelopes_tenant_scoped(): void
    {
        $user = $this->createTenantMember();

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('legacy_cards', fn ($cards): bool => count($cards) === 4)
            ->where('installment_today.breakdown', fn ($breakdown): bool => collect($breakdown)->pluck('key')->all() === [
                'spp_pokok', 'spp_jasa', 'uep_pokok', 'uep_jasa', 'pl_pokok', 'pl_jasa',
            ])
            ->where('installment_today.detail.rows', fn ($rows): bool => collect($rows)->pluck('label')->all() === ['Angsuran', 'Pencairan', 'Total'])
            ->has('kpi_details.pemanfaat.kelompok.rows')
            ->has('kpi_details.pemanfaat.pemanfaat.rows')
            ->has('kpi_details.jatuh_tempo.tagihan.rows')
            ->where('installment_today.detail.rows.2.spp', 0)
            ->where('installment_today.detail.rows.2.uep', 0)
            ->where('installment_today.detail.rows.2.pl', 0)
            ->where('installment_today.breakdown', fn ($breakdown): bool => collect($breakdown)->every(fn ($row): bool => array_key_exists('amount', $row) && ! array_key_exists('value', $row)))
        );
    }

    public function test_dashboard_due_date_preview_is_returned_for_the_current_tenant(): void
    {
        $user = $this->createTenantMember();

        $this->actingAs($user)->get('/dashboard?due_date=2026-01-15')->assertInertia(fn ($page) => $page
            ->where('tagihan_due_date', '2026-01-15')
            ->where('kpi_details.jatuh_tempo.tagihan.total', 0)
            ->where('kpi_details.jatuh_tempo.tagihan.rows', []));
    }

    public function test_dashboard_due_date_preview_changes_only_the_tagihan_bucket(): void
    {
        $user = $this->createTenantMember();

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('kpi_details.jatuh_tempo.hari_ini.total', 0)
            ->where('kpi_details.jatuh_tempo.menunggak.total', 0)
            ->where('legacy_cards.2.value', 0));

        $this->actingAs($user)->get('/dashboard?due_date=2026-01-15')->assertInertia(fn ($page) => $page
            ->where('tagihan_due_date', '2026-01-15')
            ->where('kpi_details.jatuh_tempo.hari_ini.total', 0)
            ->where('kpi_details.jatuh_tempo.menunggak.total', 0)
            ->where('legacy_cards.2.value', 0));
    }

    public function test_dashboard_seeded_kpis_are_live_and_tenant_scoped(): void
    {
        $user = $this->createTenantMember();
        $product = LoanProduct::query()->where('code', 'spp')->firstOrFail();

        foreach ([['E2E-KPI-PROPOSAL', 'draft'], ['E2E-KPI-UNFEASIBLE', 'unfeasible']] as [$number, $status]) {
            Loan::query()->create([
                'legacy_source' => 'dashboard_test',
                'loan_product_row_id' => $product->row_id,
                'loan_number' => $number,
                'proposed_at' => now()->toDateString(),
                'principal_amount' => 100_000,
                'term_months' => 1,
                'installment_method' => 'flat',
                'status' => $status,
            ]);
        }

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('legacy_cards.1.value', 1)
            ->where('legacy_cards.3.value', 1)
            ->where('kpi_details.pinjaman.proposal.total', 1)
            ->where('kpi_details.pinjaman.tidak_layak.total', 1));
    }

    public function test_dashboard_returns_member_identity_and_penalty_inclusive_due_buckets(): void
    {
        $user = $this->createTenantMember();
        $product = LoanProduct::query()->where('code', 'spp')->firstOrFail();
        $person = Person::query()->create([
            'national_identity_number' => '3273010101010099',
            'full_name' => 'Anggota Dashboard',
            'phone' => '081234567890',
        ]);
        $member = Member::query()->create([
            'member_number' => 'E2E-DASH-MEMBER',
            'person_row_id' => $person->row_id,
            'registered_at' => now()->toDateString(),
            'status' => 'active',
        ]);
        $group = Group::query()->create(['code' => 'E2E-DASH-GROUP', 'name' => 'Kelompok Dashboard', 'status' => 'active']);
        GroupMember::query()->create(['group_row_id' => $group->row_id, 'member_row_id' => $member->row_id, 'joined_at' => now()->toDateString(), 'status' => 'active']);
        $loan = Loan::query()->create([
            'legacy_source' => 'dashboard_test',
            'loan_product_row_id' => $product->row_id,
            'loan_number' => 'E2E-DUE-A',
            'proposed_at' => now()->subMonth()->toDateString(),
            'disbursed_at' => now()->subMonth(),
            'principal_amount' => 90000,
            'term_months' => 1,
            'installment_method' => 'flat',
            'status' => 'active',
        ]);
        LoanBorrower::query()->create(['loan_row_id' => $loan->row_id, 'group_row_id' => $group->row_id, 'member_row_id' => $member->row_id]);
        LoanBeneficiary::query()->create(['loan_row_id' => $loan->row_id, 'member_row_id' => $member->row_id, 'allocated_amount' => 90000]);
        LoanInstallment::query()->create([
            'loan_row_id' => $loan->row_id,
            'installment_number' => 1,
            'due_date' => now()->subDays(10)->toDateString(),
            'principal_due' => 90000,
            'interest_due' => 0,
            'penalty_due' => 16000,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertInertia(fn ($page) => $page
            ->where('kpi_details.pemanfaat.kelompok.rows.0.group_name', 'Kelompok Dashboard')
            ->where('kpi_details.pemanfaat.pemanfaat.rows.0.nik', '3273010101010099')
            ->where('kpi_details.pemanfaat.pemanfaat.rows.0.nama_anggota', 'Anggota Dashboard')
            ->where('kpi_details.jatuh_tempo.menunggak.rows.0.amount', 106000)
            ->where('kpi_details.jatuh_tempo.menunggak.total', 1)
            ->where('legacy_cards.2.meta.0.value', 1));
    }

    public function test_dashboard_installment_breakdown_classifies_all_non_installment_loan_journals_as_disbursement(): void
    {
        $user = $this->createTenantMember();
        $receivable = Account::query()->where('code', '1.1.03.01')->firstOrFail();

        $this->seedJournal('E2E-ANGSURAN-001', 'loan_installment', 'angsuran', $receivable->row_id, 0, 100_000);
        $this->seedJournal('E2E-PENCAIRAN-001', 'loan', 'pencairan', $receivable->row_id, 0, 500_000);
        $this->seedJournal('E2E-LOAN-OTHER-001', 'loan', 'reversal', $receivable->row_id, 0, 250_000);
        $this->seedJournal('E2E-LOAN-ANGSURAN-001', 'loan', 'angsuran', $receivable->row_id, 0, 999_999);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('installment_today.detail.rows.0.spp', 1099999)
            ->where('installment_today.detail.rows.1.spp', 750000)
            ->where('installment_today.detail.rows.2.spp', 1849999)
            ->where('installment_today.total', 1099999));
    }

    public function test_authenticated_user_without_membership_is_forbidden(): void
    {
        $this->createTenantMember();

        $stranger = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Stranger',
            'email' => 'stranger@example.test',
            'username' => 'stranger_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        $this->actingAs($stranger)->get('/dashboard')->assertForbidden();
    }

    private function createTenantMember(): User
    {
        $tenantDb = (string) config('database.connections.tenant.database');

        $shard = DatabaseShard::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'local',
            'name' => 'Local Shard',
            'driver' => (string) config('database.connections.tenant.driver', 'mysql'),
            'host' => (string) config('database.connections.tenant.host', '127.0.0.1'),
            'port' => (int) config('database.connections.tenant.port', 3306),
            'database_name' => $tenantDb,
            'credential_reference' => str_ends_with($tenantDb, '_test') ? 'test' : 'local',
            'placement_type' => 'shared',
            'status' => 'active',
        ]);

        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'local',
            'name' => 'Local Tenant',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
            'metadata' => ['domains' => ['localhost']],
        ]);
        $this->issueActiveLicenseFor($tenant);

        TenantPlacement::query()->create([
            'tenant_id' => $tenant->row_id,
            'shard_id' => $shard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);

        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenant->row_id,
            'name' => 'Dashboard User',
            'email' => 'dashboard@example.test',
            'username' => 'dashboard_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        TenantMembership::query()->create([
            'tenant_id' => $tenant->row_id,
            'user_id' => $user->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        Artisan::call('migrate:fresh', [
            '--database' => 'tenant',
            '--path' => 'database/migrations/shard',
            '--force' => true,
        ]);
        Artisan::call('tenancy:sync-registry', ['--shard' => 'local']);

        config(['tenancy.local_tenant' => 'local']);
        app(TenantContext::class)->initialize($tenant, $tenant->placement()->with('shard')->firstOrFail(), $shard);
        app(DefaultChartOfAccountsProvisioner::class)->ensureDefaults();
        app(TenantLoanProductProvisioner::class)->ensureDefaults();

        return $user;
    }

    private function seedJournal(string $number, string $sourceType, string $transactionType, int $accountRowId, float $debit, float $credit): void
    {
        $entry = JournalEntry::query()->create([
            'journal_number' => $number,
            'transaction_date' => now()->toDateString(),
            'sequence_number' => JournalEntry::query()->count() + 1,
            'source_type' => $sourceType,
            'transaction_type' => $transactionType,
            'description' => 'Dashboard regression fixture',
            'status' => 'posted',
            'posted_at' => now(),
        ]);

        JournalLine::query()->create([
            'journal_entry_row_id' => $entry->row_id,
            'line_number' => 1,
            'account_row_id' => $accountRowId,
            'debit' => $debit,
            'credit' => $credit,
            'description' => 'Dashboard regression fixture',
        ]);
    }
}
