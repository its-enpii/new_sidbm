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

- **Saldo belum tersimpan:** belum ada sumber saldo tersimpan tenant-scoped; owner memilih
  snapshot kas harian atau tetap memakai saldo jurnal.
- **Cetak PDF dan tanggal pembayaran:** belum ada endpoint dokumen atau sumber pembayaran manual
  yang disetujui; tetap di modul pinjaman sampai owner menetapkan kontraknya.
- **Pesan per baris:** dashboard hanya menautkan ke Hub billing; pengiriman langsung, retry, dan
  audit status membutuhkan endpoint baru.
- **Pipeline Pinjaman dan Jurnal Terbaru:** data `pipeline` tetap dikirim oleh servis, tetapi
  tidak ditampilkan sebagai blok terpisah. Jurnal Terbaru tetap tampil sebagai blok ketujuh.
- **Keputusan owner yang masih terbuka:** saldo tersimpan, cetak PDF, tanggal pembayaran manual,
  dan pengiriman pesan langsung belum memiliki sumber data atau endpoint tenant-scoped yang
  disetujui. Dashboard tidak mengarang aksi tersebut; owner perlu memilih kontrak snapshot,
  dokumen, pembayaran, serta retry/audit pesan sebelum parity penuh dapat diklaim.

## Evidence matrix

| Legacy content | New dashboard | Evidence / decision |
| --- | --- | --- |
| Pemanfaat, proposal, jatuh tempo, tidak layak | Four tenant-scoped KPI cards and named drill-downs | `DashboardService::kpiDetails()` envelopes and `DashboardTest` contract assertions |
| SPP/UEP/PL pokok dan jasa | Six breakdown keys plus Angsuran/Pencairan/Total rows | `installmentToday()` resolves active tenant accounts and posted journal entries |
| Tagihan per jatuh tempo | Preview date, grouped loan rows, WhatsApp billing link | `WhatsappNotificationService::dueOn`; direct per-row sending remains owner-gated |
| Saldo tersimpan, PDF, tanggal pembayaran | Not shown | No approved tenant-scoped source or document/payment endpoint in new |
| Pipeline and Jurnal Terbaru | Pipeline data only; recent journals visible | Seven blocks including four legacy KPIs |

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
- The dashboard feature tests provision the default tenant chart of accounts before querying
  journal-backed cards, seed live proposal and tidak layak loans, and assert the four-card KPI
  envelope rather than hardcoded presentation values.
- QA baseline: `scrollWidth - clientWidth` was 43px at 390×844 and 0 at 1440×900.
  Hiding navigation links and changing the dashboard width did not resolve it. Both changes
  were reverted. `TrendBarChart` now applies `sr-only` to a wrapper rather than the table
  itself, to contain its intrinsic column widths. This is a candidate fix, not a measured cause.
- PHP syntax checks passed for both services, the dashboard test and the fixture. Missing
  `vendor` blocked Pint, feature tests and fixture execution; missing `node_modules` blocked
  Vite. No new browser measurements or screenshots are available. Verify both viewports
  immediately after Escape and after the dialog transition, excluding fixed and locally
  clipped descendants from the offender list but not from the document-width assertion.
