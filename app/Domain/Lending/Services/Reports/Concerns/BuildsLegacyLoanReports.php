<?php

declare(strict_types=1);

namespace App\Domain\Lending\Services\Reports\Concerns;

use App\Domain\Membership\Models\OrganizationProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Helper bersama untuk laporan paritas legacy `perkembangan_piutang/*`.
 *
 * Semua data dibaca dari tabel modern shard (`loans`, `loan_installments`,
 * `loan_payments`, `loan_payment_allocations`, `loan_borrowers`,
 * `loan_beneficiaries`, `groups`, `organization_units`, dst.) — bukan tabel legacy.
 */
trait BuildsLegacyLoanReports
{
    /**
     * Status pinjaman aktif yang dipakai laporan legacy (A / W).
     *
     * @var list<string>
     */
    private const LEGACY_ACTIVE_STATUSES = ['active', 'disbursed', 'write_off_pending'];

    /**
     * @return array{legal_name: string, short_name: ?string, district_name: string, regency_name: string, registration_number: string, address: string, phone: string, logo_url: ?string, email: string}
     */
    protected function identity(): array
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
            'email' => (string) ($profile?->email ?? ''),
        ];
    }

    /**
     * Label "Bulan {nama} {tahun}" untuk judul laporan legacy.
     */
    protected function periodLabel(int $year, int $month): string
    {
        $names = $this->monthNames();

        return ($names[$month] ?? "Bulan {$month}").' '.$year;
    }

    /**
     * @return array<int, string>
     */
    protected function monthNames(): array
    {
        return [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
    }

    /**
     * Daftar produk pinjaman (JPP) milik tenant, opsional difilter kode produk.
     *
     * @return Collection<int, object>
     */
    protected function products(int $tenantId, ?string $productCode = null): Collection
    {
        $query = DB::connection('tenant')
            ->table('loan_products')
            ->where('tenant_id', $tenantId)
            ->orderBy('code');

        if ($productCode !== null && $productCode !== '' && $productCode !== 'all') {
            $query->where('code', $productCode);
        }

        return $query->get(['row_id', 'code', 'name', 'interest_method']);
    }

    /**
     * Query dasar pinjaman kelompok (loan_borrowers.group_row_id tidak null)
     * dengan join relasi kelompok, desa, dan data ketua.
     */
    protected function groupLoansBase(int $tenantId, string $asOf): Builder
    {
        return DB::connection('tenant')
            ->table('loans as l')
            ->join('loan_borrowers as b', function ($j): void {
                $j->on('b.tenant_id', '=', 'l.tenant_id')
                    ->on('b.loan_row_id', '=', 'l.row_id');
            })
            ->join('groups as g', function ($j): void {
                $j->on('g.tenant_id', '=', 'b.tenant_id')
                    ->on('g.row_id', '=', 'b.group_row_id');
            })
            ->leftJoin('organization_units as v', function ($j): void {
                $j->on('v.tenant_id', '=', 'g.tenant_id')
                    ->on('v.row_id', '=', 'g.organization_unit_row_id');
            })
            ->leftJoinSub($this->ketuaOfficerSub($tenantId, $asOf), 'go', function ($j): void {
                $j->on('go.group_row_id', '=', 'g.row_id');
            })
            ->leftJoin('members as km', function ($j): void {
                $j->on('km.tenant_id', '=', 'g.tenant_id')
                    ->on('km.row_id', '=', 'go.member_row_id');
            })
            ->leftJoin('people as kp', function ($j): void {
                $j->on('kp.tenant_id', '=', 'km.tenant_id')
                    ->on('kp.row_id', '=', 'km.person_row_id');
            })
            ->leftJoinSub($this->beneficiaryCountSub($tenantId), 'bc', function ($j): void {
                $j->on('bc.loan_row_id', '=', 'l.row_id');
            })
            ->where('l.tenant_id', $tenantId)
            ->whereNotNull('b.group_row_id');
    }

    /**
     * Sub-query: hitung pemanfaat nyata (baris `loan_beneficiaries`) per pinjaman.
     */
    protected function beneficiaryCountSub(int $tenantId): Builder
    {
        return DB::connection('tenant')
            ->table('loan_beneficiaries')
            ->where('tenant_id', $tenantId)
            ->groupBy('loan_row_id')
            ->selectRaw('loan_row_id, COUNT(*) as members_count');
    }

    /**
     * Sub-query: satu baris petugas ketua per kelompok (yang paling awal diangkat).
     */
    protected function ketuaOfficerSub(int $tenantId, string $asOf): Builder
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

    /**
     * Agregat pembayaran (allocations) per pinjaman s.d. tanggal tertentu.
     *
     * @param  list<int>  $loanRowIds
     * @return Collection<string, object>
     */
    protected function allocationTotals(int $tenantId, array $loanRowIds, string $asOf): Collection
    {
        if ($loanRowIds === []) {
            return collect();
        }

        return DB::connection('tenant')
            ->table('loan_payment_allocations as a')
            ->join('loan_payments as p', function ($j): void {
                $j->on('p.tenant_id', '=', 'a.tenant_id')
                    ->on('p.row_id', '=', 'a.payment_row_id');
            })
            ->where('a.tenant_id', $tenantId)
            ->whereIn('p.loan_row_id', $loanRowIds)
            ->where('p.paid_at', '<=', $asOf.' 23:59:59')
            ->groupBy('p.loan_row_id')
            ->selectRaw("p.loan_row_id, SUM(CASE WHEN a.component = 'principal' THEN a.amount ELSE 0 END) as sum_pokok")
            ->selectRaw("SUM(CASE WHEN a.component = 'interest' THEN a.amount ELSE 0 END) as sum_jasa")
            ->get()
            ->keyBy('loan_row_id');
    }

    /**
     * Agregat jadwal angsuran per pinjaman: target (jatuh tempo <= asOf) & total.
     *
     * @param  list<int>  $loanRowIds
     * @return Collection<string, object>
     */
    protected function installmentTotals(int $tenantId, array $loanRowIds, string $asOf): Collection
    {
        if ($loanRowIds === []) {
            return collect();
        }

        return DB::connection('tenant')
            ->table('loan_installments')
            ->where('tenant_id', $tenantId)
            ->whereIn('loan_row_id', $loanRowIds)
            ->groupBy('loan_row_id')
            ->selectRaw('loan_row_id')
            ->selectRaw('SUM(principal_due) as total_pokok')
            ->selectRaw('SUM(interest_due) as total_jasa')
            ->selectRaw('SUM(CASE WHEN due_date <= ? THEN principal_due ELSE 0 END) as target_pokok', [$asOf])
            ->selectRaw('SUM(CASE WHEN due_date <= ? THEN interest_due ELSE 0 END) as target_jasa', [$asOf])
            ->selectRaw('MIN(CASE WHEN due_date <= ? THEN due_date END) as first_due', [$asOf])
            ->get()
            ->keyBy('loan_row_id');
    }
}
