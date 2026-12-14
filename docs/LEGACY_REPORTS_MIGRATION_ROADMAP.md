# Roadmap & Spesifikasi Migrasi Laporan Legacy ke Sistem Modern (SIDBM Next)

**Status:** ⚠️ **PARITAS SEBAGIAN — laporan inti sesuai format legacy; selisih & kelompok belum-termigrasi tercantum di §Status Riil.**

Sebagian laporan legacy SIDBM telah dipindahkan ke arsitektur modern (Multi-tenant, Clean Domain Service, Inertia Vue 3, Tailwind CSS, dan PDF Rendering Engine berstandar SAK Entitas Privat / PP No. 11/2021). Namun migrasi ini **belum 100% paritas format**: `PelaporanController` me-render 56 view `pelaporan.*` yang unik; inventaris legacy memuat 41 blade dokumen perguliran dan 13 blade dokumen transaksi. Modern `LoanDocumentService` menyediakan 39 key dokumen pinjaman. Selisih format dan padanan tersedia dicatat di §Status Riil.

**Scope legacy database:** `sidbm` di server SIDBM untuk di luar Jawa Tengah dan `siupk_sidbm` di server SIUPK untuk Jawa Tengah. Katalog keuangan keduanya berbeda pada sebagian judul/urutan. Katalog pinjaman berbeda pada status aktif `pinjaman_anggota_hapus`; `sidbm` juga memuat `tidak_layak` dan ID `rekap_proposal_desa` berbeda. Baris katalog `status=0` dilewati secara by-design dan bukan selisih struktur.

---

## Matriks Komprehensif Laporan

### A. Laporan Keuangan Pokok & Akuntansi (SAK EP)
| No | Laporan | File Legacy | File Modern (PDF) | Endpoint Web & PDF | Status |
|---|---|---|---|---|:---:|
| 1 | **Neraca (Balance Sheet)** | `neraca/neraca1.blade.php`, `neraca2.blade.php` | `reports/pdf/balance_sheet.blade.php` | `/accounting/reports/balance-sheet` (+`/pdf`, `/excel`) | ✅ Selesai |
| 2 | **Laba Rugi (Income Statement)** | `view/laba_rugi.blade.php` | `reports/pdf/income_statement.blade.php` | `/accounting/reports/income-statement` (+`/pdf`, `/excel`) | ✅ Selesai |
| 3 | **Arus Kas (Cash Flow)** | `view/arus_kas.blade.php` | `reports/pdf/cash_flow.blade.php` | `/accounting/reports/cash-flow` (+`/pdf`, `/excel`) | ✅ Selesai |
| 4 | **Perubahan Ekuitas (Equity Change)** | `view/perubahan_modal.blade.php` | `reports/pdf/equity_change.blade.php` | `/accounting/reports/equity-change` (+`/pdf`, `/excel`) | ✅ Selesai |
| 5 | **CALK (Catatan Atas Lap. Keuangan)** | `view/calk.blade.php`, `calk_c.blade.php` | `reports/pdf/calk.blade.php` | `/accounting/reports/calk` (+`/pdf`; tanpa `/excel`) | ✅ Selesai |
| 6 | **Neraca Saldo (Trial Balance)** | `view/neraca_saldo.blade.php` | `reports/pdf/trial_balance.blade.php` | `/accounting/reports/trial-balance` (+`/pdf`, `/excel`) | ✅ Selesai |
| 7 | **Buku Besar (General Ledger)** | `view/buku_besar.blade.php` | `reports/pdf/general_ledger.blade.php` | `/accounting/reports/general-ledger` (+`/pdf`, `/excel`) | ✅ Selesai |
| 8 | **Jurnal Transaksi (Journal Listing)** | `view/jurnal_transaksi.blade.php` | `reports/pdf/journal.blade.php` | `/accounting/reports/journals` (+`/pdf`, `/excel`) | ✅ Selesai |
| 9 | **Bukti Kas (BKM, BKK, BM)** | - | `reports/pdf/cash_evidence/*` | `/accounting/journals/{entry}/cash-evidence[/{kind}]` | ✅ Selesai |
| 10 | **Kuitansi Angsuran** | `perguliran/dokumen/kuitansi.blade.php`, `transaksi/dokumen/kuitansi.blade.php` | `reports/pdf/installment_receipt.blade.php` | `/accounting/journal-entries/{entry}/installment-receipt` | ⚠️ BEDA FORMAT (judul berubah) |

