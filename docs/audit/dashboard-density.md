# Kepadatan Dashboard

Pengukuran sumber `resources/js/Pages/Dashboard.vue` pada lane catv2pack2:

- Kartu KPI baris pertama: 4 (`legacy_cards`).
- Blok `AppCard` yang dirender: 7 (4 KPI + Angsuran Hari Ini + Pendapatan dan Beban + Jurnal Terbaru).
- Blok pipeline/status: 0; pipeline legacy sengaja tidak dipulihkan.
- Blok daftar terbaru: 1.
- Batas `docs/design.md` §8: maksimal 8 blok dan maksimal 4 KPI.
- Hasil: sesuai batas; KPI dan angsuran memiliki modal drill-down, sedangkan alert panduan
  memakai strip biasa agar tidak menambah hitungan kartu.

## Keputusan owner fase 2

- Saldo belum tersimpan dan `Tgl Pembayaran` belum ditampilkan karena new belum memiliki
  mekanisme penyimpanan/sumber data yang setara legacy.
- Pengiriman WhatsApp menggunakan kapabilitas `messages.send` dan halaman Hub billing;
  daftar tagihan memakai `WhatsappNotificationService::dueOn`.
- Legacy memiliki 42 pilihan resolver, sedangkan panduan dashboard dipatok pada 17 label
  transaksi yang telah diverifikasi.
- Cetak PDF tagihan tetap gated pada fitur dokumen; total angsuran memakai jurnal posted,
  bukan jadwal yang belum dibukukan. Grafik pendapatan/beban tetap rolling 12 bulan.
- Blok new-only seperti Pipeline Pinjaman tidak dipulihkan sebagai kartu baru agar batas
  kepadatan tetap tujuh blok.

## Keputusan owner fase 2 (konten)

- Dashboard legacy parity keeps `Angsuran` and `Pencairan` as separate rows; the `Total` row
  is the per-product sum of both rows while the headline total remains posted `Angsuran`.

- Pinjaman Aktif memakai envelope `total`/`rows`; baris pemanfaat membawa NIK, nama anggota,
  alamat (bila tersedia), nomor pinjaman, dan nomor telepon tanpa menggabungkan data tenant lain.
- Pinjaman memakai empat bucket Proposal, Verifikasi, Waiting, dan Tidak Layak. Jatuh Tempo
  memakai Hari Ini, Menunggak, dan Tagihan; `due_date` hanya mengubah bucket Tagihan.
- Detail Angsuran Hari Ini bersumber dari jurnal posted dan akun yang di-resolve dari
  `tenant_settings` (`account.pencairan_*`/`account.penerimaan_jasa_*`), bukan jadwal simulasi.
- Tindakan legacy yang belum memiliki endpoint di new tidak dipalsukan: saldo belum tersimpan,
  cetak PDF, dan pengiriman selain tautan billing WhatsApp tetap menjadi keputusan owner.

## Keputusan owner yang masih diperlukan

- **Saldo belum tersimpan:** belum ada sumber saldo tersimpan yang tenant-scoped di new; owner
  perlu memilih apakah memakai snapshot kas harian atau tetap hanya menampilkan saldo jurnal.
- **Cetak PDF tagihan:** belum ada endpoint dokumen yang disetujui untuk envelope tagihan per
  kelompok; jangan menambahkan tombol yang hanya mengunduh HTML.
- **Tanggal pembayaran:** belum ada field/API pembayaran manual yang menjadi sumber kebenaran
  legacy; implementasi membutuhkan keputusan apakah mengambil posted journal atau input baru.
- **Pesan per baris:** dashboard hanya menautkan ke Hub billing untuk pengiriman WhatsApp.
  Pengiriman langsung per baris, retry, dan audit status membutuhkan kontrak owner baru.
- **Pipeline Pinjaman dan Jurnal Terbaru:** keduanya tetap new-only dan tidak menggantikan empat
  KPI legacy; pipeline sebagai kartu tambahan tetap ditolak agar batas tujuh blok terjaga.

### Keputusan owner yang masih diperlukan

- **Saldo belum tersimpan:** belum ada endpoint tenant-scoped yang menjadi sumber saldo tersimpan;
  jangan menampilkan angka perkiraan dari jurnal dashboard.
- **Cetak PDF dan tanggal pembayaran:** belum ada kontrak UI/API baru untuk menampilkan atau
  mengubah kedua data tersebut; tetap di modul pinjaman sampai owner menetapkan sumber resmi.
- **Kirim pesan per baris:** dashboard hanya menyediakan Preview dan tautan Hub WhatsApp dengan
  tanggal jatuh tempo. Retry, audit status, serta pengiriman langsung per pemanfaat membutuhkan
  keputusan dan endpoint baru.
- **Pipeline/Jurnal Terbaru:** dipertahankan sebagai blok new-only dan tidak boleh menggantikan
  empat KPI legacy atau menambah jumlah blok di atas batas desain.

## Evidence matrix

| Legacy content | New dashboard | Evidence / decision |
| --- | --- | --- |
| Pemanfaat, proposal, jatuh tempo, tidak layak | Four tenant-scoped KPI cards and named drill-downs | `DashboardService::kpiDetails()` envelopes and `DashboardTest` contract assertions |
| SPP/UEP/PL pokok dan jasa | Six breakdown keys plus Angsuran/Pencairan/Total rows | `installmentToday()` resolves active tenant accounts and posted journal entries |
| Tagihan per jatuh tempo | Preview date, grouped loan rows, WhatsApp billing link | `WhatsappNotificationService::dueOn`; direct per-row sending remains owner-gated |
| Saldo tersimpan, PDF, tanggal pembayaran | Not shown | No approved tenant-scoped source or document/payment endpoint in new |
| Pipeline and Jurnal Terbaru | Retained as new-only blocks | Does not replace legacy KPI coverage; density remains seven blocks |

## Implementasi parity yang diverifikasi

- Semua KPI aktif, jatuh tempo, dan envelope Pemanfaat mengecualikan pencairan kosong atau
  pencairan setelah tanggal hari ini.
- Hitungan envelope dilakukan setelah query ter-group atau ter-distinct dimaterialisasi agar
  jumlah modal tidak berubah menjadi hitungan baris join.
- Baris Kelompok memakai `groups.address`, `group_row_id`, dan `loan_count`; modal tetap satu
  footer bersama sehingga tombol `Tutup` hanya muncul sekali per dialog.

## Regression evidence

- `tests/Feature/Dashboard/DashboardTest.php` is the contract for posted angsuran and
  pencairan journals, penalty-only overdue installments, legacy breakdown keys, detail totals,
  due-date preview scoping, and tenant isolation. The EnStudio fixture supplies real
  group/member/borrower/installment data for populated browser checks.
