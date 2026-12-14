<?php

declare(strict_types=1);

namespace App\Http\Controllers\Lending;

use App\Domain\Access\Services\PermissionChecker;
use App\Domain\Lending\Services\Reports\CollectibilityReportService;
use App\Domain\Lending\Services\Reports\KelompokAktifReportService;
use App\Domain\Lending\Services\Reports\KolekPerKelompokReportService;
use App\Domain\Lending\Services\Reports\LoanArrearsReportService;
use App\Domain\Lending\Services\Reports\LoanBillingNoticeReportService;
use App\Domain\Lending\Services\Reports\LoanDueBillingReportService;
use App\Domain\Lending\Services\Reports\LoanPortfolioReportService;
use App\Domain\Lending\Services\Reports\LoanScheduleVsActualService;
use App\Domain\Lending\Services\Reports\LppReportService;
use App\Domain\Lending\Services\Reports\LunasReportService;
use App\Domain\Lending\Services\Reports\PelunasanReportService;
use App\Domain\Lending\Services\Reports\PemanfaatAktifReportService;
use App\Domain\Lending\Services\Reports\PinjamanAnggotaHapusReportService;
use App\Domain\Lending\Services\Reports\PinjamanHapusReportService;
use App\Domain\Lending\Services\Reports\PojkHealthReportService;
use App\Domain\Lending\Services\Reports\ProposalReportService;
use App\Domain\Lending\Services\Reports\RekapPengajuanProposalReportService;
use App\Domain\Lending\Services\Reports\UnfeasibleLoanReportService;
use App\Domain\Lending\Services\Reports\VerificationReportService;
use App\Domain\Lending\Services\Reports\WaitingListReportService;
use App\Domain\Lending\Services\Reports\WaitingLoanReportService;
use App\Domain\Membership\Models\Group;
use App\Models\Tenant\OrganizationUnit;
use App\Models\User;
use App\Support\ReportPdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class LoanReportController
{
    public function __construct(
        private readonly PermissionChecker $permissions,
        private readonly LoanPortfolioReportService $portfolio,
        private readonly LoanScheduleVsActualService $scheduleVsActual,
        private readonly LppReportService $lpp,
        private readonly CollectibilityReportService $collectibility,
        private readonly LoanBillingNoticeReportService $billingNoticeService,
        private readonly UnfeasibleLoanReportService $unfeasibleService,
        private readonly LoanArrearsReportService $arrearsService,
        private readonly LoanDueBillingReportService $dueBillingService,
        private readonly ReportPdf $pdf,
        private readonly KelompokAktifReportService $kelompokAktif,
        private readonly PemanfaatAktifReportService $pemanfaatAktif,
        private readonly ProposalReportService $proposalReport,
        private readonly WaitingLoanReportService $waitingLoan,
        private readonly WaitingListReportService $waitingList,
        private readonly RekapPengajuanProposalReportService $rekapPengajuanProposal,
        private readonly LunasReportService $lunas,
        private readonly PelunasanReportService $pelunasan,
        private readonly PinjamanHapusReportService $pinjamanHapus,
        private readonly PinjamanAnggotaHapusReportService $pinjamanAnggotaHapus,
        private readonly KolekPerKelompokReportService $kolekPerKelompok,
        private readonly PojkHealthReportService $pojkHealth,
        private readonly VerificationReportService $verification,
    ) {}

    public function portfolio(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$asOf, $filter] = $this->filters($request);

        return Inertia::render('Lending/Reports/Portfolio', [
            ...$this->portfolio->build($asOf, $filter),
            'filters' => ['as_of' => $asOf, 'filter' => $filter],
        ]);
    }

    public function portfolioPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$asOf, $filter] = $this->filters($request);
        $data = $this->portfolio->build($asOf, $filter);

        return $this->pdf->stream(
            'reports.pdf.loan_portfolio',
            $data,
            'portofolio-pinjaman-'.$asOf.'.pdf',
            'landscape',
        );
    }

    public function scheduleVsActual(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/ScheduleVsActual', [
            ...$this->scheduleVsActual->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function scheduleVsActualPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->scheduleVsActual->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.loan_schedule_vs_actual',
            $data,
            sprintf('rencana-realisasi-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function lppDesa(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');

        return Inertia::render('Lending/Reports/LppDesa', [
            ...$this->lpp->buildDesa($year, $month, is_string($product) ? $product : null),
            'filters' => ['year' => $year, 'month' => $month, 'product' => $product],
        ]);
    }

    public function lppDesaPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');
        $data = $this->lpp->buildDesa($year, $month, is_string($product) ? $product : null);

        return $this->pdf->stream(
            'reports.pdf.lending.lpp_desa',
            $data,
            sprintf('lpp-desa-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function lppKelompok(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');

        return Inertia::render('Lending/Reports/LppKelompok', [
            ...$this->lpp->buildKelompok($year, $month, is_string($product) ? $product : null),
            'filters' => ['year' => $year, 'month' => $month, 'product' => $product],
        ]);
    }

    public function lppKelompokPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');
        $data = $this->lpp->buildKelompok($year, $month, is_string($product) ? $product : null);

        return $this->pdf->stream(
            'reports.pdf.lending.lpp_kelompok',
            $data,
            sprintf('lpp-kelompok-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function kolekDesa(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');

        return Inertia::render('Lending/Reports/KolekDesa', [
            ...$this->collectibility->buildDesa($year, $month, is_string($product) ? $product : null),
            'filters' => ['year' => $year, 'month' => $month, 'product' => $product],
        ]);
    }

    public function kolekDesaPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');
        $data = $this->collectibility->buildDesa($year, $month, is_string($product) ? $product : null);

        return $this->pdf->stream(
            'reports.pdf.lending.kolek_desa',
            $data,
            sprintf('kolektibilitas-desa-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function cadanganPenghapusan(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');

        return Inertia::render('Lending/Reports/CadanganPenghapusan', [
            ...$this->collectibility->buildCadangan($year, $month, is_string($product) ? $product : null),
            'filters' => ['year' => $year, 'month' => $month, 'product' => $product],
        ]);
    }

    public function cadanganPenghapusanPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');
        $data = $this->collectibility->buildCadangan($year, $month, is_string($product) ? $product : null);

        return $this->pdf->stream(
            'reports.pdf.lending.cadangan_penghapusan',
            $data,
            sprintf('cadangan-penghapusan-ckpn-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function billingNotice(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $villageRowId = $request->filled('village_row_id') ? (int) $request->query('village_row_id') : null;
        $groupRowId = $request->filled('group_row_id') ? (int) $request->query('group_row_id') : null;
        $onlyDue = $request->query('only_due', '1') !== '0' && $request->query('only_due') !== 'false';

        $data = $this->billingNoticeService->build($year, $month, $villageRowId, $groupRowId, $onlyDue);

        $villages = OrganizationUnit::query()
            ->villages()
            ->active()
            ->orderBy('name')
            ->get(['row_id', 'name', 'code'])
            ->map(fn ($v): array => ['value' => (string) $v->row_id, 'label' => (string) $v->name, 'meta' => (string) ($v->code ?? '')])
            ->values()
            ->all();

        $groups = Group::query()
            ->with([
                'village:row_id,name,code',
                'activeOfficers.member.person',
            ])
            ->orderBy('name')
            ->get(['row_id', 'name', 'code', 'organization_unit_row_id'])
            ->map(function ($g): array {
                $chair = $g->activeOfficers->first(fn ($officer): bool => in_array(strtolower((string) $officer->position), ['chair', 'ketua', 'chief'], true));
                $chairName = $chair?->member?->person?->full_name;
                $villageName = $g->village?->name;

                return [
                    'value' => (string) $g->row_id,
                    'label' => (string) $g->name.' | '.($chairName ?: '-'),
                    'meta' => (string) $g->code.($villageName ? ' · '.$villageName : ''),
                    'code' => $g->code,
                    'village_row_id' => $g->organization_unit_row_id,
                ];
            })
            ->values()
            ->all();

        return Inertia::render('Lending/Reports/BillingNotice', [
            ...$data,
            'villages' => $villages,
            'groupsList' => $groups,
            'filters' => [
                'year' => $year,
                'month' => $month,
                'village_row_id' => $villageRowId ? (string) $villageRowId : null,
                'group_row_id' => $groupRowId ? (string) $groupRowId : null,
                'only_due' => $onlyDue,
            ],
        ]);
    }

    public function billingNoticePdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $villageRowId = $request->filled('village_row_id') ? (int) $request->query('village_row_id') : null;
        $groupRowId = $request->filled('group_row_id') ? (int) $request->query('group_row_id') : null;
        $onlyDue = $request->query('only_due', '1') !== '0' && $request->query('only_due') !== 'false';

        $data = $this->billingNoticeService->build($year, $month, $villageRowId, $groupRowId, $onlyDue);

        return $this->pdf->stream(
            'reports.pdf.loan_billing_notice',
            $data,
            sprintf('surat-tagihan-%04d-%02d.pdf', $year, $month),
            'portrait',
        );
    }

    public function tidakLayak(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');

        return Inertia::render('Lending/Reports/TidakLayak', [
            ...$this->unfeasibleService->build($year, $month, is_string($product) ? $product : null),
            'filters' => ['year' => $year, 'month' => $month, 'product' => $product],
        ]);
    }

    public function tidakLayakPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');
        $data = $this->unfeasibleService->build($year, $month, is_string($product) ? $product : null);

        return $this->pdf->stream(
            'reports.pdf.lending.tidak_layak',
            $data,
            sprintf('pinjaman-tidak-layak-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function tunggakan(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');

        return Inertia::render('Lending/Reports/Tunggakan', [
            ...$this->arrearsService->build($year, $month, is_string($product) ? $product : null),
            'filters' => ['year' => $year, 'month' => $month, 'product' => $product],
        ]);
    }

    public function tunggakanPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $product = $request->query('product', 'all');
        $data = $this->arrearsService->build($year, $month, is_string($product) ? $product : null);

        return $this->pdf->stream(
            'reports.pdf.lending.tunggakan',
            $data,
            sprintf('daftar-tunggakan-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function jatuhTempo(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $day = $request->filled('day') ? (int) $request->query('day') : null;
        $villageRowId = $request->filled('village_row_id') ? (int) $request->query('village_row_id') : null;

        $villages = OrganizationUnit::query()
            ->villages()
            ->active()
            ->orderBy('name')
            ->get(['row_id', 'name', 'code'])
            ->map(fn ($v): array => ['value' => (string) $v->row_id, 'label' => (string) $v->name, 'meta' => (string) ($v->code ?? '')])
            ->values()
            ->all();

        return Inertia::render('Lending/Reports/JatuhTempo', [
            ...$this->dueBillingService->build($year, $month, $day, $villageRowId),
            'villages' => $villages,
            'filters' => [
                'year' => $year,
                'month' => $month,
                'day' => $day,
                'village_row_id' => $villageRowId ? (string) $villageRowId : null,
            ],
        ]);
    }

    public function jatuhTempoPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $day = $request->filled('day') ? (int) $request->query('day') : null;
        $villageRowId = $request->filled('village_row_id') ? (int) $request->query('village_row_id') : null;
        $data = $this->dueBillingService->build($year, $month, $day, $villageRowId);

        return $this->pdf->stream(
            'reports.pdf.lending.jatuh_tempo',
            $data,
            sprintf('daftar-tagihan-jatuh-tempo-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    // --- Laporan paritas legacy perkembangan_piutang & POJK ---

    public function kelompokAktif(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/KelompokAktif', [
            ...$this->kelompokAktif->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function kelompokAktifPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->kelompokAktif->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.kelompok_aktif',
            $data,
            sprintf('daftar-kelompok-aktif-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function pemanfaatAktif(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/PemanfaatAktif', [
            ...$this->pemanfaatAktif->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function pemanfaatAktifPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->pemanfaatAktif->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.pemanfaat_aktif',
            $data,
            sprintf('daftar-pemanfaat-aktif-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function proposal(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/ProposalPinjaman', [
            ...$this->proposalReport->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function proposalPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->proposalReport->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.proposal',
            $data,
            sprintf('daftar-proposal-pinjaman-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function verifikasi(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/Verifikasi', [
            ...$this->verification->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function verifikasiPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->verification->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.verifikasi',
            $data,
            sprintf('daftar-verifikasi-pinjaman-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function waiting(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/Waiting', [
            ...$this->waitingLoan->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function waitingPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->waitingLoan->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.waiting',
            $data,
            sprintf('daftar-pinjaman-waiting-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function waitingList(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/WaitingList', [
            ...$this->waitingList->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function waitingListPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->waitingList->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.waiting_list',
            $data,
            sprintf('daftar-tunggu-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function rekapPengajuanProposal(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/RekapPengajuanProposal', [
            ...$this->rekapPengajuanProposal->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function rekapPengajuanProposalPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->rekapPengajuanProposal->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.rekap_pengajuan_proposal',
            $data,
            sprintf('pengajuan-proposal-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function lunas(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/Lunas', [
            ...$this->lunas->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function lunasPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->lunas->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.lunas',
            $data,
            sprintf('rekap-lunas-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function pelunasan(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/Pelunasan', [
            ...$this->pelunasan->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function pelunasanPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->pelunasan->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.pelunasan',
            $data,
            sprintf('daftar-pelunasan-3-bulan-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function pinjamanHapus(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/PinjamanHapus', [
            ...$this->pinjamanHapus->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function pinjamanHapusPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->pinjamanHapus->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.pinjaman_hapus',
            $data,
            sprintf('penghapusan-pinjaman-kelompok-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function pinjamanAnggotaHapus(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/PinjamanAnggotaHapus', [
            ...$this->pinjamanAnggotaHapus->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function pinjamanAnggotaHapusPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->pinjamanAnggotaHapus->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.pinjaman_anggota_hapus',
            $data,
            sprintf('penghapusan-pinjaman-anggota-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    public function kolekKelompok(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $weekly = $request->boolean('weekly');

        return Inertia::render('Lending/Reports/KolekKelompok', [
            ...$this->kolekPerKelompok->build($year, $month, null, $weekly),
            'filters' => ['year' => $year, 'month' => $month, 'weekly' => $weekly],
        ]);
    }

    public function kolekKelompokPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $weekly = $request->boolean('weekly');
        $data = $this->kolekPerKelompok->build($year, $month, null, $weekly);

        return $this->pdf->stream(
            'reports.pdf.lending.kolek_kelompok',
            $data,
            sprintf('kolektibilitas-kelompok-%s-%04d-%02d.pdf', $weekly ? 'mingguan' : 'bulanan', $year, $month),
            'landscape',
        );
    }

    public function pojkHealth(Request $request): InertiaResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);

        return Inertia::render('Lending/Reports/PojkHealth', [
            ...$this->pojkHealth->build($year, $month),
            'filters' => ['year' => $year, 'month' => $month],
        ]);
    }

    public function pojkHealthPdf(Request $request): Response|StreamedResponse
    {
        $this->authorize($request);
        [$year, $month] = $this->yearMonth($request);
        $data = $this->pojkHealth->build($year, $month);

        return $this->pdf->stream(
            'reports.pdf.lending.pojk_health',
            $data,
            sprintf('penilaian-tingkat-kesehatan-pojk-%04d-%02d.pdf', $year, $month),
            'landscape',
        );
    }

    private function authorize(Request $request): void
    {
        /** @var User|null $user */
        $user = $request->user();
        $this->permissions->denyUnless($user, 'loans.view');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function filters(Request $request): array
    {
        $asOf = (string) $request->query('as_of', date('Y-m-d'));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) !== 1) {
            $asOf = date('Y-m-d');
        }

        $filter = (string) $request->query('filter', 'all');
        if (! in_array($filter, ['all', 'overdue', 'current'], true)) {
            $filter = 'all';
        }

        return [$asOf, $filter];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function yearMonth(Request $request): array
    {
        $year = (int) $request->query('year', date('Y'));
        $month = (int) $request->query('month', date('n'));
        if ($year < 2000 || $year > 2100) {
            $year = (int) date('Y');
        }
        if ($month < 1 || $month > 12) {
            $month = (int) date('n');
        }

        return [$year, $month];
    }
}
