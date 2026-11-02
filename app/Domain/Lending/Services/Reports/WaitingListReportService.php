<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Laporan DAFTAR TUNGGU (paritas legacy `perkembangan_piutang/waiting_list`).
 *
 * Legacy: status 'W' dengan tgl_tunggu <= tanggal kondisi ATAU status 'A'
 * yang tgl_tunggu <= tanggal kondisi dan tgl_cair >= 1 Januari tahun berjalan.
 * Modern dipetakan: status `waiting` (tgl tunggu = approved_at/verified_at/proposed_at)
 * atau status aktif yang baru dicairkan pada tahun laporan.
 *
 * Varian anggota: baris pengajuan per pemanfaat (anggota) + pinjaman lalu per anggota.
 *
 * Kolom legacy: No | Nama Anggota | Alamat | Tanggal Tunggu | Pengajuan |
 * Pinjaman Lalu | Verifikasi | Verifikasi Lalu, subtotal per desa.
 */
final class WaitingListReportService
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
            ->where(function ($w) use ($asOf, $yearStart): void {
                $w->where('l.status', 'waiting')
                    ->orWhere(function ($q) use ($asOf, $yearStart): void {
                        $q->whereIn('l.status', self::LEGACY_ACTIVE_STATUSES)
                            ->whereNotNull('l.disbursed_at')
                            ->where('l.disbursed_at', '<=', $asOf)
                            ->where('l.disbursed_at', '>=', $yearStart);
                    });
            })
            ->orderBy('v.name')
            ->orderByRaw('COALESCE(l.approved_at, l.verified_at, l.proposed_at, l.disbursed_at) ASC')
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
                'l.principal_amount',
                'l.status',
                'g.row_id as group_row_id',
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
            ->leftJoinSub($this->addressSub($tenantId), 'addr', function ($j): void {
                $j->on('addr.member_row_id', '=', 'm.row_id');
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
                'addr.address as member_address',
            ])
            ->groupBy('loan_row_id');

        // Riwayat pinjaman per anggota (pinjaman lain s.d. tanggal kondisi) untuk "Pinjaman Lalu".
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
        $grand = ['loans_count' => 0, 'members_count' => 0, 'pengajuan' => 0.0, 'pinjaman_lalu' => 0.0, 'verifikasi' => 0.0, 'verifikasi_lalu' => 0.0];

        foreach ($this->products($tenantId, $productCode) as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villages = [];
            $prodTotals = ['loans_count' => 0, 'members_count' => 0, 'pengajuan' => 0.0, 'pinjaman_lalu' => 0.0, 'verifikasi' => 0.0, 'verifikasi_lalu' => 0.0];

            foreach ($prodLoans as $loan) {
                $waitingAt = $loan->approved_at ?? $loan->verified_at ?? $loan->proposed_at ?? $loan->disbursed_at;

                $key = (string) ($loan->village_code ?: $loan->village_name);
                if (! isset($villages[$key])) {
                    $villages[$key] = [
                        'village_code' => (string) ($loan->village_code ?? '-'),
                        'village_name' => (string) ($loan->village_name ?? 'Lain-lain'),
                        'groups' => [],
                        'subtotal' => ['loans_count' => 0, 'members_count' => 0, 'pengajuan' => 0.0, 'pinjaman_lalu' => 0.0, 'verifikasi' => 0.0, 'verifikasi_lalu' => 0.0],
                    ];
                }

                $members = [];
                foreach (($beneficiaries->get($loan->row_id) ?? collect()) as $ben) {
                    $prev = ($previous->get((int) $ben->member_row_id) ?? collect())
                        ->first(fn ($p) => (int) $p->loan_row_id !== (int) $loan->row_id);

                    $members[] = [
                        'member_name' => filled($ben->member_name ?? null) ? (string) $ben->member_name : '-',
                        'nik' => filled($ben->nik ?? null) ? (string) $ben->nik : '-',
                        'address' => implode(' ', array_filter([
                            (string) ($ben->member_village ?? ''),
                            (string) ($ben->member_address ?? ''),
                        ])) ?: '-',
                        'pengajuan' => (float) $ben->allocated_amount,
                        'pinjaman_lalu' => (float) ($prev->principal_amount ?? 0),
                        'verifikasi' => (float) $ben->allocated_amount,
                        'verifikasi_lalu' => (float) ($prev->principal_amount ?? 0),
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
                    ];
                }

                $group = [
                    'loan_id' => (int) $loan->id,
                    'loan_number' => (string) ($loan->loan_number ?? ('#'.$loan->id)),
                    'group_name' => (string) ($loan->group_name ?? '-'),
                    'waiting_at' => $waitingAt !== null ? (string) $waitingAt : null,
                    'status' => (string) $loan->status,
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
        $totals = ['loans_count' => 1, 'members_count' => count($members), 'pengajuan' => 0.0, 'pinjaman_lalu' => 0.0, 'verifikasi' => 0.0, 'verifikasi_lalu' => 0.0];
        foreach ($members as $m) {
            $totals['pengajuan'] += (float) $m['pengajuan'];
            $totals['pinjaman_lalu'] += (float) $m['pinjaman_lalu'];
            $totals['verifikasi'] += (float) $m['verifikasi'];
            $totals['verifikasi_lalu'] += (float) $m['verifikasi_lalu'];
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

    private function addressSub(int $tenantId): Builder
    {
        return DB::connection('tenant')
            ->table('member_addresses')
            ->where('tenant_id', $tenantId)
            ->groupBy('member_row_id')
            ->selectRaw('member_row_id, MAX(address) as address');
    }
}
