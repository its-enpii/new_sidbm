<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan DAFTAR KOLEKTIBILITAS REKAP KELOMPOK per jenis produk (SPP, UEP, dst.)
 * — paritas legacy `perkembangan_piutang/kolek_kelompok.blade.php` (bulanan) dan
 * `kolek_kelompok_v2.blade.php` (mingguan).
 *
 * Kolom legacy: No | Kelompok - Loan ID | Tanggal Cair | Alokasi | Saldo | % |
 * Tunggakan (Pokok | Jasa) | Nb | Lancar (Menunggak 1-3) | Diragukan (Menunggak 4-5) |
 * Macet (Menunggak 6+), subtotal per desa ("Jumlah {desa}") + blok resiko pinjaman.
 *
 * Varian: `$weekly = false` → periode bulanan (realisasi 1 bulan);
 * `$weekly = true` → periode mingguan (Minggu lalu s.d. Sabtu, realisasi 7 hari).
 */
final class KolekPerKelompokReportService
{
    use BuildsLegacyLoanReports;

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
    public function build(int $year, int $month, ?string $productCode = null, bool $weekly = false): array
    {
        $tenantId = $this->context->id();
        $monthStart = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();

        if ($weekly) {
            $weekEnd = CarbonImmutable::now()->startOfWeek(CarbonImmutable::SUNDAY)->addDays(6);
            $weekStart = $weekEnd->subDays(6);
            $realisasiStart = $weekStart->toDateString();
            $realisasiEnd = $weekEnd->toDateString();
            $asOf = $realisasiEnd;
            $periodLabel = 'Tanggal '.$weekStart->format('d').' sampai '.$weekEnd->format('d')
                .' Bulan '.($this->monthNames()[(int) $weekStart->month] ?? $weekStart->month).' '.$weekStart->year;
        } else {
            $realisasiStart = $monthStart->toDateString();
            $realisasiEnd = $monthEnd->toDateString();
            $asOf = $realisasiEnd;
            $periodLabel = $this->periodLabel($year, $month);
        }

        $loans = $this->groupLoansBase($tenantId, $asOf)
            ->whereIn('l.status', self::LEGACY_ACTIVE_STATUSES)
            ->whereNotNull('l.disbursed_at')
            ->where('l.disbursed_at', '<=', $asOf)
            ->orderBy('v.name')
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
                'kp.full_name as ketua_name',
            ]);

        $loanRowIds = $loans->pluck('row_id')->map(fn ($id) => (int) $id)->all();
        $inst = $this->installmentTotals($tenantId, $loanRowIds, $asOf);
        $paid = $this->allocationTotals($tenantId, $loanRowIds, $asOf);

        $realisasi = $loanRowIds === [] ? collect() : DB::connection('tenant')
            ->table('loan_payment_allocations as a')
            ->join('loan_payments as p', function ($j): void {
                $j->on('p.tenant_id', '=', 'a.tenant_id')
                    ->on('p.row_id', '=', 'a.payment_row_id');
            })
            ->where('a.tenant_id', $tenantId)
            ->whereIn('p.loan_row_id', $loanRowIds)
            ->whereBetween(DB::raw('DATE(p.paid_at)'), [$realisasiStart, $realisasiEnd])
            ->groupBy('p.loan_row_id')
            ->selectRaw("p.loan_row_id, SUM(CASE WHEN a.component = 'principal' THEN a.amount ELSE 0 END) as real_pokok")
            ->selectRaw("SUM(CASE WHEN a.component = 'interest' THEN a.amount ELSE 0 END) as real_jasa")
            ->get()
            ->keyBy('loan_row_id');

        $productBlocks = [];
        $grand = $this->emptyTotals();

        foreach ($this->products($tenantId, $productCode) as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villages = [];
            $prodTotals = $this->emptyTotals();

            foreach ($prodLoans as $loan) {
                $alokasi = (float) $loan->principal_amount;
                $i = $inst->get($loan->row_id);
                $p = $paid->get($loan->row_id);
                $r = $realisasi->get($loan->row_id);

                $sumPokok = (float) ($p->sum_pokok ?? 0);
                $sumJasa = (float) ($p->sum_jasa ?? 0);
                $targetPokok = (float) ($i->target_pokok ?? 0);
                $targetJasa = (float) ($i->target_jasa ?? 0);

                $isClosed = (string) $loan->status === 'completed'
                    && $loan->completed_at !== null && (string) $loan->completed_at <= $asOf;

                $tunggakanPokok = $isClosed ? 0.0 : max(0.0, round($targetPokok - $sumPokok, 2));
                $tunggakanJasa = $isClosed ? 0.0 : max(0.0, round($targetJasa - $sumJasa, 2));
                $saldo = $isClosed ? 0.0 : max(0.0, round($alokasi - $sumPokok, 2));

                $monthsLate = $this->monthsLate($loan, $i, $tunggakanPokok, $asOf);
                $kolek = $this->kolekBucket($monthsLate);

                $key = (string) ($loan->village_code ?: $loan->village_name);
                if (! isset($villages[$key])) {
                    $villages[$key] = [
                        'village_code' => (string) ($loan->village_code ?? '-'),
                        'village_name' => (string) ($loan->village_name ?? 'Lain-lain'),
                        'loans' => [],
                        'subtotal' => $this->emptyTotals(),
                    ];
                }

                $row = [
                    'loan_id' => (int) $loan->id,
                    'loan_number' => (string) ($loan->loan_number ?? ('#'.$loan->id)),
                    'group_name' => (string) ($loan->group_name ?? '-'),
                    'ketua' => filled($loan->ketua_name ?? null) ? (string) $loan->ketua_name : '-',
                    'disbursed_at' => $loan->disbursed_at !== null ? (string) $loan->disbursed_at : null,
                    'alokasi' => $alokasi,
                    'saldo' => $saldo,
                    'percent' => $alokasi > 0 ? (int) floor(($saldo / $alokasi) * 100) : 0,
                    'tunggakan_pokok' => $tunggakanPokok,
                    'tunggakan_jasa' => $tunggakanJasa,
                    'months_late' => $monthsLate,
                    'kolek' => $kolek,
                    'kolek1_lancar' => $kolek === 1 ? $saldo : 0.0,
                    'kolek2_diragukan' => $kolek === 2 ? $saldo : 0.0,
                    'kolek3_macet' => $kolek === 3 ? $saldo : 0.0,
                    'real_pokok' => (float) ($r->real_pokok ?? 0),
                    'real_jasa' => (float) ($r->real_jasa ?? 0),
                ];

                $villages[$key]['loans'][] = $row;
                $this->accumulate($villages[$key]['subtotal'], $row);
                $this->accumulate($prodTotals, $row);
            }

            if ($villages === []) {
                continue;
            }

            ksort($villages);

            $productBlocks[] = [
                'product_code' => (string) $prod->code,
                'product_name' => (string) $prod->name,
                'villages' => array_values($villages),
                'totals' => $prodTotals,
                'risk' => $prodTotals['kolek2_diragukan'] * 0.50 + $prodTotals['kolek3_macet'],
            ];

            foreach ($prodTotals as $k => $v) {
                $grand[$k] += $v;
            }
        }

        return [
            'year' => $year,
            'month' => $month,
            'weekly' => $weekly,
            'period_label' => $periodLabel,
            'identity' => $this->identity(),
            'products' => $productBlocks,
            'totals' => $grand,
            'periode_mulai' => $realisasiStart,
            'periode_akhir' => $realisasiEnd,
            'as_of' => $asOf,
            'tanda_tangan' => $this->signatures->html('rekap_pinjaman', [
                'year' => $year,
                'month' => $month,
                'as_of' => $asOf,
                'identity' => $this->identity(),
            ]),
        ];
    }

    /**
     * Perkiraan jumlah bulan menunggak: selisih bulan jatuh tempo tertunggak vs tanggal cair.
     */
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
     * Kolek 1 = menunggak 1-3 bulan, 2 = 4-5 bulan (varian v2: 4-6), 3 = 6+ bulan.
     */
    private function kolekBucket(int $monthsLate): int
    {
        if ($monthsLate >= 6) {
            return 3;
        }
        if ($monthsLate >= 4) {
            return 2;
        }

        return 1;
    }

    /**
     * @return array<string, float|int>
     */
    private function emptyTotals(): array
    {
        return [
            'loans_count' => 0,
            'alokasi' => 0.0,
            'saldo' => 0.0,
            'tunggakan_pokok' => 0.0,
            'tunggakan_jasa' => 0.0,
            'kolek1_lancar' => 0.0,
            'kolek2_diragukan' => 0.0,
            'kolek3_macet' => 0.0,
            'real_pokok' => 0.0,
            'real_jasa' => 0.0,
        ];
    }

    /**
     * @param  array<string, float|int>  $target
     * @param  array<string, mixed>  $row
     */
    private function accumulate(array &$target, array $row): void
    {
        $target['loans_count'] += 1;
        foreach (['alokasi', 'saldo', 'tunggakan_pokok', 'tunggakan_jasa', 'kolek1_lancar', 'kolek2_diragukan', 'kolek3_macet', 'real_pokok', 'real_jasa'] as $k) {
            $target[$k] += (float) $row[$k];
        }
    }
}
