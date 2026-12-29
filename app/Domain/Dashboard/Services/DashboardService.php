<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Lending\Models\Loan;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Domain\Notifications\Services\WhatsappNotificationService;
use App\Http\Controllers\Lending\LoanController;
use App\Services\TenantSettingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ringkasan operasional tenant — KPI live dari journal + lending.
 */
final class DashboardService
{
    private const CASH_PREFIX = '1.1.01';

    private const ACTIVE_LOAN_STATUSES = ['active', 'disbursed'];

    private const PIPELINE = [
        'draft' => 'Proposal',
        'verified' => 'Verifikasi',
        'waiting' => 'Waiting',
        'active' => 'Aktif',
        'unfeasible' => 'Tidak Layak',
    ];

    private const PIPELINE_MODAL_LIMIT = 25;

    private const DEFAULT_RECEIVABLE_CODES = [
        'spp' => '1.1.03.01',
        'uep' => '1.1.03.02',
        'pl' => '1.1.03.03',
    ];

    private const DEFAULT_REVENUE_CODES = [
        'spp' => '4.1.01.01',
        'uep' => '4.1.01.02',
        'pl' => '4.1.01.03',
    ];

    /**
     * Map pipeline tab key (Indeks di URL) ke daftar status yang harus dicakup.
     * Disengaja reuse dengan {@see LoanController::index()}.
     */
    private const PIPELINE_STATUS_MAP = [
        'proposal' => ['draft'],
        'verifikasi' => ['verified'],
        'waiting' => ['waiting', 'approved'],
        'aktif' => ['active', 'disbursed'],
        'tidak_layak' => ['unfeasible', 'tidak_layak'],
    ];

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantSettingService $settings,
    ) {}

    private function tenantId(): int
    {
        return $this->context->id();
    }

    /**
     * @return array{
     *     unit_name: ?string,
     *     as_of: string,
     *     cards: list<array{key:string,label:string,icon:string,value:float|int,format:string,hint:?string,tone:?string}>,
     *     legacy_cards: list<array{key:string,label:string,icon:string,value:int,format:string,unit:string,tone:?string,meta:list<array{label:string,value:?int,format:string,tone:?string}>}>,
     *     installment_today: array{date:string,breakdown:list<array<string,mixed>>,total:float,detail:array{columns:list<string>,rows:list<array<string,mixed>>}},
     *     tagihan_due_date: string,
     *     income_expense_trend: list<array{key:string,label:string,income:float,expense:float,profit:float}>,
     *     pipeline: list<array{status:string,label:string,count:int,amount:float}>,
     *     trend: list<array{key:string,label:string,disbursed:float,collected:float}>,
     *     recent_journals: list<array{row_id:int,journal_number:?string,transaction_date:string,description:?string,amount:float,source_type:?string}>,
     *     upcoming_due: list<array{row_id:int,due_date:string,loan_number:?string,borrower:string,amount:float,status:string,overdue:bool}>,
     *     overdue_summary: array{count:int,amount:float},
     *     counts: array{members:int,groups:int,active_loans:int}
     * }
     */
    public function build(?CarbonImmutable $tagihanDueDate = null): array
    {
        $today = CarbonImmutable::today();
        $tagihanDueDate ??= $today;
        $profile = OrganizationProfile::query()->first(['short_name', 'legal_name']);

        $cashBalance = $this->cashBalance();
        $activeOutstanding = $this->activeOutstanding($today);
        $overdue = $this->overdueSummary($today);
        $memberCount = (int) Member::query()->where('status', 'active')->count();
        $groupCount = (int) Group::query()->where('status', 'active')->count();
        $activeLoanCount = (int) Loan::query()->whereIn('status', self::ACTIVE_LOAN_STATUSES)->count();

        return [
            'unit_name' => $profile?->short_name ?: $profile?->legal_name,
            'as_of' => $today->toDateString(),
            'cards' => [
                [
                    'key' => 'cash',
                    'label' => 'Saldo Kas/Bank',
                    'icon' => 'account_balance',
                    'value' => $cashBalance,
                    'format' => 'money',
                    'hint' => 'Akun 1.1.01* (posted)',
                    'tone' => null,
                ],
                [
                    'key' => 'outstanding',
                    'label' => 'Sisa Pokok Pinjaman',
                    'icon' => 'payments',
                    'value' => $activeOutstanding['amount'],
                    'format' => 'money',
                    'hint' => $activeOutstanding['count'].' pinjaman sedang berjalan',
                    'tone' => null,
                ],
                [
                    'key' => 'overdue',
                    'label' => 'Jatuh Tempo',
                    'icon' => 'warning',
                    'value' => $overdue['amount'],
                    'format' => 'money',
                    'hint' => $overdue['count'].' menunggak',
                    'tone' => $overdue['count'] > 0 ? 'error' : null,
                ],
                [
                    'key' => 'members',
                    'label' => 'Anggota Aktif',
                    'icon' => 'groups',
                    'value' => $memberCount,
                    'format' => 'number',
                    'hint' => $groupCount.' kelompok aktif',
                    'tone' => null,
                ],
            ],
            'legacy_cards' => $this->legacyCards($today),
            'installment_today' => $this->installmentToday($today),
            'kpi_details' => $this->kpiDetails($today, $tagihanDueDate),
            'tagihan_due_date' => $tagihanDueDate->toDateString(),
            'income_expense_trend' => $this->incomeExpenseTrend($today),
            'pipeline' => $this->pipeline(),
            'trend' => $this->monthlyTrend($today),
            'recent_journals' => $this->recentJournals(),
            'upcoming_due' => $this->upcomingDue($today),
            'overdue_summary' => $overdue,
            'counts' => [
                'members' => $memberCount,
                'groups' => $groupCount,
                'active_loans' => $activeLoanCount,
            ],
        ];
    }

    /**
     * @return list<array{key:string,label:string,icon:string,value:int,format:string,unit:string,tone:?string,meta:list<array{label:string,value:?int,format:string,tone:?string}>}>
     */
    private function legacyCards(CarbonImmutable $today): array
    {
        $tenantId = $this->tenantId();

        $statusCounts = DB::connection('tenant')
            ->table('loans')
            ->where('tenant_id', $tenantId)
            ->selectRaw('status, COUNT(*) AS cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $loanGroupCount = (int) DB::connection('tenant')
            ->table('loans as l')
            ->join('loan_borrowers as b', function ($join): void {
                $join->on('l.tenant_id', '=', 'b.tenant_id')
                    ->on('l.row_id', '=', 'b.loan_row_id');
            })
            ->where('l.tenant_id', $tenantId)
            ->whereIn('l.status', ['active', 'disbursed', 'write_off_pending'])
            ->where(function ($query) use ($today): void {
                $query->whereNotNull('l.disbursed_at')->where('l.disbursed_at', '<=', $today->toDateString());
            })
            ->whereNotNull('b.group_row_id')
            ->distinct()
            ->count('b.group_row_id');

        $directMemberCount = (int) DB::connection('tenant')
            ->table('loan_beneficiaries as lb')
            ->join('loans as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'lb.tenant_id')
                    ->on('l.row_id', '=', 'lb.loan_row_id');
            })
            ->where('lb.tenant_id', $tenantId)
            ->whereIn('l.status', ['active', 'disbursed', 'write_off_pending'])
            ->where(function ($query) use ($today): void {
                $query->whereNotNull('l.disbursed_at')->where('l.disbursed_at', '<=', $today->toDateString());
            })
            ->whereNotNull('lb.member_row_id')
            ->distinct()
            ->count('lb.member_row_id');
        $directMemberCount += (int) DB::connection('tenant')
            ->table('loan_borrowers as b')
            ->join('loans as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'b.tenant_id')->on('l.row_id', '=', 'b.loan_row_id');
            })
            ->where('b.tenant_id', $tenantId)
            ->whereIn('l.status', ['active', 'disbursed', 'write_off_pending'])
            ->whereNotNull('l.disbursed_at')->where('l.disbursed_at', '<=', $today->toDateString())
            ->whereNotNull('b.member_row_id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('loan_beneficiaries as lb')
                    ->whereColumn('lb.tenant_id', 'b.tenant_id')
                    ->whereColumn('lb.loan_row_id', 'b.loan_row_id');
            })
            ->distinct()->count('b.member_row_id');

        $dueToday = (int) DB::connection('tenant')
            ->table('loan_installments as i')
            ->join('loans as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'i.tenant_id')->on('l.row_id', '=', 'i.loan_row_id');
            })
            ->where('i.tenant_id', $tenantId)
            ->whereDate('i.due_date', $today->toDateString())
            ->whereIn('i.status', ['pending', 'partial'])
            ->whereIn('l.status', self::ACTIVE_LOAN_STATUSES)
            ->where(function ($query) use ($today): void {
                $query->whereNotNull('l.disbursed_at')->where('l.disbursed_at', '<=', $today->toDateString());
            })
            ->whereRaw('(i.principal_due + i.interest_due + i.penalty_due) > (i.principal_paid + i.interest_paid + i.penalty_paid)')
            ->distinct()->count('l.row_id');

        $overdue = (int) DB::connection('tenant')
            ->table('loan_installments as i')
            ->join('loans as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'i.tenant_id')->on('l.row_id', '=', 'i.loan_row_id');
            })
            ->where('i.tenant_id', $tenantId)
            ->where('i.due_date', '<', $today->toDateString())
            ->whereIn('i.status', ['pending', 'partial'])
            ->whereIn('l.status', self::ACTIVE_LOAN_STATUSES)
            ->whereNotNull('l.disbursed_at')
            ->where('l.disbursed_at', '<=', $today->toDateString())
            ->whereRaw('(i.principal_due + i.interest_due + i.penalty_due) > (i.principal_paid + i.interest_paid + i.penalty_paid)')
            ->distinct()->count('l.row_id');

        $proposed = (int) ($statusCounts->get('draft') ?? 0);
        $verified = (int) ($statusCounts->get('verified') ?? 0);
        $waiting = (int) ($statusCounts->get('waiting') ?? 0) + (int) ($statusCounts->get('approved') ?? 0);
        $unfeasibleStatuses = ['unfeasible', 'tidak_layak'];
        $unfeasible = (int) collect($unfeasibleStatuses)->sum(fn (string $status): int => (int) ($statusCounts->get($status) ?? 0));

        return [
            [
                'key' => 'pemanfaat',
                'label' => 'Pemanfaat',
                'icon' => 'groups',
                'value' => $loanGroupCount,
                'format' => 'number',
                'unit' => 'Kelompok',
                'tone' => null,
                'meta' => [
                    ['label' => 'pemanfaat aktif', 'value' => $directMemberCount, 'format' => 'number', 'tone' => null],
                ],
            ],
            [
                'key' => 'proposal',
                'label' => 'Proposal Pinjaman',
                'icon' => 'description',
                'value' => $proposed,
                'format' => 'number',
                'unit' => 'Proposal',
                'tone' => null,
                'meta' => [
                    ['label' => 'verifikasi', 'value' => $verified, 'format' => 'number', 'tone' => null],
                    ['label' => 'waiting', 'value' => $waiting, 'format' => 'number', 'tone' => 'warning-soft'],
                    ['label' => 'tidak layak', 'value' => $unfeasible, 'format' => 'number', 'tone' => 'error-soft'],
                ],
            ],
            [
                'key' => 'due_today',
                'label' => 'Jatuh Tempo',
                'icon' => 'event',
                'value' => $dueToday,
                'format' => 'number',
                'unit' => 'Hari Ini',
                'tone' => null,
                'meta' => [
                    ['label' => 'menunggak', 'value' => $overdue, 'format' => 'number', 'tone' => $overdue > 0 ? 'error-soft' : null],
                    ['label' => 'Tagihan', 'value' => null, 'format' => 'text', 'tone' => 'warning-soft'],
                ],
            ],
            [
                'key' => 'unfeasible',
                'label' => 'Pinjaman Tidak Layak',
                'icon' => 'block',
                'value' => $unfeasible,
                'format' => 'number',
                'unit' => 'Kelompok',
                'tone' => 'error',
                'meta' => [
                    ['label' => 'Tidak layak didanai', 'value' => null, 'format' => 'text', 'tone' => 'error'],
                    ['label' => 'Tidak layak (T)', 'value' => null, 'format' => 'text', 'tone' => 'error-soft'],
                ],
            ],
        ];
    }

    /** @return array{date:string,breakdown:list<array<string,mixed>>,total:float,detail:array{columns:list<string>,rows:list<array<string,mixed>>}} */
    private function installmentToday(CarbonImmutable $today): array
    {
        $tenant = DB::connection('tenant');
        $accountMap = [];
        foreach (['spp', 'uep', 'pl'] as $product) {
            foreach (['principal' => self::DEFAULT_RECEIVABLE_CODES, 'interest' => self::DEFAULT_REVENUE_CODES] as $component => $defaults) {
                $settingKey = $component === 'principal' ? 'account.pencairan_'.$product : 'account.penerimaan_jasa_'.$product;
                $configuredCode = $this->settings->get($settingKey);
                $code = is_string($configuredCode) && $configuredCode !== '' ? $configuredCode : $defaults[$product];
                $accountMap[$product.'_'.$component] = (int) $tenant->table('accounts')
                    ->where('tenant_id', $this->tenantId())
                    ->where('is_active', true)
                    ->where('code', $code)
                    ->value('row_id');
            }
        }
        $accountIds = array_values(array_filter($accountMap));
        $rows = $tenant->table('journal_entries as entries')
            ->join('journal_lines as lines', function ($join): void {
                $join->on('lines.tenant_id', '=', 'entries.tenant_id')
                    ->on('lines.journal_entry_row_id', '=', 'entries.row_id');
            })
            ->where('entries.tenant_id', $this->tenantId())
            ->where('entries.status', 'posted')
            ->whereDate('entries.transaction_date', $today->toDateString())
            ->where(function ($query): void {
                $query->where('entries.source_type', 'loan_installment')
                    ->orWhere('entries.transaction_type', 'angsuran')
                    ->orWhere(function ($query): void {
                        $query->where('entries.source_type', 'loan')
                            ->where('entries.transaction_type', '!=', 'angsuran');
                    });
            })
            ->whereIn('lines.account_row_id', $accountIds ?: [0])
            ->select('entries.source_type', 'entries.transaction_type', 'lines.account_row_id')
            ->selectRaw('COALESCE(SUM(lines.credit - lines.debit), 0) AS amount')
            ->groupBy('entries.source_type', 'entries.transaction_type', 'lines.account_row_id')->get();

        $components = [];
        $detailRows = [
            'Angsuran' => ['spp' => 0.0, 'uep' => 0.0, 'pl' => 0.0],
            'Pencairan' => ['spp' => 0.0, 'uep' => 0.0, 'pl' => 0.0],
        ];

        foreach (['spp' => 'SPP', 'uep' => 'UEP', 'pl' => 'PL'] as $code => $label) {
            foreach ([
                'principal' => ['Pokok', 'principal'],
                'interest' => ['Jasa', 'interest'],
            ] as $component => [$componentLabel, $journalComponent]) {
                $accountId = $accountMap[$code.'_'.$journalComponent] ?? 0;
                $angsuran = round((float) ($rows->filter(fn ($row): bool => (int) $row->account_row_id === $accountId && ($row->source_type === 'loan_installment' || $row->transaction_type === 'angsuran'))->sum('amount')), 2);
                $pencairan = round((float) ($rows->filter(fn ($row): bool => (int) $row->account_row_id === $accountId && $row->source_type === 'loan' && $row->transaction_type !== 'angsuran')->sum('amount')), 2);
                $detailRows['Angsuran'][$code] += $angsuran;
                $detailRows['Pencairan'][$code] += $pencairan;

                $components[] = [
                    'key' => "{$code}_".($component === 'principal' ? 'pokok' : 'jasa'),
                    'product_code' => $code,
                    'product_label' => $label,
                    'component' => $component === 'principal' ? 'pokok' : 'jasa',
                    'label' => "{$label} {$componentLabel}",
                    'amount' => $angsuran,
                ];
            }
        }

        $total = array_sum($detailRows['Angsuran']);
        $detailRows['Total'] = [
            'spp' => round($detailRows['Angsuran']['spp'] + $detailRows['Pencairan']['spp'], 2),
            'uep' => round($detailRows['Angsuran']['uep'] + $detailRows['Pencairan']['uep'], 2),
            'pl' => round($detailRows['Angsuran']['pl'] + $detailRows['Pencairan']['pl'], 2),
        ];

        return [
            'date' => $today->toDateString(),
            'breakdown' => $components,
            'total' => round($total, 2),
            'detail' => ['columns' => ['SPP', 'UEP', 'PL'], 'rows' => array_map(
                static fn (string $label, array $values): array => ['key' => strtolower($label), 'label' => $label, ...$values],
                array_keys($detailRows),
                array_values($detailRows),
            )],
        ];
    }

    private function kpiDetails(CarbonImmutable $today, CarbonImmutable $tagihanDueDate): array
    {
        $tenantId = $this->tenantId();
        $base = DB::connection('tenant')->table('loans as l')
            ->leftJoin('loan_products as p', function ($join): void {
                $join->on('p.tenant_id', '=', 'l.tenant_id')->on('p.row_id', '=', 'l.loan_product_row_id');
            })
            ->where('l.tenant_id', $tenantId)
            ->leftJoin('loan_borrowers as b', function ($join): void {
                $join->on('b.tenant_id', '=', 'l.tenant_id')->on('b.loan_row_id', '=', 'l.row_id');
            })
            ->leftJoin('groups as g', function ($join): void {
                $join->on('g.tenant_id', '=', 'b.tenant_id')->on('g.row_id', '=', 'b.group_row_id');
            })
            ->leftJoin('members as m', function ($join): void {
                $join->on('m.tenant_id', '=', 'b.tenant_id')->on('m.row_id', '=', 'b.member_row_id');
            })
            ->leftJoin('people as people', function ($join): void {
                $join->on('people.tenant_id', '=', 'm.tenant_id')->on('people.row_id', '=', 'm.person_row_id');
            })
            ->select('l.row_id', 'b.group_row_id', 'l.loan_number', 'l.status', 'l.principal_amount', 'l.disbursed_at', 'l.created_at', 'p.code as product_code', 'g.name as group_name', 'g.address as group_address', 'g.phone as group_phone', 'people.national_identity_number', 'people.full_name', 'people.phone as member_phone')
            ->distinct();

        $rows = static function ($query): array {
            return $query->get()->map(fn ($row): array => [
                'row_id' => (int) $row->row_id,
                'loan_number' => $row->loan_number,
                'status' => $row->status,
                'principal_amount' => (float) $row->principal_amount,
                'product_code' => $row->product_code,
                'group_name' => $row->group_name,
                'date' => $row->disbursed_at ?: $row->created_at,
                'borrower' => $row->group_name,
                'allocation' => (float) $row->principal_amount,
                'nik' => $row->national_identity_number,
                'nama_anggota' => $row->full_name,
                'alamat' => $row->group_address,
                'phone' => $row->member_phone ?: $row->group_phone,
            ])->all();
        };

        $groupRows = static function ($query): array {
            return collect($query->get())->groupBy(static fn ($row): string => (string) ($row->group_row_id ?: $row->row_id))->map(static function ($items): array {
                $row = $items->first();

                return [
                    'row_id' => (int) ($row->group_row_id ?: $row->row_id),
                    'group_name' => $row->group_name,
                    'alamat' => $row->group_address,
                    'loan_number' => $row->loan_number,
                    'allocation' => (float) $items->sum('principal_amount'),
                    'loan_count' => $items->count(),
                    'status' => $row->status,
                ];
            })->values()->all();
        };

        $memberBase = DB::connection('tenant')->table('loans as l')
            ->leftJoin('loan_borrowers as b', function ($join): void {
                $join->on('b.tenant_id', '=', 'l.tenant_id')->on('b.loan_row_id', '=', 'l.row_id');
            })
            ->leftJoin('loan_beneficiaries as lb', function ($join): void {
                $join->on('lb.tenant_id', '=', 'l.tenant_id')->on('lb.loan_row_id', '=', 'l.row_id');
            })
            ->leftJoin('loan_borrowers as group_borrower', function ($join): void {
                $join->on('group_borrower.tenant_id', '=', 'l.tenant_id')
                    ->on('group_borrower.loan_row_id', '=', 'l.row_id');
            })
            ->leftJoin('groups as g', function ($join): void {
                $join->on('g.tenant_id', '=', 'group_borrower.tenant_id')
                    ->on('g.row_id', '=', 'group_borrower.group_row_id');
            })
            ->leftJoin('members as m', function ($join): void {
                $join->on('m.tenant_id', '=', 'l.tenant_id')
                    ->whereRaw('m.row_id = COALESCE(b.member_row_id, lb.member_row_id)');
            })
            ->leftJoin('people as people', function ($join): void {
                $join->on('people.tenant_id', '=', 'm.tenant_id')->on('people.row_id', '=', 'm.person_row_id');
            })
            ->leftJoin('member_addresses as addresses', function ($join): void {
                $join->on('addresses.tenant_id', '=', 'm.tenant_id')
                    ->on('addresses.member_row_id', '=', 'm.row_id')
                    ->where('addresses.is_primary', true);
            })
            ->where('l.tenant_id', $tenantId)
            ->where(function ($query): void {
                $query->whereNotNull('b.member_row_id')->orWhereNotNull('lb.member_row_id');
            })
            ->select('l.row_id', 'l.loan_number', 'l.status', 'l.principal_amount', 'l.disbursed_at', 'l.created_at', 'g.name as group_name', 'people.national_identity_number', 'people.full_name', 'people.phone as member_phone', 'addresses.address')
            ->selectRaw('COALESCE(b.member_row_id, lb.member_row_id) as member_row_id')
            ->distinct();

        $memberRows = static function ($query): array {
            return $query->get()->map(static fn ($row): array => [
                'row_id' => (int) ($row->member_row_id ?: $row->row_id),
                'loan_number' => $row->loan_number,
                'status' => $row->status,
                'principal_amount' => (float) $row->principal_amount,
                'date' => $row->disbursed_at ?: $row->created_at,
                'borrower' => $row->full_name,
                'nama_anggota' => $row->full_name,
                'nik' => $row->national_identity_number,
                'alamat' => $row->address,
                'group_name' => $row->group_name,
                'allocation' => (float) $row->principal_amount,
                'phone' => $row->member_phone,
            ])->all();
        };

        $dueRows = static function ($query): array {
            return $query->get()->map(fn ($row): array => [
                'row_id' => (int) $row->row_id,
                'loan_number' => $row->loan_number,
                'status' => $row->status,
                'principal_amount' => (float) $row->principal_amount,
                'group_name' => $row->group_name,
                'borrower' => $row->group_name,
                'amount' => (float) $row->amount,
                'due_date' => CarbonImmutable::parse($row->due_date)->toDateString(),
                'tunggakan_pokok' => (float) ($row->tunggakan_pokok ?? 0),
                'tunggakan_jasa' => (float) ($row->tunggakan_jasa ?? 0),
                'tagihan_pokok' => (float) ($row->tagihan_pokok ?? 0),
                'tagihan_jasa' => (float) ($row->tagihan_jasa ?? 0),
                'phone' => $row->group_phone ?? null,
                'can_send' => filled($row->group_phone ?? null),
            ])->all();
        };

        $dueBase = DB::connection('tenant')->table('loan_installments as i')
            ->join('loans as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'i.tenant_id')->on('l.row_id', '=', 'i.loan_row_id');
            })
            ->leftJoin('loan_borrowers as b', function ($join): void {
                $join->on('b.tenant_id', '=', 'l.tenant_id')->on('b.loan_row_id', '=', 'l.row_id');
            })
            ->leftJoin('groups as g', function ($join): void {
                $join->on('g.tenant_id', '=', 'b.tenant_id')->on('g.row_id', '=', 'b.group_row_id');
            })
            ->where('i.tenant_id', $tenantId)->whereIn('l.status', self::ACTIVE_LOAN_STATUSES)
            ->whereNotNull('l.disbursed_at')->where('l.disbursed_at', '<=', $today->toDateString())
            ->whereRaw('(i.principal_due + i.interest_due + i.penalty_due) > (i.principal_paid + i.interest_paid + i.penalty_paid)')
            ->select('l.row_id', 'l.loan_number', 'l.status', 'l.principal_amount', 'g.name as group_name', 'g.phone as group_phone')
            ->selectRaw('MIN(i.due_date) AS due_date')
            ->selectRaw('SUM(i.principal_due - i.principal_paid) AS tagihan_pokok')
            ->selectRaw('SUM((i.interest_due + i.penalty_due) - (i.interest_paid + i.penalty_paid)) AS tagihan_jasa')
            ->selectRaw('SUM(i.principal_due - i.principal_paid) AS tunggakan_pokok')
            ->selectRaw('SUM((i.interest_due + i.penalty_due) - (i.interest_paid + i.penalty_paid)) AS tunggakan_jasa')
            ->selectRaw('SUM((i.principal_due + i.interest_due + i.penalty_due) - (i.principal_paid + i.interest_paid + i.penalty_paid)) AS amount')
            ->groupBy('l.row_id', 'l.loan_number', 'l.status', 'l.principal_amount', 'g.name', 'g.phone');

        $tagihan = app(WhatsappNotificationService::class)->dueOn($tagihanDueDate);
        $tagihanRows = collect($tagihan)->groupBy(static fn (array $item): string => (string) ($item['loan_row_id'] ?? $item['loan_number']))->map(static function ($items): array {
            $first = $items->first();

            return [
                'row_id' => (int) ($first['loan_row_id'] ?? $first['installment_row_id']), 'loan_number' => $first['loan_number'],
                'status' => 'tagihan', 'principal_amount' => (float) $items->sum('principal'),
                'group_name' => $first['borrower'], 'borrower' => $first['borrower'],
                'amount' => (float) $items->sum('amount'), 'due_date' => $first['due_date'],
                'tagihan_pokok' => (float) $items->sum('principal'), 'tagihan_jasa' => (float) $items->sum('interest') + (float) $items->sum('penalty'),
                'phone' => $first['phone'], 'can_send' => (bool) $first['can_send'],
            ];
        });
        $tagihanTotal = $tagihanRows->count();
        $tagihanRows = $tagihanRows->take(self::PIPELINE_MODAL_LIMIT)->values()->all();

        return [
            'pemanfaat' => [
                'kelompok' => $this->kpiEnvelope((clone $base)->whereIn('l.status', ['active', 'disbursed', 'write_off_pending'])->whereNotNull('l.disbursed_at')->where('l.disbursed_at', '<=', $today->toDateString()), $groupRows),
                'pemanfaat' => $this->kpiEnvelope((clone $memberBase)->whereIn('l.status', ['active', 'disbursed', 'write_off_pending'])->whereNotNull('l.disbursed_at')->where('l.disbursed_at', '<=', $today->toDateString()), $memberRows),
            ],
            'pinjaman' => [
                'proposal' => $this->kpiEnvelope((clone $base)->whereIn('l.status', ['draft']), $rows),
                'verifikasi' => $this->kpiEnvelope((clone $base)->whereIn('l.status', ['verified']), $rows),
                'waiting' => $this->kpiEnvelope((clone $base)->whereIn('l.status', ['waiting', 'approved']), $rows),
                'tidak_layak' => $this->kpiEnvelope((clone $base)->whereIn('l.status', ['unfeasible', 'tidak_layak']), $rows),
            ],
            'jatuh_tempo' => [
                'hari_ini' => $this->dueEnvelope((clone $dueBase)->whereDate('i.due_date', $today->toDateString()), $dueRows),
                'menunggak' => $this->dueEnvelope((clone $dueBase)->where('i.due_date', '<', $today->toDateString()), $dueRows),
                'tagihan' => ['total' => $tagihanTotal, 'rows' => $tagihanRows],
            ],
        ];
    }

    private function kpiEnvelope($query, callable $mapper): array
    {
        $total = (clone $query)->get()->count();
        $rows = $mapper((clone $query)->limit(self::PIPELINE_MODAL_LIMIT));

        return ['total' => $total, 'rows' => $rows];
    }

    private function dueEnvelope($query, callable $mapper): array
    {
        $total = (clone $query)->get()->count();
        $rows = $mapper((clone $query)->limit(self::PIPELINE_MODAL_LIMIT));

        return ['total' => $total, 'rows' => $rows];
    }

    /**
     * @return list<array{key:string,label:string,income:float,expense:float,profit:float}>
     */
    private function incomeExpenseTrend(CarbonImmutable $today): array
    {
        $start = $today->startOfMonth()->subMonths(11);
        $until = $today->startOfMonth()->addMonth();
        $isSqlite = DB::connection('tenant')->getDriverName() === 'sqlite';
        $monthExpr = $isSqlite
            ? "strftime('%Y-%m', entries.transaction_date)"
            : "DATE_FORMAT(entries.transaction_date, '%Y-%m')";

        $rows = DB::connection('tenant')
            ->table('journal_lines as lines')
            ->join('journal_entries as entries', function ($join): void {
                $join->on('entries.tenant_id', '=', 'lines.tenant_id')
                    ->on('entries.row_id', '=', 'lines.journal_entry_row_id');
            })
            ->join('accounts as accounts', function ($join): void {
                $join->on('accounts.tenant_id', '=', 'lines.tenant_id')
                    ->on('accounts.row_id', '=', 'lines.account_row_id');
            })
            ->where('lines.tenant_id', $this->tenantId())
            ->where('entries.status', 'posted')
            ->where('entries.transaction_date', '>=', $start->toDateString())
            ->where('entries.transaction_date', '<', $until->toDateString())
            ->whereIn('accounts.account_type', ['revenue', 'expense'])
            ->selectRaw("{$monthExpr} AS ym")
            ->selectRaw("COALESCE(SUM(CASE WHEN accounts.account_type = 'revenue' THEN lines.credit - lines.debit ELSE 0 END), 0) AS income")
            ->selectRaw("COALESCE(SUM(CASE WHEN accounts.account_type = 'expense' THEN lines.debit - lines.credit ELSE 0 END), 0) AS expense")
            ->groupByRaw($monthExpr)
            ->get()
            ->keyBy('ym');

        $labels = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
            7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];

        $trend = [];
        for ($i = 0; $i < 12; $i++) {
            $month = $start->addMonths($i);
            $key = $month->format('Y-m');
            $income = round((float) ($rows->get($key)?->income ?? 0), 2);
            $expense = round((float) ($rows->get($key)?->expense ?? 0), 2);

            $trend[] = [
                'key' => $key,
                'label' => ($labels[(int) $month->month] ?? $month->format('M')).' '.$month->format('y'),
                'income' => $income,
                'expense' => $expense,
                'profit' => round($income - $expense, 2),
            ];
        }

        return $trend;
    }

    private function cashBalance(): float
    {
        $tenantId = $this->tenantId();

        $cashIds = DB::connection('tenant')
            ->table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('is_postable', true)
            ->where('code', 'like', self::CASH_PREFIX.'%')
            ->pluck('row_id');

        if ($cashIds->isEmpty()) {
            return 0.0;
        }

        $year = (int) date('Y');

        $opening = (float) DB::connection('tenant')
            ->table('account_opening_balances')
            ->where('tenant_id', $tenantId)
            ->whereIn('account_row_id', $cashIds)
            ->where('fiscal_year', $year)
            ->selectRaw('COALESCE(SUM(debit - credit), 0) AS bal')
            ->value('bal');

        $yearStart = sprintf('%04d-01-01', $year);

        $movement = (float) DB::connection('tenant')
            ->table('journal_lines as lines')
            ->join('journal_entries as entries', function ($join): void {
                $join->on('entries.tenant_id', '=', 'lines.tenant_id')
                    ->on('entries.row_id', '=', 'lines.journal_entry_row_id');
            })
            ->where('lines.tenant_id', $tenantId)
            ->where('entries.status', 'posted')
            ->where('entries.transaction_date', '>=', $yearStart)
            ->whereIn('lines.account_row_id', $cashIds)
            ->selectRaw('COALESCE(SUM(lines.debit - lines.credit), 0) AS bal')
            ->value('bal');

        return round($opening + $movement, 2);
    }

    /**
     * @return array{count:int,amount:float}
     */
    private function activeOutstanding(CarbonImmutable $today): array
    {
        $activeCount = (int) Loan::query()
            ->whereIn('status', self::ACTIVE_LOAN_STATUSES)
            ->whereNotNull('disbursed_at')
            ->where('disbursed_at', '<=', $today->toDateString())
            ->count();

        $row = DB::connection('tenant')
            ->table('loans as l')
            ->leftJoin('loan_installments as i', function ($join): void {
                $join->on('l.tenant_id', '=', 'i.tenant_id')
                    ->on('l.row_id', '=', 'i.loan_row_id');
            })
            ->where('l.tenant_id', $this->tenantId())
            ->whereIn('l.status', self::ACTIVE_LOAN_STATUSES)
            ->whereNotNull('l.disbursed_at')
            ->where('l.disbursed_at', '<=', $today->toDateString())
            ->selectRaw('COALESCE(SUM(i.principal_due - i.principal_paid), 0) AS installment_outstanding')
            ->selectRaw('COALESCE(SUM(CASE WHEN i.row_id IS NULL THEN l.principal_amount ELSE 0 END), 0) AS no_installment_outstanding')
            ->first();

        $amount = ($row->installment_outstanding ?? 0) + ($row->no_installment_outstanding ?? 0);

        return [
            'count' => $activeCount,
            'amount' => round((float) $amount, 2),
        ];
    }

    /**
     * @return array{count:int,amount:float}
     */
    private function overdueSummary(CarbonImmutable $today): array
    {
        $row = DB::connection('tenant')
            ->table('loan_installments as i')
            ->join('loans as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'i.tenant_id')
                    ->on('l.row_id', '=', 'i.loan_row_id');
            })
            ->where('i.tenant_id', $this->tenantId())
            ->whereIn('l.status', self::ACTIVE_LOAN_STATUSES)
            ->whereNotNull('l.disbursed_at')
            ->where('l.disbursed_at', '<=', $today->toDateString())
            ->where('i.due_date', '<', $today->toDateString())
            ->whereRaw('(i.principal_due + i.interest_due + i.penalty_due) > (i.principal_paid + i.interest_paid + i.penalty_paid)')
            ->selectRaw('COUNT(*) AS cnt')
            ->selectRaw('COALESCE(SUM((i.principal_due + i.interest_due + i.penalty_due) - (i.principal_paid + i.interest_paid + i.penalty_paid)), 0) AS amt')
            ->first();

        return [
            'count' => (int) ($row->cnt ?? 0),
            'amount' => round((float) ($row->amt ?? 0), 2),
        ];
    }

    /**
     * @return list<array{status:string,key:string,label:string,count:int,amount:float}>
     */
    private function pipeline(): array
    {
        $rows = Loan::query()
            ->whereIn('status', array_keys(self::PIPELINE))
            ->selectRaw('status, COUNT(*) as cnt, COALESCE(SUM(principal_amount), 0) as amt')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $out = [];
        foreach (self::PIPELINE_STATUS_MAP as $key => $statuses) {
            $primary = $statuses[0];
            $label = self::PIPELINE[$primary] ?? $primary;
            $row = $rows->get($primary);
            $out[] = [
                'status' => $primary,
                'key' => $key,
                'label' => $label,
                'count' => (int) ($row->cnt ?? 0),
                'amount' => round((float) ($row->amt ?? 0), 2),
            ];
        }

        return $out;
    }

    /**
     * Daftar pinjaman ringkas (maks {@see self::PIPELINE_MODAL_LIMIT}) untuk modal
     * pipeline dashboard. Hanya menampilkan kolom yang relevan dengan status.
     *
     * Mapping status diselaraskan dengan {@see LoanController::index()}.
     *
     * @return null|array{key:string,label:string,total:int,limit:int,rows:list<array<string,mixed>>}
     */
    public function loansByStatus(string $key): ?array
    {
        if (! array_key_exists($key, self::PIPELINE_STATUS_MAP)) {
            return null;
        }

        $label = self::PIPELINE[$this->pipelineKeyToStatus($key)] ?? null;
        if ($label === null) {
            return null;
        }

        $statuses = self::PIPELINE_STATUS_MAP[$key];

        $base = Loan::query()
            ->whereIn('status', $statuses)
            ->with([
                'product:row_id,code,name',
                'borrower.group:row_id,name,address,organization_unit_row_id',
                'borrower.group.village:row_id,name',
                'installments',
                'statusHistories' => fn ($q) => $q->orderBy('changed_at'),
            ]);

        if ($key === 'aktif') {
            $base->whereHas('installments', function ($q): void {
                $q->whereRaw('principal_due > principal_paid');
            });
        }

        $total = (clone $base)->count();

        $loans = $base
            ->orderByDesc('proposed_at')
            ->orderByDesc('row_id')
            ->limit(self::PIPELINE_MODAL_LIMIT)
            ->get();

        $rows = $loans->map(fn (Loan $loan): array => $this->presentLoanForModal($loan, $key))->all();

        return [
            'key' => $key,
            'label' => $label,
            'total' => (int) $total,
            'limit' => self::PIPELINE_MODAL_LIMIT,
            'rows' => $rows,
        ];
    }

    /**
     * Pipeline key di URL (`proposal`/`verifikasi`/`waiting`/`aktif`) → status Loan (`draft`/`verified`/`waiting`/`active`).
     */
    private function pipelineKeyToStatus(string $key): string
    {
        return match ($key) {
            'proposal' => 'draft',
            'verifikasi' => 'verified',
            'waiting' => 'waiting',
            'aktif' => 'active',
            'tidak_layak' => 'unfeasible',
            default => $key,
        };
    }

    /**
     * @return array<string,mixed>
     */
    private function presentLoanForModal(Loan $loan, string $key): array
    {
        $principalRemaining = 0.0;
        $nextDue = null;

        foreach ($loan->installments as $installment) {
            $principalRemaining += (float) $installment->principal_due - (float) $installment->principal_paid;
            if ($nextDue === null && (float) $installment->principal_due > (float) $installment->principal_paid) {
                $nextDue = $installment->due_date;
            }
        }

        $histories = $loan->statusHistories->keyBy('to_status');
        $snapshot = function (string $fromKey) use ($histories, $loan): ?float {
            $row = $histories->get($fromKey);
            $value = $row?->principal_amount;
            if ($value === null) {
                $value = $loan->principal_amount;
            }

            return $value !== null ? (float) $value : null;
        };

        $group = $loan->borrower?->group;

        return [
            'row_id' => (int) $loan->row_id,
            'id' => (int) $loan->id,
            'loan_number' => $loan->loan_number ?? '—',
            'status' => $loan->status,
            'proposed_at' => $loan->proposed_at?->format('Y-m-d'),
            'verified_at' => $loan->verified_at?->format('Y-m-d'),
            'approved_at' => $loan->approved_at?->format('Y-m-d'),
            'funded_at' => $loan->funded_at?->format('Y-m-d'),
            'disbursed_at' => $loan->disbursed_at?->format('Y-m-d'),
            'principal_amount' => (float) $loan->principal_amount,
            'principal_remaining' => round($principalRemaining, 2),
            'next_due_date' => $nextDue?->format('Y-m-d'),
            'proposed_amount' => $snapshot('draft'),
            'verification_amount' => $snapshot('verified'),
            'allocated_amount' => $snapshot('active') ?? $snapshot('disbursed'),
            'product_code' => $loan->product?->code,
            'product_name' => $loan->product?->name,
            'group_name' => $group?->name ?? '—',
            'group_address' => trim(($group?->address ?? '').' '.($group?->village?->name ?? '')),
        ];
    }

    /**
     * @return list<array{key:string,label:string,disbursed:float,collected:float}>
     */
    private function monthlyTrend(CarbonImmutable $today): array
    {
        $start = $today->startOfMonth()->subMonths(5);
        $labels = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
            7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];

        $tenantId = $this->tenantId();

        $isSqlite = DB::connection('tenant')->getDriverName() === 'sqlite';
        $disbursedExpr = $isSqlite ? "strftime('%Y-%m', disbursed_at)" : "DATE_FORMAT(disbursed_at, '%Y-%m')";
        $paidExpr = $isSqlite ? "strftime('%Y-%m', paid_at)" : "DATE_FORMAT(paid_at, '%Y-%m')";

        $disbursed = DB::connection('tenant')
            ->table('loans')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', [...self::ACTIVE_LOAN_STATUSES, 'completed', 'written_off', 'rescheduled'])
            ->whereNotNull('disbursed_at')
            ->where('disbursed_at', '>=', $start->toDateString())
            ->selectRaw("{$disbursedExpr} as ym, COALESCE(SUM(principal_amount), 0) as total")
            ->groupByRaw($disbursedExpr)
            ->get()
            ->keyBy('ym');

        $collected = DB::connection('tenant')
            ->table('loan_payments')
            ->where('tenant_id', $tenantId)
            ->where('paid_at', '>=', $start->toDateTimeString())
            ->selectRaw("{$paidExpr} as ym, COALESCE(SUM(amount), 0) as total")
            ->groupByRaw($paidExpr)
            ->get()
            ->keyBy('ym');

        $trend = [];
        for ($i = 0; $i < 6; $i++) {
            $month = $start->addMonths($i);
            $key = $month->format('Y-m');
            $trend[] = [
                'key' => $key,
                'label' => ($labels[(int) $month->month] ?? $month->format('M')).' '.$month->format('y'),
                'disbursed' => round((float) ($disbursed->get($key)?->total ?? 0), 2),
                'collected' => round((float) ($collected->get($key)?->total ?? 0), 2),
            ];
        }

        return $trend;
    }

    /**
     * @return list<array{row_id:int,journal_number:?string,transaction_date:string,description:?string,amount:float,source_type:?string}>
     */
    private function recentJournals(): array
    {
        $entries = JournalEntry::query()
            ->where('status', 'posted')
            ->orderByDesc('transaction_date')
            ->orderByDesc('row_id')
            ->limit(20)
            ->get(['row_id', 'journal_number', 'transaction_date', 'description', 'source_type']);

        if ($entries->isEmpty()) {
            return [];
        }

        $ids = $entries->pluck('row_id')->all();
        $totals = DB::connection('tenant')
            ->table('journal_lines')
            ->where('tenant_id', $this->tenantId())
            ->whereIn('journal_entry_row_id', $ids)
            ->selectRaw('journal_entry_row_id')
            ->selectRaw('COALESCE(SUM(debit), 0) as debit_total')
            ->groupBy('journal_entry_row_id')
            ->get()
            ->keyBy('journal_entry_row_id');

        return $entries->map(function (JournalEntry $entry) use ($totals): array {
            return [
                'row_id' => (int) $entry->row_id,
                'journal_number' => $entry->journal_number,
                'transaction_date' => $entry->transaction_date?->toDateString() ?? '',
                'description' => $entry->description,
                'amount' => round((float) ($totals->get($entry->row_id)?->debit_total ?? 0), 2),
                'source_type' => $entry->source_type,
            ];
        })->all();
    }

    /**
     * @return list<array{row_id:int,due_date:string,loan_number:?string,borrower:string,amount:float,status:string,overdue:bool}>
     */
    private function upcomingDue(CarbonImmutable $today): array
    {
        $until = $today->addDays(14)->toDateString();

        $rows = DB::connection('tenant')
            ->table('loan_installments as i')
            ->join('loans as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'i.tenant_id')
                    ->on('l.row_id', '=', 'i.loan_row_id');
            })
            ->leftJoin('loan_borrowers as b', function ($join): void {
                $join->on('b.tenant_id', '=', 'l.tenant_id')
                    ->on('b.loan_row_id', '=', 'l.row_id');
            })
            ->leftJoin('groups as g', function ($join): void {
                $join->on('g.tenant_id', '=', 'b.tenant_id')
                    ->on('g.row_id', '=', 'b.group_row_id');
            })
            ->leftJoin('members as m', function ($join): void {
                $join->on('m.tenant_id', '=', 'b.tenant_id')
                    ->on('m.row_id', '=', 'b.member_row_id');
            })
            ->leftJoin('people as p', function ($join): void {
                $join->on('p.tenant_id', '=', 'm.tenant_id')
                    ->on('p.row_id', '=', 'm.person_row_id');
            })
            ->where('i.tenant_id', $this->tenantId())
            ->whereIn('l.status', self::ACTIVE_LOAN_STATUSES)
            ->where('i.due_date', '<=', $until)
            ->whereRaw('(i.principal_due + i.interest_due + i.penalty_due) > (i.principal_paid + i.interest_paid + i.penalty_paid)')
            ->orderBy('i.due_date')
            ->limit(10)
            ->get([
                'i.row_id',
                'i.due_date',
                'i.status',
                'l.loan_number',
                'g.name as group_name',
                'p.full_name as member_name',
                DB::raw('((i.principal_due + i.interest_due + i.penalty_due) - (i.principal_paid + i.interest_paid + i.penalty_paid)) as remaining'),
            ]);

        return $rows->map(function ($row) use ($today): array {
            $due = (string) $row->due_date;

            return [
                'row_id' => (int) $row->row_id,
                'due_date' => $due,
                'loan_number' => $row->loan_number,
                'borrower' => (string) ($row->group_name ?: $row->member_name ?: '—'),
                'amount' => round((float) $row->remaining, 2),
                'status' => (string) $row->status,
                'overdue' => $due < $today->toDateString(),
            ];
        })->all();
    }
}
