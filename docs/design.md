# design.md — new_sidbm

Dokumen ini mengikat pekerjaan UI di repo ini. Isinya diturunkan dari implementasi yang
berjalan (`resources/css/app.css`) plus aturan kepadatan kontrol yang disepakati owner,
bukan arah visual baru.

## 1. Konteks

new_sidbm adalah sistem informasi BUMDesma: pinjaman bergulir, akuntansi, pelaporan, tagihan.
Penggunanya pengurus unit dan kasir yang bekerja berjam-jam dengan tabel angka dan formulir
panjang. Layar utama: dashboard, pengajuan pinjaman, jurnal, laporan, tagihan.

Konsekuensi: kepadatan tinggi, permukaan tenang, angka menonjol, warna hanya untuk makna.
Ini aplikasi operasional (mode *Operate*), bukan halaman pemasaran.

## 2. Arah visual

**Civic Ledger** — navy institusional, permukaan netral, garis hairline sebagai pemisah,
tipografi rapat dan tenang. Signature: **angka tabular** (`font-variant-numeric: tabular-nums`)
di setiap nilai uang, dan **rule tipis** sebagai pemisah bagian, bukan kartu bertumpuk bayangan.

## 3. Token warna

Diambil dari `@theme` di `resources/css/app.css`. Dilarang menulis hex langsung di komponen.

| Peran | Token | Nilai |
|---|---|---|
| Latar halaman | `--color-surface` | `#f7f9fb` |
| Permukaan kartu | `--color-surface-container-lowest` | `#ffffff` |
| Permukaan sekunder | `--color-surface-container-low` | `#f2f4f6` |
| Teks utama | `--color-on-surface` | `#191c1e` |
| Teks sekunder | `--color-on-surface-variant` | `#42474e` |
| Garis | `--color-outline-variant` | `#c2c7cf` |
| Aksi utama | `--color-primary` | `#002746` |
| Aksen | `--color-primary-container` | `#0b3d66` |
| Bahaya | `--color-error` | `#ba1a1a` |

Pasangan teks/latar wajib ≥ 4.5:1. Dihitung dengan rumus kontras WCAG dari token di
`resources/css/app.css`: `--color-on-surface` di putih = 17.1:1,
`--color-on-surface-variant` di putih = 9.4:1, dan `--color-primary` di putih = 15.2:1.

## 4. Tipografi

- Body: **Inter** (`--font-sans`).
- Skala: `text-[13px]` untuk isi tabel dan kontrol, `text-sm` (14px) untuk label form,
  `text-base` (16px) untuk judul bagian, `text-2xl` untuk angka KPI dan judul halaman.
- Bobot hanya 400 dan 500; 600 dipakai sangat jarang untuk penekanan.
- Pengecualian: angka KPI besar pada kartu statistik dashboard dan halaman laporan boleh memakai
  `font-semibold` (600) sebagai satu-satunya penekanan pada kartunya. Selain itu bobot maksimum
  adalah 500.
- Angka uang: `tabular-nums`, satu format di seluruh aplikasi.
- Hierarki dari **ukuran dan kontras**, bukan ketebalan. Kontras tiga tingkat:
  utama `--color-on-surface`, sekunder `--color-on-surface-variant`, redup `--color-outline`.
- Sentence case. Dilarang label uppercase ber-tracking lebar di dalam formulir.
- Dilarang hint/teks penjelas yang mengulang label. Placeholder hanya contoh format,
  bukan instruksi.

## 5. Kepadatan & ukuran kontrol (MENGIKAT)

Ini standar baru setelah owner menilai kontrol terlalu tinggi:

- **Tinggi kontrol tunggal: `h-10` (40px)** untuk `AppInput`, `AppTextarea` (min-h), `SmartSelect`,
  `AppDatePicker`, `AppCurrencyInput`, `AppRadioGroup`, dan seluruh kontrol sejenis.
  Satu nilai, bukan variasi per komponen. Komponen menerapkan kelas `h-10` langsung; token CSS
  terpisah untuk tinggi kontrol tidak ada.
- **Kontrol dua-baris:** `AppSwitch` varian `field` dan compact yang memuat label + deskripsi
  memakai `min-h-10` + `py-2` agar boleh tumbuh; tiap baris tetap `truncate`. Varian `bare`
  tetap pill polos tanpa padding wadah.
