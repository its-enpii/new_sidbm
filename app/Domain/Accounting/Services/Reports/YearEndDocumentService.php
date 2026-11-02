<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Services\Reports;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AccountBalanceQuery;
use App\Domain\Accounting\Services\FiscalPeriodCloseService;
use App\Domain\Accounting\Services\ProfitAllocationService;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Reports\Services\ReportSignatureService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;

/**
 * Dokumen tutup buku tahunan (legacy `pelaporan/view/tutup_buku/*`):
 * jurnal penutup, neraca, laba rugi, CaLK, perubahan modal/ekuitas, alokasi laba.
 *
 * Catatan implementasi: tahun tutup buku legacy = `tahun-1` (dokumen tahun yang
 * DITUTUP). `closeYear()` modern belum menulis jurnal penutup, sehingga dokumen
 * `closing-journal` dirender dari data preview saldo penutupan + jurnal alokasi
 * laba yang ada, dengan `is_preview = true` dan catatan di dokumen.
 */
final class YearEndDocumentService
{
    public const SOURCE = 'profit_allocation';

    /** @var array<string, string> */
    public const KINDS = [
        'closing-journal' => 'Jurnal Penutup',
        'balance-sheet' => 'Neraca Awal Tahun',
        'income-statement' => 'Laporan Laba Rugi',
        'calk' => 'Catatan Atas Laporan Keuangan',
        'equity-change' => 'Laporan Perubahan Ekuitas',
        'profit-allocation' => 'Alokasi Pembagian Laba Usaha',
    ];

    public function __construct(
        private readonly FiscalPeriodCloseService $closer,
        private readonly ProfitAllocationService $allocation,
        private readonly BalanceSheetService $balanceSheet,
        private readonly IncomeStatementService $incomeStatement,
        private readonly CalkService $calk,
        private readonly EquityChangeService $equityChange,
        private readonly ReportSignatureService $signatures,
    ) {}

