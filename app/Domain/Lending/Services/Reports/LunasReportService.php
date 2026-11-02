<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan REKAP LUNAS (paritas legacy `perkembangan_piutang/lunas`).
 *
 * Legacy: pinjaman_kelompok status 'L' dengan tgl_lunas di dalam tahun berjalan
 * s.d. tanggal kondisi. Modern: `loans.status = 'completed'` dengan `completed_at`
 * di dalam tahun laporan.
 *
 * Kolom legacy: No | Nama Anggota | Alamat | Pengajuan | Pinjaman Lalu | Verifikasi |
 * Verifikasi Lalu | Alokasi | Alokasi Lalu (+ header Kelompok & subtotal per kelompok).
 */
final class LunasReportService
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
        $yearStart = $year.'-01-01';

        $loans = $this->groupLoansBase($tenantId, $asOf)
            ->where('l.status', 'completed')
            ->whereNotNull('l.completed_at')
            ->whereBetween('l.completed_at', [$yearStart, $asOf])
            ->orderBy('v.name')
            ->orderBy('l.completed_at')
            ->orderBy('l.id')
            ->get([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.loan_product_row_id',
                'l.proposed_at',
                'l.verified_at',
                'l.approved_at',
                'l.disbursed_at',
                'l.completed_at',
                'l.principal_amount',
                'g.name as group_name',
                'v.name as village_name',
                'v.code as village_code',
            ]);

        $loanRowIds = $loans->pluck('row_id')->map(fn ($id) => (int) $id)->all();

        $beneficiaries = $loanRowIds === [] ? collect() : DB::connection('tenant')
            ->table('loan_beneficiaries as lb')
            ->join('members as m', function ($j): void {
                $j->on('m.tenant_id', '=', 'lb.tenant_id')
                    ->on('m.row_id', '=', 'lb.member_row_id');
            })
            ->leftJoin('people as p', function ($j): void {
                $j->on('p.tenant_id', '=', 'm.tenant_id')
                    ->on('p.row_id', '=', 'm.person_row_id');
            })
            ->leftJoin('organization_units as mv', function ($j): void {
                $j->on('mv.tenant_id', '=', 'm.tenant_id')
                    ->on('mv.row_id', '=', 'm.organization_unit_row_id');
            })
            ->where('lb.tenant_id', $tenantId)
            ->whereIn('lb.loan_row_id', $loanRowIds)
            ->orderBy('p.full_name')
            ->get([
                'lb.loan_row_id',
                'lb.member_row_id',
                'lb.allocated_amount',
                'p.full_name as member_name',
                'p.national_identity_number as nik',
                'mv.name as member_village',
            ])
            ->groupBy('loan_row_id');

        $memberRowIds = $beneficiaries->flatten()->pluck('member_row_id')->unique()->map(fn ($id) => (int) $id)->all();
        $previous = $memberRowIds === [] ? collect() : DB::connection('tenant')
            ->table('loan_beneficiaries as lb')
            ->join('loans as l', function ($j): void {
                $j->on('l.tenant_id', '=', 'lb.tenant_id')
                    ->on('l.row_id', '=', 'lb.loan_row_id');
            })
            ->where('lb.tenant_id', $tenantId)
            ->whereIn('lb.member_row_id', $memberRowIds)
            ->whereIn('l.status', ['completed', 'written_off'])
            ->whereNotNull('l.completed_at')
            ->where('l.completed_at', '<=', $asOf)
            ->orderBy('l.completed_at', 'desc')
            ->get(['lb.member_row_id', 'lb.loan_row_id', 'l.principal_amount'])
            ->groupBy('member_row_id');

        $productBlocks = [];
        $grand = ['loans_count' => 0, 'members_count' => 0, 'pengajuan' => 0.0, 'pinjaman_lalu' => 0.0, 'verifikasi' => 0.0, 'verifikasi_lalu' => 0.0, 'alokasi' => 0.0, 'alokasi_lalu' => 0.0];

        foreach ($this->products($tenantId, $productCode) as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villages = [];
            $prodTotals = ['loans_count' => 0, 'members_count' => 0, 'pengajuan' => 0.0, 'pinjaman_lalu' => 0.0, 'verifikasi' => 0.0, 'verifikasi_lalu' => 0.0, 'alokasi' => 0.0, 'alokasi_lalu' => 0.0];

            foreach ($prodLoans as $loan) {
                $key = (string) ($loan->village_code ?: $loan->village_name);
                if (! isset($villages[$key])) {
                    $villages[$key] = [
                        'village_code' => (string) ($loan->village_code ?? '-'),
                        'village_name' => (string) ($loan->village_name ?? 'Lain-lain'),
                        'groups' => [],
                        'subtotal' => ['loans_count' => 0, 'members_count' => 0, 'pengajuan' => 0.0, 'pinjaman_lalu' => 0.0, 'verifikasi' => 0.0, 'verifikasi_lalu' => 0.0, 'alokasi' => 0.0, 'alokasi_lalu' => 0.0],
                    ];
                }

                $members = [];
                foreach (($beneficiaries->get($loan->row_id) ?? collect()) as $ben) {
                    $prev = ($previous->get((int) $ben->member_row_id) ?? collect())
                        ->first(fn ($p) => (int) $p->loan_row_id !== (int) $loan->row_id);

                    $members[] = [
                        'member_name' => filled($ben->member_name ?? null) ? (string) $ben->member_name : '-',
                        'nik' => filled($ben->nik ?? null) ? (string) $ben->nik : '-',
                        'address' => (string) ($ben->member_village ?? '-'),
                        'pengajuan' => (float) $ben->allocated_amount,
                        'pinjaman_lalu' => (float) ($prev->principal_amount ?? 0),
                        'verifikasi' => (float) $ben->allocated_amount,
                        'verifikasi_lalu' => (float) ($prev->principal_amount ?? 0),
                        'alokasi' => (float) $ben->allocated_amount,
                        'alokasi_lalu' => (float) ($prev->principal_amount ?? 0),
                    ];
                }

                if ($members === []) {
                    $members[] = [
                        'member_name' => (string) ($loan->group_name ?? '-'),
                        'nik' => '-',
                        'address' => (string) ($loan->village_name ?? '-'),
                        'pengajuan' => (float) $loan->principal_amount,
                        'pinjaman_lalu' => 0.0,
                        'verifikasi' => (float) $loan->principal_amount,
                        'verifikasi_lalu' => 0.0,
                        'alokasi' => (float) $loan->principal_amount,
                        'alokasi_lalu' => 0.0,
                    ];
                }

                $group = [
                    'loan_id' => (int) $loan->id,
                    'loan_number' => (string) ($loan->loan_number ?? ('#'.$loan->id)),
                    'group_name' => (string) ($loan->group_name ?? '-'),
                    'completed_at' => $loan->completed_at !== null ? (string) $loan->completed_at : null,
                    'members' => $members,
                    'subtotal' => $this->sumMembers($members),
                ];

                $villages[$key]['groups'][] = $group;
                $this->mergeTotals($villages[$key]['subtotal'], $group['subtotal']);
                $this->mergeTotals($prodTotals, $group['subtotal']);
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

            $this->mergeTotals($grand, $prodTotals);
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
     * @param  list<array<string, mixed>>  $members
     * @return array<string, float|int>
     */
    private function sumMembers(array $members): array
    {
        $totals = ['loans_count' => 1, 'members_count' => count($members), 'pengajuan' => 0.0, 'pinjaman_lalu' => 0.0, 'verifikasi' => 0.0, 'verifikasi_lalu' => 0.0, 'alokasi' => 0.0, 'alokasi_lalu' => 0.0];
        foreach ($members as $m) {
            foreach (['pengajuan', 'pinjaman_lalu', 'verifikasi', 'verifikasi_lalu', 'alokasi', 'alokasi_lalu'] as $k) {
                $totals[$k] += (float) $m[$k];
            }
        }

        return $totals;
    }

    /**
     * @param  array<string, float|int>  $target
     * @param  array<string, float|int>  $source
     */
    private function mergeTotals(array &$target, array $source): void
    {
        foreach ($source as $k => $v) {
            $target[$k] += $v;
        }
    }
}
