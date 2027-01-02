<?php

declare(strict_types=1);

namespace App\Services\Control;

use App\Domain\Features\Services\FeatureAccessService;
use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Models\Platform\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ControlLicenseRenewalService
{
    public function __construct(
        private ControlAuditLogger $audit,
        private FeatureAccessService $features,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{license: License, renewed_from: string, periods: int, billing_cycle: string}
     */
    public function renew(Tenant $tenant, array $data): array
    {
        $licenseId = $this->selectLicenseId($tenant, $data);
        $periods = $this->resolvePeriods($data);

        $result = DB::connection('platform')->transaction(function () use ($tenant, $data, $licenseId, $periods): array {
            $license = License::query()
                ->where('tenant_id', (int) $tenant->row_id)
                ->lockForUpdate()
                ->find($licenseId);

            if ($license === null) {
                throw new NotFoundHttpException('Lisensi tenant tidak ditemukan.');
            }

            $cycle = $this->resolveCycle($data, $license);
            $now = CarbonImmutable::now();
            $from = $this->effectiveStart($license, $now);
            $expiresAt = $from;

            for ($index = 0; $index < $periods; $index++) {
                $expiresAt = $cycle === LicenseProduct::CYCLE_ANNUAL
                    ? $expiresAt->addYearNoOverflow()
                    : $expiresAt->addMonthNoOverflow();
            }

            $renewedFrom = $from->toIso8601String();

            $license->forceFill([
                'billing_cycle' => $cycle,
                'is_active' => true,
                'started_at' => $license->started_at ?? $now,
                'expires_at' => $expiresAt,
            ])->save();

            $fresh = $license->fresh() ?? $license;
            $expiresAtIso = $fresh->expires_at?->toIso8601String();

            $this->audit->recordInTransaction(
                'license.renew',
                $tenant,
                License::class,
                (int) $fresh->row_id,
                sprintf('Lisensi #%d diperpanjang %d siklus %s.', (int) $fresh->row_id, $periods, $cycle),
                [
                    'license_id' => (int) $fresh->row_id,
                    'application_id' => $fresh->application_id !== null ? (int) $fresh->application_id : null,
                    'periods' => $periods,
                    'billing_cycle' => $cycle,
                    'renewed_from' => $renewedFrom,
                    'expires_at' => $expiresAtIso,
                    'reason' => isset($data['reason']) ? (string) $data['reason'] : null,
                ],
            );

            return [
                'license' => $fresh,
                'renewed_from' => $renewedFrom,
                'periods' => $periods,
                'billing_cycle' => $cycle,
            ];
        });

        $this->features->flush();

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function selectLicenseId(Tenant $tenant, array $data): int
    {
        $tenantId = (int) $tenant->row_id;

        if (isset($data['license_id']) && $data['license_id'] !== '') {
            $licenseId = (int) $data['license_id'];
            $exists = License::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($licenseId)
                ->exists();

            if (! $exists) {
                throw new NotFoundHttpException('Lisensi tenant tidak ditemukan.');
            }

            return $licenseId;
        }

        if (isset($data['application_id']) && $data['application_id'] !== '') {
            $licenseId = License::query()
                ->where('tenant_id', $tenantId)
                ->where('application_id', (int) $data['application_id'])
                ->orderBy('row_id')
                ->value('row_id');

            if ($licenseId === null) {
                throw new NotFoundHttpException('Lisensi aplikasi untuk tenant tidak ditemukan.');
            }

            return (int) $licenseId;
        }

        $licenses = License::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('row_id')
            ->get(['row_id']);

        if ($licenses->isEmpty()) {
            throw new NotFoundHttpException('Tenant belum memiliki lisensi.');
        }

        if ($licenses->count() > 1) {
            throw new InvalidArgumentException('license_id atau application_id wajib diisi untuk tenant dengan lebih dari satu lisensi.');
        }

        return (int) $licenses->first()->row_id;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolvePeriods(array $data): int
    {
        $periods = isset($data['periods']) ? (int) $data['periods'] : 1;

        if ($periods < 1 || $periods > 60) {
            throw new InvalidArgumentException('Jumlah periode harus antara 1 dan 60.');
        }

        return $periods;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCycle(array $data, License $license): string
    {
        $cycle = $data['billing_cycle'] ?? null;

        if ($cycle === null || $cycle === '') {
            $cycle = $license->billing_cycle;
        }

        if (! in_array($cycle, LicenseProduct::CYCLES, true)) {
            $cycle = LicenseProduct::CYCLE_MONTHLY;
        }

        return (string) $cycle;
    }

    private function effectiveStart(License $license, CarbonImmutable $now): CarbonImmutable
    {
        if ($license->expires_at !== null && $license->expires_at->isFuture()) {
            return $license->expires_at instanceof \DateTimeInterface
                ? CarbonImmutable::instance($license->expires_at)
                : CarbonImmutable::parse((string) $license->expires_at);
        }

        return $now;
    }
}
