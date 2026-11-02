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
 * Laporan DAFTAR PEMANFAAT AKTIF (paritas legacy `perkembangan_piutang/pemanfaat_aktif`).
 *
 * Rekap pemanfaat (anggota) aktif per kelompok/produk: setiap baris `loan_beneficiaries`
 * pada pinjaman kelompok aktif s.d. tanggal kondisi.
 *
 * Kolom legacy: No | NIK | Nomor KK | Nama Anggota | Alamat | Tgl Cair | Alokasi.
 */
final class PemanfaatAktifReportService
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

        $beneficiaries = DB::connection('tenant')
            ->table('loan_beneficiaries as lb')
            ->join('loans as l', function ($j): void {
                $j->on('l.tenant_id', '=', 'lb.tenant_id')
                    ->on('l.row_id', '=', 'lb.loan_row_id');
            })
            ->join('loan_borrowers as b', function ($j): void {
                $j->on('b.tenant_id', '=', 'l.tenant_id')
                    ->on('b.loan_row_id', '=', 'l.row_id');
            })
            ->join('groups as g', function ($j): void {
                $j->on('g.tenant_id', '=', 'b.tenant_id')
                    ->on('g.row_id', '=', 'b.group_row_id');
            })
            ->join('members as m', function ($j): void {
                $j->on('m.tenant_id', '=', 'lb.tenant_id')
                    ->on('m.row_id', '=', 'lb.member_row_id');
            })
            ->leftJoin('people as p', function ($j): void {
                $j->on('p.tenant_id', '=', 'm.tenant_id')
                    ->on('p.row_id', '=', 'm.person_row_id');
            })
            ->leftJoin('organization_units as v', function ($j): void {
                $j->on('v.tenant_id', '=', 'g.tenant_id')
                    ->on('v.row_id', '=', 'g.organization_unit_row_id');
            })
            ->leftJoinSub($this->addressSub($tenantId), 'addr', function ($j): void {
                $j->on('addr.member_row_id', '=', 'm.row_id');
            })
            ->where('lb.tenant_id', $tenantId)
            ->whereNotNull('b.group_row_id')
            ->whereIn('l.status', self::LEGACY_ACTIVE_STATUSES)
            ->whereNotNull('l.disbursed_at')
            ->where('l.disbursed_at', '<=', $asOf)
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
                'p.national_identity_number as nik',
                'p.family_card_number as kk',
                'p.full_name as member_name',
                'addr.address as member_address',
                'lb.allocated_amount',
            ]);

        $productBlocks = [];
        $grand = ['members_count' => 0, 'alokasi' => 0.0];

        foreach ($this->products($tenantId, $productCode) as $prod) {
            $rows = $beneficiaries->where('loan_product_row_id', $prod->row_id);
            if ($rows->isEmpty()) {
                continue;
            }

            $groups = [];
            $prodTotals = ['members_count' => 0, 'alokasi' => 0.0];

            foreach ($rows as $row) {
                $key = (string) ($row->village_code ?: $row->village_name).'|'.$row->group_name;
                if (! isset($groups[$key])) {
                    $groups[$key] = [
                        'village_code' => (string) ($row->village_code ?? '-'),
                        'village_name' => (string) ($row->village_name ?? 'Lain-lain'),
                        'group_name' => (string) $row->group_name,
                        'members' => [],
                        'subtotal' => ['members_count' => 0, 'alokasi' => 0.0],
                    ];
                }

                $member = [
                    'loan_id' => (int) $row->id,
                    'nik' => filled($row->nik ?? null) ? (string) $row->nik : '-',
                    'kk' => filled($row->kk ?? null) ? (string) $row->kk : '-',
                    'name' => filled($row->member_name ?? null) ? (string) $row->member_name : '-',
                    'address' => filled($row->member_address ?? null) ? (string) $row->member_address : '-',
                    'disbursed_at' => $row->disbursed_at !== null ? (string) $row->disbursed_at : null,
                    'alokasi' => (float) $row->allocated_amount,
                ];

                $groups[$key]['members'][] = $member;
                $groups[$key]['subtotal']['members_count'] += 1;
                $groups[$key]['subtotal']['alokasi'] += $member['alokasi'];
                $prodTotals['members_count'] += 1;
                $prodTotals['alokasi'] += $member['alokasi'];
            }

            ksort($groups);

            $productBlocks[] = [
                'product_code' => (string) $prod->code,
                'product_name' => (string) $prod->name,
                'groups' => array_values($groups),
                'totals' => $prodTotals,
            ];

            $grand['members_count'] += $prodTotals['members_count'];
            $grand['alokasi'] += $prodTotals['alokasi'];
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
     * Alamat utama anggota (member_addresses.is_primary) — fallback alamat pertama.
     */
    private function addressSub(int $tenantId): Builder
    {
        return DB::connection('tenant')
            ->table('member_addresses')
            ->where('tenant_id', $tenantId)
            ->groupBy('member_row_id')
            ->selectRaw('member_row_id, MAX(address) as address');
    }
}
