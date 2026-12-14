<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services;

use App\Domain\Lending\Contracts\ExternalBeneficiaryChecker;
use App\Domain\Lending\Exceptions\LoanEligibilityException;
use App\Domain\Lending\Models\Loan;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class LoanEligibilityGuard
{
    private const OPEN_LOAN_STATUSES = ['active', 'waiting'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly ExternalBeneficiaryChecker $externalBeneficiaryChecker,
    ) {}

    /**
     * @return array{blocked: bool, blockers: array<int, array<string, mixed>>}
     */
    public function check(Loan $loan): array
    {
        $tenantId = $this->tenantContext->id();
        $loanRowId = (int) $loan->row_id;
        $currentBeneficiaries = DB::connection('tenant')
            ->table('loan_beneficiaries')
            ->where('tenant_id', $tenantId)
            ->where('loan_row_id', $loanRowId)
            ->get(['member_row_id', 'allocated_amount', 'written_off_at']);

        if ($currentBeneficiaries->isEmpty()) {
            return ['blocked' => false, 'blockers' => []];
        }

        $memberIds = $currentBeneficiaries
            ->pluck('member_row_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $memberLoans = $this->openMemberLoans($tenantId, $loanRowId, $memberIds);
        $groups = $this->groupsForMembers($tenantId, $memberIds);
        $groupLoans = $this->openGroupLoans($tenantId, $loanRowId, $groups->pluck('group_row_id')->all());
        $members = $this->membersById($tenantId, $memberIds);

        $blockers = [];
        if ($memberLoans->isNotEmpty()) {
            $blockers[] = $this->memberBlocker($memberLoans, $members);
        }
        if ($groupLoans->isNotEmpty()) {
            $blockers[] = $this->groupBlocker($groupLoans, $groups);
        }

        foreach ($this->externalBeneficiaryChecker->check($loan) as $blocker) {
            if (is_array($blocker) && $blocker !== []) {
                $blockers[] = $blocker;
            }
        }

        return [
            'blocked' => $blockers !== [],
            'blockers' => array_values($blockers),
        ];
    }

    public function assertDisbursable(Loan $loan): void
    {
        $result = $this->check($loan);
        if (! $result['blocked']) {
            return;
        }

        $types = collect($result['blockers'])->pluck('type')->all();
        $reasonCode = match (true) {
            in_array('member', $types, true) => LoanEligibilityException::MEMBER_HAS_OPEN_LOAN,
            in_array('group', $types, true) => LoanEligibilityException::GROUP_HAS_OPEN_LOAN,
            default => LoanEligibilityException::EXTERNAL_BENEFICIARY,
        };

        throw LoanEligibilityException::forReason(
            $reasonCode,
            $this->blockedMessage($result['blockers']),
            $result['blockers'],
        );
    }

    /**
     * @param  array<int, int>  $memberIds
     * @return Collection<int, object>
     */
    private function openMemberLoans(int $tenantId, int $loanRowId, array $memberIds): Collection
    {
        return $this->excludeSettledBeneficiaries(
            $tenantId,
            $this->openLoanBeneficiaries($tenantId, $loanRowId, $memberIds),
        );
    }

    /**
     * @param  array<int, int>  $memberIds
     * @return Collection<int, object>
     */
    private function groupsForMembers(int $tenantId, array $memberIds): Collection
    {
        return DB::connection('tenant')
            ->table('group_members as gm')
            ->join('groups as g', function ($join) use ($tenantId): void {
                $join->on('g.row_id', '=', 'gm.group_row_id')
                    ->on('g.tenant_id', '=', 'gm.tenant_id')
                    ->where('g.tenant_id', '=', $tenantId)
                    ->whereNull('g.deleted_at');
            })
            ->where('gm.tenant_id', $tenantId)
            ->whereIn('gm.member_row_id', $memberIds)
            ->whereNull('gm.left_at')
            ->get(['gm.group_row_id', 'g.name'])
            ->unique('group_row_id')
            ->values();
    }

    /**
     * @param  array<int, int>  $groupIds
     * @return Collection<int, object>
     */
    private function openGroupLoans(int $tenantId, int $loanRowId, array $groupIds): Collection
    {
        if ($groupIds === []) {
            return collect();
        }

        $groupMemberIds = DB::connection('tenant')
            ->table('group_members')
            ->where('tenant_id', $tenantId)
            ->whereIn('group_row_id', $groupIds)
            ->whereNull('left_at')
            ->pluck('member_row_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return $this->excludeSettledBeneficiaries(
            $tenantId,
            $this->openLoanBeneficiaries($tenantId, $loanRowId, $groupMemberIds),
        );
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private function excludeSettledBeneficiaries(int $tenantId, Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $rows = $rows->filter(fn ($row): bool => $row->written_off_at === null)->values();
        if ($rows->isEmpty()) {
            return collect();
        }

        $tracking = DB::connection('tenant')
            ->table('loan_installment_tracking')
            ->select(['loan_row_id', 'member_row_id'])
            ->selectRaw('SUM(principal_paid) as principal_paid')
            ->where('tenant_id', $tenantId)
            ->whereIn('loan_row_id', $rows->pluck('loan_row_id')->unique()->all())
            ->whereIn('member_row_id', $rows->pluck('member_row_id')->unique()->all())
            ->groupBy('loan_row_id', 'member_row_id')
            ->get()
            ->mapWithKeys(fn ($row): array => [
                ((int) $row->loan_row_id).'|'.((int) $row->member_row_id) => (float) $row->principal_paid,
            ]);

        return $rows
            ->filter(function ($row) use ($tracking): bool {
                $paid = (float) ($tracking->get(((int) $row->loan_row_id).'|'.((int) $row->member_row_id)) ?? 0);

                return $paid + 0.009 < (float) $row->allocated_amount;
            })
            ->values();
    }

    /**
     * @param  array<int, int>  $memberIds
     * @return Collection<int, object>
     */
    private function openLoanBeneficiaries(int $tenantId, int $loanRowId, array $memberIds): Collection
    {
        if ($memberIds === []) {
            return collect();
        }

        return DB::connection('tenant')
            ->table('loan_beneficiaries as lb')
            ->join('loans as l', function ($join) use ($tenantId): void {
                $join->on('l.row_id', '=', 'lb.loan_row_id')
                    ->on('l.tenant_id', '=', 'lb.tenant_id')
                    ->where('l.tenant_id', '=', $tenantId);
            })
            ->where('lb.tenant_id', $tenantId)
            ->whereIn('lb.member_row_id', $memberIds)
            ->whereIn('l.status', self::OPEN_LOAN_STATUSES)
            ->where('l.row_id', '!=', $loanRowId)
            ->get([
                'l.row_id as loan_row_id',
                'l.loan_number',
                'l.status',
                'lb.member_row_id',
                'lb.allocated_amount',
                'lb.written_off_at',
            ])
            ->unique(fn ($row): string => ((int) $row->loan_row_id).'|'.((int) $row->member_row_id))
            ->values();
    }

    /**
     * @param  array<int, int>  $memberIds
     * @return Collection<int, object>
     */
    private function membersById(int $tenantId, array $memberIds): Collection
    {
        return DB::connection('tenant')
            ->table('members as m')
            ->join('people as p', function ($join) use ($tenantId): void {
                $join->on('p.row_id', '=', 'm.person_row_id')
                    ->on('p.tenant_id', '=', 'm.tenant_id')
                    ->where('p.tenant_id', '=', $tenantId);
            })
            ->where('m.tenant_id', $tenantId)
            ->whereIn('m.row_id', $memberIds)
            ->get(['m.row_id', 'm.member_number', 'p.full_name'])
            ->keyBy('row_id');
    }

    /**
     * @param  Collection<int, object>  $rows
     * @param  Collection<int, object>  $members
     * @return array<string, mixed>
     */
    private function memberBlocker(Collection $rows, Collection $members): array
    {
        $memberIds = $rows->pluck('member_row_id')->map(fn ($id): int => (int) $id)->unique()->values();
        $loanRows = $rows->unique('loan_row_id')->values();

        return [
            'type' => 'member',
            'message' => 'Anggota Kelompok terdeteksi memiliki kewajiban angsuran pinjaman.',
            'loan_numbers' => $loanRows->map(fn ($row): string => $this->loanNumber($row))->values()->all(),
            'member_numbers' => $memberIds
                ->map(fn (int $id): ?string => $members->get($id)?->member_number)
                ->filter()
                ->values()
                ->all(),
            'member_names' => $memberIds
                ->map(fn (int $id): ?string => $members->get($id)?->full_name)
                ->filter()
                ->values()
                ->all(),
            'group_names' => [],
            'loans' => $this->loanLinks($loanRows),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows
     * @param  Collection<int, object>  $groups
     * @return array<string, mixed>
     */
    private function groupBlocker(Collection $rows, Collection $groups): array
    {
        $loanRows = $rows->unique('loan_row_id')->values();

        return [
            'type' => 'group',
            'message' => 'Kelompok masih memiliki kewajiban angsuran pinjaman lain.',
            'loan_numbers' => $loanRows->map(fn ($row): string => $this->loanNumber($row))->values()->all(),
            'member_numbers' => [],
            'group_names' => $groups->pluck('name')->filter()->unique()->values()->all(),
            'loans' => $this->loanLinks($loanRows),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return array<int, array{row_id: int, loan_number: string, status: string}>
     */
    private function loanLinks(Collection $rows): array
    {
        return $rows
            ->map(fn ($row): array => [
                'row_id' => (int) $row->loan_row_id,
                'loan_number' => $this->loanNumber($row),
                'status' => (string) $row->status,
            ])
            ->values()
            ->all();
    }

    private function loanNumber(object $row): string
    {
        $number = trim((string) ($row->loan_number ?? ''));

        return $number !== '' ? $number : '#'.(int) $row->loan_row_id;
    }

    /**
     * @param  array<int, array<string, mixed>>  $blockers
     */
    private function blockedMessage(array $blockers): string
    {
        $messages = collect($blockers)->pluck('message')->filter()->unique()->values();

        return $messages->isNotEmpty()
            ? $messages->implode(' ')
            : 'Pinjaman belum memenuhi syarat pencairan.';
    }
}
