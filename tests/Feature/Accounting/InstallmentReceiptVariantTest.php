<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\InstallmentReceiptService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Varian dokumen bukti angsuran (porting legacy jurnal_angsuran/dokumen).
 */
final class InstallmentReceiptVariantTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private int $productId;

    private Account $cash;

    private Account $receivable;

    private Account $revenue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Kasir Varian',
            'email' => 'variant@example.test',
            'username' => 'variant_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Varian',
            'type' => 'village',
            'is_active' => true,
        ]);

        OrganizationProfile::query()->create([
            'id' => 1,
            'legal_name' => 'LKD Uji Varian',
            'short_name' => 'LKD Varian',
            'address' => 'Jl. Varian No. 1',
        ]);

        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $this->productId = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');

        $this->cash = Account::query()->create([
            'code' => '1.1.01.01',
            'name' => 'Kas',
            'account_type' => 'asset',
            'normal_balance' => 'D',
            'level' => 4,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $this->receivable = Account::query()->create([
            'code' => '1.1.03.01',
            'name' => 'Piutang SPP',
            'account_type' => 'asset',
            'normal_balance' => 'D',
            'level' => 4,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $this->revenue = Account::query()->create([
            'code' => '4.1.01.01',
            'name' => 'Pendapatan Jasa SPP',
            'account_type' => 'revenue',
            'normal_balance' => 'C',
            'level' => 4,
            'is_postable' => true,
            'is_active' => true,
        ]);

        FiscalPeriod::query()->create([
            'fiscal_year' => 2026,
            'fiscal_month' => 7,
            'starts_at' => '2026-07-01',
            'ends_at' => '2026-07-31',
            'status' => 'open',
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_variant_route_is_registered_with_constraint(): void
    {
        $route = Route::getRoutes()->getByName('accounting.journal-entries.installment.receipt.variant');

        self::assertNotNull($route);
        self::assertSame('accounting/journal-entries/{entry}/installment-receipt/{variant}', $route->uri());
        $where = (string) ($route->wheres['variant'] ?? '');
        foreach (['thermal', 'matrix', 'lpp'] as $variant) {
            self::assertStringContainsString($variant, $where);
            self::assertTrue($route->matches(Request::create('/accounting/journal-entries/1/installment-receipt/'.$variant)));
        }
        self::assertFalse($route->matches(Request::create('/accounting/journal-entries/1/installment-receipt/xyz')));
    }

    public function test_variant_blades_exist(): void
    {
        self::assertTrue(View::exists('reports.pdf.installment_receipt_thermal'));
        self::assertTrue(View::exists('reports.pdf.installment_receipt_matrix'));
        self::assertTrue(View::exists('reports.pdf.installment_receipt_lpp'));
    }

    public function test_service_exposes_public_variant_methods(): void
    {
        $service = app(InstallmentReceiptService::class);

        self::assertSame(['struk', 'thermal', 'matrix', 'lpp'], $service->variants());
        self::assertTrue($service->supportsVariant('thermal'));
        self::assertFalse($service->supportsVariant('unknown'));

        foreach (['thermalData', 'matrixData', 'lppData', 'streamThermal'] as $method) {
            self::assertTrue(method_exists($service, $method));
            self::assertTrue((new \ReflectionMethod($service, $method))->isPublic());
        }
    }

    public function test_variant_payloads_render_legacy_layouts(): void
    {
        $entry = $this->postedInstallmentJournal();
        $service = app(InstallmentReceiptService::class);

        $thermal = view('reports.pdf.installment_receipt_thermal', $service->thermalData($entry))->render();
        self::assertStringContainsString('K U I T A N S I', $thermal);
        self::assertStringContainsString('Dibayar Oleh', $thermal);
        self::assertStringContainsString('Diterima Oleh', $thermal);
        self::assertStringContainsString('JUMLAH', $thermal);

        $matrix = view('reports.pdf.installment_receipt_matrix', $service->matrixData($entry))->render();
        self::assertStringContainsString('BUKTI ANGSURAN', $matrix);
        self::assertStringContainsString('STATUS PINJAMAN', $matrix);
        self::assertStringContainsString('TAGIHAN BULAN DEPAN', $matrix);
        self::assertStringContainsString('TOTAL TAGIHAN (M+1)', $matrix);

        $lpp = view('reports.pdf.installment_receipt_lpp', $service->lppData($entry))->render();
        self::assertStringContainsString('LAPORAN PERKEMBANGAN PINJAMAN PER KELOMPOK', $lpp);
        self::assertStringContainsString('REKAPITULASI', $lpp);
        self::assertStringContainsString('TUNGGAKAN', $lpp);
    }

    public function test_variant_routes_stream_pdf(): void
    {
        $entry = $this->postedInstallmentJournal();

        foreach (['thermal', 'matrix', 'lpp'] as $variant) {
            $this->actingAs($this->user)
                ->get('/accounting/journal-entries/'.$entry->row_id.'/installment-receipt/'.$variant)
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');
        }
    }

    public function test_unknown_variant_is_rejected(): void
    {
        $entry = $this->postedInstallmentJournal();

        $this->actingAs($this->user)
            ->get('/accounting/journal-entries/'.$entry->row_id.'/installment-receipt/xyz')
            ->assertNotFound();
    }

    private function postedInstallmentJournal(): JournalEntry
    {
        $group = Group::query()->create([
            'code' => 'KLP-VAR',
            'name' => 'Kelompok Varian',
            'status' => 'active',
            'organization_unit_row_id' => 1,
        ]);

        $loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $this->productId,
            'sequence_number' => 1,
            'loan_number' => 'PK-VAR-1',
            'proposed_at' => '2026-01-01',
            'disbursed_at' => '2026-01-15',
            'principal_amount' => 1200000,
            'interest_rate' => 1.5,
            'service_rate_total' => 18,
            'term_months' => 12,
            'installment_method' => 'flat',
            'principal_frequency' => 'monthly',
            'interest_frequency' => 'monthly',
            'status' => 'active',
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $loan->row_id,
            'group_row_id' => $group->row_id,
            'member_row_id' => null,
        ]);

        $entry = JournalEntry::query()->create([
            'transaction_date' => '2026-07-18',
            'sequence_number' => 1,
            'source_type' => 'loan_installment',
            'source_row_id' => $loan->row_id,
            'transaction_type' => 'angsuran',
            'description' => 'Angsuran SPP ke-1 Kelompok Varian a/n Siti Varian. Rincian: Pokok Rp 100.000, Jasa Rp 15.000',
            'status' => 'draft',
            'created_by_user_id' => $this->user->row_id,
        ]);

        JournalLine::query()->create([
            'journal_entry_row_id' => $entry->row_id,
            'line_number' => 1,
            'account_row_id' => $this->cash->row_id,
            'description' => 'Kas/Bank sumber dana',
            'debit' => '115000.00',
            'credit' => '0.00',
        ]);
        JournalLine::query()->create([
            'journal_entry_row_id' => $entry->row_id,
            'line_number' => 2,
            'account_row_id' => $this->receivable->row_id,
            'description' => 'Piutang pinjaman',
            'debit' => '0.00',
            'credit' => '100000.00',
        ]);
        JournalLine::query()->create([
            'journal_entry_row_id' => $entry->row_id,
            'line_number' => 3,
            'account_row_id' => $this->revenue->row_id,
            'description' => 'Pendapatan jasa',
            'debit' => '0.00',
            'credit' => '15000.00',
        ]);

        return app(JournalPostingService::class)->post($entry, (int) $this->user->row_id);
    }
}
