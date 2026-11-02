<?php

declare(strict_types=1);

namespace App\Domain\Budgeting\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\AccountBalanceQuery;
use App\Domain\Budgeting\Models\Budget;
use App\Domain\Budgeting\Models\BudgetLine;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Reports\Services\ReportSignatureService;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * Laporan E-Budgeting (legacy `pelaporan/view/e_budgeting.blade.php`).
 *
 * Struktur mengikuti paritas legacy: L1 → L2 → L3 (akun postable) dengan kolom
 * Rencana/Realisasi per bulan tampil, kolom Komulatif Bulan Lalu (rekap saja),
 * serta kolom Total/Akumulasi. Rencana = `budget_lines`, realisasi = mutasi
 * jurnal posted per bulan (bersih terhadap pembalik, bukan saldo kumulatif).
 */
final class BudgetingPdfService
{
    /** @var list<int> */
    private const QUARTERS = [1, 2, 3, 4];

    private ReportSignatureService $signatures;

    public function __construct(
        private readonly AccountBalanceQuery $balances,
        ?ReportSignatureService $signatures = null,
    ) {
        $this->signatures = $signatures ?? app(ReportSignatureService::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(int $year, string $quarter = 'rekap'): array
    {
        $this->assertYear($year);
        $quarter = strtolower(trim($quarter));
        $meta = $this->resolveQuarter($year, $quarter);
        $displayMonths = $meta['display_months'];
        $isTriwulan = $displayMonths !== [];
        $countMonths = $isTriwulan ? $displayMonths : range(1, 12);

        $rencana = $this->plannedAmounts($year);
        $saldos = $this->realizedMonthly($year);

        $accounts = Account::query()
            ->whereIn('account_type', ['revenue', 'expense'])
            ->where('is_postable', true)
            ->where(function ($q) use ($year): void {
                $q->whereNull('deactivated_at')
                    ->orWhereDate('deactivated_at', '>', $year.'-12-31');
            })
            ->orderBy('code')
            ->get(['row_id', 'code', 'name', 'account_type', 'level', 'parent_row_id']);

        $rowByAccount = [];
        foreach ($accounts as $account) {
            $monthly = [];
            foreach ($countMonths as $month) {
                $monthly[$month] = [
                    'rencana' => (float) ($rencana[(int) $account->row_id][$month] ?? 0),
                    'realisasi' => (float) ($saldos[(int) $account->row_id][$month] ?? 0),
                ];
            }
            $rowByAccount[(int) $account->row_id] = $this->accountRow($account, $monthly, $displayMonths);
        }

        $tree = $this->buildTree($accounts, $rowByAccount);

        $monthSummary = [];
        foreach ($countMonths as $month) {
            $revenue = 0.0;
            $expense = 0.0;
            foreach ($rowByAccount as $row) {
                if ($row['account_type'] === 'revenue') {
                    $revenue += $row['monthly'][$month]['rencana'];
                } else {
                    $expense += $row['monthly'][$month]['rencana'];
                }
            }
            $realRevenue = 0.0;
            $realExpense = 0.0;
            foreach ($rowByAccount as $row) {
                if ($row['account_type'] === 'revenue') {
                    $realRevenue += $row['monthly'][$month]['realisasi'];
                } else {
                    $realExpense += $row['monthly'][$month]['realisasi'];
                }
            }
            $monthSummary[$month] = [
                'rencana_surplus' => round($revenue - $expense, 2),
                'realisasi_surplus' => round($realRevenue - $realExpense, 2),
            ];
        }

        $groups = [];
        foreach ($tree as $l1) {
            $group = $this->groupSummary($l1, $countMonths, $displayMonths);
            foreach ($l1['children'] as $l2) {
                $group['children'][] = $this->groupSummary($l2, $countMonths, $displayMonths);
            }
            $groups[] = $group;
        }

        $surplus = [
            'komulatif_lalu' => round(
                array_sum(array_column($groups, 'komulatif_rencana')) - array_sum(array_column($groups, 'komulatif_rencana_beban')),
                2,
            ),
            'komulatif_lalu_realisasi' => round(
                array_sum(array_column($groups, 'komulatif_realisasi')) - array_sum(array_column($groups, 'komulatif_realisasi_beban')),
                2,
            ),
        ];

        $profile = OrganizationProfile::query()->first();
        $identity = [
            'legal_name' => (string) ($profile?->legal_name ?? ''),
            'short_name' => $profile?->short_name,
            'district_name' => (string) ($profile?->district_name ?? ''),
            'regency_name' => (string) ($profile?->regency_name ?? ''),
            'registration_number' => (string) ($profile?->registration_number ?? ''),
            'address' => (string) ($profile?->address ?? ''),
            'phone' => (string) ($profile?->phone ?? ''),
            'logo_url' => $profile?->logo_url ?? null,
        ];
        $period = [
            'year' => $year,
            'month' => null,
            'as_of' => $year.'-12-31',
            'from' => $year.'-01-01',
            'until_exclusive' => ($year + 1).'-01-01',
            'period_label' => $meta['period_label'],
            'is_monthly' => false,
        ];

        return [
            'year' => $year,
            'quarter' => $meta['key'],
            'period' => $period,
            'identity' => $identity,
            'is_triwulan' => $isTriwulan,
            'title' => 'LAPORAN PENGGUNAAN DANA (E-BUDGETING)',
            'sub_title' => $meta['sub_title'],
            'colspan' => count($displayMonths) * 2 + 1 + 2,
            'months' => $displayMonths,
            'month_labels' => $this->monthLabels($displayMonths),
            'previous_label' => 'Komulatif Bulan Lalu',
            'total_label' => $isTriwulan ? 'Total' : 'Akumulasi Januari - Desember',
            'groups' => $groups,
            'surplus' => $surplus,
            'surplus_months' => array_intersect_key($monthSummary, array_flip($displayMonths)),
            'tanda_tangan' => $this->signatures->html('laporan_keuangan', [
                'period' => $period,
                'identity' => $identity,
            ]),
        ];
    }

    /**
     * @return array{key: string, display_months: list<int>, label: string, sub_title: string, period_label: string}
     */
    private function resolveQuarter(int $year, string $quarter): array
    {
        if ($quarter === 'rekap' || $quarter === '12') {
            return [
                'key' => 'rekap',
                'display_months' => [],
                'label' => 'Januari - Desember',
                'sub_title' => strtoupper('Januari - Desember Tahun Anggaran '.$year),
                'period_label' => 'Januari – Desember '.$year,
            ];
        }

        if (! ctype_digit($quarter) || ! in_array((int) $quarter, self::QUARTERS, true)) {
            throw new DomainException('Triwulan harus 1, 2, 3, 4, atau rekap.');
        }

        $q = (int) $quarter;
        $months = [($q - 1) * 3 + 1, ($q - 1) * 3 + 2, ($q - 1) * 3 + 3];
        $labels = $this->monthLabels($months);
        $label = implode(' - ', $labels);

        return [
            'key' => (string) $q,
            'display_months' => $months,
            'label' => $label,
            'sub_title' => strtoupper('Triwulan '.$this->romawi($q).' '.$label.' Tahun Anggaran '.$year),
            'period_label' => $label.' '.$year,
        ];
    }

    /**
     * @return array<int, array<int, float>> account row_id => [month => amount]
     */
    private function plannedAmounts(int $year): array
    {
        $budgetIds = Budget::query()
            ->where('fiscal_year', $year)
            ->pluck('row_id');

        $rows = BudgetLine::query()
            ->whereIn('budget_row_id', $budgetIds)
            ->whereNull('organization_unit_row_id')
            ->get(['account_row_id', 'fiscal_month', 'amount']);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->account_row_id][(int) $row->fiscal_month] = (float) $row->amount;
        }

        return $out;
    }

