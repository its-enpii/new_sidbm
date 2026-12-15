<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounting;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\InstallmentReceiptService;
use App\Domain\Accounting\Services\JournalEntryOptionResolver;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Assets\Services\AssetService;
use App\Domain\Lending\Models\Loan;
use App\Domain\Lending\Services\LoanService;
use App\Domain\Lending\Services\LoanTrackingService;
use App\Domain\Notifications\Services\WhatsappNotificationService;
use App\Http\Requests\Accounting\JournalEntryRequest;
use App\Http\Requests\Accounting\LoanInstallmentJournalRequest;
use App\Support\ReportPdf;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class JournalEntryController
{
    public function __construct(
        private readonly JournalEntryOptionResolver $resolver,
    ) {}

    public function create(Request $request, TenantContext $context): Response
    {
        $history = $this->resolveHistory($request, $context);
        $types = $this->resolver->getTransactionTypes();
        $allowed = array_column($types, 'value');
        $preset = (string) $request->query('type', '');
        if ($preset !== '' && ! in_array($preset, $allowed, true)) {
            $preset = '';
        }

        return Inertia::render('Accounting/JournalEntries/Create', [
            'transactionTypes' => $types,
            'labels' => $this->resolver->getLabels(),
            'options' => $this->resolver->getOptionsForAllTypes(),
            'accountOptions' => $this->resolver->getAllAccountOptions(),
            'today' => now()->toDateString(),
            'history' => $history,
            'presetType' => $preset !== '' ? $preset : null,
        ]);
    }

    public function store(JournalEntryRequest $request, JournalPostingService $poster): RedirectResponse
    {
        $data = $request->validated();
        $userId = (int) $request->user()->row_id;
        $isInventory = JournalEntryOptionResolver::isAssetPurchase($data['transaction_type'] ?? null);

        if ($isInventory) {
            $qty = (int) ($data['asset_quantity'] ?? 0);
            $unit = (float) ($data['asset_unit_cost'] ?? 0);
            $data['amount'] = round($qty * $unit, 2);
            $name = trim((string) ($data['asset_name'] ?? ''));
            $data['description'] = trim((string) ($data['description'] ?? '')) !== ''
                ? (string) $data['description']
                : sprintf('Pembelian inventaris: %s (%d unit)', $name, $qty);
        }

        try {
            // SATU transaksi atomik: draft jurnal + 2 baris + aset + posting.
            // Kalau posting gagal SEMUA dibatalkan — tidak ada draft/jurnal yatim.
            $posted = DB::connection('tenant')->transaction(function () use ($data, $userId, $isInventory, $poster): JournalEntry {
                $entry = JournalEntry::query()->create([
                    'journal_number' => null,
                    'transaction_date' => $data['transaction_date'],
                    'sequence_number' => 0,
                    'source_type' => $isInventory ? 'asset_purchase' : 'manual',
                    'transaction_type' => $data['transaction_type'],
                    'source_row_id' => null,
                    'description' => $data['description'],
                    'legacy_relation' => $data['reference'] ?? null,
                    'status' => 'draft',
                    'created_by_user_id' => $userId,
                ]);

                $entry->lines()->create([
                    'line_number' => 1,
                    'account_row_id' => (int) $data['disimpan_ke_row_id'],
                    'organization_unit_row_id' => null,
                    'description' => $data['description'],
                    'debit' => (float) $data['amount'],
                    'credit' => 0,
                ]);

                $entry->lines()->create([
                    'line_number' => 2,
                    'account_row_id' => (int) $data['sumber_dana_row_id'],
                    'organization_unit_row_id' => null,
                    'description' => $data['description'],
                    'debit' => 0,
                    'credit' => (float) $data['amount'],
                ]);

                if ($isInventory) {
                    // Register inventaris ikut jurnal (sama alur legacy) — daftar di /assets.
                    $asset = app(AssetService::class)->create([
                        'name' => (string) $data['asset_name'],
                        'purchased_at' => $data['transaction_date'],
                        'quantity' => (int) $data['asset_quantity'],
                        'unit_cost' => (float) $data['asset_unit_cost'],
                        'useful_life_months' => (int) $data['asset_useful_life_months'],
                        'status' => 'good',
                        'category_code' => JournalEntryOptionResolver::ATB_PURCHASE_TYPES[$data['transaction_type']] ?? null,
                    ], $userId);

                    $entry->update(['source_row_id' => (int) $asset->row_id]);
                }
                $fresh = $entry->fresh(['lines']);

                return $poster->post($fresh, $userId);
            });
        } catch (DomainException $e) {
            // Kegagalan aturan akuntansi (periode tutup, tidak balance, dsb):
            // pengguna WAJIB melihat alasannya — dilarang gagal senyap.
            return back()->withInput()->with('error', 'Jurnal gagal dicatat: '.$e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'Jurnal gagal dicatat karena kesalahan tak terduga. Silakan coba lagi atau hubungi administrator.');
        }

        // SAFETY RAIL: input sudah lolos validasi, jurnal+baris wajib tertulis.
        if ($posted->lines()->count() < 2) {
            return back()->withInput()->with(
                'error',
                'Jurnal gagal dicatat: tidak ada baris jurnal yang tersimpan. Silakan periksa akun sumber dana & akun simpan lalu coba lagi.',
            );
        }

        session()->flash('success', [
            'message' => 'Jurnal umum berhasil dicatat.',
            'entry' => [
                'id' => $posted->id,
                'public_id' => $posted->public_id,
                'journal_number' => $posted->journal_number,
                'transaction_date' => $posted->transaction_date?->toDateString(),
                'transaction_type' => $posted->transaction_type,
                'description' => $posted->description,
            ],
            'lines' => $posted->lines->map(fn ($l) => [
                'account_code' => $l->account?->code,
                'account_name' => $l->account?->name,
                'debit' => (float) $l->debit,
                'credit' => (float) $l->credit,
            ])->all(),
        ]);

        return redirect()->route('accounting.journal-entries.create');
    }

    public function installment(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->id();

        $loans = DB::connection('tenant')
            ->table('loans as l')
            ->join('loan_products as p', function ($join) use ($tenantId): void {
                $join->on('p.row_id', '=', 'l.loan_product_row_id')
                    ->where('p.tenant_id', '=', $tenantId);
            })
            ->leftJoin('loan_borrowers as lb', function ($join) use ($tenantId): void {
                $join->on('lb.loan_row_id', '=', 'l.row_id')
                    ->where('lb.tenant_id', '=', $tenantId);
            })
            ->leftJoin('groups as g', function ($join) use ($tenantId): void {
                $join->on('g.row_id', '=', 'lb.group_row_id')
                    ->where('g.tenant_id', '=', $tenantId);
            })
            ->leftJoin('organization_units as v', function ($join) use ($tenantId): void {
                $join->on('v.row_id', '=', 'g.organization_unit_row_id')
                    ->where('v.tenant_id', '=', $tenantId);
            })
            ->where('l.tenant_id', $tenantId)
            ->whereIn('l.status', ['active', 'disbursed'])
            ->orderByDesc('l.disbursed_at')
            ->get(['l.row_id', 'l.id', 'l.loan_number', 'l.principal_amount', 'l.disbursed_at', 'p.code as product_code', 'lb.group_row_id', 'g.name as group_name', 'v.name as desa_name']);

        $loanRowIds = $loans->pluck('row_id')->all();

        $totalsPaid = $loanRowIds === []
            ? []
            : DB::connection('tenant')
                ->table('loan_installments')
                ->where('tenant_id', $tenantId)
                ->whereIn('loan_row_id', $loanRowIds)
                ->where('component', 'principal')
                ->groupBy('loan_row_id')
                ->selectRaw('loan_row_id, CAST(COALESCE(SUM(principal_paid), 0) AS CHAR) AS total_paid')
                ->pluck('total_paid', 'loan_row_id')
                ->all();

        // Ketua kelompok: pola disalin dari LoanScheduleVsActualService::ketuaOfficerSub()
        // — satu petugas ketua per kelompok (MIN row_id = yang paling awal diangkat).
        $groupRowIds = $loans->pluck('group_row_id')->filter()->unique()->values()->all();
        $ketuaByGroup = [];
        if ($groupRowIds !== []) {
            $ketuaMinRowIds = DB::connection('tenant')
                ->table('group_officers')
                ->where('tenant_id', $tenantId)
                ->whereIn('group_row_id', $groupRowIds)
                ->whereRaw("LOWER(position) IN ('ketua','chief','chair')")
                ->groupBy('group_row_id')
                ->selectRaw('group_row_id, MIN(row_id) as row_id');

            $ketuaByGroup = DB::connection('tenant')
                ->table('group_officers as go')
                ->joinSub($ketuaMinRowIds, 'picked', function ($j): void {
                    $j->on('picked.row_id', '=', 'go.row_id');
                })
                ->join('members as m', function ($j) use ($tenantId): void {
                    $j->on('m.row_id', '=', 'go.member_row_id')
                        ->where('m.tenant_id', '=', $tenantId);
                })
                ->join('people as p', function ($j) use ($tenantId): void {
                    $j->on('p.row_id', '=', 'm.person_row_id')
                        ->where('p.tenant_id', '=', $tenantId);
                })
                ->get(['go.group_row_id', 'go.member_row_id', 'p.full_name'])
                ->keyBy('group_row_id')
                ->all();
        }

        $loanOptions = $loans->map(function ($loan) use ($totalsPaid, $ketuaByGroup): array {
            $paid = (float) ($totalsPaid[$loan->row_id] ?? 0);
            $sisa = round((float) $loan->principal_amount - $paid, 2);
            $groupName = $loan->group_name ? (string) $loan->group_name : null;
            $ketuaRow = $ketuaByGroup[(int) $loan->group_row_id] ?? null;
            $ketua = (string) ($ketuaRow->full_name ?? '');
            $desa = $loan->desa_name ? (string) $loan->desa_name : null;

            return [
                'value' => (int) $loan->row_id,
                'label' => ($groupName ?? '-').' | '.($ketua !== '' ? $ketua : '-'),
                'meta' => sprintf('Loan #%d', (int) $loan->row_id),
                'product_code' => (string) $loan->product_code,
                'group_name' => $groupName,
                'ketua' => $ketua !== '' ? $ketua : null,
                'ketua_member_row_id' => $ketuaRow !== null ? (int) $ketuaRow->member_row_id : null,
                'desa' => $desa,
                'sisa_pokok' => $sisa,
                'loan_number' => $loan->loan_number,
            ];
        })->values()->all();

        $installmentRows = $loanRowIds === []
            ? collect()
            : DB::connection('tenant')
                ->table('loan_installments')
                ->where('tenant_id', $tenantId)
                ->whereIn('loan_row_id', $loanRowIds)
                ->orderBy('due_date')
                ->orderBy('installment_number')
                ->get([
                    'row_id', 'loan_row_id', 'installment_number', 'due_date',
                    'principal_due', 'interest_due', 'principal_paid', 'interest_paid',
                ]);

        $grouped = [];
        foreach ($installmentRows as $row) {
            $key = $row->loan_row_id.':'.$row->installment_number;
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'loan_row_id' => (int) $row->loan_row_id,
                    'installment_number' => (int) $row->installment_number,
                    'due_date' => (string) $row->due_date,
                    'principal_due' => 0.0,
                    'interest_due' => 0.0,
                    'principal_paid' => 0.0,
                    'interest_paid' => 0.0,
                    'principal_row_ids' => [],
                    'interest_row_ids' => [],
                ];
            }
            $principalDue = (float) $row->principal_due;
            $interestDue = (float) $row->interest_due;
            if ($principalDue > 0 || (float) $row->principal_paid > 0) {
                $grouped[$key]['principal_due'] += $principalDue;
                $grouped[$key]['principal_paid'] += (float) $row->principal_paid;
                $grouped[$key]['principal_row_ids'][] = (int) $row->row_id;
            }
            if ($interestDue > 0 || (float) $row->interest_paid > 0) {
                $grouped[$key]['interest_due'] += $interestDue;
                $grouped[$key]['interest_paid'] += (float) $row->interest_paid;
                $grouped[$key]['interest_row_ids'][] = (int) $row->row_id;
            }
        }

        $installmentOptions = [];
        foreach ($grouped as $g) {
            $principalSisa = round($g['principal_due'] - $g['principal_paid'], 2);
            $interestSisa = round($g['interest_due'] - $g['interest_paid'], 2);
            $installmentOptions[] = [
                'loan_row_id' => $g['loan_row_id'],
                'value' => $g['installment_number'],
                'installment_number' => $g['installment_number'],
                'due_date' => $g['due_date'],
                'principal_due' => $g['principal_due'],
                'interest_due' => $g['interest_due'],
                'principal_paid' => $g['principal_paid'],
                'interest_paid' => $g['interest_paid'],
                'principal_sisa' => $principalSisa,
                'interest_sisa' => $interestSisa,
            ];
        }

        $cashAccounts = $this->resolver->getOptionsFor('angsuran')['sumber_dana'];

        $peminjamOptions = $this->buildPeminjamOptions($loanRowIds, $tenantId);

        return Inertia::render('Accounting/JournalEntries/Installment', [
            'loanOptions' => $loanOptions,
            'installmentOptions' => $installmentOptions,
            'cashAccounts' => $cashAccounts,
            'peminjamOptions' => $peminjamOptions,
            'today' => now()->toDateString(),
        ]);
    }

    /**
     * @param  array<int, int>  $loanRowIds
     * @return array<int, array{loan_row_id:int, value:int, label:string, meta:string}>
     */
    private function buildPeminjamOptions(array $loanRowIds, int $tenantId): array
    {
        if ($loanRowIds === []) {
            return [];
        }

        $memberIds = DB::connection('tenant')
            ->table('loan_borrowers as b')
            ->where('b.tenant_id', $tenantId)
            ->whereIn('b.loan_row_id', $loanRowIds)
            ->whereNotNull('b.member_row_id')
            ->pluck('b.member_row_id')
            ->all();

        $beneficiaryMemberIds = DB::connection('tenant')
            ->table('loan_beneficiaries as lb')
            ->where('lb.tenant_id', $tenantId)
            ->whereIn('lb.loan_row_id', $loanRowIds)
            ->pluck('lb.member_row_id')
            ->all();

        $loanGroupRows = DB::connection('tenant')
            ->table('loan_borrowers as b')
            ->where('b.tenant_id', $tenantId)
            ->whereIn('b.loan_row_id', $loanRowIds)
            ->whereNotNull('b.group_row_id')
            ->get(['b.loan_row_id', 'b.group_row_id']);

        $groupRowIds = $loanGroupRows->pluck('group_row_id')->unique()->values()->all();

        $ketuaByGroup = [];
        if ($groupRowIds !== []) {
            $ketuaMinRowIds = DB::connection('tenant')
                ->table('group_officers')
                ->where('tenant_id', $tenantId)
                ->whereIn('group_row_id', $groupRowIds)
                ->whereRaw("LOWER(position) IN ('ketua','chief','chair')")
                ->groupBy('group_row_id')
                ->selectRaw('group_row_id, MIN(row_id) as row_id');

            $ketuaByGroup = DB::connection('tenant')
                ->table('group_officers as go')
                ->joinSub($ketuaMinRowIds, 'picked', function ($j): void {
                    $j->on('picked.row_id', '=', 'go.row_id');
                })
                ->where('go.tenant_id', $tenantId)
                ->get(['go.group_row_id', 'go.member_row_id'])
                ->keyBy('group_row_id')
                ->all();
        }

        $ketuaRows = [];
        $ketuaMemberIds = [];
        foreach ($loanGroupRows as $loanGroupRow) {
            $ketua = $ketuaByGroup[(int) $loanGroupRow->group_row_id] ?? null;
            if ($ketua === null || $ketua->member_row_id === null) {
                continue;
            }
            $ketuaMemberIds[] = (int) $ketua->member_row_id;
            $ketuaRows[] = (object) [
                'loan_row_id' => (int) $loanGroupRow->loan_row_id,
                'member_row_id' => (int) $ketua->member_row_id,
            ];
        }

        $memberIdSet = array_unique(array_merge($memberIds, $beneficiaryMemberIds, $ketuaMemberIds));

        if ($memberIdSet === []) {
            return [];
        }

        $members = DB::connection('tenant')
            ->table('members as m')
            ->join('people as p', function ($join) use ($tenantId): void {
                $join->on('p.row_id', '=', 'm.person_row_id')
                    ->where('p.tenant_id', '=', $tenantId);
            })
            ->where('m.tenant_id', $tenantId)
            ->whereIn('m.row_id', $memberIdSet)
            ->where('m.status', 'active')
            ->whereNull('m.deleted_at')
            ->get(['m.row_id', 'p.full_name', 'p.national_identity_number']);

        $memberById = $members->keyBy('row_id');

        $borrowerRows = DB::connection('tenant')
            ->table('loan_borrowers as b')
            ->where('b.tenant_id', $tenantId)
            ->whereIn('b.loan_row_id', $loanRowIds)
            ->whereNotNull('b.member_row_id')
            ->get(['b.loan_row_id', 'b.member_row_id']);

        $beneficiaryRows = DB::connection('tenant')
            ->table('loan_beneficiaries as lb')
            ->where('lb.tenant_id', $tenantId)
            ->whereIn('lb.loan_row_id', $loanRowIds)
            ->get(['lb.loan_row_id', 'lb.member_row_id']);

        $seen = [];
        $options = [];

        foreach (array_merge($borrowerRows->all(), $beneficiaryRows->all(), $ketuaRows) as $row) {
            $loanRowId = (int) $row->loan_row_id;
            $memberRowId = (int) $row->member_row_id;
            $member = $memberById->get($memberRowId);
            if ($member === null) {
                continue;
            }
            $key = $loanRowId.':'.$memberRowId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $options[] = [
                'loan_row_id' => $loanRowId,
                'value' => $memberRowId,
                'label' => (string) $member->full_name,
                'meta' => $member->national_identity_number ? 'NIK: '.$member->national_identity_number : '',
                'nik' => (string) ($member->national_identity_number ?? ''),
            ];
        }

        return $options;
    }

    public function storeInstallment(
        LoanInstallmentJournalRequest $request,
        LoanService $loanService,
        WhatsappNotificationService $notices,
    ): RedirectResponse {
        $data = $request->validated();
        $userId = (int) $request->user()->row_id;
        $posted = $loanService->recordInstallmentPayment($data, $userId);

        $waMessage = null;
        try {
            $loan = Loan::query()
                ->with(['borrower.group', 'product'])
                ->where('row_id', (int) $data['loan_id'])
                ->first();
            if ($loan !== null) {
                $notify = $notices->notifyInstallmentPayment(
                    loan: $loan,
                    payerMemberRowId: (int) $data['reference'],
                    principal: (float) $data['principal_amount'],
                    interest: (float) $data['interest_amount'],
                    penalty: (float) ($data['penalty_amount'] ?? 0),
                    transactionDate: (string) $data['transaction_date'],
                    installmentNumber: isset($data['installment_number']) ? (int) $data['installment_number'] : null,
                );
                if (is_array($notify)) {
                    $waMessage = $notify['sent']
                        ? ' WhatsApp terkirim ke '.$notify['phone'].'.'
                        : ' WhatsApp: '.$notify['message'];
                }
            }
        } catch (Throwable) {
            $waMessage = ' WhatsApp gagal dikirim.';
        }

        session()->flash('success', [
            'message' => 'Jurnal angsuran berhasil dicatat.'.($waMessage ?? ''),
            'entry' => [
                'row_id' => $posted->row_id,
                'id' => $posted->id,
                'journal_number' => $posted->journal_number,
                'transaction_date' => $posted->transaction_date?->toDateString(),
                'transaction_type' => $posted->transaction_type,
                'description' => $posted->description,
            ],
            'lines' => $posted->lines->map(fn ($l) => [
                'account_code' => $l->account?->code,
                'account_name' => $l->account?->name,
                'debit' => (float) $l->debit,
                'credit' => (float) $l->credit,
            ])->all(),
            'receipt_url' => route('accounting.journal-entries.installment.receipt', ['entry' => $posted->row_id]),
        ]);

        return redirect()->route('accounting.journal-entries.installment');
    }

    public function installmentReceipt(
        JournalEntry $entry,
        InstallmentReceiptService $receipts,
        ReportPdf $pdf,
    ): HttpResponse|StreamedResponse {
        try {
            $data = $receipts->build($entry);
        } catch (DomainException $e) {
            abort(422, $e->getMessage());
        }

        $filename = 'bukti-angsuran-'.$entry->id.'.pdf';

        return $pdf->stream('reports.pdf.installment_receipt', $data, $filename);
    }

    /**
     * Varian dokumen bukti angsuran legacy (struk thermal / matrix / LPP).
     *
     * GET /accounting/journal-entries/{entry}/installment-receipt/{variant}
     */
    public function installmentReceiptVariant(
        Request $request,
        JournalEntry $entry,
        string $variant,
        InstallmentReceiptService $receipts,
        ReportPdf $pdf,
    ): HttpResponse|StreamedResponse {
        $variant = strtolower($variant);
        if (! $receipts->supportsVariant($variant) || $variant === 'struk') {
            abort(422, 'Varian bukti angsuran tidak dikenal: '.$variant);
        }

        try {
            if ($variant === 'thermal') {
                $paper = (string) $request->query('kertas', '80');

                return $receipts->streamThermal($entry, $paper);
            }

            $data = $variant === 'matrix' ? $receipts->matrixData($entry) : $receipts->lppData($entry);
        } catch (DomainException $e) {
            abort(422, $e->getMessage());
        }

        $view = $variant === 'matrix'
            ? 'reports.pdf.installment_receipt_matrix'
            : 'reports.pdf.installment_receipt_lpp';
        $orientation = $variant === 'matrix' ? 'landscape' : 'portrait';

        return $pdf->stream($view, $data, 'bukti-angsuran-'.$variant.'-'.$entry->id.'.pdf', $orientation);
    }

    /**
     * @return array{
     *     account: array{row_id:int,code:string,name:string,normal_balance:string,account_type:string}|null,
     *     period: string,
     *     date: string|null,
     *     month: string|null,
     *     year: string|null,
     *     range: array{start:string,end:string},
     *     rows: array<int, array<string, mixed>>
     * }|null
     */
    private function resolveHistory(Request $request, TenantContext $context): ?array
    {
        $accountRowId = $request->query('account_row_id');
        if (! is_string($accountRowId) || $accountRowId === '') {
            return null;
        }

        $validated = $request->validate([
            'account_row_id' => ['required', 'integer'],
            'period' => ['nullable', Rule::in(['daily', 'monthly', 'yearly'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'month' => ['nullable', 'date_format:Y-m'],
            'year' => ['nullable', 'date_format:Y'],
        ]);

        $period = $validated['period'] ?? 'monthly';
        $tenantId = $context->id();

        $account = Account::on('tenant')
            ->where('row_id', (int) $validated['account_row_id'])
            ->where('is_active', true)
            ->first(['row_id', 'code', 'name', 'normal_balance', 'account_type']);

        if ($account === null) {
            return null;
        }

        $today = CarbonImmutable::today();

        $range = match ($period) {
            'daily' => $this->dailyRange($validated['date'] ?? $today->toDateString()),
            'monthly' => $this->monthlyRange($validated['month'] ?? $today->format('Y-m')),
            'yearly' => $this->yearlyRange($validated['year'] ?? (string) $today->year),
        };

        $rows = DB::connection('tenant')
            ->table('journal_lines as l')
            ->join('journal_entries as e', function ($join): void {
                $join->on('e.tenant_id', '=', 'l.tenant_id')
                    ->on('e.row_id', '=', 'l.journal_entry_row_id');
            })
            ->where('l.tenant_id', $tenantId)
            ->where('l.account_row_id', $account->row_id)
            ->where('e.status', 'posted')
            ->whereBetween('e.transaction_date', [$range['start'], $range['end']])
            ->orderBy('e.transaction_date')
            ->orderBy('e.sequence_number')
            ->orderBy('l.line_number')
            ->get([
                'e.id as entry_id',
                'e.transaction_date',
                'e.sequence_number',
                'e.journal_number',
                'e.public_id as entry_public_id',
                'e.description as entry_description',
                'e.transaction_type',
                'l.debit',
                'l.credit',
                'l.description as line_description',
            ]);

        $normal = (string) $account->normal_balance;
        $running = 0.0;
        $rendered = [];
        $rowCounter = 0;
        foreach ($rows as $row) {
            $debit = (float) $row->debit;
            $credit = (float) $row->credit;
            $running += $normal === 'D' ? ($debit - $credit) : ($credit - $debit);
            $rowCounter++;
            $rendered[] = [
                'entry_id' => (int) $row->entry_id,
                'transaction_date' => (string) $row->transaction_date,
                'row_sequence' => $rowCounter,
                'sequence_number' => (int) $row->sequence_number,
                'journal_number' => $row->journal_number,
                'entry_public_id' => $row->entry_public_id,
                'transaction_type' => $row->transaction_type,
                'description' => $row->line_description ?: $row->entry_description,
                'debit' => $debit,
                'credit' => $credit,
                'running_balance' => $running,
            ];
        }

        return [
            'account' => [
                'row_id' => (int) $account->row_id,
                'code' => (string) $account->code,
                'name' => (string) $account->name,
                'normal_balance' => $normal,
                'account_type' => (string) $account->account_type,
            ],
            'period' => $period,
            'date' => $validated['date'] ?? null,
            'month' => $validated['month'] ?? null,
            'year' => $validated['year'] ?? null,
            'range' => $range,
            'rows' => $rendered,
        ];
    }

    /**
     * @return array{start:string,end:string}
     */
    private function dailyRange(string $date): array
    {
        $day = CarbonImmutable::createFromFormat('Y-m-d', $date) ?? CarbonImmutable::today();

        return [
            'start' => $day->toDateString(),
            'end' => $day->toDateString(),
        ];
    }

    /**
     * @return array{start:string,end:string}
     */
    private function monthlyRange(string $month): array
    {
        $start = CarbonImmutable::createFromFormat('Y-m', $month) ?? CarbonImmutable::now()->startOfMonth();

        return [
            'start' => $start->startOfMonth()->toDateString(),
            'end' => $start->endOfMonth()->toDateString(),
        ];
    }

    /**
     * @return array{start:string,end:string}
     */
    private function yearlyRange(string $year): array
    {
        $start = CarbonImmutable::createFromFormat('Y', $year) ?? CarbonImmutable::now()->startOfYear();

        return [
            'start' => $start->startOfYear()->toDateString(),
            'end' => $start->endOfYear()->toDateString(),
        ];
    }

    public function loanGroupDetail(Request $request, int $loanId, TenantContext $context, LoanTrackingService $tracking): JsonResponse
    {
        $tenantId = $context->id();
        $loan = Loan::query()->where('row_id', $loanId)->firstOrFail();

        $borrower = DB::connection('tenant')
            ->table('loan_borrowers as lb')
            ->leftJoin('groups as g', function ($join) use ($tenantId): void {
                $join->on('g.row_id', '=', 'lb.group_row_id')
                    ->where('g.tenant_id', '=', $tenantId);
            })
            ->where('lb.tenant_id', $tenantId)
            ->where('lb.loan_row_id', $loanId)
            ->select('g.row_id as group_row_id', 'g.code as group_code', 'g.name as group_name', 'g.address as group_address', 'g.phone as group_phone', 'g.established_at')
            ->first();

        $members = $tracking->getGroupMembers($loanId);

        return response()->json([
            'loan' => [
                'row_id' => (int) $loan->row_id,
                'id' => (int) $loan->id,
                'loan_number' => (string) $loan->loan_number,
                'principal_amount' => (float) $loan->principal_amount,
            ],
            'group' => $borrower === null ? null : [
                'row_id' => (int) $borrower->group_row_id,
                'code' => $borrower->group_code,
                'name' => $borrower->group_name,
                'address' => $borrower->group_address,
                'phone' => $borrower->group_phone,
                'established_at' => $borrower->established_at,
                'member_count' => count($members),
            ],
            'members' => $members,
        ]);
    }

    /**
     * Riwayat angsuran per pinjaman. Sumber utama = loan_payments (pembayaran riil);
     * journal_entries hanya dipakai sebagai tautan nomor jurnal bila journal_entry_row_id terisi.
     */
    public function loanInstallmentHistory(Request $request, int $loanId, TenantContext $context, LoanTrackingService $tracking): JsonResponse
    {
        $tenantId = $context->id();

        $payments = DB::connection('tenant')
            ->table('loan_payments as lp')
            ->leftJoin('journal_entries as e', function ($join) use ($tenantId): void {
                $join->on('e.row_id', '=', 'lp.journal_entry_row_id')
                    ->where('e.tenant_id', '=', $tenantId);
            })
            ->where('lp.tenant_id', $tenantId)
            ->where('lp.loan_row_id', $loanId)
            ->orderByDesc('lp.paid_at')
            ->orderByDesc('lp.row_id')
            ->get([
                'lp.row_id', 'lp.payment_number', 'lp.paid_at', 'lp.amount', 'lp.payment_method',
                'lp.reference_number', 'lp.journal_entry_row_id', 'e.id as journal_id',
                'e.journal_number', 'e.transaction_date', 'e.description',
            ]);

        // Nomor angsuran: ambil dari alokasi pembayaran → loan_installments bila tautan tersedia.
        $installmentByPayment = [];
        if ($payments->isNotEmpty()) {
            $allocationRows = DB::connection('tenant')
                ->table('loan_payment_allocations as a')
                ->join('loan_installments as i', function ($join) use ($tenantId): void {
                    $join->on('i.row_id', '=', 'a.installment_row_id')
                        ->where('i.tenant_id', '=', $tenantId);
                })
                ->where('a.tenant_id', $tenantId)
                ->whereIn('a.payment_row_id', $payments->pluck('row_id')->all())
                ->orderBy('i.installment_number')
                ->get(['a.payment_row_id', 'i.installment_number']);

            foreach ($allocationRows as $r) {
                $installmentByPayment[(int) $r->payment_row_id] ??= (int) $r->installment_number;
            }
        }

        // Catatan per anggota dari tracking (bila ada), dikelompokkan per jurnal.
        $trackingByJournal = [];
        $trackingRows = DB::connection('tenant')
            ->table('loan_installment_tracking as t')
            ->join('members as m', function ($join) use ($tenantId): void {
                $join->on('m.row_id', '=', 't.member_row_id')
                    ->where('m.tenant_id', '=', $tenantId);
            })
            ->join('people as p', function ($join) use ($tenantId): void {
                $join->on('p.row_id', '=', 'm.person_row_id')
                    ->where('p.tenant_id', '=', $tenantId);
            })
            ->where('t.tenant_id', $tenantId)
            ->where('t.loan_row_id', $loanId)
            ->orderBy('t.installment_number')
            ->orderBy('p.full_name')
            ->get(['t.journal_entry_row_id', 't.installment_number', 't.member_row_id', 'p.full_name', 't.principal_paid', 't.interest_paid', 't.penalty_paid']);

        foreach ($trackingRows as $r) {
            $trackingByJournal[(int) $r->journal_entry_row_id][] = [
                'installment_number' => (int) $r->installment_number,
                'member_row_id' => (int) $r->member_row_id,
                'full_name' => (string) $r->full_name,
                'principal_paid' => (float) $r->principal_paid,
                'interest_paid' => (float) $r->interest_paid,
                'penalty_paid' => (float) $r->penalty_paid,
            ];
        }

        // Fallback nama anggota: peminjam utama dari loan_borrowers, lalu pemanfaat pertama.
        $borrowerName = DB::connection('tenant')
            ->table('loan_borrowers as lb')
            ->join('members as m', function ($join) use ($tenantId): void {
                $join->on('m.row_id', '=', 'lb.member_row_id')
                    ->where('m.tenant_id', '=', $tenantId);
            })
            ->join('people as p', function ($join) use ($tenantId): void {
                $join->on('p.row_id', '=', 'm.person_row_id')
                    ->where('p.tenant_id', '=', $tenantId);
            })
            ->where('lb.tenant_id', $tenantId)
            ->where('lb.loan_row_id', $loanId)
            ->value('p.full_name');

        if ($borrowerName === null) {
            $borrowerName = DB::connection('tenant')
                ->table('loan_beneficiaries as lb')
                ->join('members as m', function ($join) use ($tenantId): void {
                    $join->on('m.row_id', '=', 'lb.member_row_id')
                        ->where('m.tenant_id', '=', $tenantId);
                })
                ->join('people as p', function ($join) use ($tenantId): void {
                    $join->on('p.row_id', '=', 'm.person_row_id')
                        ->where('p.tenant_id', '=', $tenantId);
                })
                ->where('lb.tenant_id', $tenantId)
                ->where('lb.loan_row_id', $loanId)
                ->orderByDesc('lb.allocated_amount')
                ->value('p.full_name');
        }

        $rows = $payments->map(function ($p) use ($installmentByPayment, $trackingByJournal, $borrowerName): array {
            $journalRowId = (int) ($p->journal_entry_row_id ?? 0);
            $tracking = $journalRowId > 0 ? ($trackingByJournal[$journalRowId] ?? []) : [];
            $installmentNumber = $installmentByPayment[(int) $p->row_id]
                ?? ($tracking[0]['installment_number'] ?? null);
            $members = $tracking !== []
                ? array_values(array_unique(array_column($tracking, 'full_name')))
                : ($borrowerName !== null ? [(string) $borrowerName] : []);

            return [
                'id' => (int) $p->row_id,
                'payment_row_id' => (int) $p->row_id,
                'payment_number' => $p->payment_number,
                'journal_entry_row_id' => $journalRowId > 0 ? $journalRowId : null,
                'journal_number' => $journalRowId > 0 ? $p->journal_number : null,
                'paid_at' => (string) $p->paid_at,
                'transaction_date' => $p->transaction_date !== null ? (string) $p->transaction_date : null,
                'amount' => (float) $p->amount,
                'payment_method' => $p->payment_method,
                'reference_number' => $p->reference_number,
                'installment_number' => $installmentNumber,
                'members' => $members,
                'member_names' => $members,
                'description' => $p->description ?? ('Pembayaran angsuran '.($p->payment_number ?? '')),
                'tracking' => $tracking,
                'tracking_count' => count($tracking),
            ];
        })->values()->all();

        return response()->json(['rows' => $rows]);
    }

    public function groupMemberOptions(Request $request, int $loanId, LoanTrackingService $tracking): JsonResponse
    {
        $members = $tracking->getGroupMembers($loanId);

        return response()->json([
            'members' => array_map(fn ($m) => [
                'value' => $m['row_id'],
                'label' => $m['full_name'],
                'meta' => $m['nik'] !== '' ? 'NIK: '.$m['nik'] : '',
                'nik' => $m['nik'],
                'status' => $m['status'],
                'allocated_amount' => $m['allocated_amount'] ?? 0.0,
            ], $members),
        ]);
    }
}
