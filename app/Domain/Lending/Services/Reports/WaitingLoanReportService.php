<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan DAFTAR PINJAMAN WAITING (paritas legacy `perkembangan_piutang/waiting`).
 *
 * Legacy: pinjaman_kelompok status 'W' (waiting) diurut per desa & tgl_tunggu.
 * Modern: `loans.status = 'waiting'` (tahap daftar tunggu setelah verifikasi),
 * urut desa lalu `approved_at`/`verified_at`/`proposed_at` (pengganti tgl_tunggu).
 *
 * Kolom legacy: No | Kelompok - Loan ID. | Anggota | Tgl Cair | Tempo | Alokasi,
 * dengan subtotal per desa dan total per jenis pinjaman.
 */
final class WaitingLoanReportService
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
            ->where('l.status', 'waiting')
            ->orderBy('v.name')
            ->orderByRaw('COALESCE(l.approved_at, l.verified_at, l.proposed_at) ASC')
            ->orderBy('l.id')
            ->get([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.loan_product_row_id',
                'l.disbursed_at',
                'l.proposed_at',
                'l.verified_at',
                'l.approved_at',
                'l.principal_amount',
                'l.term_months',
                'l.installment_method',
                'l.status',
                'g.name as group_name',
                'v.name as village_name',
                'v.code as village_code',
                'kp.full_name as ketua_name',
            ]);

        $counts = DB::connection('tenant')
            ->table('loan_beneficiaries')
            ->where('tenant_id', $tenantId)
            ->groupBy('loan_row_id')
            ->selectRaw('loan_row_id, COUNT(*) as members_count')
            ->pluck('members_count', 'loan_row_id');

        $productBlocks = [];
        $grand = ['loans_count' => 0, 'members_count' => 0, 'alokasi' => 0.0];

        foreach ($this->products($tenantId, $productCode) as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villages = [];
            $prodTotals = ['loans_count' => 0, 'members_count' => 0, 'alokasi' => 0.0];

            foreach ($prodLoans as $loan) {
                $waitingAt = $loan->approved_at ?? $loan->verified_at ?? $loan->proposed_at;

                $key = (string) ($loan->village_code ?: $loan->village_name);
                if (! isset($villages[$key])) {
                    $villages[$key] = [
                        'village_code' => (string) ($loan->village_code ?? '-'),
                        'village_name' => (string) ($loan->village_name ?? 'Lain-lain'),
                        'loans' => [],
                        'subtotal' => ['loans_count' => 0, 'members_count' => 0, 'alokasi' => 0.0],
                    ];
                }

                $row = [
                    'loan_id' => (int) $loan->id,
                    'loan_number' => (string) ($loan->loan_number ?? ('#'.$loan->id)),
                    'group_name' => (string) ($loan->group_name ?? '-'),
                    'ketua' => filled($loan->ketua_name ?? null) ? (string) $loan->ketua_name : '-',
                    'members_count' => (int) ($counts[(int) $loan->row_id] ?? 0),
                    'waiting_at' => $waitingAt !== null ? (string) $waitingAt : null,
                    'disbursed_at' => $loan->disbursed_at !== null ? (string) $loan->disbursed_at : null,
                    'tempo_label' => (int) $loan->term_months.'/'.(string) ($loan->installment_method ?? '-'),
                    'alokasi' => (float) $loan->principal_amount,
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
        $target['members_count'] += (int) $row['members_count'];
        $target['alokasi'] += (float) $row['alokasi'];
    }
}
