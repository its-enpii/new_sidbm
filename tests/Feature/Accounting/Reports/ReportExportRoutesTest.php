<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting\Reports;

use App\Http\Controllers\Accounting\ReportController;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Regression guard for the "26 rute hantu" incident:
 * every report export route must point at a real controller method, and the
 * unused ghost routes must not exist (they 500'd or dead-ended before).
 */
final class ReportExportRoutesTest extends TestCase
{
    /** @return list<string> */
    public static function excelMethodProvider(): array
    {
        return array_map(
            static fn (string $name): array => [$name],
            [
                'balanceSheetExcel',
                'incomeStatementExcel',
                'cashFlowExcel',
                'equityChangeExcel',
                'generalLedgerExcel',
                'journalsExcel',
                'trialBalanceExcel',
                'fixedAssetsExcel',
                'intangibleAssetsExcel',
            ],
        );
    }

    #[DataProvider('excelMethodProvider')]
    public function test_report_controller_has_excel_method(string $method): void
    {
        self::assertTrue(
            method_exists(ReportController::class, $method),
            "ReportController::{$method}() must exist (ghost route regression).",
        );

        $reflection = new ReflectionMethod(ReportController::class, $method);
        self::assertTrue($reflection->isPublic());
    }

    public function test_excel_export_routes_resolve_to_controller_methods(): void
    {
        $routes = [
            'accounting.reports.balance-sheet.excel' => 'balanceSheetExcel',
            'accounting.reports.income-statement.excel' => 'incomeStatementExcel',
            'accounting.reports.cash-flow.excel' => 'cashFlowExcel',
            'accounting.reports.equity-change.excel' => 'equityChangeExcel',
            'accounting.reports.general-ledger.excel' => 'generalLedgerExcel',
            'accounting.reports.journals.excel' => 'journalsExcel',
            'accounting.reports.trial-balance.excel' => 'trialBalanceExcel',
            'accounting.reports.assets.fixed.excel' => 'fixedAssetsExcel',
            'accounting.reports.assets.intangible.excel' => 'intangibleAssetsExcel',
        ];

        foreach ($routes as $name => $method) {
            self::assertTrue(Route::has($name), "Route {$name} must exist.");
            $action = Route::getRoutes()->getByName($name)->getActionName();
            self::assertStringEndsWith('@'.$method, $action, "Route {$name} must point at {$method}.");
            self::assertTrue(method_exists(ReportController::class, $method));
        }
    }

    public function test_ghost_lending_and_billing_routes_are_removed(): void
    {
        self::assertNull(Route::getRoutes()->getByName('lending.loans.edit'));
        self::assertNull(Route::getRoutes()->getByName('lending.proposals.edit'));
        self::assertNull(Route::getRoutes()->getByName('lending.proposals.submit'));
        self::assertNull(Route::getRoutes()->getByName('lending.proposals.reject'));
        self::assertNull(Route::getRoutes()->getByName('billing.invoices.checkout.tripay'));
        self::assertNull(Route::getRoutes()->getByName('master-data.groups.lookup'));
        self::assertNull(Route::getRoutes()->getByName('settings.whatsapp.pair'));
    }
}
