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
 * Laporan Perkembangan Piutang (LPP) — Rekap per Desa & Rincian per Kelompok.
 * Menghitung Alokasi, Target, Realisasi (Lalu, Ini, Kumulatif), Saldo, dan Tunggakan (Pokok & Jasa).
 */
final class LppReportService
{
    /**
     * Status pinjaman yang dirender pada LPP. Baris non-aktif (lunas / reschedule /
     * hapus buku) tetap disertakan agar kolom Tunggakan dapat menampilkan penanda
     * V-LUNAS / Rescedulling / Penghapusan.
     */
    private const RENDERED_STATUSES = ['active', 'disbursed', 'completed', 'rescheduled', 'written_off'];

    /** Alias kompatibilitas. */
    private const ACTIVE = self::RENDERED_STATUSES;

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
    public function buildDesa(int $year, int $month, ?string $productCode = null): array
    {
        $tenantId = $this->context->id();
        $startOfMonth = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth()->toDateString();
        $endOfMonth = CarbonImmutable::createFromDate($year, $month, 1)->endOfMonth()->toDateString();

        $profile = OrganizationProfile::query()->first();

        // 1. Ambil Produk Pinjaman
        $productsQuery = DB::connection('tenant')
            ->table('loan_products')
            ->where('tenant_id', $tenantId)
            ->orderBy('code');

        if ($productCode !== null && $productCode !== 'all') {
            $productsQuery->where('code', $productCode);
        }

        $products = $productsQuery->get(['row_id', 'code', 'name', 'default_interest_rate', 'interest_method']);

        // 2. Ambil Pinjaman Aktif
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
            ->leftJoinSub(
                $this->ketuaOfficerSub($tenantId, $endOfMonth),
                'go',
                function ($j): void {
                    $j->on('go.group_row_id', '=', 'g.row_id');
                }
            )
            ->leftJoin('members as m2', function ($j): void {
                $j->on('m2.tenant_id', '=', 'g.tenant_id')
                    ->on('m2.row_id', '=', 'go.member_row_id');
            })
            ->leftJoin('people as p2', function ($j): void {
                $j->on('p2.tenant_id', '=', 'm2.tenant_id')
                    ->on('p2.row_id', '=', 'm2.person_row_id');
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
                'l.completed_at',
                'l.status',
                'l.principal_amount',
                'g.row_id as group_row_id',
                'g.name as group_name',
                'v.row_id as village_row_id',
                'v.name as village_name',
            ])
            ->selectRaw('p2.full_name as ketua_name')
            ->get();

        $loanRowIds = $loans->pluck('row_id')->map(fn ($id) => (int) $id)->all();

        // 3. Ambil Rencana Angsuran (Target s.d. Bulan Ini)
        $installments = $loanRowIds === []
            ? collect()
            : DB::connection('tenant')
                ->table('loan_installments')
                ->where('tenant_id', $tenantId)
                ->whereIn('loan_row_id', $loanRowIds)
                ->get([
                    'loan_row_id',
                    'installment_number',
                    'due_date',
                    'principal_due',
                    'interest_due',
                ]);

        // 4. Ambil Pembayaran & Alokasi Pembayaran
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
                ->get([
                    'p.loan_row_id',
                    'p.paid_at',
                    'a.component',
                    'a.amount',
                ]);

        // Pre-group installments & allocations by loan_row_id
        $instByLoan = $installments->groupBy('loan_row_id');
        $allocByLoan = $allocations->groupBy('loan_row_id');

        // Total akumulasi per Produk dan per Desa
        $productBlocks = [];
        $grandTotals = [
            'alokasi' => 0.0,
            'target_pokok' => 0.0,
            'target_jasa' => 0.0,
            'real_lalu_pokok' => 0.0,
            'real_lalu_jasa' => 0.0,
            'real_ini_pokok' => 0.0,
            'real_ini_jasa' => 0.0,
            'real_kumulatif_pokok' => 0.0,
            'real_kumulatif_jasa' => 0.0,
            'saldo_pokok' => 0.0,
            'saldo_jasa' => 0.0,
            'tunggakan_pokok' => 0.0,
            'tunggakan_jasa' => 0.0,
            'kelompok_count' => 0,
            'pemanfaat_count' => 0,
        ];

        foreach ($products as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villagesMap = [];
            $prodTotals = [
                'alokasi' => 0.0,
                'target_pokok' => 0.0,
                'target_jasa' => 0.0,
                'real_lalu_pokok' => 0.0,
                'real_lalu_jasa' => 0.0,
                'real_ini_pokok' => 0.0,
                'real_ini_jasa' => 0.0,
                'real_kumulatif_pokok' => 0.0,
                'real_kumulatif_jasa' => 0.0,
                'saldo_pokok' => 0.0,
                'saldo_jasa' => 0.0,
                'tunggakan_pokok' => 0.0,
                'tunggakan_jasa' => 0.0,
                'kelompok_count' => 0,
                'pemanfaat_count' => 0,
            ];

            foreach ($prodLoans as $loan) {
                $vKey = (string) ($loan->village_name ?? 'Lain-lain');
                if (! isset($villagesMap[$vKey])) {
                    $villagesMap[$vKey] = [
                        'village_name' => $vKey,
                        'alokasi' => 0.0,
                        'target_pokok' => 0.0,
                        'target_jasa' => 0.0,
                        'real_lalu_pokok' => 0.0,
                        'real_lalu_jasa' => 0.0,
                        'real_ini_pokok' => 0.0,
                        'real_ini_jasa' => 0.0,
                        'real_kumulatif_pokok' => 0.0,
                        'real_kumulatif_jasa' => 0.0,
                        'saldo_pokok' => 0.0,
                        'saldo_jasa' => 0.0,
                        'tunggakan_pokok' => 0.0,
                        'tunggakan_jasa' => 0.0,
                        'kelompok_count' => 0,
                        'pemanfaat_count' => 0,
                    ];
                }

                $alokasi = (float) $loan->principal_amount;
                $borrowerCount = max(1, (int) ($loan->borrower_count ?? 1));

                // Hitung target s.d. bulan ini
                $loanInsts = $instByLoan->get($loan->row_id) ?? collect();
                $targetPokok = 0.0;
                $targetJasa = 0.0;
                $totalJasaDue = 0.0;

                foreach ($loanInsts as $inst) {
                    $dueDate = (string) $inst->due_date;
                    $pDue = (float) $inst->principal_due;
                    $iDue = (float) $inst->interest_due;
                    $totalJasaDue += $iDue;

                    if ($dueDate <= $endOfMonth) {
                        $targetPokok += $pDue;
                        $targetJasa += $iDue;
                    }
                }

                // Hitung realisasi lalu dan ini
                $loanAllocs = $allocByLoan->get($loan->row_id) ?? collect();
                $realLaluPokok = 0.0;
                $realLaluJasa = 0.0;
                $realIniPokok = 0.0;
                $realIniJasa = 0.0;

                foreach ($loanAllocs as $alloc) {
                    $paidAt = (string) $alloc->paid_at;
                    $comp = (string) $alloc->component;
                    $amt = (float) $alloc->amount;

                    if ($paidAt < $startOfMonth) {
                        if ($comp === 'principal') {
                            $realLaluPokok += $amt;
                        } elseif ($comp === 'interest') {
                            $realLaluJasa += $amt;
                        }
                    } elseif ($paidAt <= $endOfMonth) {
                        if ($comp === 'principal') {
                            $realIniPokok += $amt;
                        } elseif ($comp === 'interest') {
                            $realIniJasa += $amt;
                        }
                    }
                }

                $realKumulatifPokok = round($realLaluPokok + $realIniPokok, 2);
                $realKumulatifJasa = round($realLaluJasa + $realIniJasa, 2);

                $saldoPokok = max(0.0, round($alokasi - $realKumulatifPokok, 2));
                $saldoJasa = max(0.0, round($totalJasaDue - $realKumulatifJasa, 2));

                $tunggakanPokok = max(0.0, round($targetPokok - $realKumulatifPokok, 2));
                $tunggakanJasa = max(0.0, round($targetJasa - $realKumulatifJasa, 2));

                // Rincian per pinjaman (baris per-loan pada LPP Rekap Desa).
                $villagesMap[$vKey]['loans'][] = [
                    'loan_id' => (int) $loan->id,
                    'loan_number' => (string) $loan->loan_number,
                    'group_name' => (string) ($loan->group_name ?? 'Individu'),
                    'ketua' => filled($loan->ketua_name ?? null) ? (string) $loan->ketua_name : '-',
                    'alokasi' => $alokasi,
                    'target_pokok' => $targetPokok,
                    'target_jasa' => $targetJasa,
                    'real_lalu_pokok' => $realLaluPokok,
                    'real_lalu_jasa' => $realLaluJasa,
                    'real_ini_pokok' => $realIniPokok,
                    'real_ini_jasa' => $realIniJasa,
                    'real_kumulatif_pokok' => $realKumulatifPokok,
                    'real_kumulatif_jasa' => $realKumulatifJasa,
                    'saldo_pokok' => $saldoPokok,
                    'saldo_jasa' => $saldoJasa,
                    'tunggakan_pokok' => $tunggakanPokok,
                    'tunggakan_jasa' => $tunggakanJasa,
                ];

                // Akumulasi ke Desa
                $villagesMap[$vKey]['alokasi'] += $alokasi;
                $villagesMap[$vKey]['target_pokok'] += $targetPokok;
                $villagesMap[$vKey]['target_jasa'] += $targetJasa;
                $villagesMap[$vKey]['real_lalu_pokok'] += $realLaluPokok;
                $villagesMap[$vKey]['real_lalu_jasa'] += $realLaluJasa;
                $villagesMap[$vKey]['real_ini_pokok'] += $realIniPokok;
                $villagesMap[$vKey]['real_ini_jasa'] += $realIniJasa;
                $villagesMap[$vKey]['real_kumulatif_pokok'] += $realKumulatifPokok;
                $villagesMap[$vKey]['real_kumulatif_jasa'] += $realKumulatifJasa;
                $villagesMap[$vKey]['saldo_pokok'] += $saldoPokok;
                $villagesMap[$vKey]['saldo_jasa'] += $saldoJasa;
                $villagesMap[$vKey]['tunggakan_pokok'] += $tunggakanPokok;
                $villagesMap[$vKey]['tunggakan_jasa'] += $tunggakanJasa;
                $villagesMap[$vKey]['kelompok_count'] += 1;
                $villagesMap[$vKey]['pemanfaat_count'] += $borrowerCount;

                // Akumulasi ke Produk
                $prodTotals['alokasi'] += $alokasi;
                $prodTotals['target_pokok'] += $targetPokok;
                $prodTotals['target_jasa'] += $targetJasa;
                $prodTotals['real_lalu_pokok'] += $realLaluPokok;
                $prodTotals['real_lalu_jasa'] += $realLaluJasa;
                $prodTotals['real_ini_pokok'] += $realIniPokok;
                $prodTotals['real_ini_jasa'] += $realIniJasa;
                $prodTotals['real_kumulatif_pokok'] += $realKumulatifPokok;
                $prodTotals['real_kumulatif_jasa'] += $realKumulatifJasa;
                $prodTotals['saldo_pokok'] += $saldoPokok;
                $prodTotals['saldo_jasa'] += $saldoJasa;
                $prodTotals['tunggakan_pokok'] += $tunggakanPokok;
                $prodTotals['tunggakan_jasa'] += $tunggakanJasa;
                $prodTotals['kelompok_count'] += 1;
                $prodTotals['pemanfaat_count'] += $borrowerCount;
            }

            // Urutkan desa berdasarkan nama
            ksort($villagesMap);

            $productBlocks[] = [
                'product_code' => (string) $prod->code,
                'product_name' => (string) $prod->name,
                'villages' => array_values($villagesMap),
                'totals' => $prodTotals,
            ];

            // Akumulasi ke Grand Totals
            foreach ($prodTotals as $k => $val) {
                $grandTotals[$k] += $val;
            }
        }

        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        $periodLabel = ($monthNames[$month] ?? "Bulan {$month}")." {$year}";
        $prevMonthName = $monthNames[$month === 1 ? 12 : $month - 1] ?? 'Bulan Lalu';
        $prevYear = $month === 1 ? $year - 1 : $year;

        return [
            'year' => $year,
            'month' => $month,
            'period_label' => $periodLabel,
            'period_end' => $endOfMonth,
            'period_prev_label' => "s.d. {$prevMonthName} {$prevYear} Lalu",
            'period_current_label' => "{$monthNames[$month]} {$year} Ini",
            'period_cumulative_label' => "s.d. {$periodLabel} Ini",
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
     * @return array{
     *   year: int,
     *   month: int,
     *   period_label: string,
     *   identity: array{legal_name: string, short_name: ?string},
     *   products: list<array<string, mixed>>,
     *   totals: array<string, float|int>
     * }
     */
    public function buildKelompok(int $year, int $month, ?string $productCode = null): array
    {
        $tenantId = $this->context->id();
        $startOfMonth = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth()->toDateString();
        $endOfMonth = CarbonImmutable::createFromDate($year, $month, 1)->endOfMonth()->toDateString();

        $profile = OrganizationProfile::query()->first();

        // 1. Ambil Produk Pinjaman
        $productsQuery = DB::connection('tenant')
            ->table('loan_products')
            ->where('tenant_id', $tenantId)
            ->orderBy('code');

        if ($productCode !== null && $productCode !== 'all') {
            $productsQuery->where('code', $productCode);
        }

        $products = $productsQuery->get(['row_id', 'code', 'name', 'default_interest_rate', 'interest_method']);

        // 2. Ambil Pinjaman Aktif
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
            ->leftJoinSub(
                $this->ketuaOfficerSub($tenantId, $endOfMonth),
                'go',
                function ($j): void {
                    $j->on('go.group_row_id', '=', 'g.row_id');
                }
            )
            ->leftJoin('members as m2', function ($j): void {
                $j->on('m2.tenant_id', '=', 'g.tenant_id')
                    ->on('m2.row_id', '=', 'go.member_row_id');
            })
            ->leftJoin('people as p2', function ($j): void {
                $j->on('p2.tenant_id', '=', 'm2.tenant_id')
                    ->on('p2.row_id', '=', 'm2.person_row_id');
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
                'l.interest_rate',
                'l.installment_method',
                'l.status',
                'l.completed_at',
                'g.row_id as group_row_id',
                'g.name as group_name',
                'g.code as group_code',
                'g.address as group_address',
                'v.row_id as village_row_id',
                'v.code as village_code',
                'v.name as village_name',
            ])
            ->selectRaw('(SELECT COUNT(*) FROM loan_beneficiaries lb WHERE lb.tenant_id = l.tenant_id AND lb.loan_row_id = l.row_id) as borrower_count')
            ->selectRaw('p2.full_name as ketua_name')
            ->get();

        $loanRowIds = $loans->pluck('row_id')->map(fn ($id) => (int) $id)->all();

        $installments = $loanRowIds === []
            ? collect()
            : DB::connection('tenant')
                ->table('loan_installments')
                ->where('tenant_id', $tenantId)
                ->whereIn('loan_row_id', $loanRowIds)
                ->get([
                    'loan_row_id',
                    'installment_number',
                    'due_date',
                    'principal_due',
                    'interest_due',
                ]);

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
                ->get([
                    'p.loan_row_id',
                    'p.paid_at',
                    'a.component',
                    'a.amount',
                ]);

        $instByLoan = $installments->groupBy('loan_row_id');
        $allocByLoan = $allocations->groupBy('loan_row_id');

        $productBlocks = [];
        $grandTotals = [
            'alokasi' => 0.0,
            'target_pokok' => 0.0,
            'target_jasa' => 0.0,
            'real_lalu_pokok' => 0.0,
            'real_lalu_jasa' => 0.0,
            'real_ini_pokok' => 0.0,
            'real_ini_jasa' => 0.0,
            'real_kumulatif_pokok' => 0.0,
            'real_kumulatif_jasa' => 0.0,
            'saldo_pokok' => 0.0,
            'saldo_jasa' => 0.0,
            'tunggakan_pokok' => 0.0,
            'tunggakan_jasa' => 0.0,
            'kelompok_count' => 0,
            'pemanfaat_count' => 0,
        ];

        foreach ($products as $prod) {
            $prodLoans = $loans->where('loan_product_row_id', $prod->row_id);
            if ($prodLoans->isEmpty()) {
                continue;
            }

            $villagesMap = [];
            $prodTotals = [
                'alokasi' => 0.0,
                'target_pokok' => 0.0,
                'target_jasa' => 0.0,
                'real_lalu_pokok' => 0.0,
                'real_lalu_jasa' => 0.0,
                'real_ini_pokok' => 0.0,
                'real_ini_jasa' => 0.0,
                'real_kumulatif_pokok' => 0.0,
                'real_kumulatif_jasa' => 0.0,
                'saldo_pokok' => 0.0,
                'saldo_jasa' => 0.0,
                'tunggakan_pokok' => 0.0,
                'tunggakan_jasa' => 0.0,
                'kelompok_count' => 0,
                'pemanfaat_count' => 0,
            ];

            foreach ($prodLoans as $loan) {
                $vKey = (string) ($loan->village_name ?? 'Lain-lain');
                if (! isset($villagesMap[$vKey])) {
                    $villagesMap[$vKey] = [
                        'village_name' => $vKey,
                        'village_code' => (string) ($loan->village_code ?? ''),
                        'sebutan_desa' => '',
                        'loans' => [],
                        'subtotal' => [
                            'alokasi' => 0.0,
                            'target_pokok' => 0.0,
                            'target_jasa' => 0.0,
                            'real_lalu_pokok' => 0.0,
                            'real_lalu_jasa' => 0.0,
                            'real_ini_pokok' => 0.0,
                            'real_ini_jasa' => 0.0,
                            'real_kumulatif_pokok' => 0.0,
                            'real_kumulatif_jasa' => 0.0,
                            'saldo_pokok' => 0.0,
                            'saldo_jasa' => 0.0,
                            'tunggakan_pokok' => 0.0,
                            'tunggakan_jasa' => 0.0,
                            'kelompok_count' => 0,
                            'pemanfaat_count' => 0,
                        ],
                    ];
                }

                $alokasi = (float) $loan->principal_amount;
                $borrowerCount = max(1, (int) ($loan->borrower_count ?? 1));

                $loanInsts = $instByLoan->get($loan->row_id) ?? collect();
                $targetPokok = 0.0;
                $targetJasa = 0.0;
                $totalJasaDue = 0.0;

                foreach ($loanInsts as $inst) {
                    $dueDate = (string) $inst->due_date;
                    $pDue = (float) $inst->principal_due;
                    $iDue = (float) $inst->interest_due;
                    $totalJasaDue += $iDue;

                    if ($dueDate <= $endOfMonth) {
                        $targetPokok += $pDue;
                        $targetJasa += $iDue;
                    }
                }

                $loanAllocs = $allocByLoan->get($loan->row_id) ?? collect();
                $realLaluPokok = 0.0;
                $realLaluJasa = 0.0;
                $realIniPokok = 0.0;
                $realIniJasa = 0.0;

                foreach ($loanAllocs as $alloc) {
                    $paidAt = (string) $alloc->paid_at;
                    $comp = (string) $alloc->component;
                    $amt = (float) $alloc->amount;

                    if ($paidAt < $startOfMonth) {
                        if ($comp === 'principal') {
                            $realLaluPokok += $amt;
                        } elseif ($comp === 'interest') {
                            $realLaluJasa += $amt;
                        }
                    } elseif ($paidAt <= $endOfMonth) {
                        if ($comp === 'principal') {
                            $realIniPokok += $amt;
                        } elseif ($comp === 'interest') {
                            $realIniJasa += $amt;
                        }
                    }
                }

                $realKumulatifPokok = round($realLaluPokok + $realIniPokok, 2);
                $realKumulatifJasa = round($realLaluJasa + $realIniJasa, 2);

                $saldoPokok = max(0.0, round($alokasi - $realKumulatifPokok, 2));
                $saldoJasa = max(0.0, round($totalJasaDue - $realKumulatifJasa, 2));

                $tunggakanPokok = max(0.0, round($targetPokok - $realKumulatifPokok, 2));
                $tunggakanJasa = max(0.0, round($targetJasa - $realKumulatifJasa, 2));

                $loanData = [
                    'loan_id' => (int) $loan->id,
                    'loan_number' => (string) $loan->loan_number,
                    'group_name' => (string) ($loan->group_name ?? 'Individu'),
                    'group_code' => $loan->group_code,
                    'group_address' => $loan->group_address ?? null,
                    'ketua' => filled($loan->ketua_name ?? null) ? (string) $loan->ketua_name : '-',
                    'kode_desa' => (string) ($loan->village_code ?? ''),
                    'nama_desa' => (string) ($loan->village_name ?? ''),
                    'sebutan_desa' => '',
                    'disbursed_at' => (string) $loan->disbursed_at,
                    'jangka' => (int) ($loan->term_months ?? 0),
                    'pros_jasa' => (float) ($loan->interest_rate ?? 0),
                    'sistem_pokok' => (string) ($loan->installment_method ?? ''),
                    'status' => (string) ($loan->status ?? 'active'),
                    'tgl_lunas' => $this->dateOnly($loan->completed_at ?? null),
                    'alokasi' => $alokasi,
                    'pemanfaat_count' => $borrowerCount,
                    'target_pokok' => $targetPokok,
                    'target_jasa' => $targetJasa,
                    'real_lalu_pokok' => $realLaluPokok,
                    'real_lalu_jasa' => $realLaluJasa,
                    'real_ini_pokok' => $realIniPokok,
                    'real_ini_jasa' => $realIniJasa,
                    'real_kumulatif_pokok' => $realKumulatifPokok,
                    'real_kumulatif_jasa' => $realKumulatifJasa,
                    'saldo_pokok' => $saldoPokok,
                    'saldo_jasa' => $saldoJasa,
                    'tunggakan_pokok' => $tunggakanPokok,
                    'tunggakan_jasa' => $tunggakanJasa,
                ];

                $villagesMap[$vKey]['loans'][] = $loanData;

                // Subtotal Desa
                $sub = &$villagesMap[$vKey]['subtotal'];
                $sub['alokasi'] += $alokasi;
                $sub['target_pokok'] += $targetPokok;
                $sub['target_jasa'] += $targetJasa;
                $sub['real_lalu_pokok'] += $realLaluPokok;
                $sub['real_lalu_jasa'] += $realLaluJasa;
                $sub['real_ini_pokok'] += $realIniPokok;
                $sub['real_ini_jasa'] += $realIniJasa;
                $sub['real_kumulatif_pokok'] += $realKumulatifPokok;
                $sub['real_kumulatif_jasa'] += $realKumulatifJasa;
                $sub['saldo_pokok'] += $saldoPokok;
                $sub['saldo_jasa'] += $saldoJasa;
                $sub['tunggakan_pokok'] += $tunggakanPokok;
                $sub['tunggakan_jasa'] += $tunggakanJasa;
                $sub['kelompok_count'] += 1;
                $sub['pemanfaat_count'] += $borrowerCount;
                unset($sub);

                // Prod Totals
                $prodTotals['alokasi'] += $alokasi;
                $prodTotals['target_pokok'] += $targetPokok;
                $prodTotals['target_jasa'] += $targetJasa;
                $prodTotals['real_lalu_pokok'] += $realLaluPokok;
                $prodTotals['real_lalu_jasa'] += $realLaluJasa;
                $prodTotals['real_ini_pokok'] += $realIniPokok;
                $prodTotals['real_ini_jasa'] += $realIniJasa;
                $prodTotals['real_kumulatif_pokok'] += $realKumulatifPokok;
                $prodTotals['real_kumulatif_jasa'] += $realKumulatifJasa;
                $prodTotals['saldo_pokok'] += $saldoPokok;
                $prodTotals['saldo_jasa'] += $saldoJasa;
                $prodTotals['tunggakan_pokok'] += $tunggakanPokok;
                $prodTotals['tunggakan_jasa'] += $tunggakanJasa;
                $prodTotals['kelompok_count'] += 1;
                $prodTotals['pemanfaat_count'] += $borrowerCount;
            }

            ksort($villagesMap);

            $productBlocks[] = [
                'product_code' => (string) $prod->code,
                'product_name' => (string) $prod->name,
                'villages' => array_values($villagesMap),
                'totals' => $prodTotals,
            ];

            foreach ($prodTotals as $k => $val) {
                $grandTotals[$k] += $val;
            }
        }

        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        return [
            'year' => $year,
            'month' => $month,
            'period_label' => ($monthNames[$month] ?? "Bulan {$month}")." {$year}",
            'period_end' => $endOfMonth,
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

    private function dateOnly(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $raw = (string) $value;

        return substr($raw, 0, 10);
    }

    /**
     * Sub-query: satu baris petugas ketua per kelompok (ambil yang paling awal
     * diangkat) supaya JOIN tidak menggandakan baris pinjaman.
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
}