    public function supports(string $kind): bool
    {
        return array_key_exists($kind, self::KINDS);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(string $kind, int $year): array
    {
        if (! $this->supports($kind)) {
            throw new DomainException("Jenis dokumen tutup buku [{$kind}] tidak dikenal.");
        }
        if ($year < 2000 || $year > 2100) {
            throw new DomainException('Tahun harus antara 2000–2100.');
        }

        $payload = match ($kind) {
            'closing-journal' => $this->closingJournal($year),
            'balance-sheet' => $this->balanceSheetDoc($year),
            'income-statement' => $this->incomeStatementDoc($year),
            'calk' => $this->calkDoc($year),
            'equity-change' => $this->equityChangeDoc($year),
            'profit-allocation' => $this->profitAllocationDoc($year),
        };

        $payload['kind'] = $kind;
        $payload['kind_label'] = self::KINDS[$kind];
        $payload['year'] = $year;
        $payload['next_year'] = $year + 1;

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function closingJournal(int $year): array
    {
        $asOf = CarbonImmutable::create($year, 12, 31)->startOfDay();
        $preview = $this->closer->yearEndOpeningPreview($year);
        $netIncome = $this->closer->overview($year)['net_income'];

        $earningsCode = AccountBalanceQuery::CURRENT_EARNINGS_CODE;
        $entries = [];
        $number = 1;
        $debitTotal = 0.0;
        $creditTotal = 0.0;

        foreach ($preview as $row) {
            if ((string) $row['code'] === $earningsCode) {
                continue;
            }
            $amount = abs((float) $row['signed']);
            if ($amount < 0.005) {
                continue;
            }
            $isAsset = (string) $row['account_type'] === 'asset';
            $debit = $isAsset ? $amount : 0.0;
            $credit = $isAsset ? 0.0 : $amount;
            $entries[] = $this->closingLine($number, $year, $asOf, $row, $debit, $credit);
            $debitTotal += $debit;
            $creditTotal += $credit;
            $number++;
        }

        foreach ($this->allocationJournals($year) as $entry) {
            foreach ($entry->lines as $line) {
                $entries[] = $this->closingLine(
                    $number,
                    $year,
                    $asOf,
                    [
                        'code' => (string) ($line->account?->code ?? ''),
                        'name' => (string) ($line->description ?: ($line->account?->name ?? '')),
                    ],
                    (float) $line->debit,
                    (float) $line->credit,
                    (string) $entry->journal_number,
                );
                $debitTotal += (float) $line->debit;
                $creditTotal += (float) $line->credit;
                $number++;
            }
        }

        $balance = round($netIncome + ($debitTotal - $creditTotal), 2);
        if (abs($balance) >= 0.005) {
            $entries[] = $this->closingLine(
                $number,
                $year,
                $asOf,
                ['code' => $earningsCode, 'name' => 'Laba/Rugi Tahun Berjalan (menutup laba rugi)'],
                $balance < 0 ? abs($balance) : 0.0,
                $balance > 0 ? $balance : 0.0,
                'PENUTUP',
            );
            if ($balance < 0) {
                $debitTotal += abs($balance);
            } else {
                $creditTotal += $balance;
            }
        }

        return [
            'title' => 'JURNAL PENUTUP',
            'sub_title' => strtoupper('Tahun '.$year),
            'period' => $this->period($year),
            'identity' => $this->identity(),
            'is_preview' => true,
            'note' => 'Jurnal penutup belum dibuat otomatis oleh tutup buku modern. '
                .'Dokumen ini menampilkan saldo penutupan dan jurnal alokasi laba yang sudah diposting.',
            'entries' => $entries,
            'totals' => ['debit' => round($debitTotal, 2), 'credit' => round($creditTotal, 2)],
            'net_income' => round($netIncome, 2),
            'tanda_tangan' => $this->signature($year),
        ];
    }

    /**
     * @param  array{code: string, name: string}  $account
     * @return array<string, mixed>
     */
    private function closingLine(int $number, int $year, CarbonImmutable $asOf, array $account, float $debit, float $credit, string $ref = ''): array
    {
        return [
            'number' => $number,
            'date' => $asOf->toDateString(),
            'ref' => $ref !== '' ? $ref : substr('CL'.$year, 0, 6),
            'code' => $account['code'],
            'name' => $account['name'],
            'description' => $account['name'],
            'debit' => round($debit, 2),
            'credit' => round($credit, 2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function balanceSheetDoc(int $year): array
    {
        // Neraca awal tahun = posisi 31 Desember tahun buku yang ditutup.
        $data = $this->balanceSheet->build($year, 12);
        $data['title'] = 'NERACA AWAL TAHUN';
        $data['sub_title'] = strtoupper('Tahun '.($year + 1));
        $data['is_preview'] = false;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function incomeStatementDoc(int $year): array
    {
        $data = $this->incomeStatement->build($year, null);
        $data['title'] = 'LAPORAN LABA RUGI';
        $data['sub_title'] = strtoupper('Tahun '.$year);
        $data['is_preview'] = false;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function calkDoc(int $year): array
    {
        $data = $this->calk->build($year, null);
        $data['title'] = 'CATATAN ATAS LAPORAN KEUANGAN';
        $data['sub_title'] = strtoupper('Tahun '.$year);
        $data['is_preview'] = false;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function equityChangeDoc(int $year): array
    {
        $data = $this->equityChange->build($year, null);
        $data['title'] = 'LAPORAN PERUBAHAN EKUITAS';
        $data['sub_title'] = strtoupper('Tahun '.$year);
        $data['is_preview'] = false;

        return $data;
    }

    /**
     * Alokasi pembagian laba usaha (legacy alokasi_laba.blade.php).
     *
     * @return array<string, mixed>
     */
    private function profitAllocationDoc(int $year): array
    {
        $form = $this->allocation->formState($year);
        $communityLabels = ProfitAllocationService::COMMUNITY_LABELS;

        $community = [];
        foreach ($communityLabels as $key => $label) {
            $community[$key] = ['label' => $label, 'amount' => 0.0];
        }

        $villages = [];
        foreach ($form['villages'] as $village) {
            $villages[(int) $village['row_id']] = ['name' => (string) $village['name'], 'amount' => 0.0];
        }

        $investor = 0.0;
        $retained = 0.0;

        foreach ($this->allocationJournals($year) as $entry) {
            foreach ($entry->lines as $line) {
                $code = (string) ($line->account?->code ?? '');
                $credit = (float) $line->credit;
                if ($credit <= 0) {
                    continue;
                }
                if ($code === ProfitAllocationService::COMMUNITY_CODE) {
                    $matched = false;
                    $description = strtoupper((string) ($line->description ?? ''));
                    foreach ($communityLabels as $key => $label) {
                        if ($description !== '' && str_contains(strtoupper($label), $description)) {
                            $community[$key]['amount'] += $credit;
                            $matched = true;

                            break;
                        }
                    }
                    if (! $matched) {
                        $first = array_key_first($community);
                        $community[$first]['amount'] += $credit;
                    }
                } elseif ($code === ProfitAllocationService::VILLAGE_CODE) {
                    $unitId = (int) ($line->organization_unit_row_id ?? 0);
                    if (isset($villages[$unitId])) {
                        $villages[$unitId]['amount'] += $credit;
                    }
                } elseif ($code === ProfitAllocationService::INVESTOR_CODE) {
                    $investor += $credit;
                } elseif ($code === ProfitAllocationService::RETAINED_CODE) {
                    $retained += $credit;
                }
            }
        }

        $total = round(array_sum(array_column($community, 'amount')) + array_sum(array_column($villages, 'amount')) + $investor + $retained, 2);
        $surplus = (float) $form['available'];

        return [
            'title' => 'ALOKASI PEMBAGIAN LABA USAHA',
            'sub_title' => strtoupper('Tahun '.$year),
            'period' => $this->period($year),
            'identity' => $this->identity(),
            'is_preview' => false,
            'surplus' => round($surplus, 2),
            'community' => array_values($community),
            'villages' => array_values($villages),
            'investor' => round($investor, 2),
            'retained' => round($retained, 2),
            'total' => $total,
            'tanda_tangan' => $this->signature($year),
        ];
    }

    /**
     * @return Collection<int, JournalEntry>
     */
    private function allocationJournals(int $year)
    {
        return JournalEntry::query()
            ->where('source_type', self::SOURCE)
            ->where('source_row_id', $year)
            ->where('status', 'posted')
            ->orderBy('row_id')
            ->with(['lines.account:row_id,code,name'])
            ->get(['row_id', 'id', 'journal_number', 'transaction_date', 'description']);
    }

    /**
     * @return array<string, mixed>
     */
    private function period(int $year): array
    {
        return [
            'year' => $year,
            'month' => null,
            'as_of' => $year.'-12-31',
            'from' => $year.'-01-01',
            'until_exclusive' => ($year + 1).'-01-01',
            'period_label' => 'Januari – Desember '.$year,
            'is_monthly' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function identity(): array
    {
        $profile = OrganizationProfile::query()->first();

        return [
            'legal_name' => (string) ($profile?->legal_name ?? ''),
            'short_name' => $profile?->short_name,
            'district_name' => (string) ($profile?->district_name ?? ''),
            'regency_name' => (string) ($profile?->regency_name ?? ''),
            'registration_number' => (string) ($profile?->registration_number ?? ''),
            'address' => (string) ($profile?->address ?? ''),
            'phone' => (string) ($profile?->phone ?? ''),
            'logo_url' => $profile?->logo_url ?? null,
        ];
    }

    private function signature(int $year): string
    {
        return $this->signatures->html('laporan_keuangan', [
            'period' => $this->period($year),
            'identity' => $this->identity(),
        ]);
    }
}
