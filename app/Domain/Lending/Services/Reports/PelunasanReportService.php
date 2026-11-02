<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Laporan DAFTAR KELOMPOK PELUNASAN 3 BULAN KEDEPAN
 * (paritas legacy `perkembangan_piutang/pelunasan`).
 *
 * Legacy: pinjaman_kelompok status 'A' yang sisa waktu (jangka - umur pinjaman
 * dalam bulan) berada antara 0 s.d. 3 bulan per tanggal hari ini.
 *
 * Kolom legacy: No | Nama Kelompok | Ketua | Alamat | Telpon | Tgl Cair | Jangka |
 * Jatuh Tempo | Sisa Waktu | Sisa Angsuran (Pokok | Jasa | Jumlah), subtotal per desa.
 */
final class PelunasanReportService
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
        $asOf = CarbonImmutable::now()->toDateString();

        $loans = $this->groupLoansBase($tenantId, $asOf)
            ->whereIn('l.status', ['active', 'disbursed'])
            ->whereNotNull('l.disbursed_at')
            ->where('l.disbursed_at', '<=', $asOf)
            ->orderBy('v.name')
            ->orderBy('l.id')
            ->get([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.loan_product_row_id',
                'l.disbursed_at',
                'l.principal_amount',
                'l.term_months',
                'l.installment_method',
                'g.name as group_name',
                'g.address as group_address',
                'g.phone as group_phone',
                'v.name as village_name',
                'v.code as village_code',
                'kp.full_name as ketua_name',
            ]);

        $loanRowIds = $loans->pluck('row_id')->map(fn ($id) => (int) $id)->all();
        $inst = $this->installmentTotals($tenantId, $loanRowIds, $asOf);
        $paid = $this->allocationTotals($tenantId, $loanRowIds, $asOf);

        $productBlocks = [];
        $grand = ['loans_count' => 0, 'sisa_pokok' => 0.0, 'sisa_jasa' => 0.0, 'sisa_jumlah' => 0.0];

        foreach ($this->products($tenantId, $productCode) as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villages = [];
            $prodTotals = ['loans_count' => 0, 'sisa_pokok' => 0.0, 'sisa_jasa' => 0.0, 'sisa_jumlah' => 0.0];

            foreach ($prodLoans as $loan) {
                if ($loan->disbursed_at === null) {
                    continue;
                }
                $dueDate = CarbonImmutable::parse((string) $loan->disbursed_at)->addMonthsNoOverflow((int) $loan->term_months);
                $monthsLeft = (int) ceil(CarbonImmutable::now()->startOfDay()->diffInDays($dueDate, false) / 30.44);

                if ($monthsLeft < 0 || $monthsLeft > 3) {
                    continue;
                }

                $i = $inst->get($loan->row_id);
                $p = $paid->get($loan->row_id);
                $sisaPokok = max(0.0, round((float) ($i->total_pokok ?? 0) - (float) ($p->sum_pokok ?? 0), 2));
                $sisaJasa = max(0.0, round((float) ($i->total_jasa ?? 0) - (float) ($p->sum_jasa ?? 0), 2));

                $key = (string) ($loan->village_code ?: $loan->village_name);
                if (! isset($villages[$key])) {
                    $villages[$key] = [
                        'village_code' => (string) ($loan->village_code ?? '-'),
                        'village_name' => (string) ($loan->village_name ?? 'Lain-lain'),
                        'loans' => [],
                        'subtotal' => ['loans_count' => 0, 'sisa_pokok' => 0.0, 'sisa_jasa' => 0.0, 'sisa_jumlah' => 0.0],
                    ];
                }

                $row = [
                    'loan_id' => (int) $loan->id,
                    'loan_number' => (string) ($loan->loan_number ?? ('#'.$loan->id)),
                    'group_name' => (string) ($loan->group_name ?? '-'),
                    'ketua' => filled($loan->ketua_name ?? null) ? (string) $loan->ketua_name : '-',
                    'address' => implode(' ', array_filter([
                        (string) ($loan->group_address ?? ''),
                        (string) ($loan->village_name ?? ''),
                    ])) ?: '-',
                    'phone' => filled($loan->group_phone ?? null) ? (string) $loan->group_phone : '-',
                    'disbursed_at' => (string) $loan->disbursed_at,
                    'jangka' => (int) $loan->term_months,
                    'due_date' => $dueDate->toDateString(),
                    'sisa_waktu' => max(1, $monthsLeft),
                    'sisa_pokok' => $sisaPokok,
                    'sisa_jasa' => $sisaJasa,
                    'sisa_jumlah' => round($sisaPokok + $sisaJasa, 2),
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
     * @param  array<string, float|int>  $target
     * @param  array<string, mixed>  $row
     */
    private function accumulate(array &$target, array $row): void
    {
        $target['loans_count'] += 1;
        foreach (['sisa_pokok', 'sisa_jasa', 'sisa_jumlah'] as $k) {
            $target[$k] += (float) $row[$k];
        }
    }
}
