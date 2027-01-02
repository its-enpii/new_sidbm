# Control API v1

API antar-server untuk aplikasi admin control eksternal. Base path:

```text
/api/control/v1
```

Semua endpoint berada di balik middleware `control.auth` dan hanya menerima token pada header. Query string, session web, dan cookie tidak pernah dipakai sebagai autentikasi.

## Konfigurasi

```dotenv
CONTROL_API_ENABLED=true
CONTROL_API_KEY=          # token penuh (baca + tulis)
CONTROL_API_READ_KEY=     # opsional, token baca saja
```

- `CONTROL_API_KEY` boleh melakukan `GET` dan mutasi.
- `CONTROL_API_READ_KEY` hanya boleh melakukan `GET`/`HEAD`/`OPTIONS`; request mutasi mendapat `403`.
- Jika kedua key kosong, API fail-closed (`401`) untuk semua request.
- Jika `CONTROL_API_ENABLED=false`, API mengembalikan `403`.
- Token tidak boleh di-commit; isi hanya melalui environment/secret manager.

Urutan pembacaan header: `Authorization: Bearer <token>`, `X-Control-Key`, lalu `X-API-Key`.

## Envelope & Error

Respons sukses:

```json
{
  "status": "success",
  "meta": { "total": 1, "generated_at": "2026-01-15T10:00:00+07:00" },
  "data": {}
}
```

Respons error:

```json
{
  "status": "error",
  "code": "CONTROL_API_UNAUTHORIZED",
  "message": "Token Control API tidak valid."
}
```

Kode error utama:

| HTTP | `code` | Arti |
|---|---|---|
| 401 | `CONTROL_API_UNAUTHORIZED` | Token tidak ada, salah, atau konfigurasi key kosong |
| 403 | `CONTROL_API_DISABLED` | `CONTROL_API_ENABLED=false` |
| 403 | `CONTROL_API_READ_ONLY` | Token baca dipakai untuk request mutasi |
| 404 | `TENANT_NOT_FOUND` / `INVOICE_NOT_FOUND` / `LICENSE_NOT_FOUND` | Resource tidak ditemukan |
| 409 | `PAYMENT_IDEMPOTENCY_CONFLICT` | Referensi pembayaran dipakai lagi dengan payload berbeda |
| 409 | `INVOICE_NOT_PAYABLE` / `INVOICE_NOT_VOIDABLE` | Transisi status tidak diizinkan |
| 422 | `CONTROL_VALIDATION_FAILED` | Validasi payload gagal (`errors` berisi detail field) |
| 422 | `PAYMENT_EXCEEDS_REMAINING` / `PAYMENT_REJECTED` / `LICENSE_RENEWAL_REJECTED` | Aturan bisnis menolak payload |

## Kapabilitas & Domain Kerja Sama

`GET /health`

```json
{
  "status": "success",
  "data": {
    "service": "sidbm-control-api",
    "version": "v1",
    "status": "ok",
    "generated_at": "2026-01-15T10:00:00+07:00",
    "capabilities": {
      "tenants": true,
      "subscriptions": true,
      "license_renewal": true,
      "invoices": true,
      "payments": true,
      "cooperation": false
    }
  }
}
```

Domain kerja sama business-client belum ada di aplikasi ini. Satu-satunya kemunculan istilah kerja sama adalah nama berkas PDF MOU antar-desa di `app/Http/Controllers/Accounting/ReportController.php:627`, bukan entitas/API business-client. Karena itu tidak ada endpoint kerja sama dan `capabilities.cooperation` sengaja `false`.

## Tenant & Langganan

`{tenant}` menerima `id` numerik (`row_id`), `public_id`, atau `code` tenant.

- `GET /tenants` — daftar tenant.
  - Query opsional: `status`, `search` (nama/kode/public_id), `application_id`, `has_active_license=true|false`.
  - Setiap item memuat ringkasan `subscription` (`status`, `is_active`, jumlah lisensi, `current_expires_at`).
- `GET /tenants/{tenant}` — detail tenant, metadata, daftar lisensi, dan ringkasan langganan.
- `GET /tenants/{tenant}/subscription` — status langganan/lisensi lengkap:
  - `status`: `active`, `expired`, `revoked`, atau `inactive`.
  - `licenses[]`: status per lisensi, siklus, `started_at`, `expires_at`, aplikasi, produk.
  - `billing_gate`: hasil `SubscriptionGateService::check()` untuk invoice `blocks_access` yang terbuka.

Status langganan diturunkan dari tabel `licenses` (`is_active` + `expires_at > now()`), sesuai gerbang akses aplikasi (`EnsureSubscriptionActive` → `FeatureAccessService::resolveLicense`). Tabel `plans`/`subscriptions` tidak dipakai dan tidak diubah.

### Perpanjangan Lisensi

`POST /tenants/{tenant}/license/renew`

```json
{
  "license_id": 12,
  "billing_cycle": "monthly",
  "periods": 2,
  "reason": "Perpanjangan kontrak tahunan"
}
```

