<?php

declare(strict_types=1);

namespace App\Domain\Features\Services;

use App\Models\Platform\Bundle;
use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantBundle;
use App\Services\PlatformSettingService;
use App\Support\Applications\ApplicationSchema;
use App\Support\Features\PlanFeatureRegistry;
use App\Tenancy\TenantContext;
use Throwable;

/**
 * Single source of truth for feature availability across platform and tenants.
 *
 * BRIEF-f17-w3: gerbang fitur berpindah dari plan (`plans`/`subscriptions`)
 * ke LISENSI + BUNDLE. `plans`/`subscriptions` TIDAK lagi dibaca di sini.
 *
 * Hierarki resolusi (urut):
 *   1. Kill-switch global `platform_settings('ai.enabled') === false` → false
 *      (khusus token `ai`).
 *   2. Override eksplisit tenant (`tenants.ai_enabled` untuk bool; nilai di
 *      shard `tenant_settings` untuk limit/period) → pakai itu.
 *   3. Sumber dasar:
 *      - Modul inti + modul lain non-add-on → LISENSI valid
 *        (`licenses`: tenant cocok + `is_active = 1` + `expires_at > now()`).
 *        Satu lisensi per tenant menaungi SEMUA aplikasinya, jadi
 *        `application_id` tidak ikut difilter.
 *      - Add-on (`ai`, `whatsapp_gateway`) → BUNDLE aktif
 *        (`tenant_bundles` + `bundles`: `status = 'active'`, `ends_at > now()`,
 *        tenant + aplikasi ini, bundle masih `is_active`).
 *   4. Tidak ada apa pun → fail-closed (bool false; limit 0).
 *
 * Klasifikasi inti vs add-on dibaca dari registry `config('plan_features')`
 * (grup `Add-on Berbayar`). Registry tetap dipakai sebagai daftar token.
 */
final class FeatureAccessService
{
    /** Grup registry untuk token add-on (jalur bundle). */
    private const ADDON_GROUP = 'Add-on Berbayar';

    /** Token add-on yang dikenal (fallback bila registry tak memuat grup). */
    private const ADDON_TOKENS = ['ai', 'whatsapp_gateway'];

    /** @var array<string, bool> */
    private array $cache = [];

    /** @var array<string, int> */
    private array $limitCache = [];

    /** @var array<string, string> */
    private array $periodCache = [];

    public function __construct(
        private readonly PlatformSettingService $platformSettings,
        private readonly TenantContext $tenantContext,
    ) {}

    public function aiEnabled(?int $tenantRowId = null): bool
    {
        return $this->enabled('ai', $tenantRowId);
    }

    public function enabled(string $feature, ?int $tenantRowId = null): bool
    {
        $feature = PlanFeatureRegistry::canonicalToken($feature);
        $tenantIdKey = $tenantRowId ?? ($this->tenantContext->isInitialized() ? $this->tenantContext->id() : 'none');
        $cacheKey = "{$feature}|{$tenantIdKey}";

        if (array_key_exists($cacheKey, $this->cache)) {
            return $this->cache[$cacheKey];
        }

        return $this->cache[$cacheKey] = match (true) {
            $feature === 'ai' => $this->resolveAi($tenantRowId),
            $this->isAddonToken($feature) => $this->resolveBundle($feature, $tenantRowId),
            default => $this->resolveLicense($tenantRowId),
        };
    }

    /**
     * Kapasitas efektif sebuah token.
     *
     * WhatsApp:
     *   - `whatsapp_message_quota` = base produk lisensi
     *     (`base_whatsapp_message_quota`) + Σ (quantity × message_quota) bundle
     *     `whatsapp_messages` aktif.
     *   - `whatsapp_instance_limit` = base produk
     *     (`base_whatsapp_instance_limit`) + Σ (quantity × instance_limit)
     *     bundle `whatsapp_instances` aktif.
     *   - Token lama `whatsapp_quota_limit` → kuota pesan efektif.
     *
     * Token lain → 0. Fail-closed: tanpa tenant → 0.
     */
    public function limit(string $token, ?int $tenantRowId = null): int
    {
        $token = PlanFeatureRegistry::canonicalToken($token);
        $tenantIdKey = $tenantRowId ?? ($this->tenantContext->isInitialized() ? $this->tenantContext->id() : 'none');
        $cacheKey = "{$token}|{$tenantIdKey}";

        if (array_key_exists($cacheKey, $this->limitCache)) {
            return $this->limitCache[$cacheKey];
        }

        return $this->limitCache[$cacheKey] = max(0, $this->effectiveCapacity($token, $tenantRowId));
    }

