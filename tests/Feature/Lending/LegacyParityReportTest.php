<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Models\LoanBeneficiary;
use App\Domain\Lending\Models\LoanBorrower;
use App\Domain\Lending\Models\LoanInstallment;
use App\Domain\Lending\Models\LoanPayment;
use App\Domain\Lending\Models\LoanPaymentAllocation;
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
use Smalot\PdfParser\Parser;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Paritas laporan legacy perkembangan_piutang + dokumen POJK.
 *
 * Menjaga agar rute & method controller laporan baru tidak hilang (regression guard)
 * dan membuktikan 3 laporan utama (kolek-kelompok, waiting, pojk-health) merender PDF.
 */
final class LegacyParityReportTest extends TestCase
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
            'name' => 'Petugas Laporan Legacy',
            'email' => 'legacy-report@example.test',
            'username' => 'legacy_report_user',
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
            'name' => 'Desa Paritas',
            'type' => 'village',
            'is_active' => true,
        ]);

        $this->group = Group::query()->create([
            'code' => 'KLP-PAR',
            'name' => 'Kelompok Paritas',
            'status' => 'active',
            'organization_unit_row_id' => $village->row_id,
        ]);

        $person = Person::query()->create([
            'national_identity_number' => '3507010101900011',
            'full_name' => 'Siti Paritas',
            'gender' => 'P',
        ]);

        $this->member = Member::query()->create([
            'person_row_id' => $person->row_id,
            'organization_unit_row_id' => $village->row_id,
            'member_number' => 'MBR-PAR',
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
    public static function reportRouteProvider(): array
    {
        return [
            ['lending.reports.kelompok-aktif', 'kelompokAktif', 'lending/reports/kelompok-aktif'],
            ['lending.reports.kelompok-aktif.pdf', 'kelompokAktifPdf', 'lending/reports/kelompok-aktif/pdf'],
            ['lending.reports.pemanfaat-aktif', 'pemanfaatAktif', 'lending/reports/pemanfaat-aktif'],
            ['lending.reports.pemanfaat-aktif.pdf', 'pemanfaatAktifPdf', 'lending/reports/pemanfaat-aktif/pdf'],
            ['lending.reports.proposal', 'proposal', 'lending/reports/proposal'],
            ['lending.reports.proposal.pdf', 'proposalPdf', 'lending/reports/proposal/pdf'],
            ['lending.reports.waiting', 'waiting', 'lending/reports/waiting'],
            ['lending.reports.waiting.pdf', 'waitingPdf', 'lending/reports/waiting/pdf'],
            ['lending.reports.waiting-list', 'waitingList', 'lending/reports/waiting-list'],
            ['lending.reports.waiting-list.pdf', 'waitingListPdf', 'lending/reports/waiting-list/pdf'],
            ['lending.reports.rekap-pengajuan-proposal', 'rekapPengajuanProposal', 'lending/reports/rekap-pengajuan-proposal'],
            ['lending.reports.rekap-pengajuan-proposal.pdf', 'rekapPengajuanProposalPdf', 'lending/reports/rekap-pengajuan-proposal/pdf'],
            ['lending.reports.lunas', 'lunas', 'lending/reports/lunas'],
            ['lending.reports.lunas.pdf', 'lunasPdf', 'lending/reports/lunas/pdf'],
            ['lending.reports.pelunasan', 'pelunasan', 'lending/reports/pelunasan'],
            ['lending.reports.pelunasan.pdf', 'pelunasanPdf', 'lending/reports/pelunasan/pdf'],
            ['lending.reports.pinjaman-hapus', 'pinjamanHapus', 'lending/reports/pinjaman-hapus'],
            ['lending.reports.pinjaman-hapus.pdf', 'pinjamanHapusPdf', 'lending/reports/pinjaman-hapus/pdf'],
            ['lending.reports.pinjaman-anggota-hapus', 'pinjamanAnggotaHapus', 'lending/reports/pinjaman-anggota-hapus'],
            ['lending.reports.pinjaman-anggota-hapus.pdf', 'pinjamanAnggotaHapusPdf', 'lending/reports/pinjaman-anggota-hapus/pdf'],
            ['lending.reports.kolek-kelompok', 'kolekKelompok', 'lending/reports/kolek-kelompok'],
            ['lending.reports.kolek-kelompok.pdf', 'kolekKelompokPdf', 'lending/reports/kolek-kelompok/pdf'],
            ['lending.reports.pojk-health', 'pojkHealth', 'lending/reports/pojk-health'],
            ['lending.reports.pojk-health.pdf', 'pojkHealthPdf', 'lending/reports/pojk-health/pdf'],
        ];
    }

    #[DataProvider('reportRouteProvider')]
    public function test_report_route_is_registered_and_points_to_public_method(string $name, string $method, string $uri): void
    {
        self::assertTrue(Route::has($name), "Route {$name} must be registered.");
        self::assertTrue(
            method_exists(LoanReportController::class, $method),
            "LoanReportController::{$method}() must exist.",
        );

        $route = Route::getRoutes()->getByName($name);
        self::assertNotNull($route);
        self::assertSame($uri, $route->uri(), "Route {$name} must resolve to {$uri}.");
        self::assertStringEndsWith('@'.$method, $route->getActionName(), "Route {$name} must point at {$method}.");

        $reflection = new ReflectionMethod(LoanReportController::class, $method);
        self::assertTrue($reflection->isPublic());
    }

    public function test_existing_report_routes_remain_intact(): void
    {
        foreach ([
            'lending.reports.portfolio',
            'lending.reports.portfolio.pdf',
            'lending.reports.lpp-desa',
            'lending.reports.lpp-desa.pdf',
            'lending.reports.kolek-desa',
            'lending.reports.kolek-desa.pdf',
            'lending.reports.tunggakan',
            'lending.reports.tunggakan.pdf',
            'lending.reports.jatuh-tempo',
            'lending.reports.jatuh-tempo.pdf',
            'lending.reports.schedule-vs-actual',
            'lending.reports.cadangan-penghapusan',
            'lending.reports.billing-notice',
            'lending.reports.tidak-layak',
        ] as $name) {
            self::assertTrue(Route::has($name), "Existing route {$name} must remain registered.");
        }
    }

    public function test_new_pdf_blade_views_exist(): void
    {
        foreach ([
            'reports.pdf.lending.kelompok_aktif',
            'reports.pdf.lending.pemanfaat_aktif',
            'reports.pdf.lending.proposal',
            'reports.pdf.lending.waiting',
            'reports.pdf.lending.waiting_list',
            'reports.pdf.lending.rekap_pengajuan_proposal',
            'reports.pdf.lending.lunas',
            'reports.pdf.lending.pelunasan',
            'reports.pdf.lending.pinjaman_hapus',
            'reports.pdf.lending.pinjaman_anggota_hapus',
            'reports.pdf.lending.kolek_kelompok',
            'reports.pdf.lending.pojk_health',
        ] as $view) {
            self::assertTrue(view()->exists($view), "Blade view {$view} must exist.");
        }
    }

    public function test_kolek_kelompok_page_renders_inertia_component(): void
    {
        $this->seedActiveLoanWithOverdue();

        $this->actingAs($this->user)
            ->get('/lending/reports/kolek-kelompok?year=2026&month=9')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Lending/Reports/KolekKelompok')
                ->has('products', 1)
                ->where('totals.loans_count', 1)
            );
    }

    public function test_kolek_kelompok_pdf_renders_pdf(): void
    {
        $this->seedActiveLoanWithOverdue();

        $response = $this->actingAs($this->user)
            ->get('/lending/reports/kolek-kelompok/pdf?year=2026&month=9');

        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
    }

    public function test_kolek_kelompok_pdf_weekly_variant_renders_pdf(): void
    {
        $this->seedActiveLoanWithOverdue();

        $response = $this->actingAs($this->user)
            ->get('/lending/reports/kolek-kelompok/pdf?year=2026&month=9&weekly=1');

        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
    }

    public function test_waiting_page_and_pdf_render(): void
    {
        $this->seedWaitingLoan();

        $this->actingAs($this->user)
            ->get('/lending/reports/waiting?year=2026&month=9')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Lending/Reports/Waiting')
                ->has('products', 1)
                ->where('totals.loans_count', 1)
            );

        $response = $this->actingAs($this->user)
            ->get('/lending/reports/waiting/pdf?year=2026&month=9');

        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
    }

    public function test_pojk_health_page_and_pdf_render(): void
    {
        $this->seedActiveLoanWithOverdue();

        $this->actingAs($this->user)
            ->get('/lending/reports/pojk-health?year=2026&month=9')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Lending/Reports/PojkHealth')
                ->has('analisis')
                ->has('analisis.kolek_items', 5)
                ->has('analisis.rekomendasi')
                ->has('analisis.kolek_detail')
            );

        $response = $this->actingAs($this->user)
            ->get('/lending/reports/pojk-health/pdf?year=2026&month=9');

        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
    }

    public function test_pojk_health_pdf_uses_landscape_orientation(): void
    {
        $this->seedActiveLoanWithOverdue();

        $response = $this->actingAs($this->user)
            ->get('/lending/reports/pojk-health/pdf?year=2026&month=9');

        $response->assertOk();

        $document = (new Parser)->parseContent((string) $response->getContent());
        $mediaBox = $document->getPages()[0]->getDetails(true)['MediaBox'];

        self::assertGreaterThan((float) $mediaBox[3], (float) $mediaBox[2], 'POJK health PDF must be landscape.');
    }

    public function test_all_new_pdf_reports_render_without_error(): void
    {
        $this->seedActiveLoanWithOverdue();
        $this->seedWaitingLoan();

        foreach ([
            'kelompok-aktif', 'pemanfaat-aktif', 'proposal', 'waiting', 'waiting-list',
            'rekap-pengajuan-proposal', 'lunas', 'pelunasan', 'pinjaman-hapus',
            'pinjaman-anggota-hapus', 'kolek-kelompok', 'pojk-health',
        ] as $slug) {
            $response = $this->actingAs($this->user)
                ->get("/lending/reports/{$slug}/pdf?year=2026&month=9");

            $response->assertOk();
            self::assertStringContainsString(
                'application/pdf',
                (string) $response->headers->get('Content-Type'),
                "PDF {$slug} must be application/pdf.",
            );
        }
    }

    private function seedActiveLoanWithOverdue(): Loan
    {
        $loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $this->productId,
            'sequence_number' => 1,
            'loan_number' => '001/PAR/001/09/2026',
            'proposed_at' => '2026-08-01',
            'disbursed_at' => '2026-09-01',
            'principal_amount' => 5000000,
            'interest_rate' => 1.5,
            'term_months' => 10,
            'installment_method' => 'flat',
            'status' => 'active',
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $loan->row_id,
            'group_row_id' => $this->group->row_id,
            'member_row_id' => null,
        ]);

        LoanBeneficiary::query()->create([
            'loan_row_id' => $loan->row_id,
            'member_row_id' => $this->member->row_id,
            'allocated_amount' => 5000000,
        ]);

        LoanInstallment::query()->create([
            'loan_row_id' => $loan->row_id,
            'installment_number' => 1,
            'due_date' => '2026-09-15',
            'principal_due' => 500000,
            'principal_paid' => 0,
            'interest_due' => 50000,
            'interest_paid' => 0,
            'status' => 'pending',
        ]);

        $payment = LoanPayment::query()->create([
            'loan_row_id' => $loan->row_id,
            'payment_number' => 'PAY-PAR-001',
            'paid_at' => '2026-09-20 10:00:00',
            'amount' => 100000,
        ]);

        LoanPaymentAllocation::query()->create([
            'payment_row_id' => $payment->row_id,
            'installment_row_id' => null,
            'component' => 'principal',
            'amount' => 100000,
        ]);

        return $loan;
    }

    private function seedWaitingLoan(): Loan
    {
        $loan = Loan::query()->create([
            'legacy_source' => 'group_loan',
            'loan_product_row_id' => $this->productId,
            'sequence_number' => 2,
            'loan_number' => '002/PAR/001/09/2026',
            'proposed_at' => '2026-09-01',
            'verified_at' => '2026-09-05',
            'approved_at' => '2026-09-10',
            'principal_amount' => 2500000,
            'interest_rate' => 1.5,
            'term_months' => 6,
            'installment_method' => 'flat',
            'status' => 'waiting',
        ]);

        LoanBorrower::query()->create([
            'loan_row_id' => $loan->row_id,
            'group_row_id' => $this->group->row_id,
            'member_row_id' => null,
        ]);

        LoanBeneficiary::query()->create([
            'loan_row_id' => $loan->row_id,
            'member_row_id' => $this->member->row_id,
            'allocated_amount' => 2500000,
        ]);

        return $loan;
    }
}
