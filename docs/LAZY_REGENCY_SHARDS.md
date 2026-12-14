# Lazy shard kabupaten SIDBM

Shard baru hanya dibuat ketika tenant pertama suatu kabupaten didaftarkan.
`district_code` enam digit menentukan provinsi (dua digit) dan kabupaten
(empat digit). Nama wilayah berasal dari `RegionalCodeApi`, termasuk cache
dan `RegionalCodeFallback` yang sudah tersedia. Kode kabupaten legacy
bertitik dinormalisasi; hierarki yang tidak dapat diverifikasi ditolak sebelum
menulis tenant atau shard.
Nama placeholder sintetis dalam fallback bukan bukti kabupaten terverifikasi
dan tidak boleh membuat shard.

Snapshot produksi `modern-shards.json` menunjukkan shard aktif berpemilik
`sidbm` hanya `dbm` (`sidbm_shard_dbm`) dan `local` (`sidbm_shard_local`).
Provisioning lazy berlaku untuk shard kabupaten baru; snapshot tersebut tidak
membuktikan ada shard per kabupaten lain, dan tidak menyediakan nama database
baru untuk snapshot lama.

Nama shard baru memakai slug kabupaten tanpa awalan KAB./KABUPATEN/KOTA,
maksimal 52 karakter: `magelang` menjadi `sidbm_shard_magelang` (maksimal
64 karakter nama database). Nama reserved ditolak. Benturan slug, termasuk
kabupaten dan kota bernama sama dalam aplikasi yang sama, ditolak oleh
constraint unik `(owner_app, code)`, tidak diadopsi sebagai wilayah yang sama.
Indeks kode global diganti dengan scope pemilik agar aplikasi lain dapat
memiliki slug kabupaten sama dengan nama database berprefix aplikasi sendiri.
Command migrasi shard hanya memilih pemilik SIDBM atau shard legacy tanpa
pemilik, bukan shard aplikasi lain yang kebetulan memakai kode sama.

Resolver memilih hanya shard `owner_app=sidbm` dengan kabupaten yang cocok
dan status `active` atau `provisioning`. Shard provisioning dan kredensialnya
dipakai ulang saat retry. Password runtime disimpan terenkripsi memakai
`APP_KEY` di tabel platform `sidbm_shard_credentials`; tabel app-specific ini
tidak mengasumsikan struktur penyimpanan kredensial aplikasi lain. Konfigurasi
`tenancy.shard_credentials` yang lama tetap didukung.

Provisioning sinkron menggunakan koneksi admin dari nama koneksi konfigurasi
`tenancy.provisioning_connection` (default `platform`), dengan host/port shard
dari koneksi tenant, tanpa database, URL, atau Unix socket platform. Admin
memerlukan hak CREATE DATABASE, CREATE/ALTER USER dan GRANT. Host akun runtime
ditetapkan dari `tenancy.provisioning_user_host` (default `%`) saat kredensial
pertama dibuat dan dipertahankan pada retry; hak runtime dibatasi
ke database shard itu saja, termasuk DDL untuk migrasi skema shard.
Database/user dibuat dengan IF NOT EXISTS dan password akun diselaraskan ke
kredensial persisten yang sama. Migrasi menjalankan
`database/migrations/shard`; shard baru aktif dan memiliki `provisioned_at`
setelah migrasi berhasil. Kegagalan mempertahankan shard provisioning dan
kredensial untuk retry, menandai tenant `provisioning_failed`, serta menyertakan
exception asli. Kredensial disimpan sebelum transaksi provisioning/DDL.
Query log/event koneksi admin dimatikan dan error SQL yang membawa password
direduksi tanpa secret, sambil mempertahankan pesan kesalahan server.

Migrasi platform baru menambahkan penyimpanan kredensial, `provisioned_at`,
kapasitas kode shard 52 karakter, dan constraint unik pemilik/kabupaten untuk
menghindari shard ganda saat registrasi bersamaan. Sebelum backfill pada data
legacy, operator perlu menangani konflik bila beberapa shard satu aplikasi
ternyata memuat kabupaten yang sama; jangan rename atau drop database lama.
Rollback hanya menghapus tabel kredensial; indeks scoped pemilik, pelebaran
kode dan kolom metadata dibiarkan kompatibel agar tidak memotong kode panjang,
memaksakan kembali keunikan global yang sudah tidak valid, atau menghapus
metadata platform yang dipakai aplikasi lain.

## Backfill metadata

`php artisan tenancy:backfill-regency --force` mengisi kode provinsi/kabupaten
tenant dari kode kecamatan, menormalisasi kode legacy, lalu mengisi metadata
wilayah shard dari tenant berwilayah pertama menurut urutan placement.
Shard tanpa tenant berwilayah tetap NULL. Output adalah
`tenants_updated=N shards_updated=N`; run kedua tanpa perubahan data menghasilkan
keduanya nol. Command tidak menjalankan provisioning, migrasi skema shard,
atau rename database. Nama database existing, termasuk `sidbm_shard_local`
dan `sidbm_shard_dbm`, tidak diubah.

Eksekusi migrasi/backfill produksi dilakukan oleh orkestrator, bukan lane ini.
Tes menggunakan SQLite dan fake batas DDL MySQL; tidak memerlukan server MySQL
atau layanan wilayah sungguhan. Verifikasi SQL DDL menguji statement idempoten,
identitas user/password yang sama, dan GRANT yang hanya mencakup shard target.
