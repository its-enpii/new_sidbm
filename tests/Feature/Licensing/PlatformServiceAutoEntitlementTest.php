<?php

declare(strict_types=1);

namespace Tests\Feature\Licensing;

use App\Domain\Features\Services\FeatureAccessService;
use App\Models\Platform\InvoiceItem;
use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Models\Platform\Tenant;
use App\Models\User;
use App\Services\Billing\InvoicePaymentService;
use App\Services\Billing\InvoiceService;
use App\Services\Platform\PlatformServiceEntitlementService;
use App\Support\Applications\ApplicationSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Fasilitas platform (`holding`, `website`) = layanan otomatis, BUKAN produk
 * berbayar:
 *   - website → tenant dengan minimal 1 aplikasi business;
 *   - holding → tenant dengan lebih dari 1 aplikasi business;
 *   - tidak pernah dijual, tidak menentukan akses lisensi.
 */
final class PlatformServiceAutoEntitlementTest extends TestCase
{
    private const TYPES = ['business_app', 'platform_service'];

    private PlatformServiceEntitlementService $service;

    private Tenant $tenant;

    /** @var array<string, int> */
    private array $appIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh', ['--database' => 'platform', '--path' => 'database/migrations/platform', '--force' => true]);
        $this->ensureTenantApplicationsTable();
        ApplicationSchema::flush();

        foreach ([
            'sidbm' => 'business_app',
            'pamsides' => 'business_app',
            'holding' => 'platform_service',
            'website' => 'platform_service',
        ] as $slug => $type) {
            $this->appIds[$slug] = $this->registerApplication($slug, $type, 'https://'.$slug.'.example.test');
        }

