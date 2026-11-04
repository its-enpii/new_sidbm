<?php

declare(strict_types=1);

namespace Tests\Feature\Licensing;

use App\Domain\Features\Services\FeatureAccessService;
use App\Http\Middleware\EnsureSubscriptionActive;
use App\Models\Platform\Bundle;
use App\Models\Platform\License;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantBundle;
use App\Models\User;
use App\Services\PlatformSettingService;
use App\Support\Applications\ApplicationSchema;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

/**
 * BRIEF-f17-w3 — gerbang fitur dari PLAN → LISENSI + BUNDLE.
 *
 * - Modul inti (`journals`, `accounts`, `reports_core`, `master_data`, dst.)
 *   → lisensi valid (`is_active` + `expires_at > now()`; tanpa filter
 *   `application_id` karena satu lisensi per tenant).
 * - Add-on (`ai`, `whatsapp_gateway`) → bundle aktif
 *   (`tenant_bundles` + `bundles`, tenant + aplikasi ini).
 * - `plans`/`subscriptions` sudah dihapus (BRIEF-f17-w4a) — tidak dibaca.
 */
final class LicenseAndBundleGateTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private FeatureAccessService $features;

    private User $admin;

    protected function tearDown(): void
    {
        DB::connection('platform')->table('tenant_bundles')->delete();
        DB::connection('platform')->table('bundles')->delete();
        DB::connection('platform')->table('licenses')->delete();
        app(PlatformSettingService::class)->set('ai.enabled', true, 'bool');
        $this->features->flush();
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();

        // Jangan memakai `withoutMiddleware()`: stub-nya di-bind ke container
        // dan dipakai ulang sampai akhir test, sehingga request KEDUA ke URI
        // yang sama berhenti menjalankan `subscription.active`/`feature:*`
        // (test ini mengirim beberapa request per test). Pembangunan ulang DB
        // uji sudah mengosongkan `jobs`/`failed_jobs`, jadi ganti cukup
        // `PreventRequestForgery`; `ResolveTenant` tetap jalan (tenant uji
        // punya placement + registry sehingga context konsisten).
        $this->app->instance(PreventRequestForgery::class, new class
        {
            public function handle($request, $next)
            {
                return $next($request);
            }
        });

        // BRIEF-f17-w4a: infra test menerbitkan lisensi aktif untuk tiap tenant
        // uji. Kasus "tanpa lisensi" di kelas ini mencabutnya pada baris yang
        // sama (UNIQUE tenant_id) — bukan menghapus baris.
        $this->revokeLicense();

        app(PlatformSettingService::class)->set('ai.enabled', true, 'bool');
        $this->app->forgetInstance(PlatformSettingService::class);
        $this->app->forgetInstance(FeatureAccessService::class);
        $this->features = app(FeatureAccessService::class);
        $this->features->flush();

        $this->admin = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Admin Uji',
            'username' => 'admin_'.Str::lower(Str::random(6)),
            'email' => 'admin_'.Str::lower(Str::random(6)).'@example.test',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => true,
        ]);

        // Tenant produksi tanpa override AI → keputusan murni dari bundle.
        $this->setTenantAi(null, false);
    }

    // ---------------------------------------------------------------------
    // Lisensi → modul inti
    // ---------------------------------------------------------------------

    public function test_core_route_rejected_without_license(): void
    {
        $this->withoutLicenseGate();
        $response = $this->actingAs($this->admin)->json('GET', '/lending/loans');

        $response->assertStatus(403);
        $response->assertJson([
            'status' => 'feature_disabled',
            'feature' => 'lending',
        ]);
    }

    public function test_core_features_rejected_without_license(): void
    {
        $this->features->flush();

        self::assertFalse($this->features->enabled('journals', $this->testTenant->row_id));
        self::assertFalse($this->features->enabled('accounts', $this->testTenant->row_id));
        self::assertFalse($this->features->enabled('reports_core', $this->testTenant->row_id));
        self::assertFalse($this->features->enabled('master_data', $this->testTenant->row_id));
        self::assertFalse($this->features->resolveLicense());
    }

    public function test_core_route_passes_with_active_license(): void
    {
        $this->withoutLicenseGate();
        $this->issueLicense();

        $response = $this->actingAs($this->admin)->json('GET', '/lending/loans');

        self::assertNotSame(403, $response->getStatusCode());
        self::assertTrue($this->features->enabled('journals', $this->testTenant->row_id));
        self::assertTrue($this->features->resolveLicense($this->testTenant->row_id));
    }

    public function test_core_route_rejected_with_expired_license(): void
    {
        $this->withoutLicenseGate();
        $this->issueLicense(expiresAt: now()->subMinute());

        $response = $this->actingAs($this->admin)->json('GET', '/lending/loans');

        $response->assertStatus(403);
        $response->assertJson(['status' => 'feature_disabled']);
        self::assertFalse($this->features->resolveLicense());
    }

    public function test_core_route_rejected_with_inactive_license(): void
    {
        $this->withoutLicenseGate();
        $this->issueLicense(isActive: false);

        $this->actingAs($this->admin)->json('GET', '/lending/loans')->assertStatus(403);
        self::assertFalse($this->features->resolveLicense());
    }

    public function test_license_of_other_tenant_does_not_apply(): void
    {
        $this->withoutLicenseGate();
        $this->withApplicationIdColumn('licenses');

        $other = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'tenant-other',
            'name' => 'Tenant Lain',
            'status' => 'active',
        ]);

        License::query()->updateOrCreate(['tenant_id' => $other->row_id], [
            'tenant_id' => $other->row_id,
            'secret_hash' => hash('sha256', 'other'),
            'is_active' => true,
            'expires_at' => now()->addMonth(),
        ]);
        $this->features->flush();

        self::assertFalse($this->features->resolveLicense());
        $this->actingAs($this->admin)->json('GET', '/lending/loans')->assertStatus(403);
    }

    /**
     * Lisensi milik aplikasi LAIN tetap menaungi tenant di app ini: indeks
     * `licenses_tenant_id_unique` (satu baris per tenant) → `application_id`
     * tidak boleh difilter. Tenant multi-app (`local`) harus tetap lolos.
     */
    public function test_license_issued_for_another_application_still_covers_tenant(): void
    {
        $this->withoutLicenseGate();
        $this->withApplicationIdColumn('licenses');
        $ownId = $this->registerApplication((string) config('billing.application_slug'));
        $otherId = $this->registerApplication('akubumdes');

        License::query()->updateOrCreate(['tenant_id' => $this->testTenant->row_id], [
            'tenant_id' => $this->testTenant->row_id,
            'application_id' => $otherId,
            'secret_hash' => hash('sha256', 'multi-app'),
            'is_active' => true,
            'expires_at' => now()->addMonth(),
        ]);
        $this->features->flush();

        self::assertNotSame($ownId, $otherId);
        self::assertTrue($this->features->resolveLicense());
        self::assertNotSame(403, $this->actingAs($this->admin)->json('GET', '/lending/loans')->getStatusCode());
    }

    public function test_license_gate_middleware_rejects_without_license_and_passes_with_one(): void
    {
        // `subscription.active` sekarang = pemeriksaan lisensi pada /dashboard.
        $this->actingAs($this->admin)->get('/dashboard')->assertRedirect();
        $this->actingAs($this->admin)->json('GET', '/dashboard')
            ->assertStatus(403)
            ->assertJson(['status' => 'license_inactive']);

        $this->features->flush();
        $this->issueLicense();

        self::assertNotSame(403, $this->actingAs($this->admin)->json('GET', '/dashboard')->getStatusCode());
    }

    // ---------------------------------------------------------------------
    // Bundle → add-on
    // ---------------------------------------------------------------------

    public function test_ai_bundle_active_enables_ai_without_quota_row(): void
    {
        $this->issueBundle(Bundle::KIND_AI);

        $this->features->flush();

        self::assertTrue($this->features->aiEnabled());
        self::assertTrue($this->features->resolveBundle('ai'));

        // Bundle `ai` tidak boleh membuat baris kuota WhatsApp (tabel diisi
        // `BundleService::provisionQuota()` milik admin, bukan repo ini).
        $quotaRows = 0;
        if (Schema::connection('platform')->hasTable('tenant_whatsapp_quotas')) {
            $quotaRows = DB::connection('platform')->table('tenant_whatsapp_quotas')
                ->where('tenant_id', $this->testTenant->row_id)
                ->count();
        }
        self::assertSame(0, $quotaRows, 'Bundle ai tidak boleh membuat baris kuota.');
        self::assertSame(0, $this->features->limit('whatsapp_quota_limit', $this->testTenant->row_id));
    }

    public function test_ai_route_passes_with_ai_bundle(): void
    {
        // Rute uji khusus bergerbang `feature:ai` (rute asisten vendor tidak
        // dijamin ter-mount di suite ini).
        $uri = '/__uji_gerbang_ai';
        Route::middleware(['feature:ai'])->get($uri, fn () => response('', 204));
        $this->app['router']->getRoutes()->refreshNameLookups();

        // Tanpa bundle → add-on ditolak.
        $this->actingAs($this->admin)->json('GET', $uri)->assertStatus(403);

        $this->issueBundle(Bundle::KIND_AI);
        $this->features->flush();

        $this->actingAs($this->admin)->json('GET', $uri)->assertNoContent();
        self::assertTrue($this->features->enabled('ai'));
    }

    public function test_whatsapp_bundle_active_provides_quota_limit(): void
    {
        $this->issueBundle(Bundle::KIND_WHATSAPP, quotaLimit: 750, quotaPeriod: 'weekly');
        $this->features->flush();

        self::assertTrue($this->features->enabled('whatsapp_gateway'));
        self::assertTrue($this->features->resolveBundle('whatsapp_gateway'));
        self::assertSame(750, $this->features->limit('whatsapp_quota_limit', $this->testTenant->row_id));
        self::assertSame(750, $this->features->limit('whatsapp_quota_custom', $this->testTenant->row_id));
        self::assertSame('weekly', $this->features->period('whatsapp_quota_period', $this->testTenant->row_id));

        self::assertNotSame(403, $this->actingAs($this->admin)->json('GET', '/whatsapp')->getStatusCode());
    }

    public function test_no_bundle_rejects_addons(): void
    {
        $this->withoutLicenseGate();
        $this->issueLicense();
        $this->features->flush();

        self::assertFalse($this->features->aiEnabled());
        self::assertFalse($this->features->enabled('ai'));
        self::assertFalse($this->features->enabled('whatsapp_gateway'));
        self::assertSame(0, $this->features->limit('whatsapp_quota_limit', $this->testTenant->row_id));
        self::assertNull($this->features->period('whatsapp_quota_period', $this->testTenant->row_id));

        $uri = '/__uji_gerbang_whatsapp';
        Route::middleware(['feature:whatsapp_gateway'])->get($uri, fn () => response('', 204));
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->actingAs($this->admin)->json('GET', $uri)
            ->assertStatus(403)
            ->assertJson(['status' => 'feature_disabled', 'feature' => 'whatsapp_gateway']);
    }

    public function test_expired_or_revoked_bundle_rejects_addon(): void
    {
        $this->issueBundle(Bundle::KIND_AI, endsAt: now()->subMinute());
        $this->issueBundle(Bundle::KIND_WHATSAPP, status: TenantBundle::STATUS_REVOKED);
        $this->features->flush();

        self::assertFalse($this->features->aiEnabled());
        self::assertFalse($this->features->enabled('whatsapp_gateway'));
        self::assertSame(0, $this->features->limit('whatsapp_quota_limit', $this->testTenant->row_id));
    }

    public function test_bundle_of_other_application_does_not_apply(): void
    {
        $ownId = $this->registerApplication((string) config('billing.application_slug'));
        $otherId = $this->registerApplication('website');
        self::assertNotSame($ownId, $otherId);

        $bundle = $this->bundle(Bundle::KIND_AI);
        TenantBundle::query()->create([
            'tenant_id' => $this->testTenant->row_id,
            'application_id' => $otherId,
            'bundle_id' => $bundle->row_id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMonth(),
            'status' => TenantBundle::STATUS_ACTIVE,
        ]);
        $this->features->flush();

        self::assertFalse($this->features->aiEnabled());
        self::assertFalse($this->features->resolveBundle('ai'));
    }

    public function test_ai_kill_switch_beats_active_bundle(): void
    {
        $this->issueBundle(Bundle::KIND_AI);
        app(PlatformSettingService::class)->set('ai.enabled', false, 'bool');
        $this->features->flush();

        self::assertFalse($this->features->aiEnabled());
    }

    public function test_tenant_override_beats_missing_bundle(): void
    {
        $this->setTenantAi(true, false);
        $this->features->flush();

        self::assertTrue($this->features->aiEnabled());
        self::assertFalse($this->features->resolveBundle('ai'));
    }

    public function test_plan_and_subscription_entities_are_removed(): void
    {
        // BRIEF-f17-w4a: model `Plan`/`Subscription` sudah dihapus — gerbang
        // hanya membaca lisensi/bundle. Modul inti tanpa lisensi tetap ditolak.
        self::assertFileDoesNotExist(app_path('Models/Platform/Plan.php'));
        self::assertFileDoesNotExist(app_path('Models/Platform/Subscription.php'));

        $this->features->flush();

        self::assertFalse($this->features->enabled('lending'));
        self::assertFalse($this->features->aiEnabled());
        self::assertSame(0, $this->features->limit('whatsapp_quota_limit', $this->testTenant->row_id));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function coreGateProvider(): array
    {
        return [
            'lending' => ['lending', '/lending/loans'],
            'analysis_reports' => ['analysis_reports', '/lending/reports/portfolio'],
            'budgeting' => ['budgeting', '/budgeting'],
            'assets' => ['assets', '/accounting/assets'],
        ];
    }

    #[DataProvider('coreGateProvider')]
    public function test_core_token_gated_by_license(string $token, string $uri): void
    {
        $this->withoutLicenseGate();
        $this->actingAs($this->admin)->json('GET', $uri)->assertStatus(403);

        $this->issueLicense();
        $this->features->flush();

        self::assertTrue($this->features->enabled($token, $this->testTenant->row_id));
        self::assertNotSame(403, $this->actingAs($this->admin)->json('GET', $uri)->getStatusCode());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Uji gerbang `feature:*` murni: lewati `subscription.active` (kini
     * pemeriksaan lisensi) agar yang diamati adalah keputusan token.
     *
     * CATATAN: `withoutMiddleware([...])` menyisipkan stub TERBAGI (`new class`)
     * ke container; stub itu dipakai ulang sampai akhir test sehingga request
     * KEDUA ke URI yang sama tidak lagi diuji `feature:*`. Test di kelas ini
     * mengirim beberapa request per test, jadi `EnsureSubscriptionActive`
     * diganti instance NYATA yang selalu meneruskan request.
     */
    private function withoutLicenseGate(): void
    {
        $this->app->instance(EnsureSubscriptionActive::class, new class
        {
            public function handle($request, $next)
            {
                return $next($request);
            }
        });
    }

    private function issueLicense(?bool $isActive = true, ?\DateTimeInterface $expiresAt = null, ?int $applicationId = null): License
    {
        $this->features->flush();

        $attributes = [
            'tenant_id' => $this->testTenant->row_id,
            'secret_hash' => hash('sha256', Str::random(16)),
            'is_active' => $isActive,
            'expires_at' => $expiresAt ?? now()->addMonth(),
        ];

        if ($applicationId !== null) {
            $this->withApplicationIdColumn('licenses');
            $attributes['application_id'] = $applicationId;
        }

        // Idempoten: `licenses.tenant_id` UNIQUE → update baris yang ada.
        return License::query()->updateOrCreate(
            ['tenant_id' => $this->testTenant->row_id],
            $attributes,
        );
    }

    private function revokeLicense(): void
    {
        License::query()->updateOrCreate(
            ['tenant_id' => $this->testTenant->row_id],
            [
                'secret_hash' => hash('sha256', Str::random(16)),
                'is_active' => false,
                'expires_at' => now()->subDay(),
            ],
        );
        if (isset($this->features)) {
            $this->features->flush();
        }
    }

    /**
     * Subset migrasi platform test tidak memuat `application_id` pada
     * `licenses` (migrasi itu hanya berjalan bila `applications` ada).
     * Tambahkan kolomnya bila perlu agar kasus "lisensi diterbitkan untuk
     * aplikasi lain" dapat diuji; gerbang tetap TIDAK memfilter kolom ini.
     */
    private function withApplicationIdColumn(string $table): void
    {
        $schema = Schema::connection('platform');
        if (! $schema->hasColumn($table, 'application_id')) {
            $schema->table($table, function ($blueprint): void {
                $blueprint->unsignedBigInteger('application_id')->nullable();
            });
        }
    }

    private function bundle(string $kind, int $quotaLimit = 100, string $quotaPeriod = 'daily'): Bundle
    {
        return Bundle::query()->create([
            'application_id' => $this->registerApplication((string) config('billing.application_slug')),
            'code' => $kind.'-'.Str::lower(Str::random(6)),
            'name' => 'Bundle '.$kind,
            'kind' => $kind,
            'quota_limit' => $kind === Bundle::KIND_WHATSAPP ? $quotaLimit : null,
            'quota_period' => $kind === Bundle::KIND_WHATSAPP ? $quotaPeriod : null,
            'is_active' => true,
        ]);
    }

    private function issueBundle(
        string $kind,
        int $quotaLimit = 100,
        string $quotaPeriod = 'daily',
        ?\DateTimeInterface $endsAt = null,
        string $status = TenantBundle::STATUS_ACTIVE,
    ): TenantBundle {
        $this->features->flush();

        $bundle = $this->bundle($kind, $quotaLimit, $quotaPeriod);

        return TenantBundle::query()->create([
            'tenant_id' => $this->testTenant->row_id,
            'application_id' => $this->registerApplication((string) config('billing.application_slug')),
            'bundle_id' => $bundle->row_id,
            'starts_at' => now()->subHour(),
            'ends_at' => $endsAt ?? now()->addMonth(),
            'status' => $status,
        ]);
    }

    private function registerApplication(string $slug): int
    {
        $db = DB::connection('platform');
        $existing = $db->table('applications')->where('slug', $slug)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        $id = (int) $db->table('applications')->insertGetId([
            'name' => $slug,
            'slug' => $slug,
            'base_url' => '',
            'has_financial_report' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ApplicationSchema::flush();

        return $id;
    }

    private function setTenantAi(?bool $aiEnabled, bool $training): void
    {
        DB::connection('platform')->table('tenants')
            ->where('row_id', $this->testTenant->row_id)
            ->update(['ai_enabled' => $aiEnabled, 'is_training_mode' => $training]);
        $this->testTenant = $this->testTenant->fresh();
        app(TenantContext::class)->initialize($this->testTenant, $this->testPlacement, $this->testShard);
        $this->features->flush();
    }
}
