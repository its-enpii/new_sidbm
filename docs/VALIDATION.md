# Validation Notes

## Pemeriksaan statis

- Seluruh file PHP harus lolos `php -l`.
- `composer.json` dan `package.json` harus valid.
- Foreign key tenant komposit tidak menggunakan `ON DELETE SET NULL` pada `tenant_id`.
- Nama constraint/index MySQL harus maksimal 64 karakter.
- Migration platform dan shard tetap berada pada path terpisah.
- Backup scheduler tidak diduplikasi di Laravel atau Docker.

## Verifikasi development

```bash
cp .env.example .env
docker compose config
docker compose up --build -d
docker compose exec app php artisan key:generate
docker compose exec app php artisan about
docker compose exec app php artisan migrate --database=platform --path=database/migrations/platform
docker compose exec app php artisan tenancy:migrate-shards --shard=local --force
docker compose exec app php artisan tenancy:sync-registry --shard=local
docker compose exec app php artisan test
docker compose exec node npm run build
```

Daftarkan shard `local` pada platform sebelum menjalankan command shard. Jalankan migration dan integration test hanya pada database disposable atau hasil restore terpisah.

## Verifikasi wajib sebelum produksi

- Import data tenant nyata pada lingkungan rehearsal.
- Rekonsiliasi jumlah record, legacy ID, debit, kredit, saldo akun, dan saldo pinjaman.
- Jalankan perbandingan laporan lama dan baru.
- Uji tenant isolation, queue context, cache namespace, dan restore satu tenant dari shared shard.
- Ganti `ConfigShardCredentialProvider` dengan secret manager/credential store terenkripsi.
- Gunakan image production immutable, reverse proxy TLS, worker queue terpisah, serta kredensial unik.

Jangan menjalankan pipeline migrasi langsung terhadap satu-satunya salinan produksi.

## Mobile offline sync

- `GET /api/v1/mobile/sync/collection` mengirim `loans`, `installments`, `members`, dan `accounts` yang di-scope per petugas desa. Parameter `?since=ISO8601` bersifat opsional; respons menyediakan `generated_at`/`synced_at` untuk delta berikutnya.
- `POST /api/v1/mobile/sync/push` menerima format mutasi yang sama dengan desktop push. Whitelist tabel mobile hanya `loan_payments` (`insert`) dan `loans` (`update` terbatas untuk pipeline verifikasi).
- Pembayaran diteruskan ke `LoanService::recordInstallmentPayment()` agar aturan bisnis, jurnal, dan notifikasi tetap konsisten. `mutation_uuid` memakai mekanisme idempotensi push yang ada, dan konflik status pinjaman dicatat ke `sync_conflicts`.
- Saat mode offline aktif, endpoint `api/v1/mobile/sync/*` di-whitelist `BlockOfflineMutations`, sedangkan endpoint mutasi mobile lainnya tetap ditolak.

## Suite pengujian otomatis

Jalankan perintah berikut dari root repositori. Dokumen ini hanya mendefinisikan perintah yang dapat dieksekusi, bukan hasil eksekusi.

### Backend

```bash
php artisan test
```

Konfigurasi PHPUnit mengarahkan platform, tenant, dan RAG ke SQLite terpisah untuk pengujian. Pastikan database tersebut disposable dan tidak menunjuk ke data produksi.

### Browser E2E

```bash
npx playwright test tests/e2e
```

Konfigurasi Playwright memakai satu worker, mode headless, dan memerlukan aplikasi yang aktif pada `E2E_BASE_URL` atau default `http://localhost:56586`. Jalankan hanya pada lingkungan disposable.

## Batas bukti pengujian

- **Static inventory** memeriksa kode, konfigurasi, rute, schema, atau daftar aset tanpa menjalankan aplikasi. Ini membuktikan adanya item, bukan perilaku runtime.
- **Smoke** menjalankan pemeriksaan runtime yang tipis untuk memastikan aplikasi hidup atau halaman dapat dimuat. Ini bukan bukti cakupan bisnis maupun isolasi data.
- **Real E2E** menjalankan aplikasi nyata di browser pada lingkungan disposable untuk memverifikasi rute, interaksi, data, dan alur bisnis. Ini adalah bukti perilaku runtime, bukan sekadar inventaris.

## Baseline suite terukur (jangan dibaca sebagai klaim hijau)

Suite penuh `php artisan test` pada tree yang memuat audit dokumentasi ini menghasilkan **963 passed, 131 failed, 5 skipped (3.404 assertions), exit 2**. Set kegagalan itu **identik** dengan baseline commit `09bac74` (951 passed, 131 failed, 5 skipped) — nama tes yang gagal sama persis, sehingga tidak ada regresi yang berasal dari perubahan dokumentasi.

Prasyarat menjalankan suite tanpa gangguan SQLite:

```bash
rm -f database/platform_test.sqlite* database/tenant_test.sqlite* database/rag_test.sqlite*
touch database/platform_test.sqlite database/tenant_test.sqlite database/rag_test.sqlite
php artisan test
```

Tanpa reset file `*_test.sqlite` di atas, suite menghasilkan ratusan kegagalan palsu berupa `disk I/O error`, `attempt to write a readonly database`, dan `database disk image is malformed`. Kegagalan itu artefak lingkungan, bukan cacat aplikasi. Jalankan satu suite per satu waktu — dua proses suite paralel pada file SQLite yang sama saling merusak.

Bukti: `final-isolated-suite.log` dan `baseline-suite-09bac74.log` pada `/root/tasks/new_sidbm-docs-audit/evidence/`.
