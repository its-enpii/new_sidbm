<?php

declare(strict_types=1);

namespace Tests\Feature\Migration;

use App\Domain\Accounting\Models\Account;
use App\Domain\Migration\Accounting\AccountingMigrationReconciler;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

final class AccountBalanceReconciliationTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private const SUFFIX = '98';

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->pointLegacyAtTenant();
        $this->createFixtureTables();
    }

    protected function tearDown(): void
    {
        $schema = Schema::connection('tenant');
        $schema->dropIfExists('transaksi_'.self::SUFFIX);
        $schema->dropIfExists('saldo_'.self::SUFFIX);
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_matched_closing_balances_use_opening_plus_last_month_mutations(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'Kas');
        $equity = $this->createAccount('3.1.01.01', 'Modal');

        $this->seedOpeningBalance($cash, '100', '0');
        $this->seedOpeningBalance($equity, '0', '100');
        $this->seedSaldo('1.1.01.01', 0, '100', '0');
        $this->seedSaldo('3.1.01.01', 0, '0', '100');
        $this->seedSaldo('1.1.01.01', 12, '1500', '0');
        $this->seedSaldo('3.1.01.01', 12, '0', '1500');

        $this->seedPostedJournal('2026-06-30', $cash, $equity, '1500');

        $scope = $this->runAccountBalanceScope();

        self::assertSame('matched', $scope['status']);
        self::assertSame(2, $scope['source_count']);
        self::assertSame(2, $scope['target_count']);
        self::assertSame(2, $scope['details']['checked']);
        self::assertSame(2, $scope['details']['matched']);
        self::assertSame(0, $scope['details']['mismatches']);
        self::assertSame([], $scope['details']['legacy_only']);
        self::assertSame([], $scope['details']['target_only']);
        self::assertSame(['count' => 0, 'sample' => []], $scope['details']['ignored_codes']);
        self::assertSame([], $scope['details']['sample']);
        self::assertSame('1600.00', $scope['source_debit']);
        self::assertSame('1600.00', $scope['target_credit']);
    }

    public function test_zero_value_last_month_is_ignored_for_legacy_position(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'Kas');
        $equity = $this->createAccount('3.1.01.01', 'Modal');

        $this->seedSaldo('1.1.01.01', 11, '1500', '0');
        $this->seedSaldo('3.1.01.01', 11, '0', '1500');
        $this->seedSaldo('1.1.01.01', 12, '0', '0');
        $this->seedSaldo('3.1.01.01', 12, '0', '0');

        $this->seedPostedJournal('2026-06-30', $cash, $equity, '1500');

        $scope = $this->runAccountBalanceScope();

        self::assertSame('matched', $scope['status']);
        self::assertSame(11, $scope['details']['last_month']);
        self::assertSame('opening_plus_year_mutations', $scope['details']['basis']);
        self::assertSame(2, $scope['details']['matched']);
    }

    public function test_journals_from_other_fiscal_years_are_excluded(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'Kas');
        $equity = $this->createAccount('3.1.01.01', 'Modal');

        $this->seedSaldo('1.1.01.01', 12, '1500', '0');
        $this->seedSaldo('3.1.01.01', 12, '0', '1500');

        $this->seedPostedJournal('2025-06-30', $cash, $equity, '500');
        $this->seedPostedJournal('2026-06-30', $cash, $equity, '1500');

        $scope = $this->runAccountBalanceScope();

        self::assertSame('matched', $scope['status']);
        self::assertSame(2, $scope['details']['matched']);
        self::assertSame(0, $scope['details']['mismatches']);
    }

    public function test_opening_balances_are_included_in_target_position(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'Kas');
        $equity = $this->createAccount('3.1.01.01', 'Modal');

        $this->seedOpeningBalance($cash, '1000', '0');
        $this->seedOpeningBalance($equity, '0', '1000');
        $this->seedSaldo('1.1.01.01', 12, '1500', '0');
        $this->seedSaldo('3.1.01.01', 12, '0', '1500');

        $this->seedPostedJournal('2026-06-30', $cash, $equity, '500');

        $scope = $this->runAccountBalanceScope();

        self::assertSame('matched', $scope['status']);
        self::assertSame(2, $scope['details']['matched']);
        self::assertSame(0, $scope['details']['mismatches']);
    }

    public function test_balance_difference_reports_mismatch_sample(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'Kas');
        $equity = $this->createAccount('3.1.01.01', 'Modal');

        $this->seedSaldo('1.1.01.01', 0, '100', '0');
        $this->seedSaldo('3.1.01.01', 0, '0', '100');
        $this->seedSaldo('1.1.01.01', 12, '1500', '0');
        $this->seedSaldo('3.1.01.01', 12, '0', '1500');

        $this->seedPostedJournal('2026-06-30', $cash, $equity, '1700');

        $scope = $this->runAccountBalanceScope();

        self::assertContains($scope['status'], ['partial', 'mismatch']);
        self::assertSame(2, $scope['details']['mismatches']);
        $sampleCodes = array_column($scope['details']['sample'], 'code');
        self::assertContains('3.1.01.01', $sampleCodes);
        self::assertContains('100.00', array_column($scope['details']['sample'], 'diff'));
    }

    public function test_legacy_account_without_target_is_reported_legacy_only(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'Kas');
        $equity = $this->createAccount('3.1.01.01', 'Modal');

        $this->seedSaldo('1.1.01.01', 12, '1500', '0');
        $this->seedSaldo('3.1.01.01', 12, '0', '1500');
        $this->seedSaldo('4.1.01.01', 12, '500', '0');

        $this->seedPostedJournal('2026-06-30', $cash, $equity, '1500');

        $scope = $this->runAccountBalanceScope();

        self::assertSame('partial', $scope['status']);
        self::assertContains('4.1.01.01', $scope['details']['legacy_only']);
        self::assertSame(2, $scope['details']['matched']);
        self::assertSame(1, $scope['details']['mismatches']);
    }

    public function test_target_opening_without_legacy_is_reported_target_only(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'Kas');
        $equity = $this->createAccount('3.1.01.01', 'Modal');
        $payable = $this->createAccount('2.1.01.01', 'Utang');

        $this->seedSaldo('1.1.01.01', 12, '1500', '0');
        $this->seedSaldo('3.1.01.01', 12, '0', '1500');
        $this->seedOpeningBalance($payable, '0', '500');

        $this->seedPostedJournal('2026-06-30', $cash, $equity, '1500');

        $scope = $this->runAccountBalanceScope();

        self::assertSame('partial', $scope['status']);
        self::assertContains('2.1.01.01', $scope['details']['target_only']);
        self::assertSame(2, $scope['details']['matched']);
        self::assertSame(0, $scope['details']['mismatches']);
        self::assertContains('2.1.01.01', array_column($scope['details']['sample'], 'code'));
    }

    public function test_missing_legacy_opening_row_is_a_real_mismatch(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'Kas');
        $equity = $this->createAccount('3.1.01.01', 'Modal');

        $this->seedSaldo('1.1.01.01', 12, '1500', '0');
        $this->seedSaldo('3.1.01.01', 12, '0', '1500');

        $this->seedOpeningBalance($cash, '1000', '0');
        $this->seedOpeningBalance($equity, '0', '1000');
        $this->seedPostedJournal('2026-06-30', $cash, $equity, '1500');

        $scope = $this->runAccountBalanceScope();

        self::assertContains($scope['status'], ['partial', 'mismatch']);
        self::assertSame(2, $scope['details']['mismatches']);

        $cashSample = null;
        foreach ($scope['details']['sample'] as $sample) {
            if ($sample['code'] === '1.1.01.01') {
                $cashSample = $sample;
                break;
            }
        }

        self::assertNotNull($cashSample);
        self::assertSame('1500.00', $cashSample['legacy_debit']);
        self::assertSame('2500.00', $cashSample['target_debit']);
    }

    public function test_non_coa_legacy_code_is_ignored_not_mismatched(): void
    {
        $cash = $this->createAccount('1.1.01.01', 'Kas');
        $equity = $this->createAccount('3.1.01.01', 'Modal');

        $this->seedOpeningBalance($cash, '100', '0');
        $this->seedOpeningBalance($equity, '0', '100');
        $this->seedSaldo('1.1.01.01', 0, '100', '0');
        $this->seedSaldo('3.1.01.01', 0, '0', '100');
        $this->seedSaldo('1.1.01.01', 11, '1500', '0');
        $this->seedSaldo('3.1.01.01', 11, '0', '1500');
        $this->seedSaldo('51.01.01.1006', 11, '500', '0');

        $this->seedPostedJournal('2026-06-30', $cash, $equity, '1500');

        $scope = $this->runAccountBalanceScope();

        self::assertSame('matched', $scope['status']);
        self::assertSame(2, $scope['details']['checked']);
        self::assertSame(2, $scope['details']['matched']);
        self::assertSame(0, $scope['details']['mismatches']);
        self::assertSame([], $scope['details']['legacy_only']);
        self::assertSame(
            ['count' => 1, 'sample' => ['51.01.01.1006']],
            $scope['details']['ignored_codes'],
        );
        self::assertSame('1600.00', $scope['source_debit']);
    }

    /**
     * @return array<string, mixed>
     */
    private function runAccountBalanceScope(): array
    {
        $tenantId = (int) app(TenantContext::class)->id();
        $batchRowId = (int) DB::connection('tenant')->table('legacy_migration_batches')->insertGetId([
            'tenant_id' => $tenantId,
            'public_id' => (string) Str::ulid(),
            'source_database' => 'fixture',
            'source_suffix' => self::SUFFIX,
            'status' => 'reconciling',
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], 'row_id');

        $results = app(AccountingMigrationReconciler::class)->run($batchRowId, self::SUFFIX, null, null);
        foreach ($results as $result) {
            if ($result['scope'] === 'account_balance') {
                return $result;
            }
        }

        self::fail('account_balance scope was not produced. scopes='.implode(',', array_column($results, 'scope')));
    }

    private function pointLegacyAtTenant(): void
    {
        $tenant = config('database.connections.tenant');
        config([
            'database.connections.legacy' => array_merge($tenant, ['name' => 'legacy']),
        ]);
        DB::purge('legacy');
    }

    private function createFixtureTables(): void
    {
        $schema = Schema::connection('tenant');
        $schema->dropIfExists('transaksi_'.self::SUFFIX);
        $schema->dropIfExists('saldo_'.self::SUFFIX);

        $schema->create('transaksi_'.self::SUFFIX, function ($table): void {
            $table->bigIncrements('idt');
            $table->date('tgl_transaksi');
            $table->string('jumlah', 100)->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        $schema->create('saldo_'.self::SUFFIX, function ($table): void {
            $table->string('id', 64)->primary();
            $table->string('kode_akun', 50);
            $table->unsignedSmallInteger('tahun');
            $table->string('bulan', 4);
            $table->string('debit', 100)->default('0');
            $table->string('kredit', 100)->default('0');
        });
    }

    private function createAccount(string $code, string $name): Account
    {
        return Account::query()->create([
            'code' => $code,
            'name' => $name,
            'account_type' => 'asset',
            'normal_balance' => 'D',
            'level' => 4,
            'is_postable' => true,
            'is_active' => true,
        ]);
    }

    private function seedSaldo(string $code, int $month, string $debit, string $credit, int $year = 2026): void
    {
        DB::connection('tenant')->table('saldo_'.self::SUFFIX)->insert([
            'id' => $code.'-'.$year.'-'.$month,
            'kode_akun' => $code,
            'tahun' => $year,
            'bulan' => (string) $month,
            'debit' => $debit,
            'kredit' => $credit,
        ]);
    }

    private function seedOpeningBalance(Account $account, string $debit, string $credit, int $year = 2026): void
    {
        $tenantId = (int) app(TenantContext::class)->id();
        $id = (int) (DB::connection('tenant')->table('account_opening_balances')->max('id') ?? 0) + 1;

        DB::connection('tenant')->table('account_opening_balances')->insert([
            'tenant_id' => $tenantId,
            'id' => $id,
            'account_row_id' => $account->row_id,
            'fiscal_year' => $year,
            'debit' => $debit,
            'credit' => $credit,
            'source' => 'migration',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedPostedJournal(string $date, Account $debitAccount, Account $creditAccount, string $amount): void
    {
        $tenantId = (int) app(TenantContext::class)->id();
        $entryId = (int) (DB::connection('tenant')->table('journal_entries')->max('id') ?? 0) + 1;
        $lineId = (int) (DB::connection('tenant')->table('journal_lines')->max('id') ?? 0);
        $entryRowId = (int) DB::connection('tenant')->table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'id' => $entryId,
            'public_id' => (string) Str::ulid(),
            'journal_number' => 'JE-'.$entryId,
            'transaction_date' => $date,
            'sequence_number' => $entryId,
            'status' => 'posted',
            'posted_at' => $date.' 10:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ], 'row_id');

        DB::connection('tenant')->table('journal_lines')->insert([
            [
                'tenant_id' => $tenantId,
                'id' => $lineId + 1,
                'journal_entry_row_id' => $entryRowId,
                'line_number' => 1,
                'account_row_id' => $debitAccount->row_id,
                'debit' => $amount,
                'credit' => '0',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $tenantId,
                'id' => $lineId + 2,
                'journal_entry_row_id' => $entryRowId,
                'line_number' => 2,
                'account_row_id' => $creditAccount->row_id,
                'debit' => '0',
                'credit' => $amount,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }
}
