<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Domain\Access\Services\PermissionChecker;
use App\Domain\Features\Services\FeatureAccessService;
use App\Domain\Notifications\Models\WhatsappMessage;
use App\Domain\Notifications\Services\WhatsappQuotaService;
use App\Models\Platform\Bundle;
use App\Models\Platform\TenantBundle;
use App\Models\User;
use App\Services\TenantSettingService;
use App\Services\WhatsappGatewayService;
use App\Support\Applications\ApplicationSchema;
use App\Tenancy\Middleware\ResolveTenant;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\Concerns\IssuesTenantLicense;
use Tests\TestCase;

final class WhatsappQuotaTest extends TestCase
{
    use BuildsTenantTestDatabase;
    use IssuesTenantLicense;

    private WhatsappQuotaService $quota;

    private TenantSettingService $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->issueActiveLicenseFor();
        $this->withoutMiddleware([ResolveTenant::class, PreventRequestForgery::class]);

        $this->quota = app(WhatsappQuotaService::class);
        $this->settings = app(TenantSettingService::class);
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_usage_today_and_month_count_only_sent_messages(): void
    {
        $tenantId = $this->testTenant->row_id;

        $this->quota->recordMessage($tenantId, '628111111111', 'Halo 1', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);
        $this->quota->recordMessage($tenantId, '628111111112', 'Halo 2', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);
        $this->quota->recordMessage($tenantId, '628111111113', 'Gagal', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_FAILED, 'boom');
        $this->quota->recordMessage($tenantId, '628111111114', 'Menunggu', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_PENDING);

        $this->assertSame(2, $this->quota->getUsageToday($tenantId));
        $this->assertSame(2, $this->quota->getUsageThisMonth($tenantId));
    }

    public function test_can_send_allowed_within_default_daily_limit(): void
    {
        $tenantId = $this->testTenant->row_id;

        $result = $this->quota->canSend($tenantId, 1);

        $this->assertTrue($result['allowed']);
        $this->assertNull($result['reason']);
        $this->assertSame('daily', $result['period']);
        $this->assertSame(WhatsappQuotaService::DEFAULT_DAILY_QUOTA, $result['limit']);
        $this->assertSame(WhatsappQuotaService::DEFAULT_DAILY_QUOTA, $result['remaining']);
    }

    public function test_can_send_rejected_when_daily_quota_exhausted(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->settings->set(WhatsappQuotaService::KEY_DAILY_QUOTA, 2, 'int');
        $this->settings->set(WhatsappQuotaService::KEY_MONTHLY_QUOTA, 1000, 'int');

        $this->quota->recordMessage($tenantId, '628111111111', 'Halo 1', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);
        $this->quota->recordMessage($tenantId, '628111111112', 'Halo 2', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);

        $result = $this->quota->canSend($tenantId, 1);

        $this->assertFalse($result['allowed']);
        $this->assertNotNull($result['reason']);
        $this->assertStringContainsString('Kuota Harian', (string) $result['reason']);
        $this->assertStringContainsString('Silakan ajukan upgrade kapasitas kepada administrator layanan.', (string) $result['reason']);
        $this->assertStringNotContainsString('Superadmin', (string) $result['reason']);
        $this->assertSame(0, $result['remaining']);
        $this->assertSame(2, $result['used']);
        $this->assertSame(2, $result['limit']);
    }

    public function test_can_send_rejected_when_monthly_period_quota_exhausted(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->quota->configureQuota($tenantId, 3, WhatsappQuotaService::PERIOD_MONTHLY, 'custom');

        for ($i = 0; $i < 3; $i++) {
            $this->quota->recordMessage($tenantId, '62811111111'.$i, 'Halo '.$i, WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);
        }

        $result = $this->quota->canSend($tenantId, 1);

        $this->assertFalse($result['allowed']);
        $this->assertStringContainsString('Kuota Bulanan', (string) $result['reason']);
        $this->assertStringContainsString('Silakan ajukan upgrade kapasitas kepada administrator layanan.', (string) $result['reason']);
        $this->assertSame(0, $result['remaining']);
        $this->assertSame('monthly', $result['period']);
    }