    /** Kuota pesan WhatsApp efektif (base lisensi + add-on pesan). */
    public function messageQuota(?int $tenantRowId = null): int
    {
        return $this->limit('whatsapp_message_quota', $tenantRowId);
    }

    /** Jumlah instance WhatsApp yang diizinkan (base lisensi + add-on instance). */
    public function instanceLimit(?int $tenantRowId = null): int
    {
        return $this->limit('whatsapp_instance_limit', $tenantRowId);
    }

    /**
     * Ringkasan kapasitas WhatsApp efektif untuk UI/telemetri.
     *
     * @return array{base_message_quota:int,message_addon_quota:int,message_quota:int,base_instance_limit:int,instance_addon_limit:int,instance_limit:int,period:?string}
     */
    public function whatsappCapacity(?int $tenantRowId = null): array
    {
        $product = $this->activeLicenseProduct($tenantRowId);

        return [
            'base_message_quota' => max(0, (int) ($product?->base_whatsapp_message_quota ?? 0)),
            'message_addon_quota' => $this->sumActiveBundleCapacity(Bundle::KIND_WHATSAPP_MESSAGES, $tenantRowId),
            'message_quota' => $this->messageQuota($tenantRowId),
            'base_instance_limit' => max(0, (int) ($product?->base_whatsapp_instance_limit ?? 0)),
            'instance_addon_limit' => $this->sumActiveBundleCapacity(Bundle::KIND_WHATSAPP_INSTANCES, $tenantRowId),
            'instance_limit' => $this->instanceLimit($tenantRowId),
            'period' => $this->period('whatsapp_message_quota', $tenantRowId) ?? 'monthly',
        ];
    }

    /**
     * Periode kuota pesan (`daily|weekly|monthly`) dari bundle pesan aktif.
     *
     * Fail-closed: tanpa bundle aktif / periode tidak sah → null.
     */
    public function period(string $token, ?int $tenantRowId = null): ?string
    {
        $token = PlanFeatureRegistry::canonicalToken($token);
        $tenantIdKey = $tenantRowId ?? ($this->tenantContext->isInitialized() ? $this->tenantContext->id() : 'none');
        $cacheKey = "{$token}|{$tenantIdKey}";

        if (array_key_exists($cacheKey, $this->periodCache)) {
            return $this->periodCache[$cacheKey];
        }

        if (! str_starts_with($token, 'whatsapp_')) {
            return $this->periodCache[$cacheKey] = null;
        }

        $period = $this->activeBundle(Bundle::KIND_WHATSAPP_MESSAGES, $tenantRowId)?->quota_period;

        return $this->periodCache[$cacheKey] = is_string($period) && in_array($period, Bundle::PERIODS, true)
            ? $period
            : null;
    }

