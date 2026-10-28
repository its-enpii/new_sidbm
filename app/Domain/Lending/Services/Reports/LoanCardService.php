<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports;

use App\Domain\Lending\Models\Loan;
use App\Domain\Membership\Models\Group;
use App\Domain\Membership\Models\OrganizationProfile;
use App\Models\Tenant\OrganizationUnit;
use App\Support\BarcodePng;
use DomainException;

/**
 * Kartu angsuran per pinjaman — jadwal + realisasi ringkas.
 * Referensi legacy kartu_angsuran; layout Next lebih rapat & readable.
 */
final class LoanCardService
{
    /**
     * @return array<string, mixed>
     */
    public function build(Loan $loan): array
    {
        $loan->loadMissing([
            'product:row_id,code,name',
            'borrower.group:row_id,name,address,organization_unit_row_id',
            'borrower.group.village:row_id,name',
            'installments',
            'committee.member.person',
            'beneficiaries.member.person',
        ]);

        if (! in_array($loan->status, ['active', 'disbursed', 'completed', 'written_off', 'rescheduled'], true)) {
            // Still allow print for pipeline loans that already have schedule
            if ($loan->installments->isEmpty()) {
                throw new DomainException('Pinjaman belum memiliki jadwal angsuran.');
            }
        }

        // Merge dual-component installments by number
        $grouped = [];
        foreach ($loan->installments as $inst) {
            $n = (int) $inst->installment_number;
            if (! isset($grouped[$n])) {
                $grouped[$n] = [
                    'installment_number' => $n,
                    'due_date' => $inst->due_date?->format('Y-m-d'),
                    'principal_due' => 0.0,
                    'interest_due' => 0.0,
                    'principal_paid' => 0.0,
                    'interest_paid' => 0.0,
                    'penalty_due' => 0.0,
                    'penalty_paid' => 0.0,
                ];
            }
            $grouped[$n]['principal_due'] = round($grouped[$n]['principal_due'] + (float) $inst->principal_due, 2);
            $grouped[$n]['interest_due'] = round($grouped[$n]['interest_due'] + (float) $inst->interest_due, 2);
            $grouped[$n]['principal_paid'] = round($grouped[$n]['principal_paid'] + (float) $inst->principal_paid, 2);
            $grouped[$n]['interest_paid'] = round($grouped[$n]['interest_paid'] + (float) $inst->interest_paid, 2);
            $grouped[$n]['penalty_due'] = round($grouped[$n]['penalty_due'] + (float) $inst->penalty_due, 2);
            $grouped[$n]['penalty_paid'] = round($grouped[$n]['penalty_paid'] + (float) $inst->penalty_paid, 2);
            // keep earliest due if mixed
            $due = $inst->due_date?->format('Y-m-d');
            if ($due && ($grouped[$n]['due_date'] === null || $due < $grouped[$n]['due_date'])) {
                $grouped[$n]['due_date'] = $due;
            }
        }
        ksort($grouped);

        $rows = [];
        $totPlanP = $totPlanI = $totPaidP = $totPaidI = 0.0;
        foreach ($grouped as $g) {
            $pRem = max(0.0, round($g['principal_due'] - $g['principal_paid'], 2));
            $iRem = max(0.0, round($g['interest_due'] - $g['interest_paid'], 2));
            $status = 'pending';
            if ($pRem <= 0.009 && $iRem <= 0.009 && ($g['principal_due'] + $g['interest_due']) > 0) {
                $status = 'paid';
            } elseif ($g['principal_paid'] + $g['interest_paid'] > 0.009) {
                $status = 'partial';
            }
            $rows[] = [
                ...$g,
                'principal_remaining' => $pRem,
                'interest_remaining' => $iRem,
                'status' => $status,
            ];
            $totPlanP = round($totPlanP + $g['principal_due'], 2);
            $totPlanI = round($totPlanI + $g['interest_due'], 2);
            $totPaidP = round($totPaidP + $g['principal_paid'], 2);
            $totPaidI = round($totPaidI + $g['interest_paid'], 2);
        }

        $committee = [];
        foreach ($loan->committee as $c) {
            $committee[] = [
                'position' => (string) $c->position,
                'name' => (string) ($c->member?->person?->full_name ?? '—'),
            ];
        }

        $profile = OrganizationProfile::query()->first(['legal_name', 'short_name', 'address', 'phone', 'logo_path']);
        $group = $loan->borrower?->group;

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
                'leader_name' => $this->villageLeaderName($group),
            ],
            'loan' => [
                'row_id' => (int) $loan->row_id,
                'id' => (int) $loan->id,
                'loan_number' => $loan->loan_number,
                'status' => (string) $loan->status,
                'product_code' => $loan->product?->code,
                'product_name' => $loan->product?->name,
                'principal_amount' => round((float) $loan->principal_amount, 2),
                'interest_rate' => (float) ($loan->service_rate_total ?? $loan->interest_rate ?? 0),
                'term_months' => (int) $loan->term_months,
                'disbursed_at' => $loan->disbursed_at?->format('Y-m-d'),
                'group_name' => $group?->name,
                'group_address' => $group?->address,
                'village_name' => $group?->village?->name,
                'beneficiaries_count' => $loan->beneficiaries->count(),
            ],
            'committee' => $committee,
            'rows' => array_values($rows),
            'schedule_rows' => array_map(static fn (array $row): array => [
                'installment_number' => (int) $row['installment_number'],
                'due_date' => $row['due_date'],
                'principal_due' => $row['principal_due'],
                'interest_due' => $row['interest_due'],
            ], array_values($rows)),
            'totals' => [
                'plan_principal' => $totPlanP,
                'plan_interest' => $totPlanI,
                'paid_principal' => $totPaidP,
                'paid_interest' => $totPaidI,
                'remaining_principal' => round($totPlanP - $totPaidP, 2),
                'remaining_interest' => round($totPlanI - $totPaidI, 2),
            ],
            'period' => [
                'period_label' => 'Kartu Angsuran · Pinjaman #'.$loan->id,
                'as_of' => now()->toDateString(),
            ],
            'barcode' => BarcodePng::code128((string) $loan->id, 40),
            'qr_code' => BarcodePng::qrCode((string) $loan->id),
            'members' => $this->memberShares($loan),
        ];
    }

    /**
     * Nama pimpinan/kepala desa untuk kolom "Direktur" (legacy kartu_angsuran: $dir).
     * Relasi group.village = OrganizationUnit desa; kolom tidak selalu ter-select pada eager load.
     */
    private function villageLeaderName(?Group $group): string
    {
        $village = $group?->village;
        if ($village === null) {
            return '';
        }

        $leader = $village->getAttribute('leader_name');
        if (! filled($leader) && (int) $village->row_id > 0) {
            $leader = OrganizationUnit::query()
                ->where('type', 'village')
                ->where('row_id', (int) $village->row_id)
                ->value('leader_name');
        }

        return (string) ($leader ?? '');
    }

    /**
     * Kartu angsuran per anggota — realisasi diproporsionalkan dari realisasi kelompok
     * (alokasi anggota / alokasi kelompok × realisasi), mengikuti legacy cetak_kartu_angsuran_anggota.
     *
     * @return array<string, mixed>
     */
    public function buildForMember(Loan $loan, int $memberRowId): array
    {
        $data = $this->build($loan);

        $share = null;
        foreach ($data['members'] as $member) {
            if ((int) $member['member_row_id'] === $memberRowId) {
                $share = $member;
                break;
            }
        }

        if ($share === null) {
            throw new DomainException('Anggota tidak terdaftar sebagai pemanfaat pinjaman ini.');
        }

        $memberRows = [];
        $totPokok = $totJasa = 0.0;
        foreach ($data['rows'] as $row) {
            $pokok = round($share['principal_ratio'] * (float) $row['principal_paid'], 2);
            $jasa = round($share['interest_ratio'] * (float) $row['interest_paid'], 2);
            $planPokok = round($share['principal_ratio'] * (float) $row['principal_due'], 2);
            $planJasa = round($share['interest_ratio'] * (float) $row['interest_due'], 2);
            $totPokok = round($totPokok + $pokok, 2);
            $totJasa = round($totJasa + $jasa, 2);

            $memberRows[] = [
                'installment_number' => (int) $row['installment_number'],
                'due_date' => $row['due_date'],
                'principal_due' => $planPokok,
                'interest_due' => $planJasa,
                'principal_paid' => $pokok,
                'interest_paid' => $jasa,
                'penalty_due' => round($share['principal_ratio'] * (float) $row['penalty_due'], 2),
                'penalty_paid' => round($share['principal_ratio'] * (float) $row['penalty_paid'], 2),
                'principal_remaining' => round(max(0.0, $planPokok - $pokok), 2),
                'interest_remaining' => round(max(0.0, $planJasa - $jasa), 2),
                'status' => $row['status'],
            ];
        }

        $data['member'] = $share;
        $data['member']['paid_principal_total'] = $totPokok;
        $data['member']['paid_interest_total'] = $totJasa;
        $data['member']['principal_remaining_total'] = round($share['allocated_amount'] - $totPokok, 2);
        $data['member']['interest_remaining_total'] = round((float) $share['interest_amount'] - $totJasa, 2);
        $data['member_rows'] = $memberRows;
        $data['barcode'] = BarcodePng::code128((string) $loan->id, 40);
        $data['qr_code'] = BarcodePng::qrCode((string) $loan->id);
        $data['period']['period_label'] = 'Kartu Angsuran Anggota · '.$share['name'];

        return $data;
    }

    /**
     * Porsi alokasi setiap pemanfaat terhadap total alokasi kelompok.
     *
     * @return array<int, array<string, mixed>>
     */
    private function memberShares(Loan $loan): array
    {
        $total = (float) $loan->beneficiaries->sum(fn ($b): float => (float) ($b->allocated_amount ?? 0));
        $principal = (float) $loan->principal_amount;
        if ($total <= 0.0) {
            $total = $principal;
        }
        $interest = round($principal * ((float) ($loan->service_rate_total ?? 0)) / 100, 2);

        $members = [];
        foreach ($loan->beneficiaries as $beneficiary) {
            $allocated = (float) ($beneficiary->allocated_amount ?? 0);
            $ratio = $total > 0.0 ? $allocated / $total : 0.0;
            $members[] = [
                'row_id' => (int) $beneficiary->row_id,
                'member_row_id' => (int) $beneficiary->member_row_id,
                'member_id' => $beneficiary->member?->id,
                'member_number' => $beneficiary->member?->member_number,
                'name' => (string) ($beneficiary->member?->person?->full_name ?? '—'),
                'phone' => (string) ($beneficiary->member?->person?->phone ?? ''),
                'allocated_amount' => round($allocated, 2),
                'principal_ratio' => $ratio,
                'interest_ratio' => $ratio,
                'interest_amount' => round($interest * $ratio, 2),
                'written_off' => $beneficiary->isWrittenOff(),
            ];
        }

        return $members;
    }
}