    /**
     * Mutasi realisasi per bulan dihitung dari selisih saldo kumulatif berjalan
     * (sesuai legacy: `saldo_realisasi -= realisasi_bulan_lalu`), sehingga jurnal
     * pembalik dan bulan tanpa transaksi tetap konsisten.
     *
     * @return array<int, array<int, float>> account row_id => [month => signed movement]
     */
    private function realizedMonthly(int $year): array
    {
        $accounts = Account::query()
            ->whereIn('account_type', ['revenue', 'expense'])
            ->where('is_postable', true)
            ->get(['row_id', 'code', 'account_type']);

        $out = [];
        foreach ($accounts as $account) {
            $previous = 0.0;
            $monthly = [];
            for ($month = 1; $month <= 12; $month++) {
                $asOf = CarbonImmutable::create($year, $month, 1)->endOfMonth()->startOfDay();
                $signed = $this->balances->asOfRaw($account, $asOf)['signed'];
                $monthly[$month] = round($signed - $previous, 2);
                $previous = $signed;
            }
            $out[(int) $account->row_id] = $monthly;
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $accounts
     * @param  array<int, array<string, mixed>>  $rowByAccount
     * @return list<array<string, mixed>>
     */
    private function buildTree($accounts, array $rowByAccount): array
    {
        $byParent = [];
        foreach ($accounts as $account) {
            $byParent[(int) ($account->parent_row_id ?? 0)][] = $account;
        }

        $l1s = $accounts->where('level', 1)->sortBy('code');
        $tree = [];
        foreach ($l1s as $l1) {
            $l2s = [];
            foreach ($byParent[(int) $l1->row_id] ?? [] as $l2) {
                if ((int) $l2->level !== 2) {
                    continue;
                }
                $l3s = [];
                foreach ($byParent[(int) $l2->row_id] ?? [] as $l3) {
                    if ((int) $l3->level !== 3) {
                        continue;
                    }
                    $rows = [];
                    foreach ($byParent[(int) $l3->row_id] ?? [] as $account) {
                        $rowId = (int) $account->row_id;
                        if (! isset($rowByAccount[$rowId])) {
                            continue;
                        }
                        $rows[] = $rowByAccount[$rowId];
                    }
                    if ($rows !== []) {
                        $l3s[] = ['level' => 3, 'code' => (string) $l3->code, 'name' => (string) $l3->name, 'rows' => $rows];
                    }
                }
                if ($l3s !== []) {
                    $l2s[] = ['level' => 2, 'code' => (string) $l2->code, 'name' => (string) $l2->name, 'children' => $l3s];
                }
            }
            if ($l2s !== []) {
                $tree[] = ['level' => 1, 'code' => (string) $l1->code, 'name' => (string) $l1->name, 'children' => $l2s];
            }
        }

        return $tree;
    }

    /**
     * @param  array<int, array{rencana: float, realisasi: float}>  $monthly
     * @param  list<int>  $displayMonths
     * @return array<string, mixed>
     */
    private function accountRow(object $account, array $monthly, array $displayMonths): array
    {
        $totalRencana = 0.0;
        $totalRealisasi = 0.0;
        $display = [];
        foreach ($monthly as $month => $pair) {
            $totalRencana += $pair['rencana'];
            $totalRealisasi += $pair['realisasi'];
            if (in_array($month, $displayMonths, true)) {
                $display[] = $pair;
            }
        }

        return [
            'account_type' => (string) $account->account_type,
            'code' => (string) $account->code,
            'name' => (string) $account->name,
            'monthly' => $monthly,
            'display' => $display,
            'komulatif_bulan_lalu' => 0.0,
            'total_rencana' => round($totalRencana, 2),
            'total_realisasi' => round($totalRealisasi, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<int>  $countMonths
     * @param  list<int>  $displayMonths
     * @return array<string, mixed>
     */
    private function groupSummary(array $node, array $countMonths, array $displayMonths): array
    {
        $rows = [];
        foreach ($node['children'] ?? [] as $child) {
            if (isset($child['rows'])) {
                $rows = array_merge($rows, $child['rows']);
            }
        }
        if (isset($node['rows'])) {
            $rows = $node['rows'];
        }

        $monthly = [];
        $rencanaTotal = 0.0;
        $realisasiTotal = 0.0;
        foreach ($countMonths as $month) {
            $rencana = 0.0;
            $realisasi = 0.0;
            foreach ($rows as $row) {
                $rencana += $row['monthly'][$month]['rencana'];
                $realisasi += $row['monthly'][$month]['realisasi'];
            }
            $monthly[$month] = ['rencana' => round($rencana, 2), 'realisasi' => round($realisasi, 2)];
            $rencanaTotal += $rencana;
            $realisasiTotal += $realisasi;
        }

        $display = [];
        foreach ($displayMonths as $month) {
            $display[] = $monthly[$month];
        }

        $accountType = $this->groupAccountType($node, $rows);

        return [
            'level' => (int) $node['level'],
            'code' => (string) $node['code'],
            'name' => (string) $node['name'],
            'account_type' => $accountType,
            'monthly' => $monthly,
            'display' => $display,
            'komulatif_bulan_lalu' => 0.0,
            'komulatif_rencana' => $accountType === 'revenue' ? round($rencanaTotal, 2) : 0.0,
            'komulatif_rencana_beban' => $accountType === 'expense' ? round($rencanaTotal, 2) : 0.0,
            'komulatif_realisasi' => $accountType === 'revenue' ? round($realisasiTotal, 2) : 0.0,
            'komulatif_realisasi_beban' => $accountType === 'expense' ? round($realisasiTotal, 2) : 0.0,
            'total_rencana' => round($rencanaTotal, 2),
            'total_realisasi' => round($realisasiTotal, 2),
            'children' => $node['children'] ?? [],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<array<string, mixed>>  $rows
     */
    private function groupAccountType(array $node, array $rows): string
    {
        foreach ($rows as $row) {
            return (string) $row['account_type'];
        }

        return str_starts_with((string) $node['code'], '4') ? 'revenue' : 'expense';
    }

    /**
     * @param  list<int>  $months
     * @return array<int, string>
     */
    private function monthLabels(array $months): array
    {
        $all = $this->allMonthLabels();
        $out = [];
        foreach ($months as $month) {
            $out[$month] = $all[$month];
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    private function allMonthLabels(): array
    {
        return [
            1 => 'Januari',
            2 => 'Februari',
            3 => 'Maret',
            4 => 'April',
            5 => 'Mei',
            6 => 'Juni',
            7 => 'Juli',
            8 => 'Agustus',
            9 => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember',
        ];
    }

    private function romawi(int $number): string
    {
        return match ($number) {
            1 => 'I',
            2 => 'II',
            3 => 'III',
            4 => 'IV',
            default => (string) $number,
        };
    }

    private function assertYear(int $year): void
    {
        if ($year < 2000 || $year > 2100) {
            throw new DomainException('Tahun harus antara 2000–2100.');
        }
    }
}
