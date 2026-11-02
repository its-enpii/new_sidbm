<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting\Reports;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Budgeting\Models\Budget;
use App\Domain\Budgeting\Models\BudgetLine;
use App\Domain\Budgeting\Services\BudgetingPdfService;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Http\Controllers\Accounting\ReportController;
use App\Http\Controllers\Budgeting\BudgetController;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Paritas legacy DOK-3: PDF E-Budgeting (EB_1..EB_12) + 6 dokumen tutup buku.
 * Menjaga rute baru terdaftar & dapat merender PDF.
 */
final class YearEndDocumentsTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Bendahara Tutup Buku',
            'email' => 'year-end@example.test',
            'username' => 'year_end_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        app(DefaultChartOfAccountsProvisioner::class)->ensureDefaults();

        OrganizationProfile::query()->create([
            'id' => 1,
            'legal_name' => 'BUMDESMA UJI TUTUP BUKU',
            'short_name' => 'BUMDESMA Uji',
            'district_name' => 'Kecamatan Uji',
            'regency_name' => 'Kabupaten Uji',
            'registration_number' => 'AHU-0001',
            'address' => 'Jl. Uji',
            'phone' => '0812',
        ]);

        FiscalPeriod::query()->create([
            'fiscal_year' => 2026,
            'fiscal_month' => 12,
            'starts_at' => '2026-12-01',
            'ends_at' => '2026-12-31',
            'status' => 'closed',
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function yearEndKindProvider(): array
    {
        return [
            ['closing-journal', 'reports.pdf.year_end.closing_journal', 'accounting/reports/year-end/closing-journal/pdf'],
            ['balance-sheet', 'reports.pdf.year_end.balance_sheet', 'accounting/reports/year-end/balance-sheet/pdf'],
            ['income-statement', 'reports.pdf.year_end.income_statement', 'accounting/reports/year-end/income-statement/pdf'],
            ['calk', 'reports.pdf.year_end.calk', 'accounting/reports/year-end/calk/pdf'],
            ['equity-change', 'reports.pdf.year_end.equity_change', 'accounting/reports/year-end/equity-change/pdf'],
            ['profit-allocation', 'reports.pdf.year_end.profit_allocation', 'accounting/reports/year-end/profit-allocation/pdf'],
        ];
    }

    public function test_budgeting_pdf_route_is_registered(): void
    {
        self::assertTrue(Route::has('budgeting.pdf'));
        $route = Route::getRoutes()->getByName('budgeting.pdf');
        self::assertNotNull($route);
        self::assertSame('budgeting/{year}/pdf', $route->uri());
        self::assertStringEndsWith('@pdf', $route->getActionName());

        $reflection = new ReflectionMethod(BudgetController::class, 'pdf');
        self::assertTrue($reflection->isPublic());
    }

    public function test_budgeting_routes_remain_intact(): void
    {
        foreach ([
            'budgeting.index',
            'budgeting.save',
            'budgeting.copy-previous',
            'budgeting.approve',
            'budgeting.reopen',
        ] as $name) {
            self::assertTrue(Route::has($name), "Route {$name} must remain registered.");
        }
    }

    #[DataProvider('yearEndKindProvider')]
    public function test_year_end_route_is_registered(string $kind, string $view, string $uri): void
    {
        self::assertTrue(Route::has('accounting.reports.year-end.pdf'));
        $route = Route::getRoutes()->getByName('accounting.reports.year-end.pdf');
        self::assertNotNull($route);
        self::assertSame('accounting/reports/year-end/{jenis}/pdf', $route->uri());
        self::assertStringEndsWith('@yearEndDocumentPdf', $route->getActionName());
        self::assertTrue(
            (new ReflectionMethod(ReportController::class, 'yearEndDocumentPdf'))->isPublic(),
        );
        self::assertTrue(view()->exists($view), "Blade view {$view} must exist.");

        $response = $this->actingAs($this->user)->get('/'.$uri.'?year=2026');
        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
    }

    public function test_year_end_unknown_kind_is_not_routed(): void
    {
        $this->actingAs($this->user)
            ->get('/accounting/reports/year-end/tidak-ada/pdf?year=2026')
            ->assertNotFound();
    }

    /**
     * @return list<array{0: string}>
     */
    public static function budgetingQuarterProvider(): array
    {
        return [['1'], ['2'], ['3'], ['4'], ['rekap']];
    }

    #[DataProvider('budgetingQuarterProvider')]
    public function test_budgeting_pdf_renders_for_each_quarter(string $q): void
    {
        $response = $this->actingAs($this->user)->get('/budgeting/2026/pdf?q='.$q);

        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
    }

    public function test_budgeting_pdf_uses_saved_budget_lines(): void
    {
        $budget = Budget::query()->create([
            'fiscal_year' => 2026,
            'name' => 'Anggaran 2026',
            'status' => Budget::STATUS_DRAFT,
        ]);
        $revenue = Account::query()
            ->where('account_type', 'revenue')
            ->where('is_postable', true)
            ->firstOrFail();
        BudgetLine::query()->create([
            'budget_row_id' => $budget->row_id,
            'account_row_id' => $revenue->row_id,
            'organization_unit_row_id' => null,
            'fiscal_month' => 2,
            'amount' => 1500000,
        ]);

        $data = app(BudgetingPdfService::class)->build(2026, '1');

        self::assertTrue($data['is_triwulan']);
        self::assertSame([1, 2, 3], $data['months']);
        self::assertStringContainsString('TRIWULAN I', $data['sub_title']);
        self::assertStringContainsString('JANUARI - FEBRUARI - MARET', $data['sub_title']);

        $rekap = app(BudgetingPdfService::class)->build(2026, 'rekap');
        self::assertFalse($rekap['is_triwulan']);
        self::assertSame([], $rekap['months']);
        self::assertStringContainsString('JANUARI - DESEMBER', $rekap['sub_title']);
        self::assertSame('Akumulasi Januari - Desember', $rekap['total_label']);
        self::assertSame('LAPORAN PENGGUNAAN DANA (E-BUDGETING)', $rekap['title']);
    }
}
