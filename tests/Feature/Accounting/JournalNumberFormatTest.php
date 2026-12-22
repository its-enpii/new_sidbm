<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalNumberGenerator;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanInstallmentTracking;
use App\Domain\Lending\Models\LoanProduct;
use App\Domain\Lending\Services\LoanService;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantPlacement;
use App\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

final class JournalNumberFormatTest extends TestCase
{
    use BuildsTenantTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_numbers_continue_across_months_and_reset_each_year(): void
    {
        $generator = app(JournalNumberGenerator::class);

        self::assertSame('260001', $generator->next('2026-01-01'));
        self::assertSame('260002', $generator->next(new DateTimeImmutable('2026-12-31')));
        self::assertSame('270001', $generator->next('2027-01-01'));
        self::assertSame('260003', $generator->next('2026-02-01'));
    }

    public function test_numbers_are_unique_within_each_tenant_but_can_repeat_between_tenants(): void
    {
        $generator = app(JournalNumberGenerator::class);
        $firstNumber = $generator->next('2026-08-01');
        JournalEntry::query()->create([
            'transaction_date' => '2026-08-01',
            'journal_number' => $firstNumber,
            'status' => 'posted',
        ]);

        $otherTenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'tenant-b',
            'name' => 'Tenant B',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);
        $placement = TenantPlacement::query()->create([
            'tenant_id' => $otherTenant->row_id,
            'shard_id' => $this->testShard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);
        $this->issueActiveLicenseFor($otherTenant);
        app(TenantContext::class)->initialize($otherTenant, $placement, $this->testShard);

        $otherNumber = $generator->next('2026-08-01');
        self::assertSame('260001', $otherNumber);
        JournalEntry::query()->create([
            'transaction_date' => '2026-08-01',
            'journal_number' => $otherNumber,
            'status' => 'posted',
        ]);
        self::assertSame('260002', $generator->next('2026-09-01'));

        app(TenantContext::class)->initialize($this->testTenant, $this->testPlacement, $this->testShard);
        self::assertSame('260001', $firstNumber);
        self::assertSame('260002', $generator->next('2026-09-01'));
        self::assertSame(1, JournalEntry::query()->count());
    }

    public function test_generator_skips_existing_legacy_numbers_without_changing_them(): void
    {
        $legacy = JournalEntry::query()->create([
            'id' => 260001,
            'journal_number' => '260001',
            'transaction_date' => '2020-01-01',
            'source_type' => 'legacy_transaksi',
            'status' => 'posted',
        ]);

        self::assertSame('260002', app(JournalNumberGenerator::class)->next('2026-08-01'));
        self::assertSame('260001', $legacy->fresh()->journal_number);
    }

    public function test_backfill_uses_the_shared_sequence_and_preserves_existing_and_legacy_codes(): void
    {
        $generator = app(JournalNumberGenerator::class);
        self::assertSame('260001', $generator->next('2026-01-01'));

        $missing = JournalEntry::query()->create([
            'transaction_date' => '2026-08-01',
            'status' => 'posted',
        ]);
        $empty = JournalEntry::query()->create([
            'transaction_date' => '2026-09-01',
            'journal_number' => '',
            'status' => 'posted',
        ]);
        $legacy = JournalEntry::query()->create([
            'id' => 123456,
            'transaction_date' => '2020-01-01',
            'source_type' => 'legacy_transaksi',
            'status' => 'posted',
        ]);
        $existing = JournalEntry::query()->create([
            'transaction_date' => '2026-08-01',
            'journal_number' => '2608001',
            'status' => 'posted',
        ]);
        $draft = JournalEntry::query()->create([
            'transaction_date' => '2026-08-01',
            'status' => 'draft',
        ]);

        $this->artisan('accounting:backfill-journal-numbers', ['tenant' => $this->testTenant->code])
            ->assertSuccessful();

        app(TenantContext::class)->initialize($this->testTenant, $this->testPlacement, $this->testShard);
        self::assertSame('260002', $missing->fresh()->journal_number);
        self::assertSame('260003', $empty->fresh()->journal_number);
        self::assertSame('123456', $legacy->fresh()->journal_number);
        self::assertSame('2608001', $existing->fresh()->journal_number);
        self::assertNull($draft->fresh()->journal_number);
        self::assertSame('260004', $generator->next('2026-12-31'));
    }

