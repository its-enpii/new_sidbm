<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Services;

use App\Domain\Features\Services\FeatureAccessService;
use App\Domain\Notifications\Contracts\QuotaChecker;
use App\Domain\Notifications\Models\WhatsappMessage;
use App\Services\TenantSettingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Menegakkan kuota pengiriman WhatsApp per tenant dengan periode fleksibel.
 *
 * Kuota dikonfigurasi melalui `tenant_settings`:
 *  - whatsapp.quota_period  ('daily' | 'weekly' | 'monthly', default 'daily')
 *  - whatsapp.quota_limit   (integer, 0 = unlimited)
 *  - whatsapp.quota_tier    (default 'standard')
 *
 * Pengaturan lama tetap didukung sebagai fallback:
 *  - whatsapp.daily_quota   (default 100)
 *  - whatsapp.monthly_quota (default 2500)
 */
final class WhatsappQuotaService implements QuotaChecker
{
    public const KEY_DAILY_QUOTA = 'whatsapp.daily_quota';

    public const KEY_MONTHLY_QUOTA = 'whatsapp.monthly_quota';

    public const KEY_QUOTA_PERIOD = 'whatsapp.quota_period';

    public const KEY_QUOTA_LIMIT = 'whatsapp.quota_limit';

    public const KEY_QUOTA_TIER = 'whatsapp.quota_tier';

    public const PERIOD_DAILY = 'daily';

    public const PERIOD_WEEKLY = 'weekly';

    public const PERIOD_MONTHLY = 'monthly';

    public const DEFAULT_DAILY_QUOTA = 100;

    public const DEFAULT_MONTHLY_QUOTA = 2500;

    public const DEFAULT_WEEKLY_QUOTA = 500;

    public const DEFAULT_PERIOD = self::PERIOD_DAILY;

    public const DEFAULT_TIER = 'standard';

    /** @var list<string> */
    public const PERIODS = [self::PERIOD_DAILY, self::PERIOD_WEEKLY, self::PERIOD_MONTHLY];

    /** @var list<array{key:string,label:string,description:string,additional_daily:int,additional_monthly:int,tier:string}> */
    private const PACKAGES = [
        [
            'key' => 'starter',
            'label' => 'Paket Starter',
            'description' => 'Tambahan 500 pesan per bulan untuk kebutuhan harian.',
            'additional_daily' => 20,
            'additional_monthly' => 500,
            'tier' => 'starter',
        ],
        [
            'key' => 'business',
            'label' => 'Paket Bisnis',
            'description' => 'Tambahan 2.000 pesan per bulan untuk operasional padat.',
            'additional_daily' => 80,
            'additional_monthly' => 2000,
            'tier' => 'business',
        ],
        [
            'key' => 'unlimited',
            'label' => 'Paket Unlimited',
            'description' => 'Kapasitas tanpa batas untuk lembaga besar.',
            'additional_daily' => 0,
            'additional_monthly' => 0,
            'tier' => 'unlimited',
        ],
    ];

    public function __construct(
        private TenantSettingService $settings,
        private TenantContext $context,
        private FeatureAccessService $features,
    ) {}

    public function getDailyLimit(int $tenantId): int
    {
        return max(0, (int) $this->setting(self::KEY_DAILY_QUOTA, self::DEFAULT_DAILY_QUOTA));
    }

    public function getMonthlyLimit(int $tenantId): int
    {
        return max(0, (int) $this->setting(self::KEY_MONTHLY_QUOTA, self::DEFAULT_MONTHLY_QUOTA));
    }

    public function getWeeklyLimit(int $tenantId): int
    {
        return max(0, (int) $this->setting(self::KEY_DAILY_QUOTA, self::DEFAULT_WEEKLY_QUOTA));
    }

    public function getPeriod(int $tenantId): string
    {
        $period = (string) $this->setting(self::KEY_QUOTA_PERIOD, self::DEFAULT_PERIOD);

        return in_array($period, self::PERIODS, true) ? $period : self::DEFAULT_PERIOD;
    }

