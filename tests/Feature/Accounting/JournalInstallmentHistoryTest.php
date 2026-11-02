<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\OrganizationProfile;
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

/**
 * Riwayat angsuran harus bersumber dari loan_payments (pembayaran riil),
 * bukan dari journal_entries.source_type='loan_installment' yang tidak pernah terisi.
 */
final class JournalInstallmentHistoryTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private int $productId;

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
            'name' => 'Kasir Angsuran',
            'email' => 'angsuran@example.test',
            'username' => 'angsuran_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        $village = OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Sukamaju',
            'type' => 'village',
            'is_active' => true,
        ]);

        $this->group = Group::query()->create([
            'code' => 'KLP-HIST',
            'name' => 'Kelompok Mawar',
            'status' => 'active',
            'organization_unit_row_id' => $village->row_id,
        ]);

        $ketuaPerson = Person::query()->create([
            'national_identity_number' => '3507010101900011',
            'full_name' => 'Ketua Siti',
            'gender' => 'P',
        ]);
        $ketua = Member::query()->create([
            'person_row_id' => $ketuaPerson->row_id,
            'organization_unit_row_id' => $village->row_id,
            'member_number' => 'MBR-K01',
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);

        $borrowerPerson = Person::query()->create([
            'national_identity_number' => '3507010101900012',
            'full_name' => 'Peminjam Budi',
            'gender' => 'L',
        ]);
        $this->member = Member::query()->create([
            'person_row_id' => $borrowerPerson->row_id,
            'organization_unit_row_id' => $village->row_id,
            'member_number' => 'MBR-A01',
            'registered_at' => '2026-01-01',
            'status' => 'active',
        ]);

        DB::connection('tenant')->table('group_officers')->insert([
            'tenant_id' => $this->testTenant->row_id,
            'id' => 1,
            'group_row_id' => $this->group->row_id,
            'member_row_id' => $ketua->row_id,
            'position' => 'chair',
            'started_at' => '2026-01-01',
            'ended_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        OrganizationProfile::query()->create([
            'id' => 1,
            'legal_name' => 'LKD Uji Angsuran',
            'short_name' => 'LKD Angsuran',
            'address' => 'Jl. Uji No. 1',
        ]);

        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $this->productId = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');

        $this->loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $this->productId,
            'sequence_number' => 1,
            'loan_number' => 'PK-HIST-1',
            'proposed_at' => '2026-01-01',
            'disbursed_at' => '2026-01-15',
            'principal_amount' => 3000000,
            'interest_rate' => 1.5,
            'term_months' => 12,
            'installment_method' => 'flat',
            'status' => 'active',
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $this->loan->row_id,
            'group_row_id' => $this->group->row_id,
            'member_row_id' => $this->member->row_id,
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_history_reads_three_rows_from_loan_payments(): void
    {
        $installmentOne = $this->seedInstallment(1);
        $this->seedPayment('PAY-001', '2026-02-10 09:00:00', 260000, $installmentOne);
        $this->seedPayment('PAY-002', '2026-03-10 09:00:00', 260000, null);
        $this->seedPayment('PAY-003', '2026-04-10 09:00:00', 260000, null);

        // Jurnal lama ber-source loan_installment TIDAK boleh menjadi sumber riwayat.
        JournalEntry::query()->create([
            'transaction_date' => '2026-02-10',
            'sequence_number' => 1,
            'source_type' => 'loan_installment',
            'source_row_id' => $this->loan->row_id,
            'description' => 'Jurnal palsu dari source loan_installment',
            'status' => 'posted',
        ]);

        $response = $this->actingAs($this->user)
            ->getJson('/accounting/loans/'.$this->loan->row_id.'/installment-history')
            ->assertOk();

        $rows = $response->json('rows');
        self::assertCount(3, $rows);
        self::assertSame(['PAY-003', 'PAY-002', 'PAY-001'], array_column($rows, 'payment_number'));
        self::assertSame(1, $rows[2]['installment_number']);
        self::assertNull($rows[1]['installment_number']);
        self::assertSame('Peminjam Budi', $rows[2]['member_names'][0]);
        self::assertSame('TF', $rows[0]['payment_method']);
        self::assertNull($rows[0]['journal_number']);
        self::assertSame(260000.0, (float) $rows[0]['amount']);
        self::assertStringNotContainsString(
            'Jurnal palsu',
            (string) json_encode($rows),
        );
    }

    public function test_history_keeps_journal_number_when_linked(): void
    {
        $journal = JournalEntry::query()->create([
            'transaction_date' => '2026-02-10',
            'sequence_number' => 2,
            'journal_number' => 'JU-2026-0002',
            'source_type' => 'legacy_transaksi',
            'description' => 'Angsuran legacy',
            'status' => 'posted',
        ]);
        $this->seedPayment('PAY-010', '2026-02-10 09:00:00', 260000, null, (int) $journal->row_id);

        $rows = $this->actingAs($this->user)
            ->getJson('/accounting/loans/'.$this->loan->row_id.'/installment-history')
            ->assertOk()
            ->json('rows');

        self::assertCount(1, $rows);
        self::assertSame('JU-2026-0002', $rows[0]['journal_number']);
        self::assertEquals($journal->row_id, $rows[0]['journal_entry_row_id']);
    }

    public function test_loan_options_label_includes_group_ketua_and_desa(): void
    {
        $response = $this->actingAs($this->user)->get('/accounting/journal-entries/installment');
        $response->assertOk();

        $loanOptions = $response->viewData('page')['props']['loanOptions'];
        self::assertCount(1, $loanOptions);

        $option = $loanOptions[0];
        self::assertSame('Kelompok Mawar', $option['group_name']);
        self::assertSame('Ketua Siti', $option['ketua']);
        self::assertSame('Desa Sukamaju', $option['desa']);
        self::assertSame(
            'Loan #'.$this->loan->id.' · SPP · Kelompok Mawar · Ketua: Ketua Siti · Desa: Desa Sukamaju · Sisa Pokok Rp 3.000.000',
            $option['label'],
        );
        // Format lama ('Loan #x · SPP · Sisa Pokok ...') tidak boleh lagi dipakai.
        self::assertMatchesRegularExpression('/^Loan #\d+ · SPP · Kelompok Mawar · Ketua: \S+ \S+ · Desa: Desa/u', (string) $option['label']);
        self::assertStringNotContainsString(' · Sisa Pokok Rp 3.000.000 · ', (string) $option['label']);
    }

    private function seedInstallment(int $number): int
    {
        return (int) DB::connection('tenant')->table('loan_installments')->insertGetId([
            'tenant_id' => $this->testTenant->row_id,
            'id' => $number,
            'loan_row_id' => $this->loan->row_id,
            'installment_number' => $number,
            'due_date' => '2026-02-10',
            'principal_due' => 250000,
            'interest_due' => 10000,
            'principal_paid' => 250000,
            'interest_paid' => 10000,
            'status' => 'paid',
            'paid_at' => '2026-02-10 09:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedPayment(string $number, string $paidAt, float $amount, ?int $installmentRowId, ?int $journalRowId = null): int
    {
        $paymentRowId = (int) DB::connection('tenant')->table('loan_payments')->insertGetId([
            'tenant_id' => $this->testTenant->row_id,
            'id' => (int) DB::connection('tenant')->table('loan_payments')->count() + 1,
            'loan_row_id' => $this->loan->row_id,
            'public_id' => (string) Str::ulid(),
            'payment_number' => $number,
            'paid_at' => $paidAt,
            'amount' => $amount,
            'payment_method' => 'TF',
            'reference_number' => 'REF-'.$number,
            'journal_entry_row_id' => $journalRowId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($installmentRowId !== null) {
            DB::connection('tenant')->table('loan_payment_allocations')->insert([
                'tenant_id' => $this->testTenant->row_id,
                'id' => 1,
                'payment_row_id' => $paymentRowId,
                'installment_row_id' => $installmentRowId,
                'component' => 'principal',
                'amount' => 250000,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $paymentRowId;
    }
}
