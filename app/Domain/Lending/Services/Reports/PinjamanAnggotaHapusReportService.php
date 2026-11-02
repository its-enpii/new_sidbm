<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Services\Reports\Concerns\BuildsLegacyLoanReports;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan PENGHAPUSAN PINJAMAN ANGGOTA
 * (paritas legacy `perkembangan_piutang/pinjaman_anggota_hapus`).
 *
 * Legacy: pinjaman anggota ber-status 'H' (hapus buku) beserta transaksi hapus.
 * Modern: baris `loan_beneficiary_write_offs` (hapus buku per pemanfaat) yang
 * terakhir tercatat s.d. tanggal kondisi.
 *
 * Kolom legacy: No | Anggota | NIK | Tgl Cair | Tgl Hapus | Alokasi |
 * Jumlah Penghapusan | Catatan, subtotal per kelompok & per desa.
 */
final class PinjamanAnggotaHapusReportService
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

        $haplotts = DB::connection('tenant')
            ->table('loan_beneficiary_write_offs as bw')
            ->join('loans as l', function ($j): void {
                $j->on('l.tenant_id', '=', 'bw.tenant_id')
                    ->on('l.row_id', '=', 'bw.loan_row_id');
            })
            ->join('loan_borrowers as b', function ($j): void {
                $j->on('b.tenant_id', '=', 'l.tenant_id')
                    ->on('b.loan_row_id', '=', 'l.row_id');
            })
            ->join('groups as g', function ($j): void {
                $j->on('g.tenant_id', '=', 'b.tenant_id')
                    ->on('g.row_id', '=', 'b.group_row_id');
            })
            ->leftJoin('organization_units as v', function ($j): void {
                $j->on('v.tenant_id', '=', 'g.tenant_id')
                    ->on('v.row_id', '=', 'g.organization_unit_row_id');
            })
            ->join('members as m', function ($j): void {
                $j->on('m.tenant_id', '=', 'bw.tenant_id')
                    ->on('m.row_id', '=', 'bw.member_row_id');
            })
            ->leftJoin('people as p', function ($j): void {
                $j->on('p.tenant_id', '=', 'm.tenant_id')
                    ->on('p.row_id', '=', 'm.person_row_id');
            })
            ->where('bw.tenant_id', $tenantId)
            ->whereNotNull('b.group_row_id')
            ->where('bw.written_off_at', '<=', $asOf.' 23:59:59')
            ->orderBy('v.name')
            ->orderBy('g.name')
            ->orderBy('l.id')
            ->orderBy('p.full_name')
            ->get([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.loan_product_row_id',
                'l.disbursed_at',
                'g.name as group_name',
                'v.name as village_name',
                'v.code as village_code',
                'p.full_name as member_name',
                'p.national_identity_number as nik',
                'bw.principal_balance',
                'bw.written_off_at',
                'bw.reason',
            ]);

        $productBlocks = [];
        $grand = ['loans_count' => 0, 'members_count' => 0, 'alokasi' => 0.0, 'penghapusan' => 0.0];

        foreach ($this->products($tenantId, $productCode) as $prod) {
            $rows = $haplotts->where('loan_product_row_id', $prod->row_id);
            if ($rows->isEmpty()) {
                continue;
            }

            $villages = [];
            $prodTotals = ['loans_count' => 0, 'members_count' => 0, 'alokasi' => 0.0, 'penghapusan' => 0.0];

            foreach ($rows as $row) {
                $key = (string) ($row->village_code ?: $row->village_name).'|'.$row->group_name;
                if (! isset($villages[$key])) {
                    $villages[$key] = [
                        'village_code' => (string) ($row->village_code ?? '-'),
                        'village_name' => (string) ($row->village_name ?? 'Lain-lain'),
                        'group_name' => (string) $row->group_name,
                        'members' => [],
                        'subtotal' => ['loans_count' => 0, 'members_count' => 0, 'alokasi' => 0.0, 'penghapusan' => 0.0],
                    ];
                }

                $penghapusan = round((float) $row->principal_balance, 2);
                $member = [
                    'loan_id' => (int) $row->id,
                    'loan_number' => (string) ($row->loan_number ?? ('#'.$row->id)),
                    'member_name' => filled($row->member_name ?? null) ? (string) $row->member_name : '-',
                    'nik' => filled($row->nik ?? null) ? (string) $row->nik : '-',
                    'disbursed_at' => $row->disbursed_at !== null ? (string) $row->disbursed_at : null,
                    'written_off_at' => (string) $row->written_off_at,
                    'alokasi' => (float) $row->principal_balance,
                    'penghapusan' => $penghapusan,
                    'notes' => filled($row->reason ?? null) ? (string) $row->reason : '-',
                ];

                $villages[$key]['members'][] = $member;
                $villages[$key]['subtotal']['loans_count'] += 1;
                $villages[$key]['subtotal']['members_count'] += 1;
                $villages[$key]['subtotal']['alokasi'] += $member['alokasi'];
                $villages[$key]['subtotal']['penghapusan'] += $penghapusan;

                $prodTotals['loans_count'] += 1;
                $prodTotals['members_count'] += 1;
                $prodTotals['alokasi'] += $member['alokasi'];
                $prodTotals['penghapusan'] += $penghapusan;
            }

            ksort($villages);

            $productBlocks[] = [
                'product_code' => (string) $prod->code,
                'product_name' => (string) $prod->name,
                'groups' => array_values($villages),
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
}
