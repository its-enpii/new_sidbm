<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBeneficiary;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Lending\Services\Reports\VerificationReportService;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Http\Controllers\Lending\LoanReportController;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Tenancy\Middleware\ResolveTenant;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Paritas laporan legacy `perkembangan_piutang/verifikasi`
 * (Daftar Pinjaman Verifikasi — status 'V' → modern 'verified').
 */
final class VerificationReportTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private User $user;

    private int $productId;

    private Group $group;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Petugas Verifikasi',
            'email' => 'verifikasi-report@example.test',
            'username' => 'verifikasi_report_user',
            'password' => 'password',
            'status' => 'active',
        ]);

        app(DefaultChartOfAccountsProvisioner::class)->ensureDefaults();
        app(TenantLoanProductProvisioner::class)->ensureDefaults();
        $this->productId = (int) DB::connection('tenant')->table('loan_products')->where('code', 'spp')->value('row_id');

        FiscalPeriod::query()->create([
            'fiscal_year' => 2026,
            'fiscal_month' => 9,
            'starts_at' => '2026-09-01',
            'ends_at' => '2026-09-30',
            'status' => 'open',
        ]);

        $village = OrganizationUnit::query()->create([
            'id' => 1,
            'code' => 'V001',
            'name' => 'Desa Verifikasi',
            'type' => 'village',
            'is_active' => true,
        ]);

        $this->group = Group::query()->create([
            'code' => 'KLP-VER',
            'name' => 'Kelompok Verifikasi',
            'status' => 'active',
            'organization_unit_row_id' => $village->row_id,
        ]);

        $person = Person::query()->create([
            'national_identity_number' => '3507010101900022',
            'full_name' => 'Budi Verifikasi',
            'gender' => 'L',
        ]);

        $this->member = Member::query()->create([
            'person_row_id' => $person->row_id,
            'organization_unit_row_id' => $village->row_id,
            'member_number' => 'MBR-VER',
            'registered_at' => '2026-01-01',
            'status' => 'active',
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
    public static function routeProvider(): array
    {
        return [
            ['lending.reports.verifikasi', 'verifikasi', 'lending/reports/verifikasi'],
            ['lending.reports.verifikasi.pdf', 'verifikasiPdf', 'lending/reports/verifikasi/pdf'],
        ];
    }

    #[DataProvider('routeProvider')]
    public function test_route_is_registered_and_points_to_public_method(string $name, string $method, string $uri): void
    {
        self::assertTrue(Route::has($name), "Route {$name} must be registered.");
        self::assertTrue(method_exists(LoanReportController::class, $method), "LoanReportController::{$method}() must exist.");

        $route = Route::getRoutes()->getByName($name);
        self::assertNotNull($route);
        self::assertSame($uri, $route->uri());
        self::assertStringEndsWith('@'.$method, $route->getActionName());

        self::assertTrue((new ReflectionMethod(LoanReportController::class, $method))->isPublic());
    }

    public function test_existing_proposal_routes_remain_intact(): void
    {
        foreach (['lending.reports.proposal', 'lending.reports.proposal.pdf'] as $name) {
            self::assertTrue(Route::has($name), "Existing route {$name} must remain registered.");
        }
    }

    public function test_blade_view_exists_and_keeps_legacy_structure(): void
    {
        self::assertTrue(view()->exists('reports.pdf.lending.verifikasi'));

        $blade = (string) file_get_contents(resource_path('views/reports/pdf/lending/verifikasi.blade.php'));
        self::assertStringContainsString('DAFTAR PINJAMAN VERIFIKASI', $blade);
        self::assertStringContainsString('Kelompok - Loan ID.', $blade);
        self::assertStringContainsString('Rekom Verifikator', $blade);
        self::assertStringContainsString('J U M L A H', $blade);
        self::assertStringContainsString('{!! $tanda_tangan', $blade);
    }

    public function test_service_only_includes_verified_loans(): void
    {
        $this->seedLoan('verified', 1, '001/VER/001/09/2026');
        $this->seedLoan('draft', 2, '002/VER/001/09/2026');
        $this->seedLoan('waiting', 3, '003/VER/001/09/2026');

        $data = app(VerificationReportService::class)->build(2026, 9);

        self::assertSame('Bulan September 2026', $data['sub_judul']);
        self::assertCount(1, $data['products']);
        self::assertSame(1, $data['totals']['loans_count']);
        self::assertCount(1, $data['products'][0]['villages'][0]['loans']);
    }

    public function test_verifikasi_page_renders_inertia_component(): void
    {
        $this->seedLoan('verified', 1, '001/VER/001/09/2026');

        $this->actingAs($this->user)
            ->get('/lending/reports/verifikasi?year=2026&month=9')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Lending/Reports/Verifikasi')
                ->has('products', 1)
                ->where('totals.loans_count', 1)
            );
    }

    public function test_verifikasi_pdf_renders_pdf(): void
    {
        $this->seedLoan('verified', 1, '001/VER/001/09/2026');

        $response = $this->actingAs($this->user)
            ->get('/lending/reports/verifikasi/pdf?year=2026&month=9');

        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
    }

    private function seedLoan(string $status, int $sequence, string $number): Loan
    {
        $loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $this->productId,
            'sequence_number' => $sequence,
            'loan_number' => $number,
            'proposed_at' => '2026-09-01',
            'verified_at' => $status === 'verified' ? '2026-09-05' : null,
            'principal_amount' => 3000000,
            'interest_rate' => 1.5,
            'term_months' => 6,
            'installment_method' => 'flat',
            'verification_notes' => $status === 'verified' ? 'Layak dibiayai' : null,
            'status' => $status,
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $loan->row_id,
            'group_row_id' => $this->group->row_id,
            'member_row_id' => null,
        ]);

        LoanBeneficiary::query()->create([
            'loan_row_id' => $loan->row_id,
            'member_row_id' => $this->member->row_id,
            'allocated_amount' => 3000000,
        ]);

        return $loan;
    }
}
