<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domain\Features\Services\FeatureAccessService;
use App\Models\Platform\AuditLog;
use App\Models\Platform\Invoice;
use App\Models\Platform\InvoiceItem;
use App\Models\Platform\InvoicePayment;
use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Models\Platform\Tenant;
use App\Support\Applications\ApplicationSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

final class ControlApiTest extends TestCase
{
    use BuildsTenantTestDatabase;

    private const FULL_KEY = 'control-full-test-key';

    private const READ_KEY = 'control-read-test-key';

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();

        Config::set('services.control.enabled', true);
        Config::set('services.control.api_key', self::FULL_KEY);
        Config::set('services.control.read_key', self::READ_KEY);
        ApplicationSchema::flush();
        app(FeatureAccessService::class)->flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(FeatureAccessService::class)->flush();
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_auth_rejects_missing_invalid_and_query_tokens_and_enforces_read_scope(): void
    {
        $this->flushHeaders();
        $this->getJson('/api/control/v1/health')
            ->assertUnauthorized()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('code', 'CONTROL_API_UNAUTHORIZED');

        $this->withHeader('Authorization', 'Bearer wrong-key')
            ->getJson('/api/control/v1/health')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'CONTROL_API_UNAUTHORIZED');

        $this->flushHeaders();
        $this->getJson('/api/control/v1/health?api_key='.urlencode(self::FULL_KEY))
            ->assertUnauthorized();

        foreach ([
            ['Authorization', 'Bearer '.self::FULL_KEY],
            ['X-Control-Key', self::FULL_KEY],
            ['X-API-Key', self::FULL_KEY],
        ] as [$header, $value]) {
            $this->flushHeaders();
            $this->withHeader($header, $value)
                ->getJson('/api/control/v1/health')
                ->assertOk()
                ->assertJsonPath('status', 'success');
        }

        $this->flushHeaders();
        $this->withHeader('X-Control-Key', self::READ_KEY)
            ->getJson('/api/control/v1/health')
            ->assertOk();

        $this->flushHeaders();
        $this->withHeader('X-Control-Key', self::READ_KEY)
            ->postJson('/api/control/v1/tenants/tenant-a/license/renew', ['periods' => 1])
            ->assertForbidden()
            ->assertJsonPath('code', 'CONTROL_API_READ_ONLY');

        Config::set('services.control.api_key', '');
        Config::set('services.control.read_key', '');