    /**
     * Batas efektif untuk periode aktif: base produk lisensi + Σ add-on
     * pesan aktif (`FeatureAccessService`). Tanpa entitlement, jatuh ke
     * konfigurasi tenant lama (kompatibilitas: paket upgrade & setting).
     */
    public function getPeriodLimit(int $tenantId): int
    {
        $raw = $this->setting(self::KEY_QUOTA_LIMIT, null);

        if ($raw !== null && $raw !== '') {
            return max(0, (int) $raw);
        }

        $period = $this->getPeriod($tenantId);
        $entitlement = $this->features->messageQuota($tenantId);

        if ($entitlement > 0) {
            return $entitlement;
        }

        return match ($period) {
            self::PERIOD_MONTHLY => $this->getMonthlyLimit($tenantId),
            self::PERIOD_WEEKLY => self::DEFAULT_WEEKLY_QUOTA,
            default => $this->getDailyLimit($tenantId),
        };
    }

    public function getTier(int $tenantId): string
    {
        $tier = (string) $this->setting(self::KEY_QUOTA_TIER, self::DEFAULT_TIER);

        return $tier !== '' ? $tier : self::DEFAULT_TIER;
    }

    public function isUnlimited(int $tenantId): bool
    {
        return $this->getTier($tenantId) === 'unlimited';
    }

    public function periodLabel(string $period): string
    {
        return match ($period) {
            self::PERIOD_WEEKLY => 'Mingguan',
            self::PERIOD_MONTHLY => 'Bulanan',
            default => 'Harian',
        };
    }

    public function getUsageToday(int $tenantId): int
    {
        return $this->countMessages(
            $tenantId,
            CarbonImmutable::today()->startOfDay(),
            CarbonImmutable::today()->endOfDay(),
        );
    }

    public function getUsageThisMonth(int $tenantId): int
    {
        $now = CarbonImmutable::now();

        return $this->countMessages($tenantId, $now->startOfMonth(), $now->endOfMonth());
    }

    public function getUsageThisWeek(int $tenantId): int
    {
        $now = CarbonImmutable::now();

        return $this->countMessages($tenantId, $now->startOfWeek(), $now->endOfWeek());
    }

    public function getPeriodUsage(int $tenantId, string $period): int
    {
        $now = CarbonImmutable::now();

        return match ($period) {
            self::PERIOD_WEEKLY => $this->countMessages($tenantId, $now->startOfWeek(), $now->endOfWeek()),
            self::PERIOD_MONTHLY => $this->countMessages($tenantId, $now->startOfMonth(), $now->endOfMonth()),
            default => $this->countMessages(
                $tenantId,
                CarbonImmutable::today()->startOfDay(),
                CarbonImmutable::today()->endOfDay(),
            ),
        };
    }

