# Roadmap Fitur & Status Implementasi (SIDBM Next vs Legacy)

Tujuan: **SIDBM Next menggantikan SIDBM legacy dalam operasional harian tenant dan tingkat Kabupaten.**

Referensi legacy: F:\Workspace\laragon\www\sidbm
Dokumentasi Arsitektur: PROJECT_OVERVIEW.md, DATABASE_STRUCTURE.md, CUTOVER_RUNBOOK.md, PERBANDINGAN_SIDBM_LEGACY_VS_NEXT.md.

> **Status pembaruan (2026-12-13).** Tabel inventaris di bawah membedakan **terverifikasi**, **parsial**, dan **rencana**. Bagian ledger rilis dan statistik pengujian adalah **bukti historis**, bukan status saat ini. Tidak ada klaim 100% paritas legacy dalam dokumen ini; paritas tetap dibuktikan per katalog laporan dan hasil migrasi tenant.

## Inventaris Status Saat Ini

| Zona | Status | Bukti jalur/kelas saat ini | Keterangan |
|---|---|---|---|
| Landing Page & Auth | ✅ Terverifikasi | `routes/web.php:1`, `resources/views`, `app/Http/Controllers/Auth` | Halaman publik dan autentikasi tersedia. Redesain visual dan larangan bocor stack tidak menjadi ukuran kelengkapan fungsional. |
| Master Data | ✅ Terverifikasi | `routes/web.php:1`, `app/Domain` | CRUD, riwayat terkait, dan aliran data master tersedia melalui modul/route Next. Validasi kesamaan field legacy per tenant tetap dilakukan pada cutover. |
| Alur Perguliran Pinjaman | ✅ Terverifikasi | `routes/web.php:449`, `app/Domain/Lending` | Rute lending aktif di bawah gate `feature:lending`; alur proposal hingga angsuran dan tindakan lanjutan tersedia di route. |
| Jurnal & Akuntansi | ✅ Terverifikasi | `routes/web.php:1`, `app/Domain/Accounting` | Jurnal, reversal, dan edit jurnal tersedia. Edit atomik dikonfirmasi sebagai perilaku implementasi pada catatan rilis historis. |
| Cetak Struk & Kuitansi | ✅ Terverifikasi | `app/Domain/Accounting`, `routes/web.php:1` | Layanan dan endpoint cetak tersedia. Kompatibilitas format cetak tetap diverifikasi saat uji cutover. |
| Laporan Akuntansi Core | ✅ Terverifikasi | `routes/web.php:1`, `app/Domain/Accounting/Services/Reports` | Endpoint laporan akuntansi inti tersedia. Kesamaan angka dibandingkan legacy harus dibuktikan per tenant dan periode. |
| Laporan Piutang & Kolektibilitas | ✅ Terverifikasi | `app/Domain/Lending/Services/Reports`, `routes/web.php:449` | Laporan piutang Next tersedia. Ini bukan bukti bahwa seluruh katalog laporan legacy identik. |
| Analisis Kinerja & Aset | ⚠️ Parsial | `app/Domain/Lending/Services/Reports`, `app/Domain/Accounting` | Laporan Next tersedia, tetapi kecocokan penuh dengan katalog dan angka legacy belum dinyatakan pada dokumen ini. |
| Paket LPJ Tahunan | ⚠️ Parsial | `app/Domain/Accounting/Services/Reports`, `resources/views` | Komponen laporan tersedia, namun kesamaan penuh paket LPJ dengan legacy belum dinyatakan sebagai status terverifikasi. |
| Dokumen Perguliran (39 Dokumen) | ✅ Terverifikasi | `app/Domain/Lending/Services/Reports/LoanDocumentService.php:32` | Inventaris implementasi dokumen perguliran berjumlah 39 entri, bukan 37. Daftar dan urutan dokumen tetap mengikuti kelas layanan. |
| Tutup Buku & Alokasi Laba | ✅ Terverifikasi | `app/Domain/Accounting`, `routes/web.php:1` | Kontrol periode fiskal dan layanan alokasi laba tersedia pada domain akuntansi. |
| Inventaris / Aset Tetap | ✅ Terverifikasi | `app/Domain/Accounting`, `app/Services` | Register aset dan jurnal pembelian inventaris tersedia. Daftar aset terpisah tidak dianggap bagian kelengkapan laporan. |
| E-Budgeting / RAPB | ✅ Terverifikasi | `app/Domain/Accounting`, `routes/web.php:1` | Input dan penyimpanan RAPB per akun/periode tersedia. Validasi angka tahunan tetap dilakukan pada cutover. |
| Global Search | ✅ Terverifikasi | `routes/web.php:358`, `app/Http/Controllers` | Endpoint pencarian global tersedia. Cakupan tipe data harus dipastikan dari controller dan uji akses per peran. |
| SaaS Billing & Payment Gateway | ⚠️ Parsial | `app/Services/Billing/InvoiceService.php:1`, `routes/web.php:211`, `routes/web.php:378` | Layanan invoice dan rute admin/tenant tersedia. Rute yang diperiksa menampilkan checkout/payment Tripay; klaim perilaku Duitku tidak diperlakukan sebagai status terverifikasi dalam tabel ini. |
| Monitoring Kabupaten (Regency) | ✅ Terverifikasi | `routes/web.php:168` | Grup route khusus pengguna regency tersedia untuk dashboard dan laporan konsolidasi. |
| Monitoring Provinsi (Province) | ✅ Terverifikasi | `routes/web.php:157` | Grup route khusus pengguna province tersedia untuk monitoring lintas wilayah. |
| Pembatasan Operator Desa (Village Scope) | ✅ Terverifikasi | `app/Models`, `app/Domain`, `routes/web.php:1` | Pemisahan akses data berbasis scope tersedia di kode Next. Uji isolation tetap menjadi prasyarat cutover tenant. |
| AI Assistant & RAG | ⚠️ Parsial | `app/Http/Controllers`, `routes/web.php:1`, `/admin/features` | Fitur asisten dan gating per tenant tersedia. Ketersediaan infrastruktur vector/model runtime tidak dinyatakan sebagai status selesai tanpa pemeriksaan lingkungan. |
| Penagihan add-on AI | ⏳ Rencana | `app/Services/Billing/InvoiceService.php:1` | Tagihan langganan add-on AI secara otomatis per tenant belum menjadi status terverifikasi. |
| Redis Infrastructure | ⚠️ Parsial | `config/cache.php`, `config/session.php`, `config/queue.php` | Kode konfigurasi Redis tersedia. Ketersediaan cache, session, dan worker pada lingkungan operasional harus diverifikasi runtime. |
| Automated Testing Suite | ⚠️ Parsial | `phpunit.xml`, `tests/` | Suite backend tersedia. Tidak ada hitungan tetap yang dinyatakan sebagai status terkini; angka pada bagian historis hanya bukti pada tanggal tersebut. |

