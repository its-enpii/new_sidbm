<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Services\Reports;

use App\Domain\Accounting\Services\AccountBalanceQuery;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Reports\Services\ReportSignatureService;

/**
 * CALK V2 — paritas legacy `pelaporan.view.calk_c`.
 *
 * Berbeda dari CALK v1: V2 hanya menyajikan daftar akun bertingkat
 * (level 1 → 2 → 3 → 4) dengan saldo s.d. tanggal kondisi, ditutup
 * dengan "Jumlah Liabilitas + Ekuitas" dan blok tanda tangan.
 *
 * Sumber data: tabel akun/jurnal modern (BalanceSheetService::buildDetailTree),
 * bukan tabel legacy `akun_level*`.
 */
final class CalkV2Service
{
    private ReportSignatureService $signatures;

    public function __construct(
        private readonly AccountBalanceQuery $balances,
        private readonly BalanceSheetService $balanceSheet,
        ?ReportSignatureService $signatures = null,
    ) {
        $this->signatures = $signatures ?? app(ReportSignatureService::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(int $year, ?int $month): array
    {
        $period = $this->balances->resolvePeriod($year, $month);
        $asOf = (string) $period['as_of'];

        $summary = $this->balanceSheet->buildDetailTree($year, $month);
        $profile = OrganizationProfile::query()->first();

        $identity = [
            'legal_name' => (string) ($profile?->legal_name ?? ''),
            'short_name' => $profile?->short_name,
            'district_name' => (string) ($profile?->district_name ?? ''),
            'regency_name' => (string) ($profile?->regency_name ?? ''),
            'registration_number' => (string) ($profile?->registration_number ?? ''),
            'address' => (string) ($profile?->address ?? ''),
            'phone' => (string) ($profile?->phone ?? ''),
            'logo_url' => $profile?->logo_url ?? null,
            'email' => (string) ($profile?->email ?? ''),
        ];

        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $subJudul = 'Tahun '.$year;
        if ($month !== null) {
            $subJudul = 'Bulan '.($monthNames[$month] ?? $month).' Tahun '.$year;
        }

        return [
            'year' => $year,
            'month' => $month,
            'as_of' => $asOf,
            'period' => $period,
            'period_label' => (string) ($period['period_label'] ?? $subJudul),
            'tanggal_nama' => $subJudul,
            'sub_judul' => $subJudul,
            'nama_lembaga' => (string) ($profile?->legal_name ?? ''),
            'identity' => $identity,
            'sections' => $summary['sections'] ?? [],
            'total_asset' => round((float) ($summary['total_asset'] ?? 0), 2),
            'total_liability_equity' => round((float) ($summary['total_liability_equity'] ?? 0), 2),
            'difference' => round((float) ($summary['difference'] ?? 0), 2),
            'tanda_tangan' => $this->signatures->html('calk_c', [
                'year' => $year,
                'month' => $month,
                'as_of' => $asOf,
                'identity' => $identity,
            ]),
        ];
    }
}