---

### B. Laporan Perkembangan Pinjaman (LPP & Kolektibilitas)
| No | Laporan | File Legacy | File Modern (PDF) | Endpoint Web & PDF | Status |
|---|---|---|---|---|:---:|
| 1 | **Daftar Kelompok Aktif** | `perkembangan_piutang/kelompok_aktif.blade.php` | `reports/pdf/lending/kelompok_aktif.blade.php` | `/lending/reports/kelompok-aktif` (+`/pdf`) | ✅ Selesai |
| 1a | **Portofolio Pinjaman (Aging)** | - | `reports/pdf/loan_portfolio.blade.php` | `/lending/reports/portfolio` (+`/pdf`) | ✅ Tambahan modern |
| 2 | **Rencana vs Realisasi** | `perkembangan_piutang/rencana_realisasi.blade.php` | `reports/pdf/loan_schedule_vs_actual.blade.php` | `/lending/reports/schedule-vs-actual` (+`/pdf`) | ⚠️ BEDA FORMAT |
| 3 | **LPP Rekap per Desa** | `perkembangan_piutang/lpp_desa.blade.php` | `reports/pdf/lending/lpp_desa.blade.php` | `/lending/reports/lpp-desa` (+`/pdf`) | ✅ Selesai |
| 4 | **LPP Rincian per Kelompok** | `perkembangan_piutang/lpp_kelompok.blade.php` | `reports/pdf/lending/lpp_kelompok.blade.php` | `/lending/reports/lpp-kelompok` (+`/pdf`) | ✅ Selesai |
| 5 | **Kolektibilitas Pinjaman (Rekap Desa)** | `perkembangan_piutang/kolek_desa.blade.php` | `reports/pdf/lending/kolek_desa.blade.php` | `/lending/reports/kolek-desa` (+`/pdf`) | ✅ Selesai |
| 6 | **Cadangan Penghapusan Piutang (CKPN)** | `perkembangan_piutang/cadangan_penghapusan.blade.php` | `reports/pdf/lending/cadangan_penghapusan.blade.php` | `/lending/reports/cadangan-penghapusan` (+`/pdf`) | ✅ Selesai |

---

### C. Analisis Kinerja Keuangan & Rekapitulasi Inventaris
| No | Laporan | File Legacy | File Modern (PDF) | Endpoint Web & PDF | Status |
|---|---|---|---|---|:---:|
| 1 | **Penilaian Tingkat Kesehatan Usaha** | `view/penilaian_kesehatan.blade.php` | `reports/pdf/penilaian_kesehatan.blade.php` | `/accounting/reports/financial-health` (+`/pdf`; tanpa `/excel`) | ⚠️ BEDA FORMAT (dipulihkan ke format legacy 2026-10-06) |
| 2 | **Rekapitulasi Aset Tetap** | `view/aset_tetap.blade.php` | `reports/pdf/assets/fixed_assets.blade.php` | PDF: `/accounting/reports/assets/fixed/pdf`; Excel: `/accounting/reports/assets/fixed/excel` | ⚠️ BEDA FORMAT (label judul/kolom) |
| 3 | **Rekapitulasi Aset Tak Berwujud** | `view/aset_tak_berwujud.blade.php` | `reports/pdf/assets/intangible_assets.blade.php` | PDF: `/accounting/reports/assets/intangible/pdf`; Excel: `/accounting/reports/assets/intangible/excel` | ⚠️ BEDA FORMAT (judul salah cetak diperbaiki 2026-10-06) |

---