- Padding horizontal 12px (`px-3`), radius 8px (`rounded-lg`).
- Padding kartu satu sumber dari `AppCard`: standar `p-6`; kepadatan rapat memakai
  `density="dense"` (`p-4 sm:p-5`); `padded="false"` hanya untuk kartu full-bleed.
  Kelas `p-*` manual tidak dipakai untuk menimpa padding kartu.
- Ikon di dalam kontrol 16–18px, jarak ke teks 8px.
- Celah vertikal antar field: 12px (`space-y-3`); antar kelompok: 20px.
- **Dilarang text wrap di dalam kontrol.** Label terpilih, nilai, dan placeholder wajib
  satu baris dengan ellipsis (`truncate`). Pengecualian sah: daftar opsi `SmartSelect`
  boleh wrap, karena di situlah teks panjang memang perlu terbaca utuh.
- Tombol stepper plus/minus di `AppCurrencyInput` dihapus. Nominal diisi langsung,
  termasuk nilai negatif (tanda minus di depan).

## 6. Navigasi

- Sidebar memuat pekerjaan domain: dashboard, pinjaman, akuntansi, pelaporan, pengguna.
- **Tagihan/invoice bukan menu sidebar.** Ia hidup sebagai ikon di navbar atas,
  bersebelahan dengan notifikasi, dengan badge jumlah tertunggak bila ada.
- Header atas tinggi 64px, satu baris, tanpa wrap di semua viewport.

## 7. Komponen wajib

Kit di `resources/js/Components/`. Dilarang menulis elemen mentah untuk hal yang sudah ada:

`AppButton`, `AppCard`, `AppInput`, `AppTextarea`, `SmartSelect`, `AppSwitch`, `AppCheckbox`,
`AppRadioGroup`, `AppDatePicker`, `AppCurrencyInput`, `AppBadge`, `AppIcon`, `AppIconButton`,
`AppEmptyState`, `AppModal`, `SmartDataTable`, `NotificationDropdown`.

Tabel data 100% `SmartDataTable`. Kartu 100% `AppCard`. Tombol 100% `AppButton`/`AppIconButton`.

## 8. Dashboard

Dashboard mendekati dashboard legacy: **ringkas, bukan konsol analitik**.

- Maksimal 4 kartu KPI di baris pertama, berasal dari `legacy_cards`: Pemanfaat,
  Proposal Pinjaman, Jatuh Tempo, Pinjaman Tidak Layak.
- Satu kartu `Angsuran Hari Ini`, satu kartu grafik `Pendapatan dan Beban`, dan satu kartu
  `Jurnal Terbaru`; kondisi kosong memakai `AppEmptyState`. KPI dan angsuran membuka
  `AppModal` untuk drill-down tenant aktif.
- Dilarang menumpuk lebih dari 8 blok dalam satu halaman.
- Angka besar satu kali per kartu; label pendek tanpa kalimat penjelas.
- Modal pipeline dan tautan daftar pinjaman di dashboard dihapus atas perintah owner
  (commit `3137c3c`); jangan dihidupkan kembali tanpa perintah owner baru.

**Kontrak props**

`DashboardController` mengirim `unitName`, `as_of`, `legacy_cards`, `installment_today`,
`kpi_details`, `tagihan_due_date`, `income_expense_trend`, `recent_journals`, dan `counts`.
Detail hanya memuat 25 baris per tab dan selalu dibatasi `tenant_id`; `?due_date=YYYY-MM-DD`
hanya mengubah `tagihan_due_date` dan detail tagihan. Pipeline lama sengaja tidak dikirim
karena modal pipeline bukan keputusan owner saat ini.

**Keputusan owner yang tertunda:** alert saldo belum ditampilkan karena new belum memiliki
mekanisme saldo tersimpan; tautan tagihan per grup dan tanggal pembayaran WA belum didukung
API; panduan transaksi new memiliki lebih banyak opsi daripada 17 label legacy.

Dashboard phase 2 keeps the seven-block density limit while restoring legacy content: four KPI
cards, six SPP/UEP/PL pokok-jasa breakdown items, a separate Pencairan row in the installment
detail modal, a Total row that includes both Angsuran and Pencairan by product, and named Pinjaman Aktif, Pinjaman, and Jatuh Tempo drill-downs. Preview and
Kirim Pesan are available for the existing billing capability; saldo tersimpan, PDF cetak, and
non-billing message actions remain owner decisions until their new endpoints exist.

