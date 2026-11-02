<?php

declare(strict_types=1);

namespace App\Domain\Features\Services;

use App\Models\Platform\Bundle;
use App\Models\Platform\License;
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
     * Kapasitas numerik (kuota) sebuah token.
     *
     * Token `whatsapp_*` dibaca dari bundle WhatsApp aktif
     * (`tenant_bundles` + `bundles`: `quota_limit`), bukan dari
     * `plan.features`. Token lain → 0 (tidak ada sumber kuota lain).
     *
     * Fail-closed: tanpa tenant / tanpa bundle aktif → 0. Nilai eksplisit
     * pada bundle (termasuk 0 = unlimited) dihormati.
     */
    public function limit(string $token, ?int $tenantRowId = null): int
    {
        $token = PlanFeatureRegistry::canonicalToken($token);
        $tenantIdKey = $tenantRowId ?? ($this->tenantContext->isInitialized() ? $this->tenantContext->id() : 'none');
        $cacheKey = "{$token}|{$tenantIdKey}";

        if (array_key_exists($cacheKey, $this->limitCache)) {
            return $this->limitCache[$cacheKey];
        }

        $tenant = $this->resolveTenant($tenantRowId);
        if ($tenant === null) {
            return $this->limitCache[$cacheKey] = 0;
        }

        if (! str_starts_with($token, 'whatsapp_')) {
            return $this->limitCache[$cacheKey] = 0;
        }

        $bundle = $this->activeBundle(Bundle::KIND_WHATSAPP, $tenantRowId);
        if ($bundle === null) {
            return $this->limitCache[$cacheKey] = 0;
        }

        return $this->limitCache[$cacheKey] = max(0, (int) ($bundle->quota_limit ?? 0));
    }

    /**
     * Periode kuota (`daily|weekly|monthly`) dari bundle WhatsApp aktif.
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

        $bundle = $this->activeBundle(Bundle::KIND_WHATSAPP, $tenantRowId);
        $period = $bundle?->quota_period;

        return $this->periodCache[$cacheKey] = is_string($period) && in_array($period, Bundle::PERIODS, true)
            ? $period
            : null;
    }

    /**
     * Apakah tenant memiliki LISENSI valid.
     *
     * Valid = `licenses.tenant_id` cocok + `is_active = 1` +
     * `expires_at > now()`. Indeks `licenses_tenant_id_unique` menjamin satu
     * baris per tenant yang menaungi SEMUA aplikasinya → `application_id`
     * TIDAK ikut difilter (kolom itu hanya info penerbitan).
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
                ->exists();
        } catch (Throwable) {
            return false;
        }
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
     * Bundle aktif untuk $kind & (tenant, aplikasi deployment ini).
     */
    private function activeBundle(string $kind, ?int $tenantRowId): ?Bundle
    {
        $tenant = $this->resolveTenant($tenantRowId);
        if ($tenant === null) {
            return null;
        }

        $applicationId = $this->currentApplicationId();
        if ($applicationId === null) {
            return null;
        }

        try {
            $tenantBundle = TenantBundle::query()
                ->where('tenant_id', (int) $tenant->row_id)
                ->where('application_id', $applicationId)
                ->where('status', TenantBundle::STATUS_ACTIVE)
                ->whereNotNull('ends_at')
                ->where('ends_at', '>', now())
                ->whereHas('bundle', function ($query) use ($kind): void {
                    $query->where('kind', $kind)->where('is_active', true);
                })
                ->orderByDesc('row_id')
                ->first();

            return $tenantBundle?->bundle;
        } catch (Throwable) {
            return null;
        }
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
            'whatsapp_gateway' => Bundle::KIND_WHATSAPP,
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
