# DOKUMENTASI AUDIT CODEBASE SIDBM NEXT — SNAPSHOT 2026-08-14

> **Snapshot historis — 14 Agustus 2026.** Angka, rute, nama berkas, hasil
> uji, dan status di bawah mencerminkan run audit saat itu; jangan dibaca
> sebagai kondisi permanen. Klaim "100%" dalam badan dokumen tetap dipertahankan
> sebagai klaim lingkup audit snapshot, bukan sertifikasi cakupan kini.

## Ground Truth Snapshot Source (2026-12-13)

Baseline workdir ini pada snapshot dokumen baru mencatat **542 named routes**,
**77 controller PHP**, **129 halaman Vue**, **48 komponen Vue**, dan **172 file
test PHP** (`tests/Unit` + `tests/Feature`). Ini juga snapshot terukur, bukan
angka permanen. Bukti:

- `/root/tasks/new_sidbm-docs-audit/evidence/production-routes-summary.json` — 542 named routes.
- `/root/tasks/new_sidbm-docs-audit/evidence/source-inventory.json` — inventory source saat snapshot.
- `/root/tasks/new_sidbm-docs-audit/evidence/production-routes.json` — daftar rute produksi per URI/action.
- `/root/projects/new_sidbm/graphify-out/graph.json` — 11.863 nodes dan 29.288 edges.

**Tanggal Audit:** 14 Agustus 2026  
**Lingkungan Audit:** Docker Desktop (Laravel 13, PHP 8.4, MySQL 8.4, PostgreSQL/pgvector, Redis, Nginx, Playwright E2E Engine)  
**Base URL Aplikasi:** `http://localhost:56586`  
**Status Audit:** snapshot terukur — lingkup modul pada 14 Agustus 2026
tercatat 100% selesai di-audit. Ini bukan klaim cakupan source/runtime kini.

---

## 1. Pemetaan Arsitektur Snapshot (45 Controller & 12 Domain Sistem)

Pada snapshot 2026-08-14, 45 Controller backend Laravel beserta jalurnya telah di-inventarisasi. Pemetaan ini tidak menggantikan baseline kini di atas:

### 1. Otentikasi, Profil & Pengguna (`app/Http/Controllers/`)
- `AuthController.php`: Alur login (`/login`), verifikasi kredensial, logout (`/logout`), dan penanganan sesi multi-tenant/superadmin/regency.
- `ProfileController.php`: Pengelolaan profil pengguna (`/profile`), update password (`/profile/account`), dan foto profil (`/profile/photo`).

### 2. Fitur Utama & Notifikasi (`app/Http/Controllers/`)
- `DashboardController.php`: Dashboard utama tenant (`/dashboard`) dan agregasi metrics.
- `SearchController.php`: Pencarian global header (`/search?q=...`).
- `WhatsappController.php`: Integrasi WhatsApp Gateway (`/wa/send`, `/wa/send-bulk`, `/wa/history`, `/wa/instance-state`).
- `NotificationCenterController.php`: Pusat notifikasi sistem (`/api/notifications`, `/api/notifications/mark-read`).
- `BillingNoticeController.php`: Pengiriman tagihan massal (`/notifications/billing`, `/notifications/billing/send`).
- `RegionalCodeController.php`: API data wilayah Indonesia (Provinsi, Kabupaten, Kecamatan, Desa).

### 3. Master Data (`app/Http/Controllers/MasterData/`)
- `VillageController.php`: Kelola data Desa (`/master-data/villages`).
- `MemberController.php`: Kelola data Anggota (`/master-data/members`), NIK 16 digit lookup (`/membership/members/lookup`).
- `GroupController.php`: Kelola data Kelompok SPP/UEP (`/master-data/groups`), opsi anggota (`/membership/groups/member-options`).
- `OtherInstitutionController.php`: Kelola data Lembaga BUMDesa LKD (`/master-data/institutions`).

### 4. Siklus Perguliran Pinjaman & Dokumen (`app/Http/Controllers/Lending/`)
- `LoanController.php`: Pengajuan proposal (`/lending/loans/create`), Verifikasi (`/verify`), Penetapan Pendanaan (`/approve`), Pencairan (`/disburse`), Pembalikan Status (`/revert`), Reschedule (`/reschedule`), Penghapusan (`/write-off`), Penyelesaian (`/complete`).
- `LoanDocumentController.php`: Cetak SPK, Surat Kelayakan, Form Verifikasi, Berita Acara Pencairan, Kuitansi Pencairan & Angsuran, Rekening Koran, Tagihan, Pernyataan Tanggung Renteng, Surat Ahli Waris, Surat Kuasa.
- `LoanReportController.php`: Laporan LPP Kelompok, LPP Desa, Kolektibilitas NPL, CKPN, Portfolio PAR, Schedule vs Actual.