### D. Dokumen Paket Pelaporan Tahunan & Administratif (LPJ)
| No | Dokumen Administratif | File Legacy | File Modern (PDF) | Endpoint Web & PDF | Status |
|---|---|---|---|---|:---:|
| 1 | **Cover Buku Laporan Tahunan** | `view/cover.blade.php` | `reports/pdf/annual/cover.blade.php` | `/accounting/reports/annual-pack/cover/pdf` | ✅ Selesai |
| 2 | **Surat Pengantar Laporan (LPJ)** | `view/surat_pengantar.blade.php` | `reports/pdf/annual/surat_pengantar.blade.php` | `/accounting/reports/annual-pack/surat-pengantar/pdf` | ✅ Selesai |
| 3 | **Berita Acara Pengesahan (LPJ)** | `view/ba_pergantian_laporan.blade.php` | `reports/pdf/annual/ba_pergantian.blade.php` | `/accounting/reports/annual-pack/ba-pergantian/pdf` | ⚠️ BEDA FORMAT (jenis BA berbeda) |
| 4 | **Naskah Kerjasama Antar Desa (MoU)** | `view/mou.blade.php` | `reports/pdf/annual/mou.blade.php` | `/accounting/reports/annual-pack/mou/pdf` | ⚠️ BEDA FORMAT (klausul nominal hilang) |
| 5 | **Hub Dokumen LPJ & Cover** | `view/index.blade.php` | `Accounting/Reports/AnnualPack.vue` | `/accounting/reports/annual-pack` | 🔀 PINDAH KE HALAMAN WEB |

---

### E. Dokumen Perguliran & Akad Pinjaman (39 Key Modern)
- Inventaris legacy mencatat 41 blade dokumen perguliran dan 13 blade dokumen transaksi. Modern `LoanDocumentService` mengekspos 39 key dokumen pinjaman (SPK, Cover Proposal, Rekomendasi Kredit, Surat Kuasa, Berita Acara Pencairan, Tanggung Renteng, Rencana Angsuran, Kartu Angsuran Kelompok/Anggota, dll.) melalui route `/lending/loans/{loan}/documents/{type}`. Status: **🔀 DIAWASI VARIAN** (jumlah key modern tidak berarti pemetaan satu-ke-satu untuk seluruh 54 blade legacy).
---

## Status Riil (snapshot evidence)

Bagian ini menggantikan klaim paritas "100%" sebelumnya. Angka di bawah berasal dari snapshot evidence lane audit.

### Ringkasan bukti (snapshot evidence)

| Bukti | Nilai |
|---|---:|
| View `pelaporan.*` unik yang dirender controller | 56 |
| Blade dokumen perguliran | 41 |
| Blade dokumen transaksi | 13 |
| Baris katalog keuangan per database | 21 |
| Baris katalog pinjaman `sidbm` | 18 |
| Baris katalog pinjaman `siupk_sidbm` | 17 |
| Key dokumen pinjaman modern | 39 |

### Padanan laporan operasional & POJK yang tersedia

| Blade legacy | Endpoint modern |
|---|---|
| `perkembangan_piutang/jatuh_tempo.blade.php` | `/lending/reports/jatuh-tempo` |
| `perkembangan_piutang/tunggakan.blade.php` | `/lending/reports/tunggakan` |
| `perkembangan_piutang/pemanfaat_aktif.blade.php` | `/lending/reports/pemanfaat-aktif` |
| `perkembangan_piutang/lunas.blade.php` | `/lending/reports/lunas` |
| `perkembangan_piutang/pelunasan.blade.php` | `/lending/reports/pelunasan` |
| `perkembangan_piutang/proposal.blade.php` | `/lending/reports/proposal` |
| `perkembangan_piutang/verifikasi.blade.php` | `/lending/reports/verifikasi` |
| `perkembangan_piutang/waiting.blade.php` | `/lending/reports/waiting` |
| `perkembangan_piutang/waiting_list.blade.php` | `/lending/reports/waiting-list` |
| `perkembangan_piutang/rekap_pengajuan_proposal.blade.php` | `/lending/reports/rekap-pengajuan-proposal` |
| `perkembangan_piutang/pinjaman_hapus.blade.php` | `/lending/reports/pinjaman-hapus` |
| `perkembangan_piutang/pinjaman_anggota_hapus.blade.php` | `/lending/reports/pinjaman-anggota-hapus` |
| `perkembangan_piutang/kolek_kelompok*.blade.php` | `/lending/reports/kolek-kelompok` |
| `pojk/penilaian_tingkat_kesehatan.blade.php` | `/lending/reports/pojk-health` |

`ts.blade.php` (Technical Support) tidak punya endpoint modern pada snapshot route production.

### Rujukan docs yang diperbaiki

