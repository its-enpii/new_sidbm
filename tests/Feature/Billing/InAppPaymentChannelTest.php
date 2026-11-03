<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Invoice;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class InAppPaymentChannelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);

        Artisan::call('migrate:fresh', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);
    }

    public function test_user_can_view_invoice_with_payment_channels(): void
    {
        [$user, $tenant, $invoice] = $this->createTenantInvoice('tenant_va_1');

        $response = $this->actingAs($user)
            ->get("/billing/invoices/{$invoice->row_id}");

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Billing/Invoices/Show')
            ->has('channels')
            ->where('invoice.number', $invoice->number)
        );
    }

    public function test_user_can_initiate_bank_virtual_account_payment(): void
    {
        [$user, $tenant, $invoice] = $this->createTenantInvoice('tenant_va_2');

        config([
            'tripay.merchant_code' => 'T12345',
            'tripay.api_key' => 'test-api-key',
            'tripay.private_key' => 'test-private-key',
        ]);

        Http::fake([
            'https://tripay.co.id/api-sandbox/transaction/create' => Http::response([
                'success' => true,
                'data' => [
                    'reference' => 'DEV-T12345-001',
                    'merchant_ref' => 'REF-001',
                    'payment_method' => 'BCAVA',
                    'payment_name' => 'BCA Virtual Account',
                    'pay_code' => '88081234567890',
                    'amount' => 250000,
                    'fee_customer' => 4000,
                    'total_amount' => 254000,
                    'expired_time' => time() + 86400,
                    'instructions' => [
                        [
                            'title' => 'Pembayaran via m-BCA (BCA Mobile)',
                            'steps' => [
                                'Pilih menu m-Transfer > BCA Virtual Account.',
                                'Masukkan nomor Virtual Account 88081234567890.',
                                'Konfirmasi dan masukkan PIN m-BCA.',
                            ],
                        ],
                    ],
                    'checkout_url' => 'https://tripay.co.id/checkout/DEV-T12345-001',
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)
            ->post("/billing/invoices/{$invoice->row_id}/pay", [
                'payment_method' => 'BCAVA',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('invoice_payments', [
            'invoice_id' => $invoice->row_id,
            'method' => 'tripay',
            'status' => 'pending',
            'tripay_reference' => 'DEV-T12345-001',
        ], 'platform');
    }

    public function test_user_can_initiate_qris_payment_with_in_app_qr_details(): void
    {
        [$user, $tenant, $invoice] = $this->createTenantInvoice('tenant_qris_1');

        config([
            'tripay.merchant_code' => 'T12345',
            'tripay.api_key' => 'test-api-key',
            'tripay.private_key' => 'test-private-key',
        ]);

        Http::fake([
            'https://tripay.co.id/api-sandbox/transaction/create' => Http::response([
                'success' => true,
                'data' => [
                    'reference' => 'DEV-T12345-QRIS',
                    'merchant_ref' => 'REF-QRIS-001',
                    'payment_method' => 'QRIS2',
                    'payment_name' => 'QRIS',
                    'amount' => 250000,
                    'fee_customer' => 0,
                    'total_amount' => 250000,
                    'expired_time' => time() + 86400,
                    'qr_url' => 'https://tripay.co.id/qr/DEV-T12345-QRIS.png',
                    'qr_string' => '00020101021226610014ID.CO.QRIS.WWW01189360000000000000000215DEV-T12345-QRIS5204541153033605802ID5908SIDBM5802ID6304ABCD',
                    'instructions' => [
                        [
                            'title' => 'Pembayaran via QRIS',
                            'steps' => [
                                'Buka aplikasi m-Banking atau e-Wallet Anda.',
                                'Pindai kode QR yang tampil di halaman ini.',
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post("/billing/invoices/{$invoice->row_id}/pay", [
                'payment_method' => 'QRIS2',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $response = $this->actingAs($user)
            ->get("/billing/invoices/{$invoice->row_id}");

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Billing/Invoices/Show')
            ->where('active_payment.method_code', 'QRIS2')
            ->where('active_payment.gateway', 'tripay')
            ->where('active_payment.payment_name', 'QRIS')
            ->where('active_payment.qr_url', 'https://tripay.co.id/qr/DEV-T12345-QRIS.png')
            ->where('active_payment.qr_string', fn ($value) => is_string($value) && str_starts_with($value, '000201'))
            ->where('active_payment.total_amount', 250000)
            ->where('active_payment.expired_time', fn ($value) => is_string($value) && $value !== '')
            ->has('active_payment.instructions', 1)
        );
    }

    public function test_in_app_payment_surface_has_no_external_navigation(): void
    {
        [$user, $tenant, $invoice] = $this->createTenantInvoice('tenant_qris_2');

        $invoice->payments()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenant->row_id,
            'method' => 'tripay',
            'status' => 'pending',
            'amount' => 250000,
            'reference' => 'REF-QRIS-002',
            'tripay_reference' => 'DEV-T12345-QRIS-2',
            'tripay_checkout_url' => 'https://tripay.co.id/checkout/DEV-T12345-QRIS-2',
            'tripay_payload' => [
                'reference' => 'DEV-T12345-QRIS-2',
                'payment_method' => 'QRIS2',
                'payment_name' => 'QRIS',
                'amount' => 250000,
                'total_amount' => 250000,
                'expired_time' => time() + 86400,
                'qr_url' => 'https://tripay.co.id/qr/DEV-T12345-QRIS-2.png',
                'qr_string' => '00020101021226610014ID.CO.QRIS.WWW01189360000000000000000215DEV-T12345-QRIS-25204541153033605802ID5908SIDBM5802ID6304ABCD',
                'instructions' => [
                    ['title' => 'Pembayaran via QRIS', 'steps' => ['Pindai kode QR di layar ini.']],
                ],
            ],
        ]);

        $response = $this->actingAs($user)
            ->get("/billing/invoices/{$invoice->row_id}");

        $response->assertOk();
        $source = $response->getContent();
        $this->assertIsString($source);
        $this->assertStringContainsString('Invoices\\/Show', $source);

        $violations = [
            'target="_blank"',
            'target=\'_blank\'',
            'window.location',
            '<a ',
            '<a\n',
            'checkout_url',
            'tripay.co.id/checkout',
            'Unduh QR',
            'download="qris_invoice.png"',
            'active_payment.checkout_url',
            'tripay_checkout_url',
        ];

        foreach ($violations as $needle) {
            $this->assertStringNotContainsString($needle, $source, "Payment surface must stay in-app; found [{$needle}].");
        }

        preg_match_all('/<iframe\b[^>]*\bsrc="([^"]+)"/i', $source, $iframes);
        foreach ($iframes[1] as $iframeSrc) {
            $this->assertStringStartsWith('/', $iframeSrc, 'Payment surface must not embed external navigation.');
        }

        // QR asset is embedded directly (rendered client-side from the safe prop).
        $this->assertStringContainsString('qr_url', $source);
        $this->assertStringContainsString('qr_string', $source);
    }

    public function test_user_can_check_status_and_sync_paid_invoice(): void
    {
        [$user, $tenant, $invoice] = $this->createTenantInvoice('tenant_va_3');

        config([
            'tripay.merchant_code' => 'T12345',
            'tripay.api_key' => 'test-api-key',
            'tripay.private_key' => 'test-private-key',
        ]);

        $invoice->payments()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenant->row_id,
            'method' => 'tripay',
            'status' => 'pending',
            'amount' => 250000,
            'reference' => 'MERCHANT-REF-99',
            'tripay_reference' => 'DEV-T12345-SYNC',
            'tripay_payload' => [
                'merchant_ref' => 'MERCHANT-REF-99',
                'reference' => 'DEV-T12345-SYNC',
                'status' => 'UNPAID',
            ],
        ]);

        Http::fake([
            'https://tripay.co.id/api-sandbox/transaction/detail*' => Http::response([
                'success' => true,
                'data' => [
                    'merchant_ref' => 'MERCHANT-REF-99',
                    'reference' => 'DEV-T12345-SYNC',
                    'status' => 'PAID',
                    'amount_received' => 250000,
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)
            ->post("/billing/invoices/{$invoice->row_id}/check-status");

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertEqualsWithDelta(250000.0, (float) $invoice->amount_paid, 0.02);
    }

    /**
     * @return array{0: User, 1: Tenant, 2: Invoice}
     */
    private function createTenantInvoice(string $code): array
    {
        $shard = DatabaseShard::query()->firstOrCreate(
            ['code' => 'local'],
            [
                'public_id' => (string) Str::ulid(),
                'name' => 'Local Shard',
                'driver' => (string) config('database.connections.tenant.driver', 'mysql'),
                'host' => 'mysql',
                'port' => 3306,
                'database_name' => (string) config('database.connections.tenant.database'),
                'credential_reference' => 'local',
                'placement_type' => 'shared',
                'status' => 'active',
            ],
        );

        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => $code,
            'name' => strtoupper($code).' Tenant',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
            'metadata' => ['domains' => ['localhost']],
        ]);

        TenantPlacement::query()->create([
            'tenant_id' => $tenant->row_id,
            'shard_id' => $shard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);

        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Billing Admin',
            'email' => Str::lower((string) Str::ulid()).'@example.test',
            'username' => 'admin_'.Str::lower(Str::random(8)),
            'password' => 'password',
            'status' => 'active',
            'tenant_id' => $tenant->row_id,
        ]);

        TenantMembership::query()->create([
            'tenant_id' => $tenant->row_id,
            'user_id' => $user->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'public_id' => (string) Str::ulid(),
            'number' => 'INV-TEST-'.Str::upper(Str::random(6)),
            'tenant_id' => $tenant->row_id,
            'purpose' => 'other',
            'status' => 'issued',
            'amount' => 250000,
            'amount_paid' => 0,
            'currency' => 'IDR',
            'due_at' => now()->addDays(7)->toDateString(),
        ]);

        config(['tenancy.local_tenant' => $code]);

        return [$user, $tenant, $invoice];
    }
}