        $this->tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'tenant-facility',
            'name' => 'Tenant Fasilitas',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);

        $this->service = app(PlatformServiceEntitlementService::class);
    }

    public function test_tenant_without_business_app_gets_no_facility_rows(): void
    {
        $this->service->syncForTenant((int) $this->tenant->row_id);

        self::assertSame(0, $this->facilityRows()->count());
    }

    public function test_single_business_app_grants_website_only(): void
    {
        $this->attachBusiness('sidbm');

        $this->service->syncForTenant((int) $this->tenant->row_id);

        self::assertSame(['website'], $this->activeFacilitySlugs());
        $row = $this->facilityRows()->where('application_id', $this->appIds['website'])->first();
        self::assertSame('https://website.example.test', $row->instance_url);
        self::assertNull($row->expired_at);
    }

    public function test_two_business_apps_grant_website_and_holding(): void
    {
        $this->attachBusiness('sidbm');
        $this->attachBusiness('pamsides');

        $this->service->syncForTenant((int) $this->tenant->row_id);

        self::assertSame(['holding', 'website'], $this->activeFacilitySlugs());
    }

    public function test_downgrade_two_to_one_deactivates_holding_keeps_website(): void
    {
        $this->attachBusiness('sidbm');
        $this->attachBusiness('pamsides');
        $this->service->syncForTenant((int) $this->tenant->row_id);
        self::assertSame(['holding', 'website'], $this->activeFacilitySlugs());

        DB::connection('platform')->table('tenant_applications')
            ->where('tenant_id', $this->tenant->row_id)
            ->where('application_id', $this->appIds['pamsides'])
            ->delete();

        $this->service->syncForTenant((int) $this->tenant->row_id);

        self::assertSame(['website'], $this->activeFacilitySlugs());
        self::assertSame(1, (int) DB::connection('platform')->table('tenant_applications')
            ->where('tenant_id', $this->tenant->row_id)
            ->where('application_id', $this->appIds['holding'])
            ->where('is_active', false)
            ->count());
    }

    public function test_sync_is_idempotent(): void
    {
        $this->attachBusiness('sidbm');
        $this->attachBusiness('pamsides');

        $this->service->syncForTenant((int) $this->tenant->row_id);
        $first = $this->facilityRows()->count();
        $this->service->syncForTenant((int) $this->tenant->row_id);
        $second = $this->facilityRows()->count();

        self::assertSame(2, $first);
        self::assertSame($first, $second);
    }

    public function test_only_business_apps_are_offered_as_paid_products(): void
    {
        self::assertSame(
            ['pamsides', 'sidbm'],
            array_column(ApplicationSchema::activeBusinessApplications(), 'slug'),
        );

        self::assertTrue(ApplicationSchema::isPlatformServiceApplicationId($this->appIds['holding']));
        self::assertTrue(ApplicationSchema::isPlatformServiceApplicationId($this->appIds['website']));
        self::assertFalse(ApplicationSchema::isPlatformServiceApplicationId($this->appIds['sidbm']));
        self::assertFalse(ApplicationSchema::isPlatformServiceApplicationId(null));
    }

    public function test_platform_service_license_does_not_grant_access(): void
    {
        License::query()->create([
            'tenant_id' => (int) $this->tenant->row_id,
            'application_id' => $this->appIds['holding'],
            'secret_hash' => hash('sha256', random_bytes(32)),
            'is_active' => true,
            'expires_at' => now()->addYear(),
        ]);

        $features = app(FeatureAccessService::class);
        $features->flush();
        self::assertFalse($features->resolveLicense((int) $this->tenant->row_id));

        License::query()->create([
            'tenant_id' => (int) $this->tenant->row_id,
            'application_id' => $this->appIds['sidbm'],
            'secret_hash' => hash('sha256', random_bytes(32)),
            'is_active' => true,
            'expires_at' => now()->addYear(),
        ]);

        $features->flush();
        self::assertTrue($features->resolveLicense((int) $this->tenant->row_id));
    }

    public function test_migration_backfills_platform_service_type_idempotently(): void
    {
        self::assertTrue(Schema::connection('platform')->hasColumn('applications', 'type'));
        self::assertSame('platform_service', DB::connection('platform')->table('applications')->where('slug', 'holding')->value('type'));
        self::assertSame('platform_service', DB::connection('platform')->table('applications')->where('slug', 'website')->value('type'));
        self::assertSame('business_app', DB::connection('platform')->table('applications')->where('slug', 'sidbm')->value('type'));

        $migration = require database_path('migrations/platform/2026_11_03_000002_add_type_to_applications_table.php');
        $migration->up();

        self::assertSame('platform_service', DB::connection('platform')->table('applications')->where('slug', 'holding')->value('type'));
    }

    public function test_license_purchase_finalization_grants_website_facility(): void
    {
        // Pembelian lisensi business menandai aplikasi itu sebagai aplikasi
        // business tenant (minimal 1) → website otomatis.
        $this->attachBusiness('sidbm');

        $product = LicenseProduct::query()->create([
            'application_id' => $this->appIds['sidbm'],
            'code' => 'sidbm-base',
            'name' => 'SIDBM Base',
            'initial_fee' => 5000000,
            'monthly_renewal_price' => 500000,
            'annual_renewal_price' => 5000000,
            'base_whatsapp_message_quota' => 0,
            'base_whatsapp_instance_limit' => 0,
            'currency' => 'IDR',
            'is_active' => true,
        ]);
        $this->tenant->forceFill(['status' => 'active', 'provisioned_at' => now()])->save();

        $admin = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->tenant->row_id,
            'name' => 'Admin Fasilitas',
            'username' => 'admin_'.Str::lower(Str::random(6)),
            'email' => Str::lower(Str::random(6)).'@example.test',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => true,
        ]);

        $invoice = app(InvoiceService::class)->create($this->tenant, [
            'purpose' => 'license_purchase',
            'due_at' => now()->addDay()->toDateTimeString(),
            'items' => [[
                'type' => 'license_purchase',
                'description' => 'Pembelian lisensi SIDBM',
                'quantity' => 1,
                'unit_price' => 5000000,
                'application_id' => $this->appIds['sidbm'],
                'billing_cycle' => 'monthly',
                'metadata' => ['product_id' => $product->row_id],
            ]],
        ], $admin);

        app(InvoicePaymentService::class)->recordManual($invoice->fresh(), [
            'amount' => (string) $invoice->amount,
            'paid_at' => now(),
        ], $admin);

        $licenses = License::query()->where('tenant_id', $this->tenant->row_id)->where('application_id', $this->appIds['sidbm'])->count();
        self::assertSame(1, $licenses);
        self::assertSame(
            InvoiceItem::FULFILLMENT_APPLIED,
            InvoiceItem::query()->where('invoice_id', $invoice->row_id)->value('fulfillment_status'),
        );

        // Fasilitas mengikuti jumlah aplikasi business, BUKAN baris lisensi.
        self::assertSame(['website'], $this->activeFacilitySlugs());
        self::assertSame(0, (int) DB::connection('platform')->table('tenant_applications')
            ->where('application_id', $this->appIds['holding'])
            ->count());
    }

    public function test_invoice_cannot_sell_platform_service_as_license(): void
    {
        $this->expectException(\RuntimeException::class);

        app(InvoiceService::class)->create($this->tenant, [
            'purpose' => 'license_purchase',
            'items' => [[
                'type' => 'license_purchase',
                'description' => 'Holding',
                'quantity' => 1,
                'unit_price' => 100000,
                'application_id' => $this->appIds['holding'],
                'billing_cycle' => 'monthly',
            ]],
        ]);
    }

    private function registerApplication(string $slug, string $type, string $baseUrl = ''): int
    {
        return (int) DB::connection('platform')->table('applications')->insertGetId([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'type' => $type,
            'base_url' => $baseUrl,
            'has_financial_report' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function attachBusiness(string $slug): void
    {
        DB::connection('platform')->table('tenant_applications')->insert([
            'tenant_id' => $this->tenant->row_id,
            'application_id' => $this->appIds[$slug],
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function ensureTenantApplicationsTable(): void
    {
        $schema = Schema::connection('platform');

        if ($schema->hasTable('tenant_applications')) {
            return;
        }

        $schema->create('tenant_applications', function ($table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('application_id');
            $table->string('instance_url', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('expired_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'application_id']);
        });
    }

    private function facilityRows()
    {
        return DB::connection('platform')->table('tenant_applications')
            ->where('tenant_id', $this->tenant->row_id)
            ->whereIn('application_id', [$this->appIds['holding'], $this->appIds['website']]);
    }

    /**
     * @return list<string>
     */
    private function activeFacilitySlugs(): array
    {
        $slugs = DB::connection('platform')->table('tenant_applications as ta')
            ->join('applications as a', 'a.id', '=', 'ta.application_id')
            ->where('ta.tenant_id', $this->tenant->row_id)
            ->where('ta.is_active', true)
            ->whereIn('a.slug', ['holding', 'website'])
            ->orderBy('a.slug')
            ->pluck('a.slug')
            ->all();

        return array_values($slugs);
    }
}