    public function test_posting_preserves_an_existing_journal_number(): void
    {
        $cash = $this->createAccount('1.1.01', 'asset');
        $equity = $this->createAccount('3.1.01', 'equity');
        FiscalPeriod::query()->create([
            'fiscal_year' => 2026,
            'fiscal_month' => 8,
            'starts_at' => '2026-08-01',
            'ends_at' => '2026-08-31',
            'status' => 'open',
        ]);
        $entry = JournalEntry::query()->create([
            'transaction_date' => '2026-08-01',
            'journal_number' => '2608001',
            'status' => 'draft',
        ]);
        $entry->lines()->createMany([
            ['line_number' => 1, 'account_row_id' => $cash->row_id, 'debit' => 100, 'credit' => 0],
            ['line_number' => 2, 'account_row_id' => $equity->row_id, 'debit' => 0, 'credit' => 100],
        ]);

        $posted = app(JournalPostingService::class)->post($entry, 1);

        self::assertSame('2608001', $posted->journal_number);
        self::assertSame('260001', app(JournalNumberGenerator::class)->next('2026-08-01'));
    }

    public function test_installment_details_and_tracking_share_one_header_code(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'asset');
        $this->createAccount('1.1.03.01', 'asset');
        $this->createAccount('4.1.01.01', 'revenue');
        $this->createAccount('4.1.01.04', 'revenue');
        $product = LoanProduct::query()->create([
            'code' => 'spp',
            'name' => 'SPP',
            'interest_method' => 'flat',
            'is_active' => true,
        ]);
        $loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $product->row_id,
            'loan_number' => '001/SPK/SPP/2026',
            'principal_amount' => 1000,
            'term_months' => 1,
            'status' => 'active',
        ]);
        $allocations = [];
        foreach (['001', '002'] as $suffix) {
            $person = Person::query()->create([
                'national_identity_number' => '3515011203900'.$suffix,
                'full_name' => 'Borrower '.$suffix,
                'gender' => 'L',
            ]);
            $member = Member::query()->create([
                'person_row_id' => $person->row_id,
                'member_number' => 'MEM-'.$suffix,
                'registered_at' => '2026-01-01',
                'status' => 'active',
            ]);
            $allocations[] = [
                'member_row_id' => (int) $member->row_id,
                'principal_paid' => 500,
                'interest_paid' => 50,
                'penalty_paid' => 5,
            ];
        }

        $entry = app(LoanService::class)->recordInstallmentPayment([
            'loan_id' => $loan->row_id,
            'cash_account_row_id' => $cash->row_id,
            'transaction_date' => '2026-08-01',
            'description' => 'Multi-member installment',
            'principal_amount' => 1000,
            'interest_amount' => 100,
            'penalty_amount' => 10,
            'installment_number' => 1,
            'member_allocations' => $allocations,
        ], 1);

        self::assertSame('posted', $entry->status);
        self::assertSame('260001', $entry->journal_number);
        self::assertMatchesRegularExpression('/^[0-9]{2}[0-9]{4}$/', $entry->journal_number);
        self::assertSame(1, JournalEntry::query()->count());
        self::assertCount(4, $entry->lines);
        self::assertSame([$entry->row_id], $entry->lines->pluck('journal_entry_row_id')->unique()->all());
        $tracking = LoanInstallmentTracking::query()->where('loan_row_id', $loan->row_id)->get();
        self::assertCount(2, $tracking);
        self::assertSame([$entry->row_id], $tracking->pluck('journal_entry_row_id')->unique()->all());
        self::assertSame('001/SPK/SPP/2026', $loan->fresh()->loan_number);
        self::assertSame('260002', app(JournalNumberGenerator::class)->next('2026-09-01'));
    }

    private function createAccount(string $code, string $type): Account
    {
        return Account::query()->create([
            'code' => $code,
            'name' => 'Account '.$code,
            'account_type' => $type,
            'normal_balance' => $type === 'asset' ? 'D' : 'C',
            'level' => 4,
            'is_postable' => true,
            'is_active' => true,
        ]);
    }
}
