<?php

declare(strict_types=1);

namespace Tests\Feature\Lending;

use App\Http\Controllers\Accounting\ReportController;
use App\Http\Controllers\Lending\LoanReportController;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Paritas artefak laporan Tunggakan & Tagihan Jatuh Tempo serta dokumen
 * Berita Acara Migrasi Data Keuangan (Kepmendesa PDTT 136/2022).
 *
 * Menjaga agar rute & method controller tidak hilang (regression guard),
 * selaras dengan pola ReportExportRoutesTest.
 */
final class LoanArrearsAndDueBillingReportTest extends TestCase
{
    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function lendingRouteProvider(): array
    {
        return [
            ['lending.reports.tunggakan', 'tunggakan'],
            ['lending.reports.tunggakan.pdf', 'tunggakanPdf'],
            ['lending.reports.jatuh-tempo', 'jatuhTempo'],
            ['lending.reports.jatuh-tempo.pdf', 'jatuhTempoPdf'],
        ];
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function accountingRouteProvider(): array
    {
        return [
            ['accounting.reports.annual-pack.ba-migrasi.pdf', 'annualBaMigrasiPdf'],
        ];
    }

    #[DataProvider('lendingRouteProvider')]
    public function test_lending_report_routes_are_registered_and_point_to_methods(string $name, string $method): void
    {
        self::assertTrue(Route::has($name), "Route {$name} must be registered.");
        self::assertTrue(
            method_exists(LoanReportController::class, $method),
            "LoanReportController::{$method}() must exist.",
        );

        $action = Route::getRoutes()->getByName($name)->getActionName();
        self::assertStringEndsWith('@'.$method, $action, "Route {$name} must point at {$method}.");

        $reflection = new ReflectionMethod(LoanReportController::class, $method);
        self::assertTrue($reflection->isPublic());
    }

    #[DataProvider('accountingRouteProvider')]
    public function test_annual_ba_migrasi_route_is_registered_and_points_to_method(string $name, string $method): void
    {
        self::assertTrue(Route::has($name), "Route {$name} must be registered.");
        self::assertTrue(
            method_exists(ReportController::class, $method),
            "ReportController::{$method}() must exist.",
        );

        $action = Route::getRoutes()->getByName($name)->getActionName();
        self::assertStringEndsWith('@'.$method, $action, "Route {$name} must point at {$method}.");

        $reflection = new ReflectionMethod(ReportController::class, $method);
        self::assertTrue($reflection->isPublic());
    }

    public function test_lending_report_paths_are_reachable_by_uri(): void
    {
        $paths = [
            'lending/reports/tunggakan' => 'lending.reports.tunggakan',
            'lending/reports/tunggakan/pdf' => 'lending.reports.tunggakan.pdf',
            'lending/reports/jatuh-tempo' => 'lending.reports.jatuh-tempo',
            'lending/reports/jatuh-tempo/pdf' => 'lending.reports.jatuh-tempo.pdf',
        ];

        foreach ($paths as $uri => $name) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Route {$name} must exist.");
            self::assertSame($uri, $route->uri(), "Route {$name} must resolve to {$uri}.");
        }
    }

    public function test_ba_migrasi_blade_view_exists(): void
    {
        self::assertTrue(
            view()->exists('reports.pdf.annual.ba_migrasi'),
            'Blade view reports.pdf.annual.ba_migrasi must exist.',
        );
    }
}
