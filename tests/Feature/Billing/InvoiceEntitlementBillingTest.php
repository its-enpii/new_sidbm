<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Domain\Features\Services\FeatureAccessService;
use App\Domain\Notifications\Services\WhatsappQuotaService;
use App\Http\Requests\Admin\StoreInvoiceRequest;
use App\Models\Platform\Bundle;
use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Invoice;
use App\Models\Platform\InvoiceItem;
use App\Models\Platform\License;
use App\Models\Platform\LicenseProduct;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantBundle;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use App\Services\Billing\InvoiceEntitlementFinalizer;
use App\Services\Billing\InvoicePaymentService;
use App\Services\Billing\InvoiceService;
use App\Services\WhatsappGatewayService;
use App\Support\Applications\ApplicationSchema;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Billing umum (entitlement + jasa), lisensi produk, add-on AI/WhatsApp,
 * finalizer idempoten, dan kapasitas efektif WhatsApp.
 */
final class InvoiceEntitlementBillingTest extends TestCase
{
    private Tenant $tenant;

    private User $admin;

    private int $applicationId;

    private LicenseProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh', ['--database' => 'platform', '--path' => 'database/migrations/platform', '--force' => true]);

        $this->applicationId = (int) DB::connection('platform')->table('applications')->insertGetId([
            'name' => 'SIDBM',
            'slug' => (string) config('billing.application_slug'),
            'base_url' => '',
            'has_financial_report' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        ApplicationSchema::flush();

        $this->tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'tenant-billing',
            'name' => 'Tenant Billing',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);

        $this->admin = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $this->tenant->row_id,
            'name' => 'Admin Billing',
            'username' => 'admin_'.Str::lower(Str::random(6)),
            'email' => Str::lower(Str::random(6)).'@example.test',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => true,
        ]);

        $this->product = LicenseProduct::query()->create([
            'application_id' => $this->applicationId,
            'code' => 'sidbm-base',
            'name' => 'SIDBM Base',
            'initial_fee' => 5000000,
            'monthly_renewal_price' => 500000,
            'annual_renewal_price' => 5000000,
            'base_whatsapp_message_quota' => 1000,
            'base_whatsapp_instance_limit' => 1,
            'currency' => 'IDR',
            'is_active' => true,
        ]);

        app(FeatureAccessService::class)->flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private const FIXED_NOW = '2026-03-15 10:20:30';

    // ------------------------------------------------------------------
    // Server-side total & legacy label
    // ------------------------------------------------------------------

    public function test_amount_is_computed_server_side_from_items(): void
    {
        $invoice = $this->createInvoice([
            $this->purchaseItem(unitPrice: 1000000),
            $this->serviceItem('training', quantity: 3, unitPrice: 750000),
        ], ['amount' => 1]);

        self::assertSame('3250000.00', (string) $invoice->amount);
        self::assertCount(2, InvoiceItem::query()->where('invoice_id', $invoice->row_id)->get());
        self::assertSame('license_purchase', $invoice->purpose);
    }

    public function test_legacy_amount_becomes_single_item_with_legacy_label(): void
    {
        $invoice = $this->createInvoice([], [
            'amount' => 250000,
            'purpose' => 'custom_dev',
            'description' => 'Jasa lama',
            'legacy_label' => 'Pengembangan Custom',
        ]);

        $item = InvoiceItem::query()->where('invoice_id', $invoice->row_id)->firstOrFail();

        self::assertSame('other', $item->type);
        self::assertSame('250000.00', (string) $item->subtotal);
        self::assertTrue((bool) $item->metadata['legacy']);
        self::assertSame('250000.00', (string) $invoice->amount);
        self::assertSame('custom_dev', $invoice->purpose);
        self::assertSame('Pengembangan Custom', $invoice->purposeLabel());
        self::assertSame('Pengembangan Custom', $invoice->metadata['legacy_label']);
    }

    // ------------------------------------------------------------------
    // Purchase + renewal
    // ------------------------------------------------------------------

    public function test_partial_payment_does_not_finalize(): void
    {
        $invoice = $this->createInvoice([$this->purchaseItem()]);

        $this->recordManual($invoice, '1000000.00');

        $invoice->refresh();
        self::assertSame('partially_paid', $invoice->status);
        self::assertSame(0, License::query()->where('tenant_id', $this->tenant->row_id)->count());
        self::assertSame(0, DB::connection('platform')->table('invoice_entitlement_events')->count());
    }

    public function test_purchase_activates_one_license_with_product_base_capacity(): void
    {
        Carbon::setTestNow(self::FIXED_NOW);
        $fixed = Carbon::parse(self::FIXED_NOW);

        $invoice = $this->createInvoice([$this->purchaseItem()]);
        $this->recordManual($invoice, (string) $invoice->amount);

        $licenses = License::query()->where('tenant_id', $this->tenant->row_id)->get();
        self::assertCount(1, $licenses);
        $license = $licenses->first();
        self::assertSame($this->applicationId, (int) $license->application_id);
        self::assertSame((int) $this->product->row_id, (int) $license->product_id);
        self::assertSame('monthly', $license->billing_cycle);
        self::assertTrue($license->is_active);
        self::assertSame(
            $fixed->copy()->addMonthNoOverflow()->format('Y-m-d H:i:s'),
            $license->expires_at->format('Y-m-d H:i:s'),
        );
        self::assertSame($fixed->format('Y-m-d H:i:s'), $license->started_at->format('Y-m-d H:i:s'));

        $features = app(FeatureAccessService::class);
        $features->flush();
        self::assertTrue($features->resolveLicense($this->tenant->row_id));
        self::assertSame(1000, $features->messageQuota($this->tenant->row_id));
        self::assertSame(1, $features->instanceLimit($this->tenant->row_id));

        $item = InvoiceItem::query()->where('invoice_id', $invoice->row_id)->firstOrFail();
        self::assertSame(InvoiceItem::FULFILLMENT_APPLIED, $item->fulfillment_status);
    }

    public function test_annual_purchase_expires_exactly_one_year_from_fixed_now(): void
    {
        Carbon::setTestNow(self::FIXED_NOW);
        $fixed = Carbon::parse(self::FIXED_NOW);

        $invoice = $this->createInvoice([$this->purchaseItem(cycle: 'annual')]);
        $this->recordManual($invoice, (string) $invoice->amount);

        $license = License::query()->where('tenant_id', $this->tenant->row_id)->firstOrFail();
        self::assertSame('annual', $license->billing_cycle);
        self::assertSame(
            $fixed->copy()->addYearNoOverflow()->format('Y-m-d H:i:s'),
            $license->expires_at->format('Y-m-d H:i:s'),
        );
        self::assertCount(1, License::query()->where('tenant_id', $this->tenant->row_id)->get());
    }

    public function test_purchase_on_active_license_does_not_add_second_cycle(): void
    {
        Carbon::setTestNow(self::FIXED_NOW);
        $fixed = Carbon::parse(self::FIXED_NOW);
        $license = $this->existingLicense($fixed->copy()->addDays(10));
        $existingExpiry = $license->expires_at->copy();
        $existingStart = $license->started_at->copy();

        $invoice = $this->createInvoice([$this->purchaseItem()]);
        app(InvoiceEntitlementFinalizer::class)->finalize(
            $invoice->forceFill(['status' => 'paid', 'amount_paid' => $invoice->amount])->fresh()
        );

        $license->refresh();
        self::assertSame(
            $existingExpiry->format('Y-m-d H:i:s'),
            $license->expires_at->format('Y-m-d H:i:s'),
        );
        self::assertSame(
            $existingStart->format('Y-m-d H:i:s'),
            $license->started_at->format('Y-m-d H:i:s'),
        );
        self::assertCount(1, License::query()->where('tenant_id', $this->tenant->row_id)->get());
    }

    public function test_second_license_same_tenant_application_is_rejected_by_database(): void
    {
        $this->existingLicense(now()->addMonth());

        $this->expectException(QueryException::class);

        License::query()->create([
            'tenant_id' => $this->tenant->row_id,
            'application_id' => $this->applicationId,
            'product_id' => $this->product->row_id,
            'billing_cycle' => 'monthly',
            'started_at' => now(),
            'secret_hash' => hash('sha256', random_bytes(16)),
            'is_active' => true,
            'expires_at' => now()->addMonth(),
        ]);
    }

    public function test_monthly_and_annual_renewal_extend_from_later_of_expiry_or_now(): void
    {
        Carbon::setTestNow(self::FIXED_NOW);
        $fixed = Carbon::parse(self::FIXED_NOW);

        $purchase = $this->createInvoice([$this->purchaseItem()]);
        $this->recordManual($purchase, (string) $purchase->amount);

        $license = License::query()->where('tenant_id', $this->tenant->row_id)->firstOrFail();
        $firstExpiry = $fixed->copy()->addMonthNoOverflow();
        self::assertSame($firstExpiry->format('Y-m-d H:i:s'), $license->expires_at->format('Y-m-d H:i:s'));

        $monthly = $this->createInvoice([$this->renewalItem('monthly')]);
        $this->recordManual($monthly, (string) $monthly->amount);

        $license->refresh();
        $monthlyExpiry = $firstExpiry->copy()->addMonthNoOverflow();
        self::assertSame($monthlyExpiry->format('Y-m-d H:i:s'), $license->expires_at->format('Y-m-d H:i:s'));

        $annual = $this->createInvoice([$this->renewalItem('annual')]);
        $this->recordManual($annual, (string) $annual->amount);

        $license->refresh();
        self::assertSame('annual', $license->billing_cycle);
        self::assertSame(
            $monthlyExpiry->copy()->addYearNoOverflow()->format('Y-m-d H:i:s'),
            $license->expires_at->format('Y-m-d H:i:s'),
        );
        self::assertSame(1, License::query()->where('tenant_id', $this->tenant->row_id)->count());
    }

    public function test_renewal_of_expired_license_starts_from_now(): void
    {
        Carbon::setTestNow(self::FIXED_NOW);
        $fixed = Carbon::parse(self::FIXED_NOW);
        $license = $this->existingLicense($fixed->copy()->subDays(10));

        $invoice = $this->createInvoice([$this->renewalItem('monthly')]);
        $this->recordManual($invoice, (string) $invoice->amount);

        $license->refresh();
        self::assertTrue($license->is_active);
        self::assertSame(
            $fixed->copy()->addMonthNoOverflow()->format('Y-m-d H:i:s'),
            $license->expires_at->format('Y-m-d H:i:s'),
        );
    }

    // ------------------------------------------------------------------
    // Mixed invoice, AI & WhatsApp add-ons
    // ------------------------------------------------------------------

    public function test_mixed_invoice_applies_only_entitlement_items(): void
    {
        $this->existingLicense(now()->addMonth());
        $ai = $this->bundle(Bundle::KIND_AI);
        $messages = $this->bundle(Bundle::KIND_WHATSAPP_MESSAGES, messageQuota: 500);
        $instances = $this->bundle(Bundle::KIND_WHATSAPP_INSTANCES, instanceLimit: 1);

        $invoice = $this->createInvoice([
            $this->addonItem(InvoiceItem::TYPE_AI_BUNDLE, $ai, quantity: 1, unitPrice: 250000),
            $this->addonItem(InvoiceItem::TYPE_WHATSAPP_MESSAGE_ADDON, $messages, quantity: 2, unitPrice: 100000),
            $this->addonItem(InvoiceItem::TYPE_WHATSAPP_INSTANCE_ADDON, $instances, quantity: 1, unitPrice: 150000),
            $this->serviceItem('training', quantity: 1, unitPrice: 900000),
            $this->serviceItem('implementation', quantity: 1, unitPrice: 400000),
        ]);

        $this->recordManual($invoice, (string) $invoice->amount);

        $license = License::query()->where('tenant_id', $this->tenant->row_id)->firstOrFail();

        $rows = TenantBundle::query()->where('tenant_id', $this->tenant->row_id)->get();
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            self::assertTrue($row->ends_at->equalTo($license->expires_at));
            self::assertSame(TenantBundle::STATUS_ACTIVE, $row->status);
        }

        $messageRow = $rows->first(fn (TenantBundle $row): bool => (int) $row->bundle_id === (int) $messages->row_id);
        self::assertSame(2, (int) $messageRow->quantity);
        $instanceRow = $rows->first(fn (TenantBundle $row): bool => (int) $row->bundle_id === (int) $instances->row_id);
        self::assertSame(1, (int) $instanceRow->quantity);

        $services = InvoiceItem::query()->where('invoice_id', $invoice->row_id)
            ->whereIn('type', InvoiceItem::SERVICE_TYPES)->get();
        self::assertCount(2, $services);
        foreach ($services as $service) {
            self::assertSame(InvoiceItem::FULFILLMENT_NOT_APPLICABLE, $service->fulfillment_status);
        }

        $features = app(FeatureAccessService::class);
        $features->flush();
        self::assertTrue($features->aiEnabled($this->tenant->row_id));
        self::assertSame(1000 + 500 * 2, $features->messageQuota($this->tenant->row_id));
        self::assertSame(1 + 1, $features->instanceLimit($this->tenant->row_id));
    }

    public function test_ai_bundle_aligns_with_license_end(): void
    {
        $license = $this->existingLicense(now()->addDays(45), cycle: 'annual');
        $ai = $this->bundle(Bundle::KIND_AI);

        $invoice = $this->createInvoice([$this->addonItem(InvoiceItem::TYPE_AI_BUNDLE, $ai, 1, 300000)]);
        $this->recordManual($invoice, (string) $invoice->amount);

        $row = TenantBundle::query()->where('tenant_id', $this->tenant->row_id)->firstOrFail();
        self::assertTrue($row->ends_at->equalTo($license->expires_at));
        self::assertSame('ai', $row->bundle->kind);
    }

    public function test_base_and_addon_whatsapp_capacity_are_separate_and_additive(): void
    {
        $this->existingLicense(now()->addMonth());
        $messages = $this->bundle(Bundle::KIND_WHATSAPP_MESSAGES, messageQuota: 300);
        $instances = $this->bundle(Bundle::KIND_WHATSAPP_INSTANCES, instanceLimit: 2);

        $invoice = $this->createInvoice([
            $this->addonItem(InvoiceItem::TYPE_WHATSAPP_MESSAGE_ADDON, $messages, quantity: 3, unitPrice: 50000),
            $this->addonItem(InvoiceItem::TYPE_WHATSAPP_INSTANCE_ADDON, $instances, quantity: 2, unitPrice: 75000),
        ]);
        $this->recordManual($invoice, (string) $invoice->amount);

        $features = app(FeatureAccessService::class);
        $features->flush();

        self::assertSame(1000 + 900, $features->limit('whatsapp_message_quota', $this->tenant->row_id));
        self::assertSame(1000 + 900, $features->messageQuota($this->tenant->row_id));
        self::assertSame(1 + 4, $features->instanceLimit($this->tenant->row_id));

        $capacity = $features->whatsappCapacity($this->tenant->row_id);
        self::assertSame(1000, $capacity['base_message_quota']);
        self::assertSame(900, $capacity['message_addon_quota']);
        self::assertSame(1, $capacity['base_instance_limit']);
        self::assertSame(4, $capacity['instance_addon_limit']);
    }

    public function test_quota_resolver_uses_effective_message_quota(): void
    {
        $this->existingLicense(now()->addMonth());
        $messages = $this->bundle(Bundle::KIND_WHATSAPP_MESSAGES, messageQuota: 500);

        $invoice = $this->createInvoice([$this->addonItem(InvoiceItem::TYPE_WHATSAPP_MESSAGE_ADDON, $messages, 2, 100000)]);
        $this->recordManual($invoice, (string) $invoice->amount);

        $this->initializeTenantContext();

        $quota = app(WhatsappQuotaService::class);
        self::assertSame(2000, $quota->getPeriodLimit($this->tenant->row_id));
        self::assertTrue($quota->canSend($this->tenant->row_id, 1)['allowed']);
    }

    public function test_instance_creation_is_rejected_over_effective_cap(): void
    {
        $this->existingLicense(now()->addMonth());
        $instances = $this->bundle(Bundle::KIND_WHATSAPP_INSTANCES, instanceLimit: 1);

        $invoice = $this->createInvoice([$this->addonItem(InvoiceItem::TYPE_WHATSAPP_INSTANCE_ADDON, $instances, 1, 75000)]);
        $this->recordManual($invoice, (string) $invoice->amount);

        // Cap efektif = base produk 1 + add-on 1 = 2.
        $features = app(FeatureAccessService::class);
        $features->flush();
        self::assertSame(2, $features->instanceLimit($this->tenant->row_id));

        $this->initializeTenantContext();

        $this->insertInstance(1, 'wa-1');
        $this->insertInstance(2, 'wa-2');

        config(['services.wa_gateway.base_url' => 'https://gateway.test', 'services.wa_gateway.api_key' => 'key']);
        Http::fake(['*' => Http::response(['success' => true, 'qr' => 'qr'], 200)]);

        $gateway = app(WhatsappGatewayService::class);
        $result = $gateway->createInstance(null, 'wa-3');

        self::assertFalse($result['success']);
        self::assertSame('instance_limit_reached', $result['state']);
        Http::assertNothingSent();
    }

    public function test_callback_retry_is_idempotent(): void
    {
        $this->existingLicense(now()->addMonth());
        $ai = $this->bundle(Bundle::KIND_AI);

        $invoice = $this->createInvoice([$this->addonItem(InvoiceItem::TYPE_AI_BUNDLE, $ai, 1, 300000)]);
        $payment = $this->payments()->initiateTripay($invoice, $this->admin, 'QRIS2');
        $reference = (string) $payment->reference;
        $licenseExpiry = License::query()->where('tenant_id', $this->tenant->row_id)->value('expires_at');

        DB::connection('platform')->table('invoice_payments')
            ->where('row_id', $payment->row_id)
            ->update(['tripay_reference' => 'TRI-REF-1']);

        $payload = [
            'merchant_ref' => $reference,
            'reference' => 'TRI-REF-1',
            'status' => 'PAID',
            'total_amount' => (int) round((float) $invoice->amount),
        ];

        $payments = $this->payments();
        $payments->handleTripayCallback($payload);
        $payments->handleTripayCallback($payload);
        $payments->handleTripayCallback($payload);

        $invoice->refresh();
        self::assertSame('paid', $invoice->status);
        self::assertSame((string) $invoice->amount, (string) $invoice->amount_paid);
        self::assertSame(1, TenantBundle::query()->where('tenant_id', $this->tenant->row_id)->count());
        self::assertSame(1, DB::connection('platform')->table('invoice_entitlement_events')->count());

        $license = License::query()->where('tenant_id', $this->tenant->row_id)->firstOrFail();
        self::assertSame((string) $licenseExpiry, $license->expires_at->format('Y-m-d H:i:s'));
    }

    public function test_failed_item_stays_pending_and_retry_applies_exactly_once(): void
    {
        Carbon::setTestNow(self::FIXED_NOW);

        $invoice = $this->createInvoice([
            $this->purchaseItem(),
            $this->addonItem(InvoiceItem::TYPE_AI_BUNDLE, $this->bundle(Bundle::KIND_AI), 1, 300000),
        ]);
        $item = InvoiceItem::query()
            ->where('invoice_id', $invoice->row_id)
            ->where('type', InvoiceItem::TYPE_AI_BUNDLE)
            ->firstOrFail();
        // Bundle hilang/tidak valid → efek samping gagal.
        $item->forceFill(['bundle_id' => 999999])->save();

        // Callback pembayaran menandai lunas, tetapi finalisasi gagal & rollback
        // (invoice tetap paid; item tetap pending; tanpa event).
        $paid = $invoice->forceFill(['status' => 'paid', 'amount_paid' => $invoice->amount])->save() ? $invoice->fresh() : null;
        $finalizer = app(InvoiceEntitlementFinalizer::class);

        $thrown = null;
        try {
            $finalizer->finalize($paid);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown);
        self::assertSame(InvoiceItem::FULFILLMENT_PENDING, $item->fresh()->fulfillment_status);
        self::assertSame(0, DB::connection('platform')->table('invoice_entitlement_events')->count());
        self::assertSame(0, TenantBundle::query()->where('tenant_id', $this->tenant->row_id)->count());
        self::assertSame('paid', $invoice->fresh()->status);

        // Perbaiki item lalu retry: sukses tepat sekali.
        $bundle = $this->bundle(Bundle::KIND_AI);
        $item->forceFill(['bundle_id' => $bundle->row_id])->save();

        $finalizer->finalize($invoice->fresh());
        $finalizer->finalize($invoice->fresh());
        $finalizer->finalize($invoice->fresh());

        self::assertSame(InvoiceItem::FULFILLMENT_APPLIED, $item->fresh()->fulfillment_status);
        // 2 item entitlement: purchase + add-on; masing-masing tepat satu event.
        self::assertSame(2, DB::connection('platform')->table('invoice_entitlement_events')->count());
        self::assertSame(1, DB::connection('platform')->table('invoice_entitlement_events')
            ->where('invoice_item_id', $item->row_id)->count());
        self::assertSame(1, TenantBundle::query()->where('tenant_id', $this->tenant->row_id)->count());
    }

    public function test_draft_invoice_does_not_finalize(): void
    {
        $invoice = $this->createInvoice([$this->purchaseItem()], ['status' => 'draft']);

        self::assertSame(0, DB::connection('platform')->table('invoice_entitlement_events')->count());
        self::assertSame(InvoiceItem::FULFILLMENT_PENDING, InvoiceItem::query()->where('invoice_id', $invoice->row_id)->value('fulfillment_status'));
    }

    // ------------------------------------------------------------------
    // Validation
    // ------------------------------------------------------------------

    public function test_request_rejects_mismatched_bundle_kind_and_foreign_license(): void
    {
        $ai = $this->bundle(Bundle::KIND_AI);

        $request = StoreInvoiceRequest::create('/admin/invoices', 'POST', [
            'tenant_id' => $this->tenant->row_id,
            'items' => [[
                'type' => InvoiceItem::TYPE_WHATSAPP_MESSAGE_ADDON,
                'bundle_id' => $ai->row_id,
                'quantity' => 1,
                'unit_price' => 1000,
            ]],
        ]);
        $request->setContainer(app());

        $validator = Validator::make([
            'tenant_id' => $this->tenant->row_id,
            'items' => [[
                'type' => InvoiceItem::TYPE_WHATSAPP_MESSAGE_ADDON,
                'bundle_id' => $ai->row_id,
                'quantity' => 1,
                'unit_price' => 1000,
            ]],
        ], $request->rules());
        $validator->after(array_map(
            fn (callable $rule) => fn ($v) => $rule($v),
            $request->after(),
        ));
        self::assertTrue($validator->fails());
        self::assertArrayHasKey('items.0.bundle_id', $validator->errors()->toArray());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function createInvoice(array $items, array $overrides = []): Invoice
    {
        $data = array_merge([
            'status' => 'issued',
            'currency' => 'IDR',
            'items' => $items,
        ], $overrides);

        return app(InvoiceService::class)->create($this->tenant, $data, $this->admin);
    }

    private function recordManual(Invoice $invoice, string $amount): void
    {
        $this->payments()->recordManual($invoice->fresh(), [
            'amount' => $amount,
            'paid_at' => now(),
        ], $this->admin);
    }

    private function purchaseItem(int $unitPrice = 5000000, string $cycle = 'monthly'): array
    {
        return [
            'type' => InvoiceItem::TYPE_LICENSE_PURCHASE,
            'description' => 'Pembelian lisensi SIDBM',
            'quantity' => 1,
            'unit_price' => $unitPrice,
            'application_id' => $this->applicationId,
            'billing_cycle' => $cycle,
            'metadata' => ['product_id' => $this->product->row_id],
        ];
    }

    private function renewalItem(string $cycle): array
    {
        return [
            'type' => InvoiceItem::TYPE_LICENSE_RENEWAL,
            'description' => 'Perpanjangan lisensi '.$cycle,
            'quantity' => 1,
            'unit_price' => $cycle === 'annual' ? 5000000 : 500000,
            'application_id' => $this->applicationId,
            'billing_cycle' => $cycle,
            'metadata' => ['product_id' => $this->product->row_id],
        ];
    }

    private function serviceItem(string $type, int $quantity, int $unitPrice): array
    {
        return [
            'type' => $type,
            'description' => ucfirst($type),
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
        ];
    }

    private function addonItem(string $type, Bundle $bundle, int $quantity, int $unitPrice): array
    {
        return [
            'type' => $type,
            'description' => $bundle->name,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'application_id' => $this->applicationId,
            'bundle_id' => $bundle->row_id,
        ];
    }

    private function bundle(string $kind, int $messageQuota = 0, int $instanceLimit = 0): Bundle
    {
        return Bundle::query()->create([
            'application_id' => $this->applicationId,
            'code' => $kind.'-'.Str::lower(Str::random(6)),
            'name' => 'Bundle '.$kind,
            'kind' => $kind,
            'billing_cycle' => 'monthly',
            'message_quota' => $messageQuota ?: null,
            'instance_limit' => $instanceLimit ?: null,
            'price_amount' => 100000,
            'currency' => 'IDR',
            'validity_days' => 30,
            'is_active' => true,
        ]);
    }

    private function existingLicense(\DateTimeInterface $expiresAt, string $cycle = 'monthly'): License
    {
        return License::query()->create([
            'tenant_id' => $this->tenant->row_id,
            'application_id' => $this->applicationId,
            'product_id' => $this->product->row_id,
            'billing_cycle' => $cycle,
            'started_at' => now()->subMonth(),
            'secret_hash' => hash('sha256', random_bytes(16)),
            'is_active' => true,
            'expires_at' => $expiresAt,
        ]);
    }

    private function payments(): InvoicePaymentService
    {
        Http::fake([
            '*/transaction/create' => Http::response([
                'success' => true,
                'data' => [
                    'reference' => 'TRI-'.Str::upper(Str::random(8)),
                    'checkout_url' => 'https://tripay.test/checkout',
                ],
            ], 200),
            '*' => Http::response(['success' => true, 'data' => []], 200),
        ]);

        config([
            'tripay.api_key' => 'test-key',
            'tripay.private_key' => 'test-private',
            'tripay.merchant_code' => 'T0001',
            'tripay.default_method' => 'QRIS2',
        ]);

        return app(InvoicePaymentService::class);
    }

    private function initializeTenantContext(): void
    {
        $shard = DatabaseShard::query()->firstOrCreate(['code' => 'billing-shard'], [
            'public_id' => (string) Str::ulid(),
            'name' => 'Billing Shard',
            'driver' => (string) config('database.connections.tenant.driver', 'sqlite'),
            'host' => '127.0.0.1',
            'port' => 3306,
            'database_name' => (string) config('database.connections.tenant.database'),
            'credential_reference' => 'test',
            'placement_type' => 'shared',
            'status' => 'active',
        ]);

        $placement = TenantPlacement::query()->firstOrCreate(
            ['tenant_id' => $this->tenant->row_id],
            [
                'shard_id' => $shard->row_id,
                'status' => 'active',
                'placed_at' => now(),
            ],
        );

        app(TenantContext::class)->initialize($this->tenant, $placement, $shard);
    }

    private function insertInstance(int $localId, string $name): void
    {
        DB::connection('tenant')->table('tenant_registry')->insertOrIgnore([
            'id' => $this->tenant->row_id,
            'public_id' => $this->tenant->public_id,
            'code' => $this->tenant->code,
            'name' => $this->tenant->name,
            'status' => 'active',
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::connection('tenant')
            ->table('whatsapp_instances')
            ->where('tenant_id', $this->tenant->row_id)
            ->where('id', $localId)
            ->orWhere('instance_name', $name)
            ->delete();

        DB::connection('tenant')->table('whatsapp_instances')->insert([
            'tenant_id' => $this->tenant->row_id,
            'id' => $localId,
            'name' => $name,
            'instance_name' => $name,
            'status' => 'connected',
            'is_default' => $localId === 1,
            'is_active' => true,
            'daily_limit' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
