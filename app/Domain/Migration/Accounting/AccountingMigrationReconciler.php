<?php

declare(strict_types=1);

namespace App\Domain\Migration\Accounting;

use App\Domain\Migration\Support\LegacyAmountParser;
use App\Domain\Migration\Support\LegacyConnection;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class AccountingMigrationReconciler
{
    public function __construct(
        private TenantContext $context,
        private LegacyConnection $legacy,
        private LegacyAmountParser $amounts,
    ) {}

    /**
     * @return list<array{scope: string, status: string, source_count: int, target_count: int, source_debit: ?string, target_debit: ?string, source_credit: ?string, target_credit: ?string, details: array<string, mixed>}>
     */
    public function run(
        int $batchRowId,
        string $suffix,
        ?string $fromDate,
        ?string $toDate,
    ): array {
        $tenantId = $this->context->id();
        $conn = (string) config('tenancy.tenant_connection', 'tenant');
        $trxTable = $this->legacy->transaksiTable($suffix);
        $saldoTable = $this->legacy->saldoTable($suffix);
        $results = [];

        // Scope by source_table for tenant (all batches) so re-runs stay reconcilable.
        $sourceCount = $this->countLegacyTransaksi($trxTable, $fromDate, $toDate);
        $mappingCount = (int) DB::connection($conn)->table('legacy_record_mappings')
            ->where('tenant_id', $tenantId)
            ->where('source_table', $trxTable)
            ->where('target_table', 'journal_entries')
            ->count();
        $entryCount = (int) DB::connection($conn)->table('journal_entries')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'legacy_transaksi')
            ->count();

        $results[] = $this->persist($batchRowId, 'transaksi_count', null, null, [
            'source_count' => $sourceCount,
            'target_count' => $mappingCount,
            'status' => $sourceCount === $mappingCount ? 'matched' : 'mismatch',
            'details' => [
                'legacy_migratable' => $sourceCount,
                'mappings' => $mappingCount,
                'journal_entries_legacy_source' => $entryCount,
                'batch_row_id' => $batchRowId,
            ],
        ]);

        // lines = 2x entries for source table mappings
        $lineCount = (int) DB::connection($conn)->table('journal_lines as l')
            ->join('journal_entries as e', function ($j): void {
                $j->on('e.tenant_id', '=', 'l.tenant_id')
                    ->on('e.row_id', '=', 'l.journal_entry_row_id');
            })
            ->join('legacy_record_mappings as m', function ($j) use ($trxTable): void {
                $j->on('m.tenant_id', '=', 'e.tenant_id')
                    ->on('m.target_row_id', '=', 'e.row_id')
                    ->where('m.source_table', $trxTable)
                    ->where('m.target_table', 'journal_entries');
            })
            ->where('l.tenant_id', $tenantId)
            ->count();

        $expectedLines = $mappingCount * 2;
        $results[] = $this->persist($batchRowId, 'journal_lines_count', null, null, [
            'source_count' => $expectedLines,
            'target_count' => $lineCount,
            'status' => $lineCount === $expectedLines ? 'matched' : 'mismatch',
            'details' => ['expected' => $expectedLines, 'actual' => $lineCount],
        ]);

        // sums — legacy abs(jumlah) for non-zero rows vs target lines
        $legacySum = $this->sumLegacyJumlah($trxTable, $fromDate, $toDate);
        $debitSum = (string) (DB::connection($conn)->table('journal_lines as l')
            ->join('legacy_record_mappings as m', function ($j) use ($trxTable): void {
                $j->on('m.tenant_id', '=', 'l.tenant_id')
                    ->on('m.target_row_id', '=', 'l.journal_entry_row_id')
                    ->where('m.source_table', $trxTable)
                    ->where('m.target_table', 'journal_entries');
            })
            ->where('l.tenant_id', $tenantId)
            ->sum('l.debit') ?? '0');
        $creditSum = (string) (DB::connection($conn)->table('journal_lines as l')
            ->join('legacy_record_mappings as m', function ($j) use ($trxTable): void {
                $j->on('m.tenant_id', '=', 'l.tenant_id')
                    ->on('m.target_row_id', '=', 'l.journal_entry_row_id')
                    ->where('m.source_table', $trxTable)
                    ->where('m.target_table', 'journal_entries');
            })
            ->where('l.tenant_id', $tenantId)
            ->sum('l.credit') ?? '0');

        $debitSum = bcadd($debitSum, '0', 2);
        $creditSum = bcadd($creditSum, '0', 2);
        $sumsOk = bccomp($legacySum, $debitSum, 2) === 0 && bccomp($debitSum, $creditSum, 2) === 0;

        $results[] = $this->persist($batchRowId, 'transaksi_sums', null, null, [
            'source_count' => $sourceCount,
            'target_count' => $mappingCount,
            'source_debit' => $legacySum,
            'target_debit' => $debitSum,
            'source_credit' => $legacySum,
            'target_credit' => $creditSum,
            'status' => $sumsOk ? 'matched' : 'mismatch',
            'details' => [],
        ]);

        // unbalanced entries
        $unbalanced = (int) DB::connection($conn)->selectOne(
            "SELECT COUNT(*) AS c FROM (
                SELECT e.row_id
                FROM journal_entries e
                INNER JOIN legacy_record_mappings m
                  ON m.tenant_id = e.tenant_id AND m.target_row_id = e.row_id
                 AND m.source_table = ? AND m.target_table = 'journal_entries'
                INNER JOIN journal_lines l ON l.tenant_id = e.tenant_id AND l.journal_entry_row_id = e.row_id
                WHERE e.tenant_id = ?
                GROUP BY e.row_id
                HAVING ROUND(SUM(l.debit), 2) <> ROUND(SUM(l.credit), 2)
            ) x",
            [$trxTable, $tenantId],
        )->c;

        $results[] = $this->persist($batchRowId, 'journals_balanced', null, null, [
            'source_count' => 0,
            'target_count' => $unbalanced,
            'status' => $unbalanced === 0 ? 'matched' : 'mismatch',
            'details' => ['unbalanced_entries' => $unbalanced],
        ]);

        // openings sample recon
        if ($this->legacy->tableExists($saldoTable)) {
            $openMismatch = 0;
            $openChecked = 0;
            $legacyOpenings = $this->legacy->select(
                "SELECT kode_akun, tahun, debit, kredit FROM `{$saldoTable}` WHERE CAST(bulan AS UNSIGNED) = 0",
            );
            foreach ($legacyOpenings as $row) {
                $code = trim((string) $row->kode_akun);
                $year = (int) $row->tahun;
                // Non-COA saldo keys (desa/kec alokasi) — not migration targets.
                if (preg_match('/^[1-5](\.\d+){1,3}$/', $code) !== 1) {
                    continue;
                }
                try {
                    $d = $this->parseOpeningSide($row->debit ?? '0');
                    $c = $this->parseOpeningSide($row->kredit ?? $row->credit ?? '0');
                } catch (InvalidArgumentException) {
                    $openMismatch++;
                    $openChecked++;

                    continue;
                }
                if (bccomp($d, '0.00', 2) === 0 && bccomp($c, '0.00', 2) === 0) {
                    continue;
                }
                $openChecked++;
                $account = DB::connection($conn)->table('accounts')
                    ->where('tenant_id', $tenantId)
                    ->where('code', $code)
                    ->first(['row_id']);
                if ($account === null) {
                    $openMismatch++;

                    continue;
                }
                $target = DB::connection($conn)->table('account_opening_balances')
                    ->where('tenant_id', $tenantId)
                    ->where('account_row_id', $account->row_id)
                    ->where('fiscal_year', $year)
                    ->first(['debit', 'credit']);
                if ($target === null
                    || bccomp(bcadd((string) $target->debit, '0', 2), $d, 2) !== 0
                    || bccomp(bcadd((string) $target->credit, '0', 2), $c, 2) !== 0
                ) {
                    $openMismatch++;
                }
            }
            $results[] = $this->persist($batchRowId, 'openings', null, null, [
                'source_count' => $openChecked,
                'target_count' => $openChecked - $openMismatch,
                'status' => $openMismatch === 0 ? 'matched' : 'mismatch',
                'details' => ['checked' => $openChecked, 'mismatches' => $openMismatch],
            ]);
        }

        // closing balance recon — legacy saldo_* cumulative position vs target opening plus fiscal-year mutations
        if ($this->legacy->tableExists($saldoTable)) {
            $year = $this->resolveAccountBalanceYear($saldoTable, $fromDate, $toDate);
            if ($year !== null) {
                // The running month can exist with zero rows; use the last month that has values.
                $lastMonthRow = $this->legacy->selectOne(
                    "SELECT MAX(CAST(bulan AS UNSIGNED)) AS m FROM `{$saldoTable}`
                     WHERE tahun = ? AND CAST(bulan AS UNSIGNED) > 0
                       AND (CAST(debit AS DECIMAL(20,2)) <> 0 OR CAST(kredit AS DECIMAL(20,2)) <> 0)",
                    [$year],
                );
                $lastMonth = $lastMonthRow !== null ? (int) ($lastMonthRow->m ?? 0) : 0;

                if ($lastMonth > 0) {
                    $yearStart = sprintf('%04d-01-01', $year);
                    $yearEnd = sprintf('%04d-12-31', $year);
                    $accountCodes = [];
                    foreach (DB::connection($conn)->table('accounts')
                        ->where('tenant_id', $tenantId)
                        ->get(['code']) as $account) {
                        $code = trim((string) $account->code);
                        if ($this->isCoaCode($code)) {
                            $accountCodes[$code] = true;
                        }
                    }

                    $targetByCode = [];
                    $openingRows = DB::connection($conn)->table('account_opening_balances as o')
                        ->join('accounts as a', function ($j): void {
                            $j->on('a.tenant_id', '=', 'o.tenant_id')
                                ->on('a.row_id', '=', 'o.account_row_id');
                        })
                        ->where('o.tenant_id', $tenantId)
                        ->where('o.fiscal_year', $year)
                        ->selectRaw('a.code AS code')
                        ->selectRaw('CAST(o.debit AS CHAR) AS debit_total')
                        ->selectRaw('CAST(o.credit AS CHAR) AS credit_total')
                        ->get();
                    foreach ($openingRows as $openingRow) {
                        $code = trim((string) $openingRow->code);
                        if (! $this->isCoaCode($code)) {
                            continue;
                        }
                        $td = bcadd((string) ($openingRow->debit_total ?? '0'), '0', 2);
                        $tc = bcadd((string) ($openingRow->credit_total ?? '0'), '0', 2);
                        if (bccomp($td, '0.00', 2) === 0 && bccomp($tc, '0.00', 2) === 0) {
                            continue;
                        }
                        $targetByCode[$code] = ['debit' => $td, 'credit' => $tc];
                    }

                    // Bound to the same fiscal year; prior-year journals are not part of this position.
                    $targetRows = DB::connection($conn)->table('journal_lines as l')
                        ->join('journal_entries as e', function ($j): void {
                            $j->on('e.tenant_id', '=', 'l.tenant_id')
                                ->on('e.row_id', '=', 'l.journal_entry_row_id');
                        })
                        ->join('accounts as a', function ($j): void {
                            $j->on('a.tenant_id', '=', 'l.tenant_id')
                                ->on('a.row_id', '=', 'l.account_row_id');
                        })
                        ->where('l.tenant_id', $tenantId)
                        ->where('e.transaction_date', '>=', $yearStart)
                        ->where('e.transaction_date', '<=', $yearEnd)
                        ->groupBy('l.account_row_id', 'a.code')
                        ->selectRaw('a.code AS code')
                        ->selectRaw('CAST(COALESCE(SUM(l.debit), 0) AS CHAR) AS debit_total')
                        ->selectRaw('CAST(COALESCE(SUM(l.credit), 0) AS CHAR) AS credit_total')
                        ->get();
                    foreach ($targetRows as $targetRow) {
                        $code = trim((string) $targetRow->code);
                        if (! $this->isCoaCode($code)) {
                            continue;
                        }
                        $existing = $targetByCode[$code] ?? ['debit' => '0.00', 'credit' => '0.00'];
                        $targetByCode[$code] = [
                            'debit' => bcadd($existing['debit'], (string) ($targetRow->debit_total ?? '0'), 2),
                            'credit' => bcadd($existing['credit'], (string) ($targetRow->credit_total ?? '0'), 2),
                        ];
                    }

                    $legacyByCode = [];
                    $ignoredCodes = [];
                    $legacyRows = $this->legacy->select(
                        "SELECT kode_akun, CAST(bulan AS UNSIGNED) AS bulan_num, debit, kredit FROM `{$saldoTable}`
                         WHERE tahun = ? AND CAST(bulan AS UNSIGNED) IN (0, ?)",
                        [$year, $lastMonth],
                    );
                    foreach ($legacyRows as $row) {
                        $code = trim((string) $row->kode_akun);
                        if (! $this->isCoaCode($code)) {
                            $ignoredCodes[$code] = true;

                            continue;
                        }
                        $entry = $legacyByCode[$code] ?? ['debit' => '0.00', 'credit' => '0.00'];
                        try {
                            $ld = $this->parseOpeningSide($row->debit ?? '0');
                            $lc = $this->parseOpeningSide($row->kredit ?? $row->credit ?? '0');
                        } catch (InvalidArgumentException) {
                            $ld = '0.00';
                            $lc = '0.00';
                        }
                        $legacyByCode[$code] = [
                            'debit' => bcadd($entry['debit'], $ld, 2),
                            'credit' => bcadd($entry['credit'], $lc, 2),
                        ];
                    }
                    ksort($legacyByCode);
                    ksort($ignoredCodes);
                    $ignoredCodeCount = count($ignoredCodes);
                    $ignoredCodeSample = array_slice(array_keys($ignoredCodes), 0, 10);

                    $checked = 0;
                    $matched = 0;
                    $legacyOnly = [];
                    $sample = [];
                    $sourceDebit = '0.00';
                    $sourceCredit = '0.00';
                    $targetDebit = '0.00';
                    $targetCredit = '0.00';

                    foreach ($legacyByCode as $code => $row) {
                        $checked++;
                        $ld = $row['debit'];
                        $lc = $row['credit'];
                        $sourceDebit = bcadd($sourceDebit, $ld, 2);
                        $sourceCredit = bcadd($sourceCredit, $lc, 2);

                        if (! isset($accountCodes[$code])) {
                            $legacyOnly[] = $code;
                            unset($targetByCode[$code]);
                            if (count($sample) < 10) {
                                $sample[] = [
                                    'code' => $code,
                                    'legacy_debit' => $ld,
                                    'target_debit' => '0.00',
                                    'legacy_credit' => $lc,
                                    'target_credit' => '0.00',
                                    'diff' => $this->absoluteDifference($ld, '0.00', $lc, '0.00'),
                                ];
                            }

                            continue;
                        }

                        $target = $targetByCode[$code] ?? ['debit' => '0.00', 'credit' => '0.00'];
                        unset($targetByCode[$code]);
                        $td = bcadd($target['debit'], '0', 2);
                        $tc = bcadd($target['credit'], '0', 2);
                        $targetDebit = bcadd($targetDebit, $td, 2);
                        $targetCredit = bcadd($targetCredit, $tc, 2);

                        if ($this->withinTolerance($ld, $td) && $this->withinTolerance($lc, $tc)) {
                            $matched++;

                            continue;
                        }

                        if (count($sample) < 10) {
                            $sample[] = [
                                'code' => $code,
                                'legacy_debit' => $ld,
                                'target_debit' => $td,
                                'legacy_credit' => $lc,
                                'target_credit' => $tc,
                                'diff' => $this->absoluteDifference($ld, $td, $lc, $tc),
                            ];
                        }
                    }

                    $targetOnly = [];
                    foreach (array_keys($targetByCode) as $code) {
                        $targetOnly[] = $code;
                        $target = $targetByCode[$code];
                        $td = bcadd($target['debit'], '0', 2);
                        $tc = bcadd($target['credit'], '0', 2);
                        $targetDebit = bcadd($targetDebit, $td, 2);
                        $targetCredit = bcadd($targetCredit, $tc, 2);
                        if (count($sample) < 10) {
                            $sample[] = [
                                'code' => $code,
                                'legacy_debit' => '0.00',
                                'target_debit' => $td,
                                'legacy_credit' => '0.00',
                                'target_credit' => $tc,
                                'diff' => $this->absoluteDifference('0.00', $td, '0.00', $tc),
                            ];
                        }
                    }
                    sort($targetOnly);

                    $mismatches = $checked - $matched;
                    $allMatched = $mismatches === 0 && $targetOnly === [];
                    $status = $allMatched ? 'matched' : ($matched > 0 ? 'partial' : 'mismatch');

                    $results[] = $this->persist($batchRowId, 'account_balance', null, $yearEnd, [
                        'source_count' => $checked,
                        'target_count' => $matched,
                        'source_debit' => $sourceDebit,
                        'target_debit' => $targetDebit,
                        'source_credit' => $sourceCredit,
                        'target_credit' => $targetCredit,
                        'status' => $status,
                        'details' => [
                            'year' => $year,
                            'last_month' => $lastMonth,
                            'basis' => 'opening_plus_year_mutations',
                            'checked' => $checked,
                            'matched' => $matched,
                            'mismatches' => $mismatches,
                            'legacy_only' => array_values($legacyOnly),
                            'target_only' => $targetOnly,
                            'ignored_codes' => [
                                'count' => $ignoredCodeCount,
                                'sample' => $ignoredCodeSample,
                            ],
                            'sample' => $sample,
                        ],
                    ]);
                }
            }
        }

        return $results;
    }

    public function allCriticalMatched(array $results): bool
    {
        foreach ($results as $r) {
            if (($r['status'] ?? '') !== 'matched') {
                return false;
            }
        }

        return true;
    }

    private function countLegacyTransaksi(string $table, ?string $fromDate, ?string $toDate): int
    {
        $this->legacy->assertSafeTableName($table);
        // Match normalizer: skip empty/zero jumlah (placeholders), count migratable rows only.
        $sql = "SELECT COUNT(*) AS c FROM `{$table}`
                WHERE deleted_at IS NULL
                  AND jumlah IS NOT NULL
                  AND TRIM(CAST(jumlah AS CHAR)) NOT IN ('', '0', '0.0', '0.00', '0,00')";
        $bindings = [];
        if ($fromDate) {
            $sql .= ' AND tgl_transaksi >= ?';
            $bindings[] = $fromDate;
        }
        if ($toDate) {
            $sql .= ' AND tgl_transaksi <= ?';
            $bindings[] = $toDate;
        }

        return (int) ($this->legacy->selectOne($sql, $bindings)->c ?? 0);
    }

    private function sumLegacyJumlah(string $table, ?string $fromDate, ?string $toDate): string
    {
        $this->legacy->assertSafeTableName($table);
        $sql = "SELECT jumlah FROM `{$table}`
                WHERE deleted_at IS NULL
                  AND jumlah IS NOT NULL
                  AND TRIM(CAST(jumlah AS CHAR)) NOT IN ('', '0', '0.0', '0.00', '0,00')";
        $bindings = [];
        if ($fromDate) {
            $sql .= ' AND tgl_transaksi >= ?';
            $bindings[] = $fromDate;
        }
        if ($toDate) {
            $sql .= ' AND tgl_transaksi <= ?';
            $bindings[] = $toDate;
        }
        $sum = '0.00';
        foreach ($this->legacy->select($sql, $bindings) as $row) {
            try {
                $parsed = $this->amounts->parse($row->jumlah ?? '');
                if (bccomp($parsed, '0.00', 2) <= 0) {
                    continue;
                }
                $sum = bcadd($sum, $parsed, 2);
            } catch (InvalidArgumentException) {
                // already failed at load; treat as recon mismatch by not adding
            }
        }

        return $sum;
    }

    private function resolveAccountBalanceYear(string $saldoTable, ?string $fromDate, ?string $toDate): ?int
    {
        foreach ([$toDate, $fromDate] as $date) {
            if ($date !== null && preg_match('/^(\d{4})/', $date, $m) === 1) {
                return (int) $m[1];
            }
        }

        $row = $this->legacy->selectOne(
            "SELECT MAX(tahun) AS y FROM `{$saldoTable}` WHERE CAST(bulan AS UNSIGNED) > 0",
        );
        $year = (int) ($row->y ?? 0);

        return $year > 0 ? $year : null;
    }

    private function withinTolerance(string $left, string $right): bool
    {
        $diff = bcsub($left, $right, 2);
        if (bccomp($diff, '0', 2) < 0) {
            $diff = bcsub('0', $diff, 2);
        }

        return bccomp($diff, '0.02', 2) <= 0;
    }

    private function isCoaCode(string $code): bool
    {
        return preg_match('/^[1-5](\.\d+){1,3}$/', $code) === 1;
    }

    private function absoluteDifference(string $legacyDebit, string $targetDebit, string $legacyCredit, string $targetCredit): string
    {
        $debitDiff = bcsub($legacyDebit, $targetDebit, 2);
        if (bccomp($debitDiff, '0', 2) < 0) {
            $debitDiff = bcsub('0', $debitDiff, 2);
        }
        $creditDiff = bcsub($legacyCredit, $targetCredit, 2);
        if (bccomp($creditDiff, '0', 2) < 0) {
            $creditDiff = bcsub('0', $creditDiff, 2);
        }

        return bcadd($debitDiff, $creditDiff, 2);
    }

    private function parseOpeningSide(mixed $raw): string
    {
        if ($raw === null || trim((string) $raw) === '' || (string) $raw === '0') {
            return '0.00';
        }
        $s = trim((string) $raw);
        if ($s === '0.0' || $s === '0.00' || $s === '0,00') {
            return '0.00';
        }

        return $this->amounts->parse($raw);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function persist(int $batchRowId, string $scope, ?string $periodStart, ?string $periodEnd, array $data): array
    {
        $tenantId = $this->context->id();
        $conn = (string) config('tenancy.tenant_connection', 'tenant');
        $now = now()->format('Y-m-d H:i:s');

        $payload = [
            'scope' => $scope,
            'status' => (string) $data['status'],
            'source_count' => (int) ($data['source_count'] ?? 0),
            'target_count' => (int) ($data['target_count'] ?? 0),
            'source_debit' => $data['source_debit'] ?? null,
            'target_debit' => $data['target_debit'] ?? null,
            'source_credit' => $data['source_credit'] ?? null,
            'target_credit' => $data['target_credit'] ?? null,
            'details' => $data['details'] ?? [],
        ];

        DB::connection($conn)->table('migration_reconciliation_results')->insert([
            'tenant_id' => $tenantId,
            'batch_row_id' => $batchRowId,
            'scope' => $scope,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'source_count' => $payload['source_count'],
            'target_count' => $payload['target_count'],
            'source_debit' => $payload['source_debit'],
            'target_debit' => $payload['target_debit'],
            'source_credit' => $payload['source_credit'],
            'target_credit' => $payload['target_credit'],
            'source_balance' => null,
            'target_balance' => null,
            'status' => $payload['status'],
            'difference_details' => json_encode($payload['details'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $payload;
    }
}