    /**
     * Apakah tenant memiliki LISENSI valid.
     *
     * Valid = `licenses.tenant_id` cocok + `is_active = 1` +
     * `expires_at > now()`. Satu tenant dapat memiliki satu lisensi per
     * aplikasi; baris lama tanpa `application_id` tetap berlaku sebagai
     * lisensi lintas-aplikasi.
     *
     * Fail-closed: tanpa tenant / tanpa lisensi valid / error skema → false.
     */
    public function resolveLicense(?int $tenantRowId = null): bool
    {
        $tenant = $this->resolveTenant($tenantRowId);
        if ($tenant === null) {
            return false;
        }

        try {
            return License::query()
                ->where('tenant_id', (int) $tenant->row_id)
                ->where('is_active', true)
                ->whereNotNull('expires_at')
                ->where('expires_at', '>', now())
                ->get(['row_id', 'application_id'])
                ->contains(fn (License $license): bool => ! $this->isPlatformServiceLicense($license));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * DEFENSIF: lisensi untuk aplikasi layanan platform (`holding`/`website`)
     * tidak pernah menentukan akses — keduanya fasilitas tambahan tanpa
     * billing, bukan produk berbayar. Baris semacam itu tidak seharusnya ada.
     */
    private function isPlatformServiceLicense(License $license): bool
    {
        if ($license->application_id === null) {
            return false;
        }

        return ApplicationSchema::isPlatformServiceApplicationId((int) $license->application_id);
    }

    /**
     * Apakah tenant memiliki BUNDLE aktif yang menaungi token add-on.
     *
     * Bundle aktif = `tenant_bundles.status = 'active'`, `ends_at > now()`,
     * `tenant_id` + `application_id` = aplikasi ini, dan bundle katalog masih
     * `is_active`.
     *
     * `ai` → kind `ai` (on/off, TANPA kuota); `whatsapp_gateway` → kind
     * `whatsapp`. Token add-on lain tak dikenal → false (fail-closed).
     */
    public function resolveBundle(string $token, ?int $tenantRowId = null): bool
    {
        $kind = $this->bundleKindForToken(PlanFeatureRegistry::canonicalToken($token));
        if ($kind === null) {
            return false;
        }

        return $this->activeBundle($kind, $tenantRowId) !== null;
    }

    public function flush(): void
    {
        $this->cache = [];
        $this->limitCache = [];
        $this->periodCache = [];
    }

    /**
     * Resolves AI feature flag based on strict hierarchy:
     * 1. Master kill-switch in platform_settings ('ai.enabled') === false -> false
     * 2. Explicit tenant override in tenants.ai_enabled: true -> true, false -> false
     * 3. Default saat NULL: warisi `tenant->is_training_mode` - training=1 ->
     *    AKTIF; produksi (non-training) -> bundle `ai` aktif (fail-closed).
     * 4. No tenant / invalid tenant -> false (fail-closed)
     *
     * Bundle `ai` hanya on/off — TIDAK ada kuota AI.
     */
    private function resolveAi(?int $tenantRowId): bool
    {
        // 1. Master platform kill-switch (default true)
        $masterEnabled = (bool) $this->platformSettings->get('ai.enabled', true);
        if (! $masterEnabled) {
            return false;
        }

        $tenant = $this->resolveTenant($tenantRowId);
        if ($tenant === null) {
            return false;
        }

        // 2. Explicit tenant override (nullable tri-state)
        $override = $tenant->aiEnabledExplicit();
        if ($override !== null) {
            return $override;
        }

        // 3. Default saat NULL (`docs/ai-assistant-project-guide.md` §7.1):
        //    training = fase pra-penagihan -> AKTIF.
        if ($tenant->is_training_mode === true) {
            return true;
        }

        // 3b. Tenant produksi -> bundle `ai` aktif (fail-closed).
        return $this->resolveBundle('ai', $tenantRowId);
    }

    /**
     * Kapasitas efektif mentah (tanpa clamp) untuk token WhatsApp.
     */
    private function effectiveCapacity(string $token, ?int $tenantRowId): int
    {
        $tenant = $this->resolveTenant($tenantRowId);
        if ($tenant === null) {
            return 0;
        }

        return match ($token) {
            'whatsapp_message_quota', 'whatsapp_quota_limit', 'whatsapp_quota_custom' => $this->baseCapacity($tenantRowId, 'message')
                + $this->sumActiveBundleCapacity(Bundle::KIND_WHATSAPP_MESSAGES, $tenantRowId),
            'whatsapp_instance_limit', 'whatsapp_gateway_limit' => $this->baseCapacity($tenantRowId, 'instance')
                + $this->sumActiveBundleCapacity(Bundle::KIND_WHATSAPP_INSTANCES, $tenantRowId),
            default => 0,
        };
    }

    private function baseCapacity(?int $tenantRowId, string $kind): int
    {
        $product = $this->activeLicenseProduct($tenantRowId);

        if ($product === null) {
            return 0;
        }

        return $kind === 'instance'
            ? max(0, (int) $product->base_whatsapp_instance_limit)
            : max(0, (int) $product->base_whatsapp_message_quota);
    }

    /**
     * @return list<TenantBundle>
     */
    private function activeBundleRows(string $kind, ?int $tenantRowId): array
    {
        $tenant = $this->resolveTenant($tenantRowId);
        $applicationId = $this->currentApplicationId();

        if ($tenant === null || $applicationId === null) {
            return [];
        }

        try {
            return TenantBundle::query()
                ->where('tenant_id', (int) $tenant->row_id)
                ->where('application_id', $applicationId)
                ->where('status', TenantBundle::STATUS_ACTIVE)
                ->whereNotNull('ends_at')
                ->where('ends_at', '>', now())
                ->whereHas('bundle', function ($query) use ($kind): void {
                    $query->where('is_active', true);
                    if ($kind === Bundle::KIND_WHATSAPP_MESSAGES) {
                        $query->whereIn('kind', [Bundle::KIND_WHATSAPP_MESSAGES, Bundle::KIND_WHATSAPP]);
                    } else {
                        $query->where('kind', $kind);
                    }
                })
                ->with('bundle')
                ->orderByDesc('row_id')
                ->get()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    private function sumActiveBundleCapacity(string $kind, ?int $tenantRowId): int
    {
        $total = 0;

        foreach ($this->activeBundleRows($kind, $tenantRowId) as $row) {
            $bundle = $row->bundle;
            if ($bundle === null) {
                continue;
            }

            $quantity = max(1, (int) $row->quantity);
            $total += $kind === Bundle::KIND_WHATSAPP_INSTANCES
                ? $bundle->instanceCapacityPerUnit() * $quantity
                : $bundle->messageCapacityPerUnit() * $quantity;
        }

        return $total;
    }

    /**
     * Bundles aktif (beserta quantity & masa berlaku) untuk aplikasi ini —
     * dipakai props UI.
     *
     * @return list<array<string, mixed>>
     */
    public function activeBundles(?int $tenantRowId = null): array
    {
        $rows = array_merge(
            $this->activeBundleRows(Bundle::KIND_AI, $tenantRowId),
            $this->activeBundleRows(Bundle::KIND_WHATSAPP_MESSAGES, $tenantRowId),
            $this->activeBundleRows(Bundle::KIND_WHATSAPP_INSTANCES, $tenantRowId),
        );

        return array_map(fn (TenantBundle $row): array => [
            'row_id' => (int) $row->row_id,
            'bundle_id' => (int) $row->bundle_id,
            'code' => (string) $row->bundle?->code,
            'name' => (string) $row->bundle?->name,
            'kind' => (string) $row->bundle?->kind,
            'quantity' => max(1, (int) $row->quantity),
            'message_quota' => (int) ($row->bundle?->messageCapacityPerUnit() ?? 0),
            'instance_limit' => (int) ($row->bundle?->instanceCapacityPerUnit() ?? 0),
            'starts_at' => $row->starts_at?->toDateTimeString(),
            'ends_at' => $row->ends_at?->toDateTimeString(),
            'status' => (string) $row->status,
        ], $rows);
    }

    /**
     * Lisensi valid (tenant + aplikasi deployment) beserta produknya.
     */
    public function activeLicense(?int $tenantRowId = null): ?License
    {
        $tenant = $this->resolveTenant($tenantRowId);
        if ($tenant === null) {
            return null;
        }

        try {
            return License::query()
                ->where('tenant_id', (int) $tenant->row_id)
                ->where('is_active', true)
                ->whereNotNull('expires_at')
                ->where('expires_at', '>', now())
                ->orderByDesc('row_id')
                ->first();
        } catch (Throwable) {
            return null;
        }
    }

    private function activeLicenseProduct(?int $tenantRowId): ?LicenseProduct
    {
        return $this->activeLicense($tenantRowId)?->product;
    }

    /**
     * Bundle aktif untuk $kind & (tenant, aplikasi deployment ini).
     */
    private function activeBundle(string $kind, ?int $tenantRowId): ?Bundle
    {
        $rows = $this->activeBundleRows($kind, $tenantRowId);

        return $rows === [] ? null : $rows[0]->bundle;
    }

    /**
     * Klasifikasi token: add-on (`ai`, `whatsapp_gateway`) vs inti/lainnya.
     */
    private function isAddonToken(string $token): bool
    {
        return $this->bundleKindForToken($token) !== null;
    }

    /**
     * Kind bundle untuk token add-on, atau null bila token bukan add-on.
     *
     * Sumber klasifikasi = registry `config('plan_features')` (grup
     * `Add-on Berbayar`). Bila registry tidak memuat token itu sama sekali,
     * fallback ke daftar add-on yang dikenal.
     */
    private function bundleKindForToken(string $token): ?string
    {
        $entry = PlanFeatureRegistry::forApplication($this->currentApplicationSlug())[$token] ?? null;
        $isAddon = is_array($entry)
            ? (($entry['group'] ?? null) === self::ADDON_GROUP)
            : in_array($token, self::ADDON_TOKENS, true);

        if (! $isAddon) {
            return null;
        }

        return match ($token) {
            'ai' => Bundle::KIND_AI,
            'whatsapp_gateway' => Bundle::KIND_WHATSAPP_MESSAGES,
            default => null,
        };
    }

    /**
     * `applications.id` milik deployment control-plane ini.
     */
    private function currentApplicationId(): ?int
    {
        return ApplicationSchema::representationIdForCurrentApp();
    }

    private function currentApplicationSlug(): ?string
    {
        $slug = config('billing.application_slug');

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    private function resolveTenant(?int $tenantRowId): ?Tenant
    {
        if ($tenantRowId !== null) {
            return Tenant::query()->whereKey($tenantRowId)->first();
        }

        if ($this->tenantContext->isInitialized()) {
            return $this->tenantContext->tenant();
        }

        return null;
    }
}
