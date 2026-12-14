# Integrasi Payment Gateway & Lisensi Tenant

Document ID: `docs/BILLING_PAYMENT_AUTOMATION.md`
Status: **aktif**

## 1. Ringkasan implementasi

- Gateway: Duitku, Tripay, dan Xendit dengan kredensial terpusat di `PlatformSettingService` dan fallback ke config env masing-masing (`config/duitku.php`, `config/tripay.php`, `config/xendit.php`).
- Channel default: QRIS, Virtual Account bank, dan kartu kredit/debit pada Xendit; daftar channel bawaan di `defaultChannels()` pada tiap client.
- In-app payment: `resources/js/Pages/Billing/Invoices/Show.vue`.
- Pembayaran callback diterima dan disinkronkan oleh `InvoicePaymentService`.
- Akses tenant dinilai oleh lisensi via `EnsureSubscriptionActive` (alias `subscription.active`) dan `FeatureAccessService::resolveLicense()`.

Tidak ada command `subscriptions:generate-invoices` atau `subscriptions:check-overdue`. Tidak ada scheduler auto-invoice. `routes/console.php` hanya menjadwalkan `model:prune` harian pada `02:30`.

## 2. Alur pembayaran

### 2.1 Tenant

1. Tenant membuka `/billing/invoices/{invoice}`.
2. Memilih channel pembayaran.
3. `POST /billing/invoices/{invoice}/pay` memanggil `Billing\InvoiceController::pay()` (alias route `TenantInvoiceController`).
4. `pay()` memilih gateway aktif lalu memanggil `InvoicePaymentService::initiateTripay()`/`initiateDuitku()`/`initiateXendit()`; service membuat `InvoicePayment` (`status='pending'`) dan meminta payload transaksi ke client gateway.
5. Tenant menampilkan QR/VA dan tombol **Cek Status Pembayaran**.
6. Callback diterima di `POST /tripay/callback` dan diproses `InvoicePaymentService::handleTripayCallback()`.

### 2.2 Gateway

Duitku:

- Inquiry transaksi: `POST /v2/inquiry`
- Daftar channel: `POST /paymentmethod/getpaymentmethod`
- Status: `POST /transactionStatus`
- Callback: `POST /duitku/callback`
- Signature callback: `MD5(merchantCode + amount + merchantOrderId + apiKey)`

Tripay:

- Transaksi: `POST /transaction/create`
- Callback: `POST /tripay/callback`
- Signature transaksi: `HMAC-SHA256(merchantCode + merchantRef + amount, privateKey)`
- Signature callback: `HMAC-SHA256(rawBody, privateKey)`

Xendit:

- Transaksi: `POST /v2/invoices`
- Status: `GET /v2/invoices/{invoice_id}`
- Callback: `POST /xendit/callback`
- Verifikasi: header `x-callback-token` via `XenditClient::verifyCallbackToken()`

## 3. Pembayaran dan lisensi

`InvoicePaymentService` memperbarui `InvoicePayment` dan `Invoice.amount_paid`, lalu memanggil `InvoiceService::refreshStatus()`. Saat invoice lunas, `InvoiceEntitlementFinalizer` mengaktifkan/perpanjang lisensi dan bundle terkait.

`EnsureSubscriptionActive` memeriksa `FeatureAccessService::resolveLicense()`; tanpa lisensi valid, request JSON ditolak `403` dengan `status=license_inactive`. Nama middleware tetap `subscription.active` untuk kompatibilitas, tetapi isinya kini memeriksa lisensi.

## 4. Pengujian

Kelas uji terkait (tanpa klaim jumlah snapshot):

- `Tests\Feature\Billing\InAppPaymentChannelTest`
- `Tests\Feature\Billing\DuitkuPaymentIntegrationTest`
- `Tests\Feature\Billing\XenditPaymentIntegrationTest`
- `Tests\Feature\Billing\SubscriptionGateSyncTest`
- `Tests\Feature\Billing\InvoiceBlockingTest`
- `Tests\Feature\Billing\TenantInvoicePortalTest`
- `Tests\Feature\Billing\InvoiceEmailTest`
- `Tests\Feature\Billing\PaymentCallbackCsrfTest`
