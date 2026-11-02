<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan PENGHAPUSAN PINJAMAN KELOMPOK
 * (paritas legacy `perkembangan_piutang/pinjaman_hapus`).
 *
 * Legacy: pinjaman kelompok status 'H' (hapus buku) beserta transaksi hapus
 * (rekening cadangan → piutang). Modern: `loans.status = 'written_off'` +
 * baris terakhir `loan_write_offs` s.d. tanggal kondisi.
 *
 * Kolom legacy: No | Kelompok - Loan ID. | Tgl Cair | Tgl Hapus | Alokasi |
 * Jumlah Penghapusan | Catatan, subtotal per desa & total per jenis pinjaman.
 */
final class PinjamanHapusReportService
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

        $loans = $this->groupLoansBase($tenantId, $asOf)
            ->where('l.status', 'written_off')
            ->orderBy('v.name')
            ->orderBy('l.id')
            ->get([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.loan_product_row_id',
                'l.disbursed_at',
                'l.principal_amount',
                'g.name as group_name',
                'v.name as village_name',
                'v.code as village_code',
            ]);

        $loanRowIds = $loans->pluck('row_id')->map(fn ($id) => (int) $id)->all();

        $writeOffs = $loanRowIds === [] ? collect() : DB::connection('tenant')
            ->table('loan_write_offs')
            ->where('tenant_id', $tenantId)
            ->whereIn('loan_row_id', $loanRowIds)
            ->where('written_off_at', '<=', $asOf.' 23:59:59')
            ->orderBy('written_off_at')
            ->get(['loan_row_id', 'principal_balance', 'interest_balance', 'written_off_at', 'reason'])
            ->groupBy('loan_row_id')
            ->map(fn ($rows) => $rows->last());

        $productBlocks = [];
        $grand = ['loans_count' => 0, 'alokasi' => 0.0, 'penghapusan' => 0.0];

        foreach ($this->products($tenantId, $productCode) as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villages = [];
            $prodTotals = ['loans_count' => 0, 'alokasi' => 0.0, 'penghapusan' => 0.0];

            foreach ($prodLoans as $loan) {
                $wo = $writeOffs->get($loan->row_id);

                $key = (string) ($loan->village_code ?: $loan->village_name);
                if (! isset($villages[$key])) {
                    $villages[$key] = [
                        'village_code' => (string) ($loan->village_code ?? '-'),
                        'village_name' => (string) ($loan->village_name ?? 'Lain-lain'),
                        'loans' => [],
                        'subtotal' => ['loans_count' => 0, 'alokasi' => 0.0, 'penghapusan' => 0.0],
                    ];
                }

                $row = [
                    'loan_id' => (int) $loan->id,
                    'loan_number' => (string) ($loan->loan_number ?? ('#'.$loan->id)),
                    'group_name' => (string) ($loan->group_name ?? '-'),
                    'disbursed_at' => $loan->disbursed_at !== null ? (string) $loan->disbursed_at : null,
                    'written_off_at' => $wo !== null ? (string) $wo->written_off_at : null,
                    'alokasi' => (float) $loan->principal_amount,
                    'penghapusan' => $wo !== null ? round((float) $wo->principal_balance + (float) $wo->interest_balance, 2) : 0.0,
                    'notes' => filled($wo->reason ?? null) ? (string) $wo->reason : '-',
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
        $target['alokasi'] += (float) $row['alokasi'];
        $target['penghapusan'] += (float) $row['penghapusan'];
    }
}
