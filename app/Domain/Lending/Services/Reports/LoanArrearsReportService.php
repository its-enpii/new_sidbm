<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Daftar Tunggakan Pinjaman.
 *
 * Menyajikan pinjaman aktif (status W/A) yang memiliki tunggakan pokok dan/atau
 * tunggakan jasa > 0, dikelompokkan per produk pinjaman (SPP, UEP, dst.) dan per desa.
 * Format & kolom mengikuti legacy `perkembangan_piutang/tunggakan.blade.php`:
 * No | Kelompok - Loan ID. | Telpon | Angg. | Tgl Cair | Tempo | Alokasi | Saldo |
 * Tunggakan Pokok | Tunggakan Jasa, dengan subtotal per desa dan total per jenis pinjaman.
 */
final class LoanArrearsReportService
{
    /**
     * Status pinjaman yang dianggap aktif / belum lunas.
     * Legacy memakai W (write-off pending / pemanfaat) & A (aktif).
     */
    private const ACTIVE = ['active', 'disbursed', 'write_off_pending'];

    private ReportSignatureService $signatures;

    public function __construct(
        private readonly TenantContext $context,
        ?ReportSignatureService $signatures = null,
    ) {
        $this->signatures = $signatures ?? app(ReportSignatureService::class);
    }

    /**
     * @return array{
     *   year: int,
     *   month: int,
     *   period_label: string,
     *   identity: array{legal_name: string, short_name: ?string},
     *   products: list<array<string, mixed>>,
     *   totals: array<string, float|int>
     * }
     */
    public function build(int $year, int $month, ?string $productCode = null): array
    {
        $tenantId = $this->context->id();
        $startOfMonth = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth()->toDateString();
        $endOfMonth = CarbonImmutable::createFromDate($year, $month, 1)->endOfMonth()->toDateString();

        $profile = OrganizationProfile::query()->first();

        $productsQuery = DB::connection('tenant')
            ->table('loan_products')
            ->where('tenant_id', $tenantId)
            ->orderBy('code');

        if ($productCode !== null && $productCode !== 'all') {
            $productsQuery->where('code', $productCode);
        }

        $products = $productsQuery->get(['row_id', 'code', 'name', 'interest_method']);

        $loansQuery = DB::connection('tenant')
            ->table('loans as l')
            ->leftJoin('loan_borrowers as b', function ($j): void {
                $j->on('b.tenant_id', '=', 'l.tenant_id')
                    ->on('b.loan_row_id', '=', 'l.row_id');
            })
            ->leftJoin('groups as g', function ($j): void {
                $j->on('g.tenant_id', '=', 'b.tenant_id')
                    ->on('g.row_id', '=', 'b.group_row_id');
            })
            ->leftJoin('organization_units as v', function ($j): void {
                $j->on('v.tenant_id', '=', 'g.tenant_id')
                    ->on('v.row_id', '=', 'g.organization_unit_row_id');
            })
            ->leftJoinSub($this->ketuaOfficerSub($tenantId, $endOfMonth), 'go', function ($j): void {
                $j->on('go.group_row_id', '=', 'g.row_id');
            })
            ->leftJoin('members as m2', function ($j): void {
                $j->on('m2.tenant_id', '=', 'g.tenant_id')
                    ->on('m2.row_id', '=', 'go.member_row_id');
            })
            ->leftJoin('people as p2', function ($j): void {
                $j->on('p2.tenant_id', '=', 'm2.tenant_id')
                    ->on('p2.row_id', '=', 'm2.person_row_id');
            })
            ->leftJoinSub($this->borrowerCountSub($tenantId), 'bc', function ($j): void {
                $j->on('bc.loan_row_id', '=', 'l.row_id');
            })
            ->where('l.tenant_id', $tenantId)
            ->whereIn('l.status', self::ACTIVE)
            ->orderBy('v.name')
            ->orderBy('g.name')
            ->orderBy('l.id');

        $loans = $loansQuery
            ->select([
                'l.row_id',
                'l.id',
                'l.loan_number',
                'l.loan_product_row_id',
                'l.disbursed_at',
                'l.principal_amount',
                'l.term_months',
                'l.installment_method',
                'g.name as group_name',
                'g.phone as group_phone',
                'v.name as village_name',
                'v.code as village_code',
            ])
            ->selectRaw('p2.full_name as ketua_name')
            ->selectRaw('COALESCE(bc.members_count, 1) as members_count')
            ->get();

        $loanRowIds = $loans->pluck('row_id')->map(fn ($id) => (int) $id)->all();

        $installments = $loanRowIds === []
            ? collect()
            : DB::connection('tenant')
                ->table('loan_installments')
                ->where('tenant_id', $tenantId)
                ->whereIn('loan_row_id', $loanRowIds)
                ->get(['loan_row_id', 'due_date', 'principal_due', 'interest_due']);

        $allocations = $loanRowIds === []
            ? collect()
            : DB::connection('tenant')
                ->table('loan_payment_allocations as a')
                ->join('loan_payments as p', function ($j): void {
                    $j->on('p.tenant_id', '=', 'a.tenant_id')
                        ->on('p.row_id', '=', 'a.payment_row_id');
                })
                ->where('a.tenant_id', $tenantId)
                ->whereIn('p.loan_row_id', $loanRowIds)
                ->where('p.paid_at', '<=', $endOfMonth.' 23:59:59')
                ->get(['p.loan_row_id', 'a.component', 'a.amount']);

        $instByLoan = $installments->groupBy('loan_row_id');
        $allocByLoan = $allocations->groupBy('loan_row_id');

        $productBlocks = [];
        $grandTotals = $this->emptyTotals();

        foreach ($products as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villagesMap = [];
            $prodTotals = $this->emptyTotals();

            foreach ($prodLoans as $loan) {
                $alokasi = (float) $loan->principal_amount;

                $loanInsts = $instByLoan->get($loan->row_id) ?? collect();
                $targetPokok = 0.0;
                $targetJasa = 0.0;
                $totalJasaDue = 0.0;
                foreach ($loanInsts as $inst) {
                    $totalJasaDue += (float) $inst->interest_due;
                    if ((string) $inst->due_date <= $endOfMonth) {
                        $targetPokok += (float) $inst->principal_due;
                        $targetJasa += (float) $inst->interest_due;
                    }
                }

                $sumPokok = 0.0;
                $sumJasa = 0.0;
                foreach (($allocByLoan->get($loan->row_id) ?? collect()) as $alloc) {
                    $comp = (string) $alloc->component;
                    $amt = (float) $alloc->amount;
                    if ($comp === 'principal') {
                        $sumPokok += $amt;
                    } elseif ($comp === 'interest') {
                        $sumJasa += $amt;
                    }
                }

                $tunggakanPokok = max(0.0, round($targetPokok - $sumPokok, 2));
                $tunggakanJasa = max(0.0, round($targetJasa - $sumJasa, 2));

                if ($tunggakanPokok <= 0 && $tunggakanJasa <= 0) {
                    continue;
                }

                $saldo = max(0.0, round($alokasi - $sumPokok, 2));

                $villageName = (string) ($loan->village_name ?? 'Lain-lain');
                $villageKey = (string) ($loan->village_code ?: $villageName);
                if (! isset($villagesMap[$villageKey])) {
                    $villagesMap[$villageKey] = [
                        'village_code' => (string) ($loan->village_code ?? '-'),
                        'village_name' => $villageName,
                        'loans' => [],
                        'subtotal' => $this->emptyTotals(),
                    ];
                }

                $row = [
                    'loan_id' => (int) $loan->id,
                    'loan_number' => (string) ($loan->loan_number ?? ('#'.$loan->id)),
                    'group_name' => (string) ($loan->group_name ?? 'Individu'),
                    'ketua' => filled($loan->ketua_name ?? null) ? (string) $loan->ketua_name : '-',
                    'phone' => filled($loan->group_phone ?? null) ? (string) $loan->group_phone : '-',
                    'members_count' => (int) $loan->members_count,
                    'disbursed_at' => $loan->disbursed_at !== null ? (string) $loan->disbursed_at : null,
                    'tempo_label' => (int) $loan->term_months.'/'.(string) ($loan->installment_method ?? '-'),
                    'alokasi' => $alokasi,
                    'saldo' => $saldo,
                    'tunggakan_pokok' => $tunggakanPokok,
                    'tunggakan_jasa' => $tunggakanJasa,
                ];

                $villagesMap[$villageKey]['loans'][] = $row;
                $this->accumulate($villagesMap[$villageKey]['subtotal'], $row);
                $this->accumulate($prodTotals, $row);
            }

            if ($villagesMap === []) {
                continue;
            }

            ksort($villagesMap);

            $productBlocks[] = [
                'product_code' => (string) $prod->code,
                'product_name' => (string) $prod->name,
                'method_label' => (string) ($prod->interest_method ?? ''),
                'villages' => array_values($villagesMap),
                'totals' => $prodTotals,
            ];

            foreach ($prodTotals as $k => $val) {
                $grandTotals[$k] += $val;
            }
        }

        $monthNames = $this->monthNames();

        return [
            'year' => $year,
            'month' => $month,
            'period_label' => ($monthNames[$month] ?? "Bulan {$month}")." {$year}",
            'identity' => [
                'legal_name' => (string) ($profile?->legal_name ?? ''),
                'short_name' => $profile?->short_name,
                'district_name' => (string) ($profile?->district_name ?? ''),
                'regency_name' => (string) ($profile?->regency_name ?? ''),
                'registration_number' => (string) ($profile?->registration_number ?? ''),
                'address' => (string) ($profile?->address ?? ''),
                'phone' => (string) ($profile?->phone ?? ''),
                'logo_url' => $profile?->logo_url ?? null,
            ],
            'products' => $productBlocks,
            'totals' => $grandTotals,
            'start_of_month' => $startOfMonth,
            'end_of_month' => $endOfMonth,
            'tanda_tangan' => $this->signatures->html('rekap_pinjaman', [
                'year' => $year,
                'month' => $month,
                'as_of' => $endOfMonth,
                'identity' => [
                    'legal_name' => (string) ($profile?->legal_name ?? ''),
                    'short_name' => $profile?->short_name,
                    'district_name' => (string) ($profile?->district_name ?? ''),
                    'regency_name' => (string) ($profile?->regency_name ?? ''),
                    'registration_number' => (string) ($profile?->registration_number ?? ''),
                    'address' => (string) ($profile?->address ?? ''),
                    'phone' => (string) ($profile?->phone ?? ''),
                    'logo_url' => $profile?->logo_url ?? null,
                ],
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
        $target['saldo'] += (float) $row['saldo'];
        $target['tunggakan_pokok'] += (float) $row['tunggakan_pokok'];
        $target['tunggakan_jasa'] += (float) $row['tunggakan_jasa'];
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
        ];
    }

    /**
     * Sub-query: hitung pemanfaat nyata (baris {@see loan_borrowers}) per pinjaman.
     */
    private function borrowerCountSub(int $tenantId): Builder
    {
        return DB::connection('tenant')
            ->table('loan_beneficiaries')
            ->where('tenant_id', $tenantId)
            ->groupBy('loan_row_id')
            ->selectRaw('loan_row_id, COUNT(*) as members_count');
    }

    /**
     * Sub-query: satu baris petugas ketua per kelompok (yang paling awal diangkat).
     */
    private function ketuaOfficerSub(int $tenantId, string $asOf): Builder
    {
        $minRowIds = DB::connection('tenant')
            ->table('group_officers')
            ->where('tenant_id', $tenantId)
            ->whereRaw("LOWER(position) IN ('ketua','chief','chair')")
            ->where(function ($w) use ($asOf): void {
                $w->whereNull('ended_at')->orWhere('ended_at', '>=', $asOf);
            })
            ->groupBy('group_row_id')
            ->selectRaw('MIN(row_id) as row_id');

        return DB::connection('tenant')
            ->table('group_officers as go_src')
            ->joinSub($minRowIds, 'picked', function ($j): void {
                $j->on('picked.row_id', '=', 'go_src.row_id');
            })
            ->select('go_src.group_row_id', 'go_src.member_row_id');
    }

    /**
     * @return array<int, string>
     */
    private function monthNames(): array
    {
        return [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
    }
}