- **Path fiktif A10:** rujukan lama ke folder kuitansi pinjaman warisan (`legacy` + `pinjaman`) **tidak ada** di repo legacy (folder tersebut tidak eksis). Path nyata: `perguliran/dokumen/kuitansi.blade.php` & `transaksi/dokumen/kuitansi.blade.php`. Sudah diperbaiki di matriks §A baris 10.
- **Parameter cash-evidence:** docs lama menulis `/accounting/journals/{id}/cash-evidence`; route nyata memakai `{entry}` → `/accounting/journals/{entry}/cash-evidence[/{kind}]`. Sudah diperbaiki.
- **Varian endpoint:** kolom "Endpoint Web & PDF" pada matriks kini mencantumkan varian nyata `/pdf` & `/excel` (dan menandai yang tidak punya `/excel`, mis. `calk` & `financial-health`).
- **Judul aset tak berwujud salah cetak:** `resources/views/reports/pdf/assets/intangible_assets.blade.php:17` semula berbunyi `… ASET TETAP …` (kecopy dari fixed assets). Diperbaiki `2026-10-06` menjadi `… ASET TAK BERWUJUD …`, dan label kolom ATB dikembalikan ke legacy (`Id`, `Umur Eko.`, `Amortisasi`); `fixed_assets.blade.php` juga dikembalikan ke `Id`, `Umur Eko.`, `Satuan Susut`.
- **Penilaian kesehatan:** `reports/pdf/penilaian_kesehatan.blade.php` dikembalikan ke format legacy 6 kolom (`No | Rasio | Parameter | Klasifikasi Tingkat Kesehatan (grid 4 predikat) | Skor | Status`) pada `2026-10-06`; blok ringkasan modern (`SKOR … /100` + `PREDIKAT`) dihapus dari PDF.

### Item BELUM paritas (dieksplisitkan)

- **Berita Acara (BA) — jenis dokumen berbeda.** Legacy `ba_pergantian_laporan.blade.php` = *BA Perubahan Format Pelaporan & Migrasi Data Keuangan* (lampiran revaluasi aset + penggolongan inventaris). Modern `annual/ba_pergantian.blade.php` = *BA Pengesahan & Pertanggungjawaban Laporan Keuangan* (acquit et de charge). Ini mengganti jenis, bukan memigrasikan. Status: **BEDA FORMAT / belum paritas.**
- **MoU Antar Desa — klausul nominal hilang.** Legacy `mou.blade.php:5-11` memuat `$jumlah`, `biaya_tahunan`, `taksiran_jasa`, `saksi_mou`; modern `annual/mou.blade.php:18-20` hanya 3 Pasal generik tanpa nominal. Status: **BEDA FORMAT / belum paritas.**
- **LPP Rekap Desa.** Legacy menampilkan rincian per-Kelompok/Loan-ID + kolom `%`; modern agregat per desa tanpa kolom `%`. Status: **BEDA FORMAT / belum paritas** (keputusan produk agregasi vs rincian belum diambil).
- **Rencana vs Realisasi.** Legacy `LAPORAN REALISASI PENCAIRAN KELOMPOK`; modern schedule-vs-actual merupakan subset laporan legacy. Status: **BEDA FORMAT / belum paritas penuh.** Padanan `kelompok_aktif` kini tersedia pada `/lending/reports/kelompok-aktif`; `loan_portfolio` adalah laporan aging modern tambahan.
- **Kuitansi/Bukti Angsuran.** Legacy judul `K u i t a n s i`; modern `BUKTI PENERIMAAN ANGSURAN`. Status: **BEDA FORMAT** (minor).
- **Laporan Aset Tetap & Tak Berwujud.** Judul/label sudah dikembalikan ke legacy pada `2026-10-06`; namun struktur sub-total/tfoot modern (`TOTAL <kategori>`) belum ada padanan 1:1 dengan subtotal legacy per `lev4`. Status: **parsial.**
- **Penilaian Kesehatan.** Kolom & grid sudah dikembalikan ke legacy pada `2026-10-06` (hardcode ambang mengikuti `penilaian_kesehatan.blade.php:230-241`). Skor per rasio tetap memakai kalkulasi service modern sehingga bisa berbeda angka dari legacy; ini dicatat sebagai **selisih kalkulasi yang diketahui**, bukan paritas penuh.