        $this->flushHeaders();
        $this->withHeader('X-Control-Key', self::FULL_KEY)
            ->getJson('/api/control/v1/health')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'CONTROL_API_UNAUTHORIZED');

        Config::set('services.control.api_key', self::FULL_KEY);
        Config::set('services.control.read_key', self::READ_KEY);
        Config::set('services.control.enabled', false);

        $this->flushHeaders();
        $this->withHeader('X-Control-Key', self::FULL_KEY)
            ->getJson('/api/control/v1/health')
            ->assertForbidden()
            ->assertJsonPath('code', 'CONTROL_API_DISABLED');
    }

    public function test_health_reports_capabilities_and_cooperation_false(): void
    {
        $this->api()
            ->getJson('/api/control/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.service', 'sidbm-control-api')
            ->assertJsonPath('data.version', 'v1')
            ->assertJsonPath('data.capabilities.tenants', true)
            ->assertJsonPath('data.capabilities.subscriptions', true)
            ->assertJsonPath('data.capabilities.license_renewal', true)
            ->assertJsonPath('data.capabilities.invoices', true)
            ->assertJsonPath('data.capabilities.payments', true)
            ->assertJsonPath('data.capabilities.cooperation', false);
    }

    public function test_tenant_list_detail_and_subscription_derive_license_status(): void
    {
        $tenantB = $this->makeTenant('tenant-b', 'Tenant B');
        $this->issueLicense($tenantB, now()->subDay(), true);
        $tenantC = $this->makeTenant('tenant-c', 'Tenant C');

        $this->api()
            ->getJson('/api/control/v1/tenants')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.code', 'tenant-a')
            ->assertJsonPath('data.0.subscription.status', 'active')
            ->assertJsonPath('data.0.subscription.is_active', true);

        $this->api()
            ->getJson('/api/control/v1/tenants?search=tenant-b')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.code', 'tenant-b')
            ->assertJsonPath('data.0.subscription.status', 'expired');

        $this->api()
            ->getJson('/api/control/v1/tenants?has_active_license=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.code', 'tenant-a');

        $this->api()
            ->getJson('/api/control/v1/tenants/tenant-a')
            ->assertOk()
            ->assertJsonPath('data.code', 'tenant-a')
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.licenses.0.is_valid', true);

        $this->api()
            ->getJson('/api/control/v1/tenants/'.$tenantB->row_id)
            ->assertOk()
            ->assertJsonPath('data.code', 'tenant-b');

        $this->api()
            ->getJson('/api/control/v1/tenants/tenant-b/subscription')
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.licenses.0.status', 'expired');

        $this->api()
            ->getJson('/api/control/v1/tenants/tenant-c/subscription')
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.license_count', 0)
            ->assertJsonPath('data.billing_gate.blocked', false);

        $this->api()
            ->getJson('/api/control/v1/tenants/missing-tenant')
            ->assertNotFound()
            ->assertJsonPath('code', 'TENANT_NOT_FOUND');

        $platformApplicationId = (int) DB::connection('platform')->table('applications')->insertGetId([
            'name' => 'Holding',
            'slug' => 'holding',
            'type' => ApplicationSchema::TYPE_PLATFORM_SERVICE,
            'base_url' => '',
            'has_financial_report' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        ApplicationSchema::flush();
        $this->issueLicense($tenantC, now()->addMonth(), true, $platformApplicationId);

        $this->api()
            ->getJson('/api/control/v1/tenants?has_active_license=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.code', 'tenant-a');

        $this->api()
            ->getJson('/api/control/v1/tenants?search=tenant-c')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.subscription.status', 'inactive')
            ->assertJsonPath('data.0.subscription.active_license_count', 0);

        self::assertSame($tenantC->row_id, Tenant::query()->where('code', 'tenant-c')->value('row_id'));
    }

    public function test_license_renewal_uses_max_expiry_and_audits_transactionally(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00', 'Asia/Jakarta'));

        $license = License::query()->where('tenant_id', $this->testTenant->row_id)->firstOrFail();
        $license->forceFill([
            'billing_cycle' => 'monthly',
            'is_active' => true,
            'expires_at' => Carbon::parse('2026-02-10 10:00:00', 'Asia/Jakarta'),
        ])->save();

        $this->api()
            ->postJson('/api/control/v1/tenants/tenant-a/license/renew', [
                'billing_cycle' => 'monthly',
                'periods' => 2,
                'reason' => 'Perpanjangan kontrak',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.expires_at', Carbon::parse('2026-04-10 10:00:00', 'Asia/Jakarta')->toIso8601String())
            ->assertJsonPath('data.billing_cycle', 'monthly')
            ->assertJsonPath('data.renewed_from', Carbon::parse('2026-02-10 10:00:00', 'Asia/Jakarta')->toIso8601String())
            ->assertJsonPath('data.periods', 2);

        $this->assertDatabaseHas('licenses', [
            'row_id' => $license->row_id,
            'billing_cycle' => 'monthly',
            'is_active' => true,
            'expires_at' => '2026-04-10 10:00:00',
        ], 'platform');

        $audit = AuditLog::query()
            ->where('action', 'license.renew')
            ->where('tenant_id', $this->testTenant->row_id)
            ->firstOrFail();

        self::assertSame('control_api', $audit->actor_type);
        self::assertSame((int) $license->row_id, (int) $audit->subject_id);
        self::assertSame(2, $audit->properties['periods']);
        self::assertSame('monthly', $audit->properties['billing_cycle']);
        self::assertSame('full', $audit->properties['auth_scope']);

        $features = app(FeatureAccessService::class);
        $features->flush();
        self::assertTrue($features->resolveLicense((int) $this->testTenant->row_id));

        $license->forceFill([
            'is_active' => true,
            'expires_at' => Carbon::parse('2025-12-01 10:00:00', 'Asia/Jakarta'),
        ])->save();

        $this->api()
            ->postJson('/api/control/v1/tenants/tenant-a/license/renew', [
                'billing_cycle' => 'annual',
                'periods' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('data.expires_at', Carbon::parse('2027-01-15 10:00:00', 'Asia/Jakarta')->toIso8601String());

        self::assertSame(
            '2027-01-15 10:00:00',
            License::query()->findOrFail($license->row_id)->expires_at?->format('Y-m-d H:i:s'),
        );

        $tenantB = $this->makeTenant('tenant-renew-b', 'Tenant Renew B');
        $foreignLicense = $this->issueLicense($tenantB, Carbon::parse('2026-06-01 10:00:00', 'Asia/Jakarta'), true);
        $foreignExpiry = $foreignLicense->expires_at?->format('Y-m-d H:i:s');

        $this->api()
            ->postJson('/api/control/v1/tenants/tenant-a/license/renew', [
                'license_id' => $foreignLicense->row_id,
                'periods' => 1,
            ])
            ->assertNotFound()
            ->assertJsonPath('code', 'LICENSE_NOT_FOUND');

        self::assertSame(
            $foreignExpiry,
            License::query()->findOrFail($foreignLicense->row_id)->expires_at?->format('Y-m-d H:i:s'),
        );
        self::assertSame(2, AuditLog::query()->where('action', 'license.renew')->count());
    }

    public function test_invoice_create_list_detail_and_validation_are_tenant_scoped(): void
    {
        $tenantB = $this->makeTenant('tenant-b', 'Tenant B');
        $foreignLicense = $this->issueLicense($tenantB, now()->addMonth(), true);

        $created = $this->api()
            ->postJson('/api/control/v1/invoices', [
                'tenant' => 'tenant-a',
                'status' => 'issued',
                'description' => 'Pelatihan pengurus',
                'items' => [[
                    'type' => 'training',
                    'description' => 'Pelatihan pengurus',
                    'quantity' => 2,
                    'unit_price' => 250000,
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tenant.code', 'tenant-a')
            ->assertJsonPath('data.purpose', 'training')
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.amount', '500000.00')
            ->assertJsonCount(1, 'data.items');

        $numberA = (string) $created->json('data.number');
        $publicIdA = (string) $created->json('data.public_id');
        self::assertMatchesRegularExpression('/^INV-\d{6}-\d{5}$/', $numberA);

        $createdB = $this->api()
            ->postJson('/api/control/v1/invoices', [
                'tenant_id' => $tenantB->row_id,
                'status' => 'draft',
                'purpose' => 'training',
                'amount' => 300000,
                'description' => 'Tagihan tenant B',
            ])
            ->assertCreated()
            ->assertJsonPath('data.tenant.code', 'tenant-b')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.amount', '300000.00');

        $numberB = (string) $createdB->json('data.number');
        self::assertNotSame($numberA, $numberB);
        self::assertSame(1, Invoice::query()->where('number', $numberA)->where('tenant_id', $this->testTenant->row_id)->count());
        self::assertSame(1, Invoice::query()->where('number', $numberB)->where('tenant_id', $tenantB->row_id)->count());

        $this->api()
            ->getJson('/api/control/v1/invoices?tenant=tenant-a')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.number', $numberA)
            ->assertJsonPath('data.0.tenant.code', 'tenant-a');

        $this->api()
            ->getJson('/api/control/v1/invoices?tenant=tenant-b&status=draft')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.number', $numberB);

        $this->api()
            ->getJson('/api/control/v1/invoices?search=Pelatihan')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.number', $numberA);

        $this->api()
            ->getJson('/api/control/v1/invoices?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.count', 1);

        $this->api()
            ->getJson('/api/control/v1/invoices?tenant=missing-tenant')
            ->assertNotFound()
            ->assertJsonPath('code', 'TENANT_NOT_FOUND');

        $this->api()
            ->getJson('/api/control/v1/invoices/'.urlencode($numberA))
            ->assertOk()
            ->assertJsonPath('data.public_id', $publicIdA)
            ->assertJsonPath('data.items.0.type', 'training')
            ->assertJsonCount(0, 'data.payments');

        $this->api()
            ->postJson('/api/control/v1/invoices', [
                'tenant' => 'tenant-a',
                'items' => [[
                    'type' => 'license_renewal',
                    'description' => 'Cross tenant license',
                    'quantity' => 1,
                    'unit_price' => 100000,
                    'license_id' => $foreignLicense->row_id,
                    'billing_cycle' => 'monthly',
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('code', 'CONTROL_VALIDATION_FAILED')
            ->assertJsonValidationErrors('items.0.license_id');

        $this->api()
            ->postJson('/api/control/v1/invoices', ['amount' => 100000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tenant_id');

        $this->api()
            ->postJson('/api/control/v1/invoices', [
                'tenant' => 'tenant-a',
                'items' => [[
                    'type' => 'training',
                    'description' => 'Tagihan nol',
                    'quantity' => 1,
                    'unit_price' => 0,
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'CONTROL_VALIDATION_FAILED')
            ->assertJsonValidationErrors('items');

        $this->api()
            ->postJson('/api/control/v1/invoices', [
                'tenant' => 'tenant-a',
                'items' => [[
                    'type' => 'training',
                    'description' => 'Tagihan nol setelah presisi desimal',
                    'quantity' => 3,
                    'unit_price' => 0.004,
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'CONTROL_VALIDATION_FAILED')
            ->assertJsonValidationErrors('items');
    }

    public function test_license_purchase_invoice_payment_activates_and_reports_license(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00', 'Asia/Jakarta'));
        License::query()->where('tenant_id', $this->testTenant->row_id)->delete();

        $applicationId = (int) DB::connection('platform')->table('applications')->insertGetId([
            'name' => 'SIDBM Control',
            'slug' => 'sidbm-control',
            'type' => ApplicationSchema::TYPE_BUSINESS_APP,
            'base_url' => '',
            'has_financial_report' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        ApplicationSchema::flush();

        $product = LicenseProduct::query()->create([
            'application_id' => $applicationId,
            'code' => 'sidbm-control-base',
            'name' => 'SIDBM Control Base',
            'initial_fee' => 5000000,
            'monthly_renewal_price' => 500000,
            'annual_renewal_price' => 5000000,
            'base_whatsapp_message_quota' => 100,
            'base_whatsapp_instance_limit' => 1,
            'currency' => 'IDR',
            'is_active' => true,
        ]);

        $created = $this->api()
            ->postJson('/api/control/v1/invoices', [
                'tenant' => 'tenant-a',
                'purpose' => 'license_purchase',
                'status' => 'issued',
                'description' => 'Pembelian lisensi SIDBM',
                'items' => [[
                    'type' => 'license_purchase',
                    'description' => 'Lisensi SIDBM',
                    'quantity' => 1,
                    'unit_price' => 5000000,
                    'application_id' => $applicationId,
                    'billing_cycle' => 'monthly',
                    'metadata' => ['product_id' => (int) $product->row_id],
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.purpose', 'license_purchase')
            ->assertJsonPath('data.amount', '5000000.00');

        $invoiceId = (int) $created->json('data.id');

        $this->api()
            ->postJson('/api/control/v1/invoices/'.$invoiceId.'/payments', [
                'amount' => 5000000,
                'reference' => 'CONTROL-LICENSE-001',
            ])
            ->assertCreated()
            ->assertJsonPath('data.invoice.status', 'paid');

        $license = License::query()
            ->where('tenant_id', $this->testTenant->row_id)
            ->where('application_id', $applicationId)
            ->first();

        self::assertNotNull($license);
        self::assertSame('monthly', $license->billing_cycle);
        self::assertSame((int) $product->row_id, (int) $license->product_id);
        self::assertTrue($license->is_active);
        self::assertSame(
            '2026-02-15 10:00:00',
            $license->expires_at?->format('Y-m-d H:i:s'),
        );

        $item = InvoiceItem::query()->where('invoice_id', $invoiceId)->firstOrFail();
        self::assertSame(InvoiceItem::FULFILLMENT_APPLIED, $item->fulfillment_status);

        $this->api()
            ->getJson('/api/control/v1/tenants/tenant-a/subscription')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.active_license_count', 1)
            ->assertJsonPath('data.licenses.0.application_id', $applicationId)
            ->assertJsonPath('data.licenses.0.is_valid', true);
    }

    public function test_invoice_payment_is_idempotent_and_updates_status_atomically(): void
    {
        $invoiceA = $this->createInvoiceViaApi('tenant-a', 200000, 'tagihan-a');
        $tenantB = $this->makeTenant('tenant-b', 'Tenant B');
        $invoiceB = $this->createInvoiceViaApi((string) $tenantB->row_id, 100000, 'tagihan-b');

        $paymentUrl = '/api/control/v1/invoices/'.$invoiceA['public_id'].'/payments';
        $payload = [
            'amount' => 50000,
            'reference' => 'IDEM-PAY-001',
            'notes' => 'Transfer pertama',
        ];

        $this->api()
            ->postJson($paymentUrl, $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.amount', '50000.00')
            ->assertJsonPath('data.reference', 'IDEM-PAY-001')
            ->assertJsonPath('data.invoice.status', 'partially_paid')
            ->assertJsonPath('data.invoice.amount_paid', '50000.00')
            ->assertJsonPath('meta.idempotent_replay', false);

        $this->api()
            ->postJson($paymentUrl, $payload)
            ->assertOk()
            ->assertJsonPath('meta.idempotent_replay', true)
            ->assertJsonPath('data.invoice.amount_paid', '50000.00');

        self::assertSame(1, InvoicePayment::query()->where('invoice_id', $invoiceA['id'])->count());

        $this->api()
            ->postJson($paymentUrl, [
                'amount' => 60000,
                'reference' => 'IDEM-PAY-001',
                'notes' => 'Transfer pertama',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_IDEMPOTENCY_CONFLICT');

        $this->api()
            ->postJson($paymentUrl, [
                'amount' => 200000,
                'reference' => 'IDEM-PAY-TOO-MUCH',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PAYMENT_EXCEEDS_REMAINING');

        $this->api()
            ->postJson($paymentUrl, [
                'amount' => 150000,
                'reference' => 'IDEM-PAY-002',
                'paid_at' => '2026-01-15T10:00:00.123456+07:00',
            ])
            ->assertCreated()
            ->assertJsonPath('data.invoice.status', 'paid')
            ->assertJsonPath('data.invoice.amount_paid', '200000.00');

        $this->api()
            ->postJson($paymentUrl, [
                'amount' => 150000,
                'reference' => 'IDEM-PAY-002',
                'paid_at' => '2026-01-15T10:00:00.123456+07:00',
            ])
            ->assertOk()
            ->assertJsonPath('meta.idempotent_replay', true);

        $this->api()
            ->postJson($paymentUrl, [
                'amount' => 1,
                'reference' => 'IDEM-PAY-003',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVOICE_NOT_PAYABLE');

        self::assertSame(2, InvoicePayment::query()->where('invoice_id', $invoiceA['id'])->count());
        self::assertSame(
            $this->testTenant->row_id,
            InvoicePayment::query()->where('reference', 'IDEM-PAY-001')->value('tenant_id'),
        );

        $freshB = Invoice::query()->findOrFail($invoiceB['id']);
        self::assertSame('issued', $freshB->status);
        self::assertSame('0.00', (string) $freshB->amount_paid);

        $headerInvoice = $this->createInvoiceViaApi('tenant-a', 75000, 'tagihan-header-idempotency');
        $headerUrl = '/api/control/v1/invoices/'.$headerInvoice['id'].'/payments';

        $this->api()
            ->withHeader('Idempotency-Key', 'HEADER-IDEM-001')
            ->postJson($headerUrl, ['amount' => 75000, 'reference' => ''])
            ->assertCreated()
            ->assertJsonPath('data.reference', 'HEADER-IDEM-001')
            ->assertJsonPath('data.invoice.status', 'paid');

        $this->api()
            ->withHeader('Idempotency-Key', 'HEADER-IDEM-001')
            ->postJson($headerUrl, ['amount' => 75000])
            ->assertOk()
            ->assertJsonPath('meta.idempotent_replay', true);
    }

    public function test_invoice_void_persists_and_paid_invoice_cannot_be_voided(): void
    {
        $invoice = $this->createInvoiceViaApi('tenant-a', 100000, 'invoice-void');

        $this->api()
            ->postJson('/api/control/v1/invoices/'.$invoice['number'].'/void', [
                'reason' => 'Salah input',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'void')
            ->assertJsonPath('data.status_label', 'Dibatalkan');

        $this->assertDatabaseHas('invoices', [
            'row_id' => $invoice['id'],
            'status' => 'void',
        ], 'platform');

        $audit = AuditLog::query()
            ->where('action', 'invoice.void')
            ->where('subject_id', $invoice['id'])
            ->first();
        self::assertNotNull($audit);
        self::assertSame('Salah input', $audit->properties['reason']);

        $this->api()
            ->postJson('/api/control/v1/invoices/'.$invoice['id'].'/payments', [
                'amount' => 100000,
                'reference' => 'VOID-PAY-001',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVOICE_NOT_PAYABLE');

        $paid = $this->createInvoiceViaApi('tenant-a', 100000, 'invoice-paid');
        $this->api()
            ->postJson('/api/control/v1/invoices/'.$paid['id'].'/payments', [
                'amount' => 100000,
                'reference' => 'PAID-PAY-001',
            ])
            ->assertCreated()
            ->assertJsonPath('data.invoice.status', 'paid');

        $this->api()
            ->postJson('/api/control/v1/invoices/'.$paid['id'].'/void')
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVOICE_NOT_VOIDABLE');

        self::assertSame('paid', Invoice::query()->findOrFail($paid['id'])->status);
    }

    private function api(string $key = self::FULL_KEY): static
    {
        $this->flushHeaders();

        return $this->withHeader('X-Control-Key', $key);
    }

    private function makeTenant(string $code, string $name): Tenant
    {
        return Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => $code,
            'name' => $name,
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);
    }

    private function issueLicense(
        Tenant $tenant,
        \DateTimeInterface $expiresAt,
        bool $active,
        ?int $applicationId = null,
    ): License
    {
        return License::query()->create([
            'tenant_id' => (int) $tenant->row_id,
            'application_id' => $applicationId,
            'secret_hash' => hash('sha256', random_bytes(16)),
            'is_active' => $active,
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * @return array{id: int, public_id: string, number: string}
     */
    private function createInvoiceViaApi(string $tenantReference, int $amount, string $description): array
    {
        $response = $this->api()
            ->postJson('/api/control/v1/invoices', [
                'tenant' => $tenantReference,
                'status' => 'issued',
                'purpose' => 'training',
                'amount' => $amount,
                'description' => $description,
            ])
            ->assertCreated();

        return [
            'id' => (int) $response->json('data.id'),
            'public_id' => (string) $response->json('data.public_id'),
            'number' => (string) $response->json('data.number'),
        ];
    }
}
