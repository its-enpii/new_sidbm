<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Accounting\Services\Reports\BalanceSheetService;
use App\Domain\Accounting\Services\Reports\IncomeStatementService;
use App\Domain\Accounting\Services\Reports\TrialBalanceService;
use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan PENILAIAN TINGKAT KESEHATAN POJK + lampiran KOLEKTIBILITAS DETAIL
 * (paritas legacy `pelaporan/view/pojk/penilaian_tingkat_kesehatan` &
 * `kolektibilitas_detail`, kontrak data dari `PelaporanController::PTK_POJK`).
 *
 * Kontrak data: outstanding_pinjaman, npl_neto, cadangan_ppap_terbentuk,
 * ppap_wajib_minimum, ppap_coverage, pendapatan, biaya, laba_bersih, roa,
 * kolek_items, sum_kolek_total, rasio_solvabilitas/ekuitas/npl/likuiditas,
 * skor CAMEL (permodalan/kualitas_aset/manajemen/rentabilitas/likuiditas/komposit),
 * pk, pk_label, status_pengawasan, status_pengawasan_alasan, rekomendasi, kolek_detail.
 *
 * PDF dikeluarkan portrait (penilaian) + landscape (lampiran kolektibilitas) digabung
 * lewat `@page landscape_page` di blade — mengikuti perilaku legacy.
 */
final class PojkHealthReportService
{
    use BuildsLegacyLoanReports;

    /**
     * Prosentase PPAP wajib per kolektibilitas POJK.
     *
     * @var list<array{name: string, prosentase: float}>
     */
    private const KOLEK_ITEMS = [
        ['name' => 'Lancar', 'prosentase' => 0.0],
        ['name' => 'Dalam Perhatian Khusus', 'prosentase' => 5.0],
        ['name' => 'Kurang Lancar', 'prosentase' => 15.0],
        ['name' => 'Diragukan', 'prosentase' => 50.0],
        ['name' => 'Macet', 'prosentase' => 100.0],
    ];

    private ReportSignatureService $signatures;