    public function test_bulk_send_counts_against_quota(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->settings->set(WhatsappQuotaService::KEY_DAILY_QUOTA, 5, 'int');
        $this->settings->set(WhatsappQuotaService::KEY_MONTHLY_QUOTA, 1000, 'int');

        $allowed = $this->quota->canSend($tenantId, 5);
        $this->assertTrue($allowed['allowed']);

        $this->quota->recordMessage($tenantId, '628111111111', 'Halo', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);

        $rejected = $this->quota->canSend($tenantId, 5);
        $this->assertFalse($rejected['allowed']);
    }

    public function test_summary_exposes_limits_usage_tier_and_packages(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->quota->recordMessage($tenantId, '628111111111', 'Halo', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);

        $summary = $this->quota->summary($tenantId);

        $this->assertSame(WhatsappQuotaService::DEFAULT_DAILY_QUOTA, $summary['daily_limit']);
        $this->assertSame(1, $summary['daily_used']);
        $this->assertSame(WhatsappQuotaService::DEFAULT_DAILY_QUOTA - 1, $summary['daily_remaining']);
        $this->assertSame(WhatsappQuotaService::DEFAULT_MONTHLY_QUOTA, $summary['monthly_limit']);
        $this->assertSame(1, $summary['monthly_used']);
        $this->assertSame('standard', $summary['tier']);
        $this->assertCount(3, $summary['packages']);
        $this->assertSame('starter', $summary['packages'][0]['key']);
    }

    public function test_upgrade_package_raises_limits(): void
    {
        $tenantId = $this->testTenant->row_id;

        $result = $this->quota->upgrade('starter', $tenantId);

        $this->assertSame(WhatsappQuotaService::DEFAULT_DAILY_QUOTA + 20, $result['daily_limit']);
        $this->assertSame(WhatsappQuotaService::DEFAULT_MONTHLY_QUOTA + 500, $result['monthly_limit']);
        $this->assertSame('starter', $this->quota->getTier($tenantId));

        $this->assertTrue($this->quota->canSend($tenantId, 1)['allowed']);
    }

    public function test_unlimited_upgrade_bypasses_quota(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->quota->upgrade('unlimited', $tenantId);

        $this->assertTrue($this->quota->isUnlimited($tenantId));

        for ($i = 0; $i < 150; $i++) {
            $this->quota->recordMessage($tenantId, '62811111111'.$i, 'Halo '.$i, WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);
        }

        $result = $this->quota->canSend($tenantId, 50);
        $this->assertTrue($result['allowed']);
    }

    public function test_gateway_send_text_is_blocked_and_recorded_when_quota_exhausted(): void
    {
        $this->enableGateway();
        $tenantId = $this->testTenant->row_id;
        $this->settings->set(WhatsappQuotaService::KEY_DAILY_QUOTA, 1, 'int');
        $this->settings->set(WhatsappQuotaService::KEY_MONTHLY_QUOTA, 1000, 'int');

        $this->quota->recordMessage($tenantId, '628111111111', 'Halo', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);

        Http::fake([
            '*/send-message' => Http::response(['success' => true], 200),
        ]);

        $gateway = app(WhatsappGatewayService::class);
        $result = $gateway->sendText('628123456789', 'Pesan yang diblokir');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Kuota Harian', (string) $result['message']);

        // Blocked attempt is persisted as a failed message for the audit trail.
        $this->assertDatabaseHas('whatsapp_messages', [
            'tenant_id' => $tenantId,
            'phone_number' => '628123456789',
            'status' => WhatsappMessage::STATUS_FAILED,
        ], 'tenant');

        Http::assertNothingSent();
    }

    public function test_gateway_send_text_records_successful_message(): void
    {
        $this->enableGateway();
        $tenantId = $this->testTenant->row_id;

        Http::fake([
            '*/send-message' => Http::response(['success' => true], 200),
        ]);

        $gateway = app(WhatsappGatewayService::class);
        $result = $gateway->sendText('628123456789', 'Pesan sukses');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $this->quota->getUsageToday($tenantId));

