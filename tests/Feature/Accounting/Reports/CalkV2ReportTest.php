<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting\Reports;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\Services\Reports\CalkV2Service;
use App\Http\Controllers\Accounting\ReportController;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * Paritas CALK V2 (legacy `calk_c`): daftar akun bertingkat + blok Jumlah
 * Liabilitas + Ekuitas + tanda tangan.
 */
final class CalkV2ReportTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private Account $cash;

    private Account $equity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([PreventRequestForgery::class]);
        $this->seedCoaAndPeriod();
        $this->postSampleJournals();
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
            ['accounting.reports.calk-v2', 'calkV2', 'accounting/reports/calk-v2'],
            ['accounting.reports.calk-v2.pdf', 'calkV2Pdf', 'accounting/reports/calk-v2/pdf'],
        ];
    }

    #[DataProvider('routeProvider')]
    public function test_route_is_registered_and_points_to_public_method(string $name, string $method, string $uri): void
    {
        self::assertTrue(Route::has($name), "Route {$name} must be registered.");
        self::assertTrue(method_exists(ReportController::class, $method), "ReportController::{$method}() must exist.");

        $route = Route::getRoutes()->getByName($name);
        self::assertNotNull($route);
        self::assertSame($uri, $route->uri());
        self::assertStringEndsWith('@'.$method, $route->getActionName());

        self::assertTrue((new ReflectionMethod(ReportController::class, $method))->isPublic());
    }

    public function test_existing_calk_routes_remain_intact(): void
    {
        foreach (['accounting.reports.calk', 'accounting.reports.calk.pdf', 'accounting.reports.calk.notes'] as $name) {
            self::assertTrue(Route::has($name), "Existing route {$name} must remain registered.");
        }
    }

    public function test_blade_view_exists_and_keeps_legacy_structure(): void
    {
        self::assertTrue(view()->exists('reports.pdf.calk_c'));

        $blade = (string) file_get_contents(resource_path('views/reports/pdf/calk_c.blade.php'));
        self::assertStringContainsString('CATATAN ATAS LAPORAN KEUANGAN', $blade);
        self::assertStringContainsString('Jumlah Liabilitas + Ekuitas', $blade);
        self::assertStringContainsString('Ada selisih antara Jumlah Aset dan Jumlah Liabilitas + Ekuitas sebesar', $blade);
        self::assertStringContainsString('{!! $tanda_tangan', $blade);
    }

    public function test_service_builds_sections_and_totals(): void
    {
        $data = app(CalkV2Service::class)->build(2026, 7);

        self::assertSame('Bulan Juli Tahun 2026', $data['sub_judul']);
        self::assertNotEmpty($data['sections']);
        self::assertEqualsWithDelta(1400000.0, (float) $data['total_asset'], 0.02);
        self::assertEqualsWithDelta(1400000.0, (float) $data['total_liability_equity'], 0.02);
        self::assertEqualsWithDelta(0.0, (float) $data['difference'], 0.02);
    }

    public function test_calk_v2_page_renders_inertia_component(): void
    {
        $this->actingAs($this->user())
            ->get('/accounting/reports/calk-v2?year=2026&month=7')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Accounting/Reports/CalkV2')
                ->has('sections')
                ->where('sub_judul', 'Bulan Juli Tahun 2026')
            );
    }

    public function test_calk_v2_pdf_renders_pdf(): void
    {
        $response = $this->actingAs($this->user())
            ->get('/accounting/reports/calk-v2/pdf?year=2026&month=7');

        $response->assertOk();
        self::assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
    }

    private User $user;

    private function user(): User
    {
        if (! isset($this->user)) {
            $this->user = User::query()->create([
                'public_id' => (string) Str::ulid(),
                'tenant_id' => $this->testTenant->row_id,
                'name' => 'Petugas CALK V2',
                'email' => 'calk-v2@example.test',
                'username' => 'calk_v2_user',
                'password' => 'password',
                'status' => 'active',
                'is_superadmin' => true,
            ]);
        }

        return $this->user;
    }

    private function seedCoaAndPeriod(): void
    {
        $createdAt = CarbonImmutable::parse('2026-07-01')->startOfDay();

        FiscalPeriod::query()->create([
            'fiscal_year' => 2026,
            'fiscal_month' => 7,
            'starts_at' => '2026-07-01',
            'ends_at' => '2026-07-31',
            'status' => 'open',
        ]);

        $l1Asset = Account::query()->create([
            'code' => '1.0.00.00', 'name' => 'Aset', 'account_type' => 'asset',
            'normal_balance' => 'D', 'level' => 1, 'is_postable' => false, 'is_active' => true,
            'created_at' => $createdAt,
        ]);
        $l2Asset = Account::query()->create([
            'code' => '1.1.00.00', 'name' => 'Aset Lancar', 'account_type' => 'asset',
            'normal_balance' => 'D', 'level' => 2, 'is_postable' => false, 'is_active' => true,
            'parent_row_id' => $l1Asset->row_id, 'created_at' => $createdAt,
        ]);
        $l3Asset = Account::query()->create([
            'code' => '1.1.01.00', 'name' => 'Kas', 'account_type' => 'asset',
            'normal_balance' => 'D', 'level' => 3, 'is_postable' => false, 'is_active' => true,
            'parent_row_id' => $l2Asset->row_id, 'created_at' => $createdAt,
        ]);
        $this->cash = Account::query()->create([
            'code' => '1.1.01.01', 'name' => 'Kas Tunai', 'account_type' => 'asset',
            'normal_balance' => 'D', 'level' => 4, 'is_postable' => true, 'is_active' => true,
            'parent_row_id' => $l3Asset->row_id, 'created_at' => $createdAt,
        ]);

        $l1Equity = Account::query()->create([
            'code' => '3.0.00.00', 'name' => 'Modal', 'account_type' => 'equity',
            'normal_balance' => 'C', 'level' => 1, 'is_postable' => false, 'is_active' => true,
            'created_at' => $createdAt,
        ]);
        $l2Equity = Account::query()->create([
            'code' => '3.1.00.00', 'name' => 'Modal Disetor', 'account_type' => 'equity',
            'normal_balance' => 'C', 'level' => 2, 'is_postable' => false, 'is_active' => true,
            'parent_row_id' => $l1Equity->row_id, 'created_at' => $createdAt,
        ]);
        $l3Equity = Account::query()->create([
            'code' => '3.1.01.00', 'name' => 'Modal', 'account_type' => 'equity',
            'normal_balance' => 'C', 'level' => 3, 'is_postable' => false, 'is_active' => true,
            'parent_row_id' => $l2Equity->row_id, 'created_at' => $createdAt,
        ]);
        $this->equity = Account::query()->create([
            'code' => '3.1.01.01', 'name' => 'Modal Pemilik', 'account_type' => 'equity',
            'normal_balance' => 'C', 'level' => 4, 'is_postable' => true, 'is_active' => true,
            'parent_row_id' => $l3Equity->row_id, 'created_at' => $createdAt,
        ]);
    }

    private function postSampleJournals(): void
    {
        $poster = app(JournalPostingService::class);

        $entry = JournalEntry::query()->create([
            'transaction_date' => '2026-07-05',
            'sequence_number' => 1,
            'description' => 'Setoran modal',
            'status' => 'draft',
        ]);
        JournalLine::query()->create([
            'journal_entry_row_id' => $entry->row_id, 'line_number' => 1,
            'account_row_id' => $this->cash->row_id, 'debit' => '1400000.00', 'credit' => '0.00',
        ]);
        JournalLine::query()->create([
            'journal_entry_row_id' => $entry->row_id, 'line_number' => 2,
            'account_row_id' => $this->equity->row_id, 'debit' => '0.00', 'credit' => '1400000.00',
        ]);
        $poster->post($entry, 1);
    }
}
