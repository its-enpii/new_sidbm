<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Reports\Services\ReportSignatureService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Daftar Tagihan Jatuh Tempo.
 *
 * Menyajikan jadwal angsuran (installment) yang jatuh tempo pada tanggal/periode
 * yang dipilih untuk pinjaman aktif (status W/A). Format & kolom mengikuti legacy
 * `perkembangan_piutang/jatuh_tempo.blade.php`:
 * No | Kelompok - Loan ID. | Ketua | Alamat | Tgl Cair | Alokasi |
 * Tunggakan Pokok | Tunggakan Jasa.
 */
final class LoanDueBillingReportService
{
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
     *   day: ?int,
     *   due_date: string,
     *   period_label: string,
     *   identity: array{legal_name: string, short_name: ?string, district_name: string},
     *   loans: list<array<string, mixed>>,
     *   totals: array<string, float|int>
     * }
     */
    public function build(int $year, int $month, ?int $day = null, ?int $villageRowId = null): array
    {
        $tenantId = $this->context->id();

        $dueDate = CarbonImmutable::createFromDate($year, $month, $day && $day > 0 ? min($day, 28) : 1);
        if ($day === null || $day <= 0) {
            // Tanpa hari spesifik => seluruh bulan yang dipilih.
            $rangeStart = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth()->toDateString();
            $rangeEnd = CarbonImmutable::createFromDate($year, $month, 1)->endOfMonth()->toDateString();
            $dueDate = CarbonImmutable::createFromDate($year, $month, 1)->endOfMonth();
        } else {
            $rangeStart = $dueDate->toDateString();
            $rangeEnd = $dueDate->toDateString();
        }

        $profile = OrganizationProfile::query()->first();

        $query = DB::connection('tenant')
            ->table('loans as l')
            ->join('loan_installments as i', function ($j): void {
                $j->on('i.tenant_id', '=', 'l.tenant_id')
                    ->on('i.loan_row_id', '=', 'l.row_id');
            })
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
            ->where('l.tenant_id', $tenantId)
            ->whereIn('l.status', self::ACTIVE)
            ->whereBetween('i.due_date', [$rangeStart, $rangeEnd]);

        if ($villageRowId !== null && $villageRowId > 0) {
            $query->where('v.row_id', $villageRowId);
        }

        $installments = $query
            ->orderBy('v.name')
            ->orderBy('g.name')
            ->orderBy('l.id')
            ->orderBy('i.installment_number')
            ->get([
                'i.row_id as installment_row_id',
                'i.installment_number',
                'i.due_date',
                'i.principal_due',
                'i.interest_due',
                'i.principal_paid',
                'i.interest_paid',
                'l.row_id as loan_row_id',
                'l.id as loan_id',
                'l.loan_number',
                'l.principal_amount',
                'l.disbursed_at',
                'g.name as group_name',
                'v.name as village_name',
            ]);

        $loansMap = [];
        $totals = [
            'loans_count' => 0,
            'installments_count' => 0,
            'alokasi' => 0.0,
            'tunggakan_pokok' => 0.0,
            'tunggakan_jasa' => 0.0,
        ];

        foreach ($installments as $inst) {
            $loanId = (int) $inst->loan_row_id;
            $pDue = max(0.0, (float) $inst->principal_due - (float) $inst->principal_paid);
            $iDue = max(0.0, (float) $inst->interest_due - (float) $inst->interest_paid);

            if ($pDue <= 0 && $iDue <= 0) {
                continue;
            }

            if (! isset($loansMap[$loanId])) {
                $loansMap[$loanId] = [
                    'loan_id' => (int) $inst->loan_id,
                    'loan_number' => (string) ($inst->loan_number ?? ('#'.$inst->loan_id)),
                    'group_name' => (string) ($inst->group_name ?? 'Individu'),
                    'village_name' => (string) ($inst->village_name ?? ''),
                    'disbursed_at' => $inst->disbursed_at !== null ? (string) $inst->disbursed_at : null,
                    'alokasi' => (float) $inst->principal_amount,
                    'tunggakan_pokok' => 0.0,
                    'tunggakan_jasa' => 0.0,
                    'installments_count' => 0,
                ];
                $totals['loans_count'] += 1;
                $totals['alokasi'] += (float) $inst->principal_amount;
            }

            $loansMap[$loanId]['tunggakan_pokok'] += $pDue;
            $loansMap[$loanId]['tunggakan_jasa'] += $iDue;
            $loansMap[$loanId]['installments_count'] += 1;

            $totals['tunggakan_pokok'] += $pDue;
            $totals['tunggakan_jasa'] += $iDue;
            $totals['installments_count'] += 1;
        }

        $loans = array_values($loansMap);

        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        if ($day !== null && $day > 0) {
            $periodLabel = $day.' '.($monthNames[$month] ?? "Bulan {$month}").' '.$year;
        } else {
            $periodLabel = ($monthNames[$month] ?? "Bulan {$month}").' '.$year;
        }

        return [
            'year' => $year,
            'month' => $month,
            'day' => $day,
            'due_date' => $dueDate->toDateString(),
            'period_label' => $periodLabel,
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
            'loans' => $loans,
            'totals' => $totals,
            'tanda_tangan' => $this->signatures->html('rekap_pinjaman', [
                'year' => $year,
                'month' => $month,
                'as_of' => $dueDate->toDateString(),
                'village_row_id' => $villageRowId,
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
     * @return array{0: int, 1: int, 2: ?int}
     */
    public function resolvePeriod(int $year, int $month, mixed $day): array
    {
        $dayInt = is_numeric($day) ? (int) $day : null;

        return [$year, $month, $dayInt];
    }
}
