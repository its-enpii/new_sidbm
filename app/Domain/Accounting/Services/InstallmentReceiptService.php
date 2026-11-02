<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Lending\Models\Loan;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Support\IndonesianDate;
use App\Support\IndonesianNumber;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bukti bayar angsuran.
 *
 * Menerima:
 * - source_type=loan_installment (input Next)
 * - legacy_transaksi dengan deskripsi Angs. + legacy_loan_id (data migrasi)
 */
final class InstallmentReceiptService
{
    /**
     * @return array{
     *   identity: array{legal_name: string, short_name: ?string, address: ?string},
     *   entry: array<string, mixed>,
     *   loan: array<string, mixed>|null,
     *   payer: array{name: string}|null,
     *   attendant: array{name: string}|null,
     *   amounts: array{principal: float, interest: float, penalty: float, total: float},
     *   lines: list<array{account_code: ?string, account_name: ?string, debit: float, credit: float, description: ?string}>
     * }
     */
    public function build(JournalEntry $entry): array
    {
        $entry->loadMissing(['lines.account']);

        if ($entry->status !== 'posted') {
            throw new DomainException('Hanya jurnal posted yang dapat dicetak sebagai bukti.');
        }

        if (! $this->isInstallmentJournal($entry)) {
            throw new DomainException('Bukti ini hanya untuk jurnal angsuran.');
        }

        $kind = $this->installmentKind($entry); // principal|interest|penalty|mixed
        $principal = 0.0;
        $interest = 0.0;
        $penalty = 0.0;
        $totalDebit = 0.0;
        $lines = [];

        foreach ($entry->lines as $line) {
            $debit = (float) $line->debit;
            $credit = (float) $line->credit;
            $totalDebit = round($totalDebit + $debit, 2);
            $desc = strtolower((string) ($line->description ?? ''));
            $code = (string) ($line->account?->code ?? '');
            $type = (string) ($line->account?->account_type ?? '');

            if ($credit > 0) {
                if ($kind === 'principal') {
                    $principal = round($principal + $credit, 2);
                } elseif ($kind === 'interest') {
                    $interest = round($interest + $credit, 2);
                } elseif ($kind === 'penalty') {
                    $penalty = round($penalty + $credit, 2);
                } elseif (str_contains($desc, 'denda') || str_contains($code, '4.1.01.04') || str_contains($code, 'denda')) {
                    $penalty = round($penalty + $credit, 2);
                } elseif (
                    str_contains($desc, 'jasa')
                    || str_contains($desc, 'pendapatan')
                    || $type === 'revenue'
                    || str_starts_with($code, '4.')
                ) {
                    $interest = round($interest + $credit, 2);
                } else {
                    $principal = round($principal + $credit, 2);
                }
            }

            $lines[] = [
                'account_code' => $line->account?->code,
                'account_name' => $line->account?->name,
                'debit' => $debit,
                'credit' => $credit,
                'description' => $line->description,
            ];
        }

        $loanPayload = $this->resolveLoan($entry);
        $payer = $this->resolvePayer($entry, $loanPayload);

        $profile = OrganizationProfile::query()->first([
            'legal_name', 'short_name', 'address', 'logo_path',
        ]);

        return [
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
            'entry' => [
                'row_id' => (int) $entry->row_id,
                'id' => (int) $entry->id,
                'journal_number' => $entry->journal_number,
                'transaction_date' => $entry->transaction_date?->toDateString(),
                'description' => $entry->description,
                'posted_at' => $entry->posted_at?->toDateTimeString(),
                'source_type' => (string) ($entry->source_type ?? ''),
            ],
            'loan' => $loanPayload,
            'payer' => $payer,
            'attendant' => $this->resolveAttendant($entry->created_by_user_id !== null ? (int) $entry->created_by_user_id : null),
            'amounts' => [
                'principal' => $principal,
                'interest' => $interest,
                'penalty' => $penalty,
                'total' => $totalDebit > 0 ? $totalDebit : round($principal + $interest + $penalty, 2),
            ],
            'lines' => $lines,
        ];
    }