## 9. Responsif

Empat viewport wajib: **390 / 768 / 1024 / 1440**.
- `documentElement.scrollWidth - clientWidth = 0`.
- Nol elemen dengan `getBoundingClientRect().right > innerWidth + 1`.
- Nol teks ter-clip di dalam kontrol.
- Drawer sidebar tertutup di `left = -256px` adalah benar, bukan cacat.

## 10. Kondisi batas

- Kosong: `AppEmptyState` dengan judul dan satu kalimat.
- Loading: skeleton atau teks status, bukan layar kosong.
- Error validasi: pesan di dekat field.
- Angka nol tetap tampil (`Rp 0`).

## 11. Kriteria penerimaan

1. Tinggi kontrol seragam 40px, terukur di DOM, di 390/768/1024/1440.
2. Nol kontrol dengan tinggi berbeda di halaman yang sama.
3. Nol `text-wrap` di dalam kontrol; nol teks ter-clip.
4. Sidebar tanpa grup Tagihan; ikon tagihan ada di navbar dan membuka `/billing/invoices`.
5. `AppCurrencyInput` menerima nominal negatif; nol tombol stepper.
6. Nol hint yang mengulang label; nol label uppercase ber-tracking di formulir.
7. `SmartSelect` auto-aktifkan search bila opsi > 10.
8. Gate geometri: `overflowX=0`, `offscreen=0`, `clipped=0` di 390/768/1024/1440.
9. Bukti tangkapan layar full-page keempat viewport, sudah diperiksa.

## 12. Kebijakan label kontrol

Label menjelaskan **apa yang diisi**, bukan mengulang konteks yang sudah terlihat di sekitarnya.

- **Label WAJIB** bila kontrol berdiri sendiri dan tidak ada teks lain di dekatnya yang
  menjelaskan isinya: form vertikal, atau field di dalam `AppCard` tanpa header kolom.
- **Label DILARANG** bila:
  - kontrol berada di dalam sel/baris tabel yang sudah punya header kolom;
  - kontrol adalah pencarian/filter di toolbar dan placeholder-nya sudah menyebut objek
    yang dicari (mis. "Cari anggota, kelompok, pinjaman");
  - label akan identik dengan placeholder kontrol itu sendiri;
  - kontrol berada di dalam grup yang sudah diberi judul (`fieldset`/section title) dan
    hanya ada satu field di grup itu.
- **Label opsional** untuk kontrol di dalam baris filter multi-field, dengan syarat label
  berbeda dari placeholder dan menjaga satu baris tanpa wrap.

Label tidak boleh dipakai sebagai pengganti placeholder, atau sebaliknya. Label tetap
terlihat saat field terisi; placeholder hilang saat pengguna mengetik. Kontrol di dalam
sel tabel yang sudah berheader tetap tanpa label visual.

## 13. Nav tabs

Nav tabs horizontal (`AppTabs` varian `underline` dan `pills-bar`) mengikuti lebar kontainer,
bukan lebar label atau isian.

- Grup tab memenuhi lebar parent: `getBoundingClientRect().width` grup = lebar parent ± 1px.
- Setiap tab memakai `flex-1 basis-0` sehingga lebarnya = lebar kontainer / jumlah tab ± 1px.
- Label panjang tetap satu baris dan berakhir dengan ellipsis; teks tidak boleh wrap.
- Varian `pill` vertikal (sidebar) tidak termasuk aturan ini.
- Pemakaian tab non-navigasi halaman wajib memakai prop `inline` agar tidak dipaksa full-width.

## 14. Lebar konten halaman

Semua halaman yang memakai `AuthenticatedLayout` memakai SATU lebar konten: shell layout
membungkus konten dalam `mx-auto w-full max-w-7xl` tepat di dalam `<main>`. Halaman tidak
boleh menimpanya dengan `max-w-3xl` s.d. `max-w-6xl` pada pembungkus terluar halaman.
`max-w-*` di dalam modal, kartu, dropdown, dan dialog bukan lebar konten halaman.