        $this->assertDatabaseHas('whatsapp_messages', [
            'tenant_id' => $tenantId,
            'phone_number' => '628123456789',
            'status' => WhatsappMessage::STATUS_SENT,
        ], 'tenant');
    }

    public function test_upgrade_quota_endpoint_raises_limits_and_redirects(): void
    {
        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Admin WA',
            'email' => 'admin_wa_quota@example.test',
            'username' => 'admin_wa_quota',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => true,
        ]);

        // BRIEF-f17-w3: `/whatsapp/*` kini bergerbang bundle WhatsApp aktif.
        $this->issueWhatsappBundle();

        $response = $this->actingAs($user)->post('/whatsapp/quota/upgrade', [
            'package' => 'business',
        ]);

        $response->assertRedirect('/settings/whatsapp?tab=messages');

        $tenantId = $this->testTenant->row_id;
        $this->assertSame(WhatsappQuotaService::DEFAULT_DAILY_QUOTA + 80, $this->quota->getDailyLimit($tenantId));
        $this->assertSame(WhatsappQuotaService::DEFAULT_MONTHLY_QUOTA + 2000, $this->quota->getMonthlyLimit($tenantId));
        $this->assertSame('business', $this->quota->getTier($tenantId));
    }

    private function issueWhatsappBundle(): void
    {
        $db = DB::connection('platform');
        $applicationId = $db->table('applications')
            ->where('slug', (string) config('billing.application_slug'))
            ->value('id');

        if ($applicationId === null) {
            $applicationId = $db->table('applications')->insertGetId([
                'name' => 'SIDBM',
                'slug' => (string) config('billing.application_slug'),
                'base_url' => '',
                'has_financial_report' => true,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            ApplicationSchema::flush();
        }

        $bundle = Bundle::query()->create([
            'application_id' => $applicationId,
            'code' => 'wa-'.Str::lower(Str::random(6)),
            'name' => 'Bundle WhatsApp',
            'kind' => Bundle::KIND_WHATSAPP,
            'quota_limit' => 100,
            'quota_period' => 'daily',
            'is_active' => true,
        ]);

        TenantBundle::query()->create([
            'tenant_id' => $this->testTenant->row_id,
            'application_id' => $applicationId,
            'bundle_id' => $bundle->row_id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMonth(),
            'status' => TenantBundle::STATUS_ACTIVE,
        ]);

        app(FeatureAccessService::class)->flush();
    }

    public function test_period_defaults_to_daily(): void
    {
        $tenantId = $this->testTenant->row_id;

        $this->assertSame(WhatsappQuotaService::PERIOD_DAILY, $this->quota->getPeriod($tenantId));
        $this->assertSame(WhatsappQuotaService::DEFAULT_DAILY_QUOTA, $this->quota->getPeriodLimit($tenantId));
    }

    public function test_period_limit_falls_back_to_monthly_default(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->settings->set(WhatsappQuotaService::KEY_QUOTA_PERIOD, WhatsappQuotaService::PERIOD_MONTHLY, 'string');
        $this->settings->flush();

        $this->assertSame(WhatsappQuotaService::DEFAULT_MONTHLY_QUOTA, app(WhatsappQuotaService::class)->getPeriodLimit($tenantId));
    }

    public function test_period_limit_falls_back_to_weekly_default(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->settings->set(WhatsappQuotaService::KEY_QUOTA_PERIOD, WhatsappQuotaService::PERIOD_WEEKLY, 'string');
        $this->settings->flush();

        $this->assertSame(WhatsappQuotaService::DEFAULT_WEEKLY_QUOTA, app(WhatsappQuotaService::class)->getPeriodLimit($tenantId));
    }

    public function test_get_period_rejects_invalid_value(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->settings->set(WhatsappQuotaService::KEY_QUOTA_PERIOD, 'yearly', 'string');
        $this->settings->flush();

        $this->assertSame(WhatsappQuotaService::PERIOD_DAILY, $this->quota->getPeriod($tenantId));
    }

    public function test_configure_quota_persists_period_limit_and_tier(): void
    {
        $tenantId = $this->testTenant->row_id;

        $result = $this->quota->configureQuota($tenantId, 1000, WhatsappQuotaService::PERIOD_WEEKLY, 'custom');

        $this->assertSame('weekly', $result['period']);
        $this->assertSame('Mingguan', $result['period_label']);
        $this->assertSame(1000, $result['limit']);
        $this->assertSame('custom', $result['tier']);

        $this->assertSame(WhatsappQuotaService::PERIOD_WEEKLY, $this->quota->getPeriod($tenantId));
        $this->assertSame(1000, $this->quota->getPeriodLimit($tenantId));
        $this->assertSame('custom', $this->quota->getTier($tenantId));
    }

    public function test_daily_period_enforcement_uses_today_usage(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->quota->configureQuota($tenantId, 2, WhatsappQuotaService::PERIOD_DAILY, 'custom');

        $this->quota->recordMessage($tenantId, '628111111111', 'Halo 1', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);
        $this->quota->recordMessage($tenantId, '628111111112', 'Halo 2', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);

        $this->assertSame(2, $this->quota->getPeriodUsage($tenantId, WhatsappQuotaService::PERIOD_DAILY));
        $this->assertFalse($this->quota->canSend($tenantId, 1)['allowed']);
    }

    public function test_weekly_period_enforcement_counts_this_week(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->quota->configureQuota($tenantId, 2, WhatsappQuotaService::PERIOD_WEEKLY, 'custom');

        $this->quota->recordMessage($tenantId, '628111111111', 'Halo 1', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);
        $this->quota->recordMessage($tenantId, '628111111112', 'Halo 2', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);

        $this->assertSame(2, $this->quota->getPeriodUsage($tenantId, WhatsappQuotaService::PERIOD_WEEKLY));
        $this->assertFalse($this->quota->canSend($tenantId, 1)['allowed']);
    }

    public function test_monthly_period_enforcement_counts_this_month(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->quota->configureQuota($tenantId, 1, WhatsappQuotaService::PERIOD_MONTHLY, 'custom');

        $this->quota->recordMessage($tenantId, '628111111111', 'Halo 1', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);

        $this->assertSame(1, $this->quota->getPeriodUsage($tenantId, WhatsappQuotaService::PERIOD_MONTHLY));
        $this->assertFalse($this->quota->canSend($tenantId, 1)['allowed']);
    }

    public function test_summary_exposes_period_metadata(): void
    {
        $tenantId = $this->testTenant->row_id;
        $this->quota->configureQuota($tenantId, 500, WhatsappQuotaService::PERIOD_WEEKLY, 'custom');
        $this->quota->recordMessage($tenantId, '628111111111', 'Halo', WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT);

        $summary = $this->quota->summary($tenantId);

        $this->assertSame('weekly', $summary['period']);
        $this->assertSame('Mingguan', $summary['period_label']);
        $this->assertSame(500, $summary['limit']);
        $this->assertSame(1, $summary['used']);
        $this->assertSame(499, $summary['remaining']);
        $this->assertSame(0, $summary['percentage']);
    }

    public function test_configure_quota_route_is_removed(): void
    {
        $this->assertFalse(Route::has('whatsapp.quota.configure'), 'Rute konfigurasi kuota harus dihapus dari shard tenant.');

        $this->actingAs($this->makeUser(true))->post('/whatsapp/quota/configure', [
            'period' => 'monthly',
            'limit' => 1000,
            'is_unlimited' => false,
        ])->assertNotFound();
    }

    private function makeUser(bool $isSuperadmin): User
    {
        $suffix = $isSuperadmin ? 'super' : 'regular';

        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->testTenant->row_id,
            'name' => 'Admin WA '.$suffix,
            'email' => 'admin_wa_'.$suffix.'_configure@example.test',
            'username' => 'admin_wa_'.$suffix.'_configure',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => $isSuperadmin,
        ]);

        if (! $isSuperadmin) {
            $checker = app(PermissionChecker::class);
            $checker->ensureSystemRoles();
            $checker->assignRole($user, 'viewer');
        }

        return $user;
    }

    private function enableGateway(): void
    {
        config([
            'services.wa_gateway.base_url' => 'https://gateway.test',
            'services.wa_gateway.api_key' => 'test-key',
        ]);

        $this->settings->set('whatsapp.is_enabled', true, 'bool');
        $this->settings->flush();
    }
}