### 5. Akuntansi, COA & Aset Tetap (`app/Http/Controllers/Accounting/`, `Assets/`)
- `ChartOfAccountsController.php`: Bagan Akun COA 5 Level (`/accounting/chart-of-accounts`).
- `JournalEntryController.php`: Input Jurnal Umum BKM/BKK/JU (`/accounting/journal-entries/create`), Form Angsuran (`/accounting/journal-entries/installment`).
- `JournalBrowseController.php`: Buku Jurnal (`/accounting/journals`), Pembalikan Jurnal (`/journals/{id}/reverse`).
- `CashEvidenceController.php`: Cetak Bukti Kas BKM/BKK (`/accounting/cash-evidences/{id}/print`).
- `AssetController.php`: Kelola Aset Tetap (`/accounting/assets`), Depresiasi Bulanan (`/assets/depreciate-monthly`).
- `PeriodCloseController.php`: Tutup Buku Bulanan/Tahunan (`/accounting/period-close`, `/year-close`, `/allocate`).
- `TaxEstimateController.php`: Estimasi Pajak PPh (`/accounting/tax-estimate`).
- `ReportController.php`: Laporan Neraca, Laba Rugi, Arus Kas, Perubahan Ekuitas, CALK, Buku Besar, Trial Balance, Journal, Annual Pack, Kesehatan Keuangan.

### 6. Budgeting (`app/Http/Controllers/Budgeting/`)
- `BudgetController.php`: Penganggaran operasional (`/budgeting`, `/budgeting/{year}/{month}`, `/approve`, `/reopen`).

### 7. Import Data Legacy (`app/Http/Controllers/Tenant/`)
- `TenantOnboardingImportController.php`: Pada snapshot ini, jalur onboarding direkam pada root tenant (`/onboarding/opening-balances`, `/onboarding/opening-balances/manual`, `/onboarding/aggregate-journal`, `/onboarding/active-loans`, dan `/onboarding/templates/{type}`). Baseline kini memakai per-tenant admin path `/admin/tenants/{tenant}/onboarding/*`.

### 8. Platform Admin & Migration (`app/Http/Controllers/Admin/`)
- `Admin\DashboardController.php`: Dashboard Admin Platform (`/admin`).
- `Admin\TenantController.php`: Kelola BUMDesa Tenant (`/admin/tenants`, suspend, activate, repair).
- `Admin\TenantUserController.php`: User Admin Tenant (`/admin/tenants/{tenant}/users`, reset-password).
- `Admin\PlanController.php`: Paket Langganan (`/admin/plans`).
- `Admin\InvoiceController.php`: Invoice Platform (`/admin/invoices`, void).
- `Admin\InvoicePaymentController.php`: Pembayaran Invoice Platform (`/admin/invoices/{id}/payments/manual`).
- `Admin\MigrationController.php`: GUI Migrasi Legacy Cutover (`/admin/migration`, `/admin/migrations`, `/admin/migrations/{run}`).
- `Admin\PaymentGatewayController.php`: Pengaturan Gateway (`/admin/payment-gateways`, `/active`, `/tripay`, `/tripay/test`, `/xendit`, `/xendit/test`, `/duitku`, `/duitku/test`).
- `Admin\AiAssistantController.php`: AI Orchestrator Hub (`/admin/ai-assistant`, personas, tools, sync, upload, documents, chat, conversations, audit-logs).

### 9. Assistant AI Package (`app/Http/Controllers/Assistant/`, `vendor/enpii/assistant/`)
- `AssistantToolController.php`, `PersonaInfoController.php`, `ChatController.php`, `ConfirmationController.php`: Assistant API Widget (`/assistant/persona`, `/assistant/chat`, `/assistant/confirmations/{id}`).

### 10. Regional Dashboards (`app/Http/Controllers/Regency/`, `Province/`)
- `RegencyDashboardController.php`, `RegencyReportController.php`: Dashboard & Laporan Konsolidasi Kabupaten (`/regency/*`).
- `ProvinceDashboardController.php`, `ProvinceReportController.php`: Dashboard & Laporan Konsolidasi Provinsi (`/province/*`).

### 11. Webhooks (`app/Http/Controllers/Webhooks/`)
- `TripayWebhookController.php`: Webhook Callback Tripay (`/tripay/callback`).
- `DuitkuWebhookController.php`: Webhook Callback Duitku (`/duitku/callback`).
- `XenditWebhookController.php`: Webhook Callback Xendit (`/xendit/callback`).

### 12. Tenant Billing (`app/Http/Controllers/Billing/`)
- `InvoiceController.php`: Tagihan Langganan Tenant (`/billing/invoices`, `/billing/invoices/{id}`).

---

## 2. Kesimpulan Pemetaan Codebase

Pada snapshot audit: 45 Controller backend, 312 Route Laravel, 78 Halaman Vue, 27 Komponen UI Reusable, 40+ Template Cetak PDF, 3 Webhook, dan GUI Migrasi Legacy `kecamatan_id 76` tercatat ter-inventarisasi. Angka tersebut bukan baseline runtime/source kini.