## Definisi Selesai yang Dipakai

Status **Terverifikasi** pada dokumen ini berarti jalur atau kelas implementasi ditemukan pada sumber Next yang dirujuk. Status itu **tidak** otomatis berarti:

- migrasi tenant selesai;
- hasil laporan identik dengan legacy;
- seluruh peran dan tenant telah diuji; atau
- lingkungan produksi siap.

Sesuai `docs/PROJECT_OVERVIEW.md:537`, keberhasilan migrasi tenant baru tercapai ketika placement, ID legacy, sequence, jurnal seimbang, hasil laporan utama, relasi, isolation, backup shard, dan restore rehearsal memenuhi kriteria yang didefinisikan di sana.

## Prioritas Eksekusi

### P0 — Prasyarat Cutover Harian
1. Cetak bukti angsuran dan kuitansi.
2. Daftar jurnal, reversal, dan edit jurnal atomik.
3. Laporan piutang inti dan kolektibilitas.

### P1 — Laporan Pimpinan & Bulanan
1. Arus kas, perubahan ekuitas, dan CALK.
2. Kartu angsuran dan laporan piutang.
3. Validasi angka laporan terhadap legacy per tenant.

### P2 — Operasional Multi-Tenant
1. Tutup buku dan alokasi laba.
2. Inventaris/aset tetap serta RAPB.
3. Billing, suspension, dan monitoring kabupaten/provinsi.
4. Isolasi tenant dan pembatasan operator desa.

### P3 — Infrastruktur & Pengalaman Pengguna
1. Global search.
2. Redis untuk cache, session, dan queue.
3. AI assistant dengan gating fitur dan penagihan add-on AI.

### P4 — Validasi Cutover
1. Inventaris laporan dan dokumen legacy vs Next.
2. PHPUnit dan Playwright pada versi kode terkini.
3. Restore rehearsal dan isolation test.
4. Keputusan cutover berdasarkan definisi selesai tenant.

## Ledger Rilis — Bukti Historis

Tabel berikut mencatat apa yang dilaporkan dirilis pada tanggal tersebut. **Jangan** menggunakan tabel ini sebagai status implementasi atau jumlah pengujian saat ini.

| Tanggal | Catatan rilis historis |
|---|---|
| 2026-07-28 | P0: cetak struk/kuitansi, reversal jurnal, dan portofolio pinjaman. |
| 2026-07-29 | P1: arus kas, perubahan ekuitas, CALK, kartu angsuran; P2: tutup buku, COA UI, aset tetap; P3: global search. |
| 2026-08-09 | Integrasi Tripay, generator invoice langganan, dan suspension masa tenggang. |
| 2026-08-10 | Portal kabupaten, Redis session/queue, composables/komponen UI, dan catatan rilis migrasi laporan. |
| 2026-08-11 | Redesain landing/login dan suite Playwright interactive CRUD. |
| 2026-08-12 | Integrasi Duitku, active gateway switcher, dan suite integrasi E2E. |
| 2026-08-18 | Edit jurnal atomik untuk source tertentu, retry transaksi, dan audit trail aset. |

## Ledger Statistik Pengujian — Bukti Historis

| Tanggal snapshot | Suite | Angka tercatat | Makna |
|---|---|---|---|
| 2026-08-18 | Backend PHPUnit | 258 tests; 1.779 assertions; ~5,5 menit | Bukti hasil eksekusi saat snapshot, bukan status terkini. |
| 2026-08-18 | Playwright E2E page/route | 47 tests; ~4 menit | Bukti hasil eksekusi saat snapshot, bukan status terkini. |
| 2026-08-18 | Playwright interactive CRUD | 25 tests; ~5 menit | Bukti hasil eksekusi saat snapshot, bukan status terkini. |
| 2026-08-10 | Backend PHPUnit sebelum perluasan | 201 tests; 1.506 assertions | Bukti historis sebelum snapshot 2026-08-18. |

Pengujian terkini dijalankan ulang pada checkout target dengan:

```bash
php artisan test
```

Suite browser/Playwright dijalankan sesuai konfigurasi proyek pada lingkungan yang disiapkan untuk pengujian; hasilnya dicantumkan sebagai bukti eksekusi, bukan disalin dari ledger di atas.