    public function __construct(
        private readonly TenantContext $context,
        private readonly BalanceSheetService $balanceSheet,
        private readonly IncomeStatementService $incomeStatement,
        private readonly TrialBalanceService $trialBalance,
        private readonly CollectibilityReportService $collectibility,
        ?ReportSignatureService $signatures = null,
    ) {
        $this->signatures = $signatures ?? app(ReportSignatureService::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(int $year, ?int $month = null): array
    {
        $month = $month ?? (int) date('n');
        $tenantId = $this->context->id();
        $asOf = CarbonImmutable::createFromDate($year, $month, 1)->endOfMonth()->toDateString();

        // 1. Neraca & Laba Rugi (data keuangan modern)
        $balance = $this->balanceSheet->build($year, $month);
        $income = $this->incomeStatement->build($year, $month);
        $totalAset = (float) ($balance['totals']['assets'] ?? 0);
        $totalEkuitas = (float) ($balance['totals']['equity'] ?? 0);
        $pendapatan = (float) ($income['totals']['revenue'] ?? 0);
        $biaya = (float) ($income['totals']['expense'] ?? 0);
        $labaBersih = round($pendapatan - $biaya, 2);

        $liabilities = max(0.0, round($totalAset - $totalEkuitas, 2));
        $kasSetaraKas = 0.0;
        $liabilitasLancar = 0.0;
        $modalDisetor = 0.0;
        foreach ($balance['sections'] ?? [] as $section) {
            foreach ($section['children'] ?? [] as $l2) {
                $balanceValue = (float) ($l2['balance'] ?? 0);
                $code = (string) ($l2['code'] ?? '');
                if (str_starts_with($code, '1.1.01') || str_starts_with($code, '1.1.02')) {
                    $kasSetaraKas += $balanceValue;
                }
                if (str_starts_with($code, '2.1')) {
                    $liabilitasLancar += $balanceValue;
                }
                if (str_starts_with($code, '3.1')) {
                    $modalDisetor += $balanceValue;
                }
            }
        }

        // 2. Cadangan piutang (CKPN / PPAP terbentuk)
        $ckpn = (float) ($this->collectibility->buildCadangan($year, $month)['totals']['total_ckpn'] ?? 0);

        // 3. Kolektibilitas POJK (5 kategori, saldo pokok)
        $kolek = $this->buildKolek($tenantId, $year, $asOf);

        $outstanding = (float) $kolek['outstanding_pinjaman'];
        $nplNeto = (float) $kolek['npl_neto'];
        $ppapWajib = (float) $kolek['ppap_wajib_minimum'];

        $rasioSolvabilitas = $liabilities > 0 ? round(($totalAset / $liabilities) * 100, 2) : 0.0;
        $rasioEkuitas = $modalDisetor > 0 ? round(($totalEkuitas / $modalDisetor) * 100, 2) : 0.0;
        $rasioNpl = $outstanding > 0 ? round(($nplNeto / $outstanding) * 100, 2) : 0.0;
        $rasioLikuiditas = $liabilitasLancar > 0 ? round(($kasSetaraKas / $liabilitasLancar) * 100, 2) : 0.0;
        $roa = $totalAset > 0 ? round(($labaBersih / $totalAset) * 100, 2) : 0.0;
        $ppapCoverage = $ppapWajib <= 0 ? 100.0 : ($ckpn > 0 ? round(($ckpn / $ppapWajib) * 100, 2) : 0.0);

        // 4. Skor CAMEL
        $skorSolv = $this->scoreBand($rasioSolvabilitas, [120 => 100, 115 => 75, 110 => 50, 105 => 25, 0 => 0]);
        $skorEk = $this->scoreBand($rasioEkuitas, [100 => 100, 90 => 75, 75 => 50, 60 => 25, 0 => 0]);
        $skorPermodalan = ($skorSolv + $skorEk) / 2;

        $skorNpl = $this->scoreBandReverse($rasioNpl, [2 => 100, 3.5 => 75, 5 => 50, 10 => 25, 100 => 0]);
        $skorPpap = $this->scoreBand($ppapCoverage, [100 => 100, 80 => 75, 60 => 50, 40 => 25, 0 => 0]);
        $skorKualitasAset = ($skorNpl + $skorPpap) / 2;

        $skorManajemen = 75;
        $skorRentabilitas = $this->scoreBand($roa, [2.5 => 100, 1.5 => 75, 0.5 => 50, 0 => 25, -9999 => 0]);
        $skorLikuiditas = $this->scoreBand($rasioLikuiditas, [10 => 100, 7 => 75, 4 => 50, 2 => 25, 0 => 0]);

        $skorKomposit = ($skorPermodalan * 0.25) + ($skorKualitasAset * 0.35) + ($skorManajemen * 0.20)
            + ($skorRentabilitas * 0.10) + ($skorLikuiditas * 0.10);

        $triggerPk5 = ($rasioNpl >= 25) || ($rasioEkuitas < 50) || ($ppapCoverage < 50);

        $pk = 5;
        if (! $triggerPk5) {
            $pk = match (true) {
                $skorKomposit >= 81 => 1,
                $skorKomposit >= 66 => 2,
                $skorKomposit >= 51 => 3,
                default => 4,
            };
        }

        $pkLabels = [1 => 'Sangat Sehat', 2 => 'Sehat', 3 => 'Cukup Sehat', 4 => 'Kurang Sehat', 5 => 'Tidak Sehat'];
        $pkLabel = $pkLabels[$pk];

        $alasan = [];
        $warna = '#28a745';
        if ($pk === 5) {
            $status = 'Pengawasan Khusus';
            $warna = '#dc3545';
            $alasan[] = 'Peringkat Komposit (PK 5)';
        } elseif ($rasioEkuitas < 50 || $rasioNpl >= 25) {
            $status = 'Pengawasan Khusus';
            $warna = '#dc3545';
            if ($rasioEkuitas < 50) {
                $alasan[] = 'Rasio Ekuitas <50% ('.number_format($rasioEkuitas, 2).'%)';
            }
            if ($rasioNpl >= 25) {
                $alasan[] = 'NPL Neto >=25% ('.number_format($rasioNpl, 2).'%)';
            }
        } elseif ($pk === 4 || ($rasioEkuitas >= 50 && $rasioEkuitas < 75) || ($rasioNpl > 5 && $rasioNpl < 25)) {
            $status = 'Pengawasan Intensif';
            $warna = '#fd7e14';
            if ($pk === 4) {
                $alasan[] = 'Peringkat Komposit (PK 4)';
            }
            if ($rasioEkuitas >= 50 && $rasioEkuitas < 75) {
                $alasan[] = 'Rasio Ekuitas 50% s.d <75% ('.number_format($rasioEkuitas, 2).'%)';
            }
            if ($rasioNpl > 5 && $rasioNpl < 25) {
                $alasan[] = 'NPL Neto >5% s.d <25% ('.number_format($rasioNpl, 2).'%)';
            }
        } else {
            $status = 'Pengawasan Normal';
            $alasan[] = 'Seluruh rasio utama terpenuhi';
        }

        $analisis = [
            'total_aset' => $totalAset,
            'total_liabilitas' => $liabilities,
            'kas_setara_kas' => $kasSetaraKas,
            'liabilitas_lancar' => $liabilitasLancar,
            'modal_disetor' => $modalDisetor,
            'total_ekuitas' => $totalEkuitas,
            'outstanding_pinjaman' => $outstanding,
            'npl_neto' => $nplNeto,
            'cadangan_ppap_terbentuk' => $ckpn,
            'ppap_wajib_minimum' => $ppapWajib,
            'ppap_coverage' => $ppapCoverage,
            'pendapatan' => $pendapatan,
            'biaya' => $biaya,
            'laba_bersih' => $labaBersih,
            'roa' => $roa,
            'kolek_items' => $kolek['kolek_items'],
            'sum_kolek_total' => $kolek['sum_kolek_total'],
            'rasio_solvabilitas' => $rasioSolvabilitas,
            'rasio_ekuitas' => $rasioEkuitas,
            'rasio_npl_neto' => $rasioNpl,
            'rasio_likuiditas' => $rasioLikuiditas,
            'skor_permodalan' => $skorPermodalan,
            'skor_kualitas_aset' => $skorKualitasAset,
            'skor_manajemen' => $skorManajemen,
            'skor_rentabilitas' => $skorRentabilitas,
            'skor_likuiditas' => $skorLikuiditas,
            'skor_komposit' => $skorKomposit,
            'pk' => $pk,
            'pk_label' => $pkLabel,
            'status_pengawasan' => $status,
            'status_pengawasan_label' => $status,
            'status_pengawasan_warna' => $warna,
            'status_pengawasan_alasan' => implode('; ', $alasan),
            'rekomendasi' => $this->rekomendasi([
                'total_aset' => $totalAset,
                'total_liabilitas' => $liabilities,
                'kas_setara_kas' => $kasSetaraKas,
                'liabilitas_lancar' => $liabilitasLancar,
                'modal_disetor' => $modalDisetor,
                'total_ekuitas' => $totalEkuitas,
                'outstanding_pinjaman' => $outstanding,
                'npl_neto' => $nplNeto,
                'cadangan_ppap_terbentuk' => $ckpn,
                'ppap_wajib_minimum' => $ppapWajib,
                'ppap_coverage' => $ppapCoverage,
                'pendapatan' => $pendapatan,
                'biaya' => $biaya,
                'laba_bersih' => $labaBersih,
                'rasio_solvabilitas' => $rasioSolvabilitas,
                'rasio_ekuitas' => $rasioEkuitas,
                'rasio_npl_neto' => $rasioNpl,
                'rasio_likuiditas' => $rasioLikuiditas,
                'roa' => $roa,
            ]),
            'kolek_detail' => $kolek['detail'],
        ];

        $monthNames = $this->monthNames();

        return [
            'year' => $year,
            'month' => $month,
            'period_label' => 'Per '.$this->indonesianDate($asOf),
            'sub_judul' => 'Per '.$this->indonesianDate($asOf),
            'month_label' => ($monthNames[$month] ?? "Bulan {$month}").' '.$year,
            'laporan_portrait' => 'Penilaian Tingkat Kesehatan POJK',
            'identity' => $this->identity(),
            'analisis' => $analisis,
            'tanda_tangan' => $this->signatures->html('laporan_keuangan', [
                'year' => $year,
                'month' => $month,
                'as_of' => $asOf,
                'identity' => $this->identity(),
            ]),
        ];
    }

    /**
     * Hitung kolektibilitas POJK 5 kategori + lampiran detail per produk/desa/kelompok.
     *
     * @return array<string, mixed>
     */
    private function buildKolek(int $tenantId, int $year, string $asOf): array
    {
        $loans = $this->groupLoansBase($tenantId, $asOf)
            ->whereIn('l.status', self::LEGACY_ACTIVE_STATUSES)
            ->whereNotNull('l.disbursed_at')
            ->where('l.disbursed_at', '<=', $asOf)
            ->orderBy('l.disbursed_at')
            ->orderBy('l.id')
            ->get([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.loan_product_row_id',
                'l.disbursed_at',
                'l.completed_at',
                'l.principal_amount',
                'l.status',
                'g.name as group_name',
                'v.name as village_name',
                'v.code as village_code',
            ]);

        $loanRowIds = $loans->pluck('row_id')->map(fn ($id) => (int) $id)->all();
        $inst = $this->installmentTotals($tenantId, $loanRowIds, $asOf);
        $paid = $this->allocationTotals($tenantId, $loanRowIds, $asOf);

        $sumKolek = array_fill(0, count(self::KOLEK_ITEMS), 0.0);
        $outstanding = 0.0;
        $npl = 0.0;
        $ppapWajib = 0.0;

        $detailRows = [];
        foreach ($loans as $loan) {
            $i = $inst->get($loan->row_id);
            $p = $paid->get($loan->row_id);

            $saldoPokok = max(0.0, round((float) $loan->principal_amount - (float) ($p->sum_pokok ?? 0), 2));
            $tunggakanPokok = max(0.0, round((float) ($i->target_pokok ?? 0) - (float) ($p->sum_pokok ?? 0), 2));

            $isClosed = (string) $loan->status === 'completed'
                && $loan->completed_at !== null && (string) $loan->completed_at <= $asOf;
            if ($isClosed) {
                $saldoPokok = 0.0;
                $tunggakanPokok = 0.0;
            }

            $monthsLate = $this->monthsLate($loan, $i, $tunggakanPokok, $asOf);
            $kategori = match (true) {
                $monthsLate <= 3 => 0,
                $monthsLate <= 6 => 1,
                $monthsLate <= 9 => 2,
                $monthsLate <= 12 => 3,
                default => 4,
            };

            $sumKolek[$kategori] += $saldoPokok;
            $outstanding += $saldoPokok;
            if ($kategori >= 2) {
                $npl += $saldoPokok;
            }
            $ppapWajib += $saldoPokok * (self::KOLEK_ITEMS[$kategori]['prosentase'] / 100);

            $detailRows[] = [
                'loan_id' => (int) $loan->id,
                'product_code' => (string) ($this->productCode($tenantId, (int) $loan->loan_product_row_id)),
                'disbursed_at' => $loan->disbursed_at !== null ? (string) $loan->disbursed_at : null,
                'group_name' => (string) ($loan->group_name ?? '-'),
                'village_code' => (string) ($loan->village_code ?? '-'),
                'village_name' => (string) ($loan->village_name ?? 'Lain-lain'),
                'alokasi' => (float) $loan->principal_amount,
                'saldo_pokok' => $saldoPokok,
                'percent' => (float) $loan->principal_amount > 0 ? (int) floor(($saldoPokok / (float) $loan->principal_amount) * 100) : 0,
                'tunggakan_pokok' => $tunggakanPokok,
                'months_late' => $monthsLate,
                'kategori' => $kategori + 1,
                'kategori_label' => self::KOLEK_ITEMS[$kategori]['name'],
                'status' => (string) $loan->status,
            ];
        }

        return [
            'kolek_items' => self::KOLEK_ITEMS,
            'sum_kolek_total' => array_map(fn ($v) => round($v, 2), $sumKolek),
            'npl_neto' => round($npl, 2),
            'ppap_wajib_minimum' => round($ppapWajib, 2),
            'outstanding_pinjaman' => round($outstanding, 2),
            'detail' => $detailRows,
        ];
    }

    /**
     * @var array<int, string>|null
     */
    private ?array $productCodes = null;

    private function indonesianDate(string $date): string
    {
        $parts = explode('-', $date);
        if (count($parts) !== 3) {
            return $date;
        }

        return (int) $parts[2].' '.($this->monthNames()[(int) $parts[1]] ?? $parts[1]).' '.$parts[0];
    }

    private function productCode(int $tenantId, int $rowId): string
    {
        if ($this->productCodes === null) {
            $this->productCodes = DB::connection('tenant')
                ->table('loan_products')
                ->where('tenant_id', $tenantId)
                ->pluck('code', 'row_id')
                ->mapWithKeys(fn ($code, $id) => [(int) $id => (string) $code])
                ->all();
        }

        return $this->productCodes[$rowId] ?? '-';
    }

    private function monthsLate(object $loan, ?object $inst, float $tunggakanPokok, string $asOf): int
    {
        if ($tunggakanPokok <= 0 || $loan->disbursed_at === null) {
            return 0;
        }

        $firstDue = $inst->first_due ?? null;
        $end = CarbonImmutable::parse($asOf);
        $start = CarbonImmutable::parse($firstDue ?? (string) $loan->disbursed_at);
        if ($start->greaterThan($end)) {
            return 0;
        }

        return max(1, (int) $start->diffInMonths($end) + 1);
    }

    /**
     * @param  array<int|float, float>  $bands
     */
    private function scoreBand(float $value, array $bands): float
    {
        foreach ($bands as $min => $score) {
            if ($value >= (float) $min) {
                return (float) $score;
            }
        }

        return 0.0;
    }

    /**
     * @param  array<int|float, float>  $bands
     */
    private function scoreBandReverse(float $value, array $bands): float
    {
        foreach ($bands as $max => $score) {
            if ($value <= (float) $max) {
                return (float) $score;
            }
        }

        return 0.0;
    }

    /**
     * Rekomendasi perbaikan per aspek CAMEL (paritas `ptkPojkRekomendasi`).
     *
     * @param  array<string, float>  $a
     * @return list<array{aspek: string, temuan: string, perbaikan: string}>
     */
    private function rekomendasi(array $a): array
    {
        $rp = fn (float $n): string => 'Rp '.number_format($n, 0, ',', '.');

        $items = [];

        if ($a['rasio_solvabilitas'] < 110) {
            $target = $a['total_liabilitas'] * 1.10;
            $items[] = [
                'aspek' => 'Permodalan',
                'temuan' => 'Rasio Solvabilitas '.number_format($a['rasio_solvabilitas'], 2).'% di bawah batas minimum 110%.',
                'perbaikan' => 'Tambahkan modal/hibah atau simpanan anggota minimal '.$rp(max(0.0, $target - $a['total_aset']))
                    .' sehingga Total Aset minimal '.$rp($target).' (110% dari Liabilitas '.$rp($a['total_liabilitas']).'); '
                    .'atau kurangi liabilitas dengan membayar jatuh tempo simpanan anggota/utang pihak ketiga tepat waktu.',
            ];
        }

        if ($a['rasio_ekuitas'] < 75) {
            $items[] = [
                'aspek' => 'Permodalan',
                'temuan' => 'Rasio Ekuitas '.number_format($a['rasio_ekuitas'], 2).'% di bawah batas minimum 75%.',
                'perbaikan' => 'Target Total Ekuitas minimal '.$rp($a['modal_disetor'] * 0.75).' (75% dari Modal Disetor '.$rp($a['modal_disetor']).'). '
                    .'Cara perbaikan: setoran Simpanan Pokok anggota baru, naikkan Simpanan Wajib, setor modal hibah, '
                    .'dan alokasikan SHU tahun berjalan ke cadangan ekuitas.',
            ];
        }

        if ($a['rasio_npl_neto'] > 5) {
            $target = $a['outstanding_pinjaman'] * 0.05;
            $items[] = [
                'aspek' => 'Kualitas Aset',
                'temuan' => 'Rasio NPL Neto '.number_format($a['rasio_npl_neto'], 2).'% di atas batas maksimum 5%.',
                'perbaikan' => 'Turunkan NPL Neto menjadi <= '.$rp($target).' (5% dari Outstanding '.$rp($a['outstanding_pinjaman']).'), '
                    .'selisih '.$rp(max(0.0, $a['npl_neto'] - $target)).'. Restrukturisasi pinjaman Kurang Lancar/Diragukan, '
                    .'hapus buku pinjaman Macet, terapkan early warning system dan review kelayakan penerima pinjaman baru.',
            ];
        }

        if ($a['ppap_coverage'] < 100) {
            $items[] = [
                'aspek' => 'Kualitas Aset',
                'temuan' => 'Coverage PPAP '.number_format($a['ppap_coverage'], 2).'% di bawah batas minimum 100%.',
                'perbaikan' => 'Tambahkan penyisihan PPAP sebesar '.$rp(max(0.0, $a['ppap_wajib_minimum'] - $a['cadangan_ppap_terbentuk']))
                    .' agar coverage menjadi 100%. Sumber dana: alokasi SHU tahun berjalan atau beban laba rugi periode berjalan. '
                    .'Formulasi PPAP POJK: Lancar 0%, DPK 5%, Kurang Lancar 15%, Diragukan 50%, Macet 100%.',
            ];
        }

        if ($a['rasio_likuiditas'] < 4) {
            $target = $a['liabilitas_lancar'] * 0.04;
            $items[] = [
                'aspek' => 'Likuiditas',
                'temuan' => 'Rasio Kas & Setara Kas '.number_format($a['rasio_likuiditas'], 2).'% di bawah batas minimum 4%.',
                'perbaikan' => 'Tambah saldo Kas/Bank minimal '.$rp(max(0.0, $target - $a['kas_setara_kas'])).' agar rasio menjadi 4% '
                    .'(target Kas & Setara Kas '.$rp($target).'). Percepat penagihan piutang, tunda pencairan pinjaman baru, '
                    .'tarik simpanan berjangka jatuh tempo.',
            ];
        }

        if ($a['roa'] < 0.5) {
            $target = $a['total_aset'] * 0.005;
            $items[] = [
                'aspek' => 'Rentabilitas',
                'temuan' => 'ROA '.number_format($a['roa'], 2).'% di bawah batas minimum 0.5%.',
                'perbaikan' => 'Naikkan laba bersih menjadi minimal '.$rp($target).' (gap '.$rp(max(0.0, $target - $a['laba_bersih'])).') '
                    .'melalui review margin jasa, efisiensi beban gaji/ATK/administrasi, dan penyaluran dana ke pinjaman produktif.',
            ];
        }

        $items[] = [
            'aspek' => 'Manajemen',
            'temuan' => 'Tata kelola dan dokumentasi manajemen perlu dilengkapi.',
            'perbaikan' => 'Lengkapi notulen rapat pengurus & rapat anggota, kebijakan risiko & SOP operasional, '
                .'serta program pelatihan SDM untuk pengurus/staf.',
        ];

        return $items;
    }
}
