<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan DAFTAR KELOMPOK AKTIF (paritas legacy `perkembangan_piutang/kelompok_aktif`).
 *
 * Rekap per jenis produk pinjaman (SPP, UEP, dst.) berisi pinjaman kelompok aktif
 * (status A/L/R/H) s.d. tanggal kondisi, lengkap dengan realisasi pokok & jasa
 * bulan berjalan serta status A (aktif), L (lunas), R (restrukturisasi), H (hapus).
 *
 * Kolom legacy: No | Kelompok - Loan ID. | Angg. | Tgl Cair | Tempo | Alokasi |
 * Saldo | Tunggakan Pokok | Tunggakan Jasa | Status.
 */
final class KelompokAktifReportService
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
    public function build(int $year, int $month, ?string $productCode = null): array
    {
        $tenantId = $this->context->id();
        $asOf = CarbonImmutable::createFromDate($year, $month, 1)->endOfMonth()->toDateString();
        $start = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth()->toDateString();

        $loans = $this->groupLoansBase($tenantId, $asOf)
            ->whereIn('l.status', self::LEGACY_ACTIVE_STATUSES)
            ->whereNotNull('l.disbursed_at')
            ->where('l.disbursed_at', '<=', $asOf)
            ->orderBy('v.name')
            ->orderBy('g.name')
            ->orderBy('l.id')
            ->get([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.loan_product_row_id',
                'l.disbursed_at',
                'l.completed_at',
                'l.principal_amount',
                'l.term_months',
                'l.installment_method',
                'l.status',
                'g.name as group_name',
                'g.phone as group_phone',
                'v.name as village_name',
                'v.code as village_code',
                'kp.full_name as ketua_name',
            ])
            ->each(function (object $row): void {
                $row->members_count = 1;
            });

        $counts = $loans->pluck('members_count', 'row_id');

        $loanRowIds = $loans->pluck('row_id')->map(fn ($id) => (int) $id)->all();
        $inst = $this->installmentTotals($tenantId, $loanRowIds, $asOf);
        $paid = $this->allocationTotals($tenantId, $loanRowIds, $asOf);

        $monthPaid = $loanRowIds === [] ? collect() : DB::connection('tenant')
            ->table('loan_payment_allocations as a')
            ->join('loan_payments as p', function ($j): void {
                $j->on('p.tenant_id', '=', 'a.tenant_id')
                    ->on('p.row_id', '=', 'a.payment_row_id');
            })
            ->where('a.tenant_id', $tenantId)
            ->whereIn('p.loan_row_id', $loanRowIds)
            ->whereBetween(DB::raw('DATE(p.paid_at)'), [$start, $asOf])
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
                $m = $monthPaid->get($loan->row_id);

                $sumPokok = (float) ($p->sum_pokok ?? 0);
                $sumJasa = (float) ($p->sum_jasa ?? 0);
                $targetPokok = (float) ($i->target_pokok ?? 0);
                $targetJasa = (float) ($i->target_jasa ?? 0);

                $status = (string) $loan->status;
                $isClosed = in_array($status, ['completed', 'written_off'], true)
                    && $loan->completed_at !== null && (string) $loan->completed_at <= $asOf;

                $tunggakanPokok = $isClosed ? 0.0 : max(0.0, round($targetPokok - $sumPokok, 2));
                $tunggakanJasa = $isClosed ? 0.0 : max(0.0, round($targetJasa - $sumJasa, 2));
                $saldo = $isClosed ? 0.0 : max(0.0, round($alokasi - $sumPokok, 2));

                $villageKey = (string) ($loan->village_code ?: ($loan->village_name ?? 'Lain-lain'));
                if (! isset($villages[$villageKey])) {
                    $villages[$villageKey] = [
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
                    'phone' => filled($loan->group_phone ?? null) ? (string) $loan->group_phone : '-',
                    'members_count' => (int) ($counts[(int) $loan->row_id] ?? 1),
                    'disbursed_at' => $loan->disbursed_at !== null ? (string) $loan->disbursed_at : null,
                    'tempo_label' => (int) $loan->term_months.'/'.(string) ($loan->installment_method ?? '-'),
                    'alokasi' => $alokasi,
                    'saldo' => $saldo,
                    'tunggakan_pokok' => $tunggakanPokok,
                    'tunggakan_jasa' => $tunggakanJasa,
                    'real_pokok' => (float) ($m->real_pokok ?? 0),
                    'real_jasa' => (float) ($m->real_jasa ?? 0),
                    'status' => $this->statusLetter($status),
                    'status_label' => $this->statusLabel($status),
                ];

                $villages[$villageKey]['loans'][] = $row;
                $this->accumulate($villages[$villageKey]['subtotal'], $row);
                $this->accumulate($prodTotals, $row);
            }

            if ($villages === []) {
                continue;
            }

            ksort($villages);

            $productBlocks[] = [
                'product_code' => (string) $prod->code,
                'product_name' => (string) $prod->name,
                'method_label' => (string) ($prod->interest_method ?? ''),
                'villages' => array_values($villages),
                'totals' => $prodTotals,
            ];

            foreach ($prodTotals as $k => $v) {
                $grand[$k] += $v;
            }
        }

        return [
            'year' => $year,
            'month' => $month,
            'period_label' => $this->periodLabel($year, $month),
            'identity' => $this->identity(),
            'products' => $productBlocks,
            'totals' => $grand,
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
     * @return array<string, float|int>
     */
    private function emptyTotals(): array
    {
        return [
            'loans_count' => 0,
            'members_count' => 0,
            'alokasi' => 0.0,
            'saldo' => 0.0,
            'tunggakan_pokok' => 0.0,
            'tunggakan_jasa' => 0.0,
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
        $target['members_count'] += (int) $row['members_count'];
        foreach (['alokasi', 'saldo', 'tunggakan_pokok', 'tunggakan_jasa', 'real_pokok', 'real_jasa'] as $key) {
            $target[$key] += (float) $row[$key];
        }
    }

    private function statusLetter(string $status): string
    {
        return match ($status) {
            'completed' => 'L',
            'written_off' => 'H',
            default => 'A',
        };
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'completed' => 'Lunas',
            'written_off' => 'Hapus Buku',
            default => 'Aktif',
        };
    }
}
