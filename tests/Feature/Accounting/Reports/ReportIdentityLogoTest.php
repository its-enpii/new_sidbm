<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting\Reports;

use App\Domain\Accounting\Services\Reports\CashFlowService;
use App\Domain\Accounting\Services\Reports\EquityChangeService;
use App\Domain\Lending\Services\Reports\LoanPortfolioReportService;
use App\Domain\Lending\Services\Reports\LoanScheduleVsActualService;
use App\Domain\Membership\Models\OrganizationProfile;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class ReportIdentityLogoTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();

        OrganizationProfile::query()->create([
            'id' => 1,
            'legal_name' => 'BUMDes Logo Test',
            'short_name' => 'Logo Test',
            'logo_path' => 'branding/logo-test.png',
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_identity_logo_url_is_populated_when_logo_path_is_set(): void
    {
        $reports = [
            'cash_flow' => app(CashFlowService::class)->build(2026, 7),
            'equity_change' => app(EquityChangeService::class)->build(2026, 7),
            'loan_portfolio' => app(LoanPortfolioReportService::class)->build('2026-07-31'),
            'loan_schedule_vs_actual' => app(LoanScheduleVsActualService::class)->build(2026, 7),
        ];

        foreach ($reports as $key => $report) {
            self::assertNotNull($report['identity']['logo_url'], "{$key} identity.logo_url should not be null");
            self::assertStringContainsString('branding/logo-test.png', (string) $report['identity']['logo_url'], $key);
        }
    }
}