    /**
     * @return array{allowed:bool,reason:?string,period:string,period_label:string,limit:int,used:int,remaining:int}
     */
    public function canSend(int $tenantId, int $count = 1): array
    {
        $count = max(1, $count);
        $period = $this->getPeriod($tenantId);
        $limit = $this->getPeriodLimit($tenantId);
        $unlimited = $this->isUnlimited($tenantId);

        if ($unlimited || $limit <= 0) {
            return [
                'allowed' => true,
                'reason' => null,
                'period' => $period,
                'period_label' => $this->periodLabel($period),
                'limit' => $limit,
                'used' => $this->getPeriodUsage($tenantId, $period),
                'remaining' => -1,
            ];
        }

        $used = $this->getPeriodUsage($tenantId, $period);
        $remaining = max(0, $limit - $used);

        if (($used + $count) > $limit) {
            return [
                'allowed' => false,
                'reason' => sprintf(
                    'Kuota %s WhatsApp telah tercapai (%d/%d pesan). Silakan ajukan upgrade kapasitas kepada administrator layanan.',
                    $this->periodLabel($period),
                    $used,
                    $limit,
                ),
                'period' => $period,
                'period_label' => $this->periodLabel($period),
                'limit' => $limit,
                'used' => $used,
                'remaining' => $remaining,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'period' => $period,
            'period_label' => $this->periodLabel($period),
            'limit' => $limit,
            'used' => $used,
            'remaining' => $remaining,
        ];
    }

    public function recordMessage(
        int $tenantId,
        string $phone,
        string $content,
        string $type,
        string $status,
        ?string $error = null,
        ?int $instanceId = null,
    ): WhatsappMessage {
        /** @var WhatsappMessage $message */
        $message = new WhatsappMessage;

        // Explicit tenant_id keeps the audit trail intact even when the record is
        // created from a queued job whose tenant context was already resolved.
        $message->forceFill([
            'tenant_id' => $tenantId,
            'instance_id' => $instanceId,
            'phone_number' => $this->truncate($phone, 30),
            'message_type' => in_array($type, [
                WhatsappMessage::TYPE_TEXT,
                WhatsappMessage::TYPE_BILLING_NOTICE,
                WhatsappMessage::TYPE_INSTALLMENT_RECEIPT,
                WhatsappMessage::TYPE_TEST,
            ], true) ? $type : WhatsappMessage::TYPE_TEXT,
            'content' => $content,
            'status' => in_array($status, [
                WhatsappMessage::STATUS_SENT,
                WhatsappMessage::STATUS_PENDING,
                WhatsappMessage::STATUS_FAILED,
            ], true) ? $status : WhatsappMessage::STATUS_SENT,
            'error_message' => $error,
        ])->save();

        return $message;
    }

    /**
     * @return array{limit:int,period:string,period_label:string,tier:string,unlimited:bool}
     */
    public function configureQuota(int $tenantId, int $limit, string $period, ?string $tier = 'custom'): array
    {
        $limit = max(0, $limit);
        $period = in_array($period, self::PERIODS, true) ? $period : self::DEFAULT_PERIOD;
        $tier = ($tier !== null && $tier !== '') ? $tier : 'custom';

        $this->settings->set(self::KEY_QUOTA_LIMIT, $limit, 'int');
        $this->settings->set(self::KEY_QUOTA_PERIOD, $period, 'string');
        $this->settings->set(self::KEY_QUOTA_TIER, $tier, 'string');

        $this->settings->flush();

        return [
            'limit' => $limit,
            'period' => $period,
            'period_label' => $this->periodLabel($period),
            'tier' => $tier,
            'unlimited' => $tier === 'unlimited' || $limit <= 0,
        ];
    }

    /**
     * @return array{
     *     period:string,
     *     period_label:string,
     *     limit:int,
     *     used:int,
     *     remaining:int,
     *     percentage:int,
     *     daily_limit:int,
     *     daily_used:int,
     *     daily_remaining:int,
     *     monthly_limit:int,
     *     monthly_used:int,
     *     monthly_remaining:int,
     *     tier:string,
     *     unlimited:bool,
     *     packages:list<array{key:string,label:string,description:string,additional_daily:int,additional_monthly:int,tier:string}>
     * }
     */
    public function summary(int $tenantId): array
    {
        $unlimited = $this->isUnlimited($tenantId);
        $period = $this->getPeriod($tenantId);
        $limit = $this->getPeriodLimit($tenantId);
        $used = $this->getPeriodUsage($tenantId, $period);

        // Kuota dianggap tanpa batas bila tier unlimited atau batas periode <= 0.
        $effectivelyUnlimited = $unlimited || $limit <= 0;
        $remaining = $effectivelyUnlimited ? -1 : max(0, $limit - $used);
        $percentage = $effectivelyUnlimited || $limit <= 0
            ? 0
            : (int) min(100, round(($used / $limit) * 100));

        $dailyLimit = $this->getDailyLimit($tenantId);
        $dailyUsed = $this->getUsageToday($tenantId);
        $monthlyLimit = $this->getMonthlyLimit($tenantId);
        $monthlyUsed = $this->getUsageThisMonth($tenantId);

        return [
            'period' => $period,
            'period_label' => $this->periodLabel($period),
            'limit' => $limit,
            'used' => $used,
            'remaining' => $remaining,
            'percentage' => $percentage,
            'daily_limit' => $dailyLimit,
            'daily_used' => $dailyUsed,
            'daily_remaining' => $unlimited || $dailyLimit <= 0 ? -1 : max(0, $dailyLimit - $dailyUsed),
            'monthly_limit' => $monthlyLimit,
            'monthly_used' => $monthlyUsed,
            'monthly_remaining' => $unlimited || $monthlyLimit <= 0 ? -1 : max(0, $monthlyLimit - $monthlyUsed),
            'tier' => $this->getTier($tenantId),
            'unlimited' => $effectivelyUnlimited,
            'packages' => self::PACKAGES,
        ];
    }

    /**
     * Terapkan paket upgrade kuota. Untuk paket 'unlimited' limit diset menjadi 0
     * yang direpresentasikan sebagai unlimited.
     *
     * @return array{daily_limit:int,monthly_limit:int,tier:string}
     */
    public function upgrade(string $packageKey, int $tenantId): array
    {
        $package = $this->findPackage($packageKey);
        if ($package === null) {
            throw new \InvalidArgumentException('Paket upgrade kuota tidak dikenal: '.$packageKey);
        }

        if ($package['tier'] === 'unlimited') {
            $this->settings->set(self::KEY_DAILY_QUOTA, 0, 'int');
            $this->settings->set(self::KEY_MONTHLY_QUOTA, 0, 'int');
            $this->settings->set(self::KEY_QUOTA_LIMIT, 0, 'int');
            $this->settings->set(self::KEY_QUOTA_TIER, 'unlimited', 'string');
            $this->settings->flush();

            return ['daily_limit' => 0, 'monthly_limit' => 0, 'tier' => 'unlimited'];
        }

        $newDaily = $this->getDailyLimit($tenantId) + (int) $package['additional_daily'];
        $newMonthly = $this->getMonthlyLimit($tenantId) + (int) $package['additional_monthly'];

        $this->settings->set(self::KEY_DAILY_QUOTA, $newDaily, 'int');
        $this->settings->set(self::KEY_MONTHLY_QUOTA, $newMonthly, 'int');
        $this->settings->set(self::KEY_QUOTA_TIER, (string) $package['tier'], 'string');
        $this->settings->flush();

        return [
            'daily_limit' => $newDaily,
            'monthly_limit' => $newMonthly,
            'tier' => (string) $package['tier'],
        ];
    }

    /**
     * @return array{key:string,label:string,description:string,additional_daily:int,additional_monthly:int,tier:string}|null
     */
    public function findPackage(string $packageKey): ?array
    {
        foreach (self::PACKAGES as $package) {
            if ($package['key'] === $packageKey) {
                return $package;
            }
        }

        return null;
    }

    /**
     * @return list<array{key:string,label:string,description:string,additional_daily:int,additional_monthly:int,tier:string}>
     */
    public function packages(): array
    {
        return self::PACKAGES;
    }

    private function countMessages(int $tenantId, CarbonImmutable $from, CarbonImmutable $to): int
    {
        try {
            return (int) WhatsappMessage::query()
                ->where('tenant_id', $tenantId)
                ->where('status', WhatsappMessage::STATUS_SENT)
                ->whereBetween('created_at', [$from, $to])
                ->count();
        } catch (\Throwable $e) {
            Log::warning('WhatsApp quota usage lookup failed', [
                'tenant_id' => $tenantId,
                'error' => $e->getMessage(),
            ]);

            return 0;
        }
    }

    private function setting(string $key, mixed $default): mixed
    {
        try {
            if (! $this->context->isInitialized()) {
                return $default;
            }

            $value = $this->settings->get($key, null);

            return $value ?? $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    private function truncate(string $value, int $length): string
    {
        return mb_substr($value, 0, $length);
    }
}