- `license_id` opsional bila tenant hanya memiliki satu lisensi; untuk tenant multi-lisensi, isi `license_id` atau `application_id`.
- `billing_cycle` opsional: `monthly` (default) atau `annual`; bila kosong memakai siklus lisensi saat ini.
- `periods` opsional: bilangan bulat 1–60 (default 1).
- Alias yang diterima: `cycle` untuk `billing_cycle`, `cycles`/`period` untuk `periods`.

Perhitungan:

```text
start = max(expires_at, now)
expires_at_baru = start + (periods × billing_cycle)
```

Perubahan lisensi, `is_active=true`, dan audit `license.renew` (subject lisensi, `tenant_id`, nilai sebelum/sesudah) ditulis dalam satu transaksi. Cache `FeatureAccessService` di-flush setelah commit. Respons `data` memuat resource lisensi terbaru beserta `renewed_from` dan `periods`.

## Invoice Pembelian

Identifier `{invoice}` menerima `row_id` numerik, `public_id`, atau nomor invoice.

### Buat Invoice

`POST /invoices`

```json
{
  "tenant": "tenant-a",
  "purpose": "license_purchase",
  "status": "issued",
  "currency": "IDR",
  "due_at": "2026-02-15",
  "description": "Pembelian lisensi SIDBM",
  "blocks_access": false,
  "items": [
    {
      "type": "license_purchase",
      "description": "Lisensi SIDBM",
      "quantity": 1,
      "unit_price": 5000000,
      "application_id": 1,
      "billing_cycle": "annual"
    }
  ]
}
```

- Tenant dapat dikirim sebagai `tenant_id`, `tenant_code`, atau `tenant` (id/public_id/code).
- `items[]` adalah sumber utama total. Tanpa `items[]`, `amount` + `description`/`purpose` membuat satu item `other` kompatibel legacy.
- Validasi item, referensi lisensi/bundle milik tenant, dan aturan entitlement memakai aturan `StoreInvoiceRequest` yang sama dengan panel admin.
- Nomor invoice dibuat server-side dan unik lintas tenant; controller melakukan retry bila terjadi tabrakan unique constraint.
- Respons `201` dengan detail invoice (`items`, `payments`).

### Daftar & Detail

- `GET /invoices`
  - Filter: `tenant`/`tenant_code`/`tenant_id`, `status` (boleh dipisah koma), `purpose`, `search` (nomor/deskripsi/nama atau kode tenant), `date_from`/`from`, `date_to`/`to`.
  - Sort: `sort` (`row_id`, `number`, `status`, `amount`, `due_at`, `issued_at`, `created_at`) dan `direction=asc|desc`.
  - Paginasi opsional dengan `page` dan `per_page` (1–100).
- `GET /invoices/{invoice}` — detail lengkap termasuk `items`, `payments`, `metadata`, dan status pembayaran.

### Pembayaran Manual (Idempoten)

`POST /invoices/{invoice}/payments`

```json
{
  "amount": 500000,
  "paid_at": "2026-01-15T10:00:00+07:00",
  "reference": "control-pay-20260115-001",
  "notes": "Pembayaran manual transfer"
}
```

- `reference` (atau header `Idempotency-Key`) wajib diisi, maksimal 150 karakter, dan menjadi kunci idempotensi per invoice.
- Replay dengan `reference` sama dan payload sama (amount, notes, serta `paid_at` bila dikirim; kolom tanggal disimpan pada presisi detik) mengembalikan payment yang sama dengan `200` dan `meta.idempotent_replay=true`; tidak ada pembayaran ganda.
- `reference` sama dengan payload berbeda mengembalikan `409 PAYMENT_IDEMPOTENCY_CONFLICT`.
- Payment baru mengembalikan `201`; invoice diperbarui menjadi `partially_paid` atau `paid` melalui `InvoiceService::refreshStatus()`, termasuk finalisasi entitlement saat lunas.
- Pembayaran tidak dapat dicatat pada invoice `draft`/`void`/`paid` atau melebihi sisa tagihan.

### Pembatalan Invoice

`POST /invoices/{invoice}/void`

```json
{ "reason": "Dibatalkan oleh admin control" }
```

Mengikuti aturan `InvoiceService::void()`: invoice `paid`, `void`, atau yang sudah dibayar sebagian tidak dapat dibatalkan. Perubahan dan audit `invoice.void` dipersist ke database platform. Sistem mencatat audit `invoice.create`, `invoice.payment`, dan `invoice.void` dengan `actor_type=control_api`.

## Isolasi & Keamanan

- Semua query mutasi mengikat resource ke tenant/invoice yang di-resolve; `license_id` milik tenant lain ditolak validasi, dan lisensi tenant lain tidak dapat diperpanjang melalui path tenant berbeda.
- Pembayaran dibatasi pada invoice target; referensi idempoten dicari hanya di invoice tersebut sehingga replay lintas tenant tidak membocorkan data.
- Token tidak pernah dicatat di audit (`properties.auth_scope` hanya menyimpan `full`/`read`).