    public function isInstallmentJournal(JournalEntry $entry): bool
    {
        $source = (string) ($entry->source_type ?? '');
        if ($source === 'loan_installment') {
            return true;
        }

        // Migrated legacy angsuran journals
        $desc = (string) ($entry->description ?? '');
        if ($source === 'legacy_transaksi' && preg_match('/\bAngs\.?\b/iu', $desc) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Varian dokumen bukti angsuran (porting legacy
     * `resources/views/transaksi/jurnal_angsuran/dokumen/`).
     *
     * @var array<string, string>
     */
    public const VARIANTS = [
        'struk' => 'Bukti Penerimaan Angsuran',
        'thermal' => 'Struk Thermal 80mm',
        'matrix' => 'Bukti Angsuran (Matrix)',
        'lpp' => 'Laporan Perkembangan Pinjaman',
    ];

    /**
     * @return list<string>
     */
    public function variants(): array
    {
        return array_keys(self::VARIANTS);
    }

    public function supportsVariant(string $variant): bool
    {
        return array_key_exists($variant, self::VARIANTS);
    }

    /**
     * Payload Blade untuk varian struk thermal (80mm / 58mm).
     *
     * @return array<string, mixed>
     */
    public function thermalData(JournalEntry $entry, string $paper = '80'): array
    {
        $data = $this->build($entry);
        $data['paper'] = $paper === '58' ? '58' : '80';
        $data['loan'] = $this->enrichLoan($data['loan'], (int) $this->loanQueryRowId($entry));
        $data['amounts']['in_words'] = strtoupper(IndonesianNumber::spelledOut($data['amounts']['total']));
        $data['title'] = 'Kuitansi';

        return $data;
    }

    /**
     * Payload Blade untuk varian struk matrix (bukti angsuran multi-info).
     *
     * @return array<string, mixed>
     */
    public function matrixData(JournalEntry $entry): array
    {
        $data = $this->build($entry);
        $loanRowId = $this->loanQueryRowId($entry);
        $loan = $this->enrichLoan($data['loan'], $loanRowId);

        $paidPrincipal = (float) ($loan['paid_principal'] ?? 0.0);
        $principalAmount = (float) ($loan['principal_amount'] ?? 0.0);
        $termMonths = max(1, (int) ($loan['term_months'] ?? 0));
        $serviceRate = (float) ($loan['service_rate_total'] ?? 0.0);

        $saldoPokok = max(0.0, round($principalAmount - $paidPrincipal, 2));
        $installmentPrincipal = floor($principalAmount / $termMonths);
        $installmentInterest = $serviceRate > 0 ? floor($principalAmount * ($serviceRate / 100) / $termMonths) : 0;
        $nextPrincipal = min((float) $installmentPrincipal, $saldoPokok);
        $nextInterest = $serviceRate > 0 ? min((float) $installmentInterest, (float) ($loan['remaining_interest'] ?? 0.0)) : 0;

        $data['loan'] = $loan;
        $data['angsuran_ke'] = (int) ($loan['installment_number'] ?? 0) + 1;
        $data['jum_angsuran'] = $termMonths;
        $data['tunggakan_pokok'] = 0.0;
        $data['tunggakan_jasa'] = 0.0;
        $data['pokok_bulan_depan'] = $nextPrincipal;
        $data['jasa_bulan_depan'] = $nextInterest;
        $data['saldo_pokok'] = $saldoPokok;
        $data['is_transfer'] = $this->isTransferReceipt($data['lines']);
        $data['amounts']['in_words'] = strtoupper(IndonesianNumber::spelledOut($data['amounts']['total']));
        $data['title'] = 'Struk Angsuran Kelompok '.($loan['group_name'] ?? '');

        return $data;
    }

    /**
     * Payload Blade Laporan Perkembangan Pinjaman (LPP) per kelompok.
     *
     * @return array<string, mixed>
     */
    public function lppData(JournalEntry $entry): array
    {
        $data = $this->build($entry);
        $loanRowId = $this->loanQueryRowId($entry);
        $loan = $this->enrichLoan($data['loan'], $loanRowId);

        $rows = [];
        $targetPokok = 0.0;
        $targetJasa = 0.0;
        $realPokok = 0.0;
        $realJasa = 0.0;
        $saldo = (float) ($loan['principal_amount'] ?? 0.0);
        $tunggakanPokok = 0.0;
        $tunggakanJasa = 0.0;

        if ($loanRowId > 0) {
            $installments = DB::connection('tenant')
                ->table('loan_installments')
                ->where('tenant_id', (int) $entry->tenant_id)
                ->where('loan_row_id', $loanRowId)
                ->orderBy('installment_number')
                ->orderBy('due_date')
                ->get();

            foreach ($installments as $inst) {
                $pDue = (float) $inst->principal_due;
                $iDue = (float) $inst->interest_due;
                $pPaid = (float) $inst->principal_paid;
                $iPaid = (float) $inst->interest_paid;
                $saldo = max(0.0, round($saldo - $pPaid, 2));
                $targetPokok = round($targetPokok + $pDue, 2);
                $targetJasa = round($targetJasa + $iDue, 2);
                $realPokok = round($realPokok + $pPaid, 2);
                $realJasa = round($realJasa + $iPaid, 2);
                $tunggakanPokok = max(0.0, round($targetPokok - $realPokok, 2));
                $tunggakanJasa = max(0.0, round($targetJasa - $realJasa, 2));

                $rows[] = [
                    'number' => (int) $inst->installment_number,
                    'due_date' => $inst->due_date !== null ? (string) $inst->due_date : null,
                    'due_date_label' => IndonesianDate::latin((string) ($inst->due_date ?? '')),
                    'target_pokok' => $pDue,
                    'target_jasa' => $iDue,
                    'real_pokok' => $pPaid,
                    'real_jasa' => $iPaid,
                    'saldo_pokok' => $saldo,
                    'tunggakan_pokok' => max(0.0, round($pDue - $pPaid, 2)),
                    'tunggakan_jasa' => max(0.0, round($iDue - $iPaid, 2)),
                ];
            }
        }

        $data['loan'] = $loan;
        $data['lpp'] = [
            'rows' => $rows,
            'target_pokok' => $targetPokok,
            'target_jasa' => $targetJasa,
            'real_pokok' => $realPokok,
            'real_jasa' => $realJasa,
            'saldo_pokok' => $saldo,
            'tunggakan_pokok' => $tunggakanPokok,
            'tunggakan_jasa' => $tunggakanJasa,
        ];
        $data['title'] = 'LAPORAN PERKEMBANGAN PINJAMAN PER KELOMPOK';

        return $data;
    }

    /**
     * PDF varian struk thermal: lebar 80mm (atau 58mm) dan tinggi mengikuti isi.
     */
    public function streamThermal(JournalEntry $entry, string $paper = '80'): Response|StreamedResponse
    {
        $data = $this->thermalData($entry, $paper);
        $html = view('reports.pdf.installment_receipt_thermal', $data)->render();

        // Legacy TransaksiController::strukThermal: lebar 80mm = 226.772pt, 58mm = 164.409pt.
        $width = $data['paper'] === '58' ? 164.409 : 226.772;
        $height = (float) ($this->lastChromeHeight() ?? 0);
        if ($height <= 0) {
            $height = 566.929;
        }

        $pdf = Pdf::loadHTML($html)
            ->setPaper([0, 0, $width, $height + 80])
            ->setCallbacks([
                'height' => [
                    'event' => 'end_frame',
                    'f' => function ($frame): void {
                        if (strtolower($frame->get_node()->nodeName) === 'body') {
                            $this->lastChromeHeight = $frame->get_padding_box()['h'];
                        }
                    },
                ],
            ]);
        $pdf->render();
        $binary = (string) $pdf->output();

        $filename = 'struk-angsuran-'.$entry->id.'.pdf';

        if (request()->boolean('download') || request()->query('download') === '1') {
            return response($binary, 200, ['Content-Type' => 'application/pdf'])
                ->setContentDisposition('attachment', $filename);
        }

        return response($binary, 200, ['Content-Type' => 'application/pdf']);
    }

    /**
     * @return 'principal'|'interest'|'penalty'|'mixed'
     */
    private function installmentKind(JournalEntry $entry): string
    {
        $desc = (string) ($entry->description ?? '');
        // Legacy: "Angs. (P) …" / "Angs. (J) …"
        if (preg_match('/Angs\.?\s*\(\s*P\s*\)/iu', $desc) === 1) {
            return 'principal';
        }
        if (preg_match('/Angs\.?\s*\(\s*J\s*\)/iu', $desc) === 1) {
            return 'interest';
        }
        if (preg_match('/Angs\.?\s*\(\s*D\s*\)/iu', $desc) === 1 || preg_match('/\bdenda\b/iu', $desc) === 1) {
            return 'penalty';
        }

        return 'mixed';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveLoan(JournalEntry $entry): ?array
    {
        $loan = null;

        // Next path: source_row_id = loans.row_id
        $sourceRowId = (int) ($entry->source_row_id ?? 0);
        if ((string) $entry->source_type === 'loan_installment' && $sourceRowId > 0) {
            $loan = Loan::query()
                ->with(['product:row_id,code,name', 'borrower.group:row_id,name,address'])
                ->where('row_id', $sourceRowId)
                ->first();
        }

        // Legacy path: legacy_loan_id = loans.id (group_loan)
        $legacyLoanId = (int) ($entry->legacy_loan_id ?? 0);
        if ($loan === null && $legacyLoanId > 0) {
            $loan = Loan::query()
                ->with(['product:row_id,code,name', 'borrower.group:row_id,name,address'])
                ->where('id', $legacyLoanId)
                ->where(function ($q): void {
                    $q->where('legacy_source', 'group_loan')
                        ->orWhereNull('legacy_source')
                        ->orWhere('legacy_source', '');
                })
                ->first();
        }

        // Parse "(8163)" from description as last resort
        if ($loan === null) {
            $desc = (string) ($entry->description ?? '');
            if (preg_match('/\((\d{3,})\)/', $desc, $m) === 1) {
                $loan = Loan::query()
                    ->with(['product:row_id,code,name', 'borrower.group:row_id,name,address'])
                    ->where('id', (int) $m[1])
                    ->first();
            }
        }

        if ($loan === null) {
            return null;
        }

        return [
            'row_id' => (int) $loan->row_id,
            'id' => (int) $loan->id,
            'loan_number' => $loan->loan_number,
            'product_code' => $loan->product?->code,
            'product_name' => $loan->product?->name,
            'group_name' => $loan->borrower?->group?->name,
            'group_address' => $loan->borrower?->group?->address,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $loanPayload
     * @return array{name: string}|null
     */
    private function resolvePayer(JournalEntry $entry, ?array $loanPayload): ?array
    {
        $tenantId = (int) $entry->tenant_id;
        $memberRowId = DB::connection('tenant')
            ->table('loan_installment_tracking')
            ->where('tenant_id', $tenantId)
            ->where('journal_entry_row_id', $entry->row_id)
            ->value('member_row_id');

        if ($memberRowId) {
            $name = DB::connection('tenant')
                ->table('members as m')
                ->join('people as p', function ($j) use ($tenantId): void {
                    $j->on('p.row_id', '=', 'm.person_row_id')
                        ->where('p.tenant_id', '=', $tenantId);
                })
                ->where('m.tenant_id', $tenantId)
                ->where('m.row_id', (int) $memberRowId)
                ->value('p.full_name');
            if (is_string($name) && $name !== '') {
                return ['name' => $name];
            }
        }

        $desc = (string) ($entry->description ?? '');
        if (preg_match('/a\/n\s+(.+?)(?:\.|$)/iu', $desc, $m) === 1) {
            return ['name' => trim($m[1])];
        }

        // Legacy "Angs. (P) NAME (id) [desa]" — name between marker and (id)
        if (preg_match('/Angs\.?\s*\([^)]+\)\s+(.+?)\s*\(\d+\)/iu', $desc, $m) === 1) {
            $name = trim($m[1]);
            if ($name !== '') {
                return ['name' => $name];
            }
        }

        if ($loanPayload !== null && ! empty($loanPayload['group_name'])) {
            return ['name' => (string) $loanPayload['group_name']];
        }

        return null;
    }

    /**
     * @return array{name: string}|null
     */
    private function resolveAttendant(?int $userId): ?array
    {
        if ($userId === null || $userId <= 0) {
            return null;
        }

        $name = DB::connection('platform')
            ->table('users')
            ->where('row_id', $userId)
            ->value('name');

        if (! is_string($name) || trim($name) === '') {
            return null;
        }

        return ['name' => trim($name)];
    }

    private ?float $lastChromeHeight = null;

    private function lastChromeHeight(): ?float
    {
        return $this->lastChromeHeight;
    }

    private function loanQueryRowId(JournalEntry $entry): int
    {
        $sourceRowId = (int) ($entry->source_row_id ?? 0);
        if ((string) $entry->source_type === 'loan_installment' && $sourceRowId > 0) {
            return $sourceRowId;
        }

        $loan = null;
        $payload = $this->resolveLoan($entry);
        if ($payload !== null) {
            $loan = Loan::query()->where('row_id', (int) $payload['row_id'])->first();
        }

        return (int) ($loan?->row_id ?? 0);
    }

    /**
     * Lengkapi data pinjaman untuk varian struk/LPP.
     *
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function enrichLoan(?array $payload, int $loanRowId): ?array
    {
        if ($payload === null || $loanRowId <= 0) {
            return $payload;
        }

        $loan = Loan::query()
            ->with(['borrower.group.village.parent', 'product:row_id,code,name'])
            ->where('row_id', $loanRowId)
            ->first();
        if ($loan === null) {
            return $payload;
        }

        $group = $loan->borrower?->group;
        $village = $group?->village;
        $district = $village?->parent;
        $tenantId = (int) $loan->tenant_id;

        $installments = DB::connection('tenant')
            ->table('loan_installments')
            ->where('tenant_id', $tenantId)
            ->where('loan_row_id', $loanRowId);

        $paidPrincipal = (float) (clone $installments)->sum('principal_paid');
        $paidInterest = (float) (clone $installments)->sum('interest_paid');
        $paidCount = (clone $installments)->where('principal_paid', '>', 0)->count();

        $payload['row_id'] = (int) $loan->row_id;
        $payload['id'] = (int) $loan->id;
        $payload['loan_number'] = $loan->loan_number;
        $payload['product_name'] = $loan->product?->name;
        $payload['principal_amount'] = (float) $loan->principal_amount;
        $payload['term_months'] = (int) $loan->term_months;
        $payload['service_rate_total'] = (float) ($loan->service_rate_total ?? $loan->interest_rate ?? 0);
        $payload['installment_method'] = (string) ($loan->installment_method ?? '');
        $payload['disbursed_at'] = $loan->disbursed_at?->toDateString();
        $payload['disbursed_at_label'] = IndonesianDate::latin((string) $loan->disbursed_at?->toDateString());
        $payload['group_name'] = $group?->name ?? $payload['group_name'] ?? null;
        $payload['group_code'] = $group?->code;
        $payload['group_address'] = $group?->address ?? $payload['group_address'] ?? null;
        $payload['village_name'] = $village?->name;
        $payload['district_name'] = $district?->name;
        $payload['paid_principal'] = $paidPrincipal;
        $payload['paid_interest'] = $paidInterest;
        $payload['installment_number'] = $paidCount;
        $payload['remaining_principal'] = max(0.0, round((float) $loan->principal_amount - $paidPrincipal, 2));
        $payload['remaining_interest'] = max(0.0, round(((float) $loan->principal_amount * ((float) ($loan->service_rate_total ?? 0) / 100)) - $paidInterest, 2));

        return $payload;
    }

    /**
     * Legacy: struk matrix menampilkan "BUKTI TRANSFER" bila sisi debit bukan kas.
     *
     * @param  list<array{account_code: ?string, account_name: ?string, debit: float, credit: float, description: ?string}>  $lines
     */
    private function isTransferReceipt(array $lines): bool
    {
        foreach ($lines as $line) {
            if ($line['debit'] > 0) {
                $code = (string) ($line['account_code'] ?? '');

                return ! (str_starts_with($code, '1.1.01.01') || str_starts_with($code, '1.1.01.02'));
            }
        }

        return false;
    }
}
