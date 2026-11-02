<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Services\Reports;

use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Models\Tenant\OrganizationUnit;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Paket Dokumen Pelaporan Tahunan & Administratif:
 * - Cover Buku Laporan
 * - Surat Pengantar Laporan
 * - Berita Acara Pergantian / Pengesahan Laporan
 * - Naskah Kesepakatan Bersama (MoU Antar Desa)
 */
final class AnnualReportPackService
{
    private ReportSignatureService $signatures;

    public function __construct(
        private readonly TenantContext $context,
        ?ReportSignatureService $signatures = null,
    ) {
        $this->signatures = $signatures ?? app(ReportSignatureService::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(int $year, ?int $month = null, string $type = 'cover'): array
    {
        $month = $month ?? 12;
        $profile = OrganizationProfile::query()->first();
        $villages = OrganizationUnit::query()->orderBy('code')->get();

        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        $asOfDate = CarbonImmutable::createFromDate($year, $month, 1)->endOfMonth();

        return [
            'type' => $type,
            'year' => $year,
            'month' => $month,
            'period_label' => ($monthNames[$month] ?? "Bulan {$month}")." {$year}",
            'date_formatted' => $asOfDate->locale('id')->translatedFormat('d F Y'),
            'date_latin' => $asOfDate->locale('id')->translatedFormat('d F Y'),
            'ba_migrasi' => $this->baMigrasiContext($asOfDate),
            'identity' => [
                'legal_name' => (string) ($profile?->legal_name ?? 'BUMDesma LKD'),
                'short_name' => $profile?->short_name,
                'district_name' => $profile?->district_name ?? '',
                'regency_name' => $profile?->regency_name ?? '',
                'province_name' => $profile?->province_name ?? '',
                'address' => $profile?->address ?? '',
                'phone' => $profile?->phone ?? '',
                'email' => $profile?->email ?? '',
                'registration_number' => $profile?->registration_number ?? '',
                'director_name' => $profile?->director_name ?? 'Direktur Utama',
                'director_title' => $profile?->director_title ?? 'Direktur Utama',
                'supervisor_name' => $profile?->supervisor_name ?? 'Ketua Badan Pengawas',
                'advisor_name' => $profile?->advisor_name ?? 'Penasihat',
                'regency_address' => $profile?->regency_address ?? '',
                'regency_code' => $profile?->regency_code ?? '',
                'logo_url' => $profile?->logo_url ?? null,
            ],
            'villages' => $villages->map(fn ($v) => [
                'name' => (string) $v->name,
                'code' => (string) $v->code,
                'head_name' => (string) ($v->head_name ?? 'Kepala Desa'),
            ])->all(),
            'tanda_tangan' => $this->signatures->html('default', [
                'tanggal' => $asOfDate,
                'identity' => [
                    'legal_name' => (string) ($profile?->legal_name ?? 'BUMDesma LKD'),
                    'short_name' => $profile?->short_name,
                    'district_name' => $profile?->district_name ?? '',
                    'regency_name' => $profile?->regency_name ?? '',
                    'province_name' => $profile?->province_name ?? '',
                    'address' => $profile?->address ?? '',
                    'phone' => $profile?->phone ?? '',
                    'email' => $profile?->email ?? '',
                    'registration_number' => $profile?->registration_number ?? '',
                    'director_name' => $profile?->director_name ?? 'Direktur Utama',
                    'director_title' => $profile?->director_title ?? 'Direktur Utama',
                    'supervisor_name' => $profile?->supervisor_name ?? 'Ketua Badan Pengawas',
                    'advisor_name' => $profile?->advisor_name ?? 'Penasihat',
                    'regency_address' => $profile?->regency_address ?? '',
                    'regency_code' => $profile?->regency_code ?? '',
                    'logo_url' => $profile?->logo_url ?? null,
                ],
            ]),
        ];
    }

    /**
     * Konteks naskah Berita Acara Perubahan Format Pelaporan & Migrasi Data Keuangan
     * sesuai Sistem Informasi Bumdesma LKD (PP No. 11/2021, Permendesa PDTT No. 15/2021
     * dan Kepmendesa PDTT No. 136/2022). Menggantikan data legacy
     * `ba_pergantian_laporan.blade.php` yang bergantung pada tabel kom_saldo/rekening eks PNPM.
     *
     * @return array<string, mixed>
     */
    private function baMigrasiContext(CarbonImmutable $date): array
    {
        return [
            'regulation' => 'Keputusan Menteri Desa, Pembangunan Daerah Tertinggal, dan Transmigrasi Republik Indonesia Nomor 136 tahun 2022 tentang Panduan Pelaporan Keuangan BUMDes, BUMDesa, dan BUMDesma LKD',
            'effective_date' => $date->toDateString(),
            'inventory_classification' => [
                'Tanah dengan umur ekonomis selamanya',
                'Gedung dengan umur ekonomis 20 tahun',
                'Kendaraan dengan umur ekonomis 10 tahun',
                'Komputer dan pendukungnya dengan umur ekonomis 4 tahun',
                'Peralatan umum dengan umur ekonomis 5 tahun.',
            ],
            'reklasifikasi_points' => [
                'Dilakukan pemisahan, penggantian nama akun (reklasifikasi) dan koreksi beban penyusutan (revaluasi aset) berdasarkan norma penyusutan terkait dengan akun Biaya dibayar dimuka, Inventaris dan aktiva tetap.',
                'Memisahkan nominal Cadangan Resiko Pinjaman dari Surplus ditahan dan/atau memperhitungkan ulang nilai resiko berdasarkan kolektibilitas.',
                'Hasil perhitungan ulang (revaluasi) aset disajikan pada lampiran Laporan Posisi Keuangan sesuai pola penyajian eks PNPM Mandiri Perdesaan menjadi format Kepmendesa PDTT Nomor 136 Tahun 2022.',
            ],
            'bendahara_name' => 'Bendahara',
            'bp_label' => 'Badan Pengawas',
            'bkad_label' => 'BKAD',
        ];
    }
}
