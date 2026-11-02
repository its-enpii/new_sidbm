<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan DAFTAR PROPOSAL PINJAMAN (paritas legacy `perkembangan_piutang/proposal`).
 *
 * Menampilkan pengajuan (proposal) pinjaman kelompok beserta statusnya
 * (Draft/Terverifikasi/Waiting/Disetujui/Aktif/Lunas/Hapus) s.d. tanggal kondisi.
 *
 * Kolom legacy: No | Kelompok - Loan ID. | Alamat | Tgl Pengajuan | Tempo | Pengajuan (+ Status).
 */
final class ProposalReportService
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
            ->whereIn('l.status', ['draft', 'verified', 'waiting', 'approved', 'unfeasible'])
            ->orderBy('v.name')
            ->orderBy('g.name')
            ->orderBy('l.id')
            ->get([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.loan_product_row_id',
                'l.proposed_at',
                'l.status',
                'l.principal_amount',
                'l.term_months',
                'l.installment_method',
                'l.verification_notes',
                'g.name as group_name',
                'g.address as group_address',
                'v.name as village_name',
                'v.code as village_code',
                'kp.full_name as ketua_name',
            ]);

        $allocated = DB::connection('tenant')
            ->table('loan_beneficiaries')
            ->where('tenant_id', $tenantId)
            ->groupBy('loan_row_id')
            ->selectRaw('loan_row_id, COUNT(*) as members_count, SUM(allocated_amount) as allocated')
            ->get()
            ->keyBy('loan_row_id');

        $productBlocks = [];
        $grand = ['loans_count' => 0, 'members_count' => 0, 'pengajuan' => 0.0, 'alokasi' => 0.0];

        foreach ($this->products($tenantId, $productCode) as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villages = [];
            $prodTotals = ['loans_count' => 0, 'members_count' => 0, 'pengajuan' => 0.0, 'alokasi' => 0.0];

            foreach ($prodLoans as $loan) {
                $agg = $allocated->get($loan->row_id);
                $pengajuan = (float) $loan->principal_amount;
                $alokasi = (float) ($agg->allocated ?? 0);

                $key = (string) ($loan->village_code ?: $loan->village_name);
                if (! isset($villages[$key])) {
                    $villages[$key] = [
                        'village_code' => (string) ($loan->village_code ?? '-'),
                        'village_name' => (string) ($loan->village_name ?? 'Lain-lain'),
                        'loans' => [],
                        'subtotal' => $prodTotals,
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
                    'proposed_at' => $loan->proposed_at !== null ? (string) $loan->proposed_at : null,
                    'tempo_label' => (int) $loan->term_months.'/'.(string) ($loan->installment_method ?? '-'),
                    'pengajuan' => $pengajuan,
                    'alokasi' => $alokasi,
                    'members_count' => (int) ($agg->members_count ?? 0),
                    'status' => (string) $loan->status,
                    'status_label' => $this->statusLabel((string) $loan->status),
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
        $target['pengajuan'] += (float) $row['pengajuan'];
        $target['alokasi'] += (float) $row['alokasi'];
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'draft' => 'Draft',
            'verified' => 'Terverifikasi',
            'waiting' => 'Daftar Tunggu',
            'approved' => 'Disetujui',
            'active', 'disbursed' => 'Aktif',
            'completed' => 'Lunas',
            'written_off' => 'Hapus Buku',
            'unfeasible' => 'Tidak Layak',
            default => ucfirst($status),
        };
    }
}
