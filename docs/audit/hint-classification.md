# Klasifikasi Hint Catatan V2

Hasil audit seluruh kemunculan hint pada `resources/js/Pages/**` sebelum perubahan lane ini.

| berkas:baris | isi hint | keranjang | alasan |
|---|---|---|---|
| resources/js/Pages/Storefront/Index.vue:735 | Jasa dihitung dari plafon awal (metode flat). | ATURAN-PRODUK | Menjelaskan metode perhitungan jasa yang tidak terlihat dari label. |
| resources/js/Pages/Settings/Whatsapp/Index.vue:392 | Placeholder: {nama}, {angsuran_ke}, {total}, {tanggal}, {pinjaman} | ATURAN-PRODUK | Memuat daftar token template yang wajib diketahui pengguna. |
| resources/js/Pages/Settings/Whatsapp/Index.vue:393 | Placeholder: {nama}, {penyetor}, {angsuran_ke}, {total} | ATURAN-PRODUK | Memuat daftar token template yang wajib diketahui pengguna. |
| resources/js/Pages/Settings/Whatsapp/Index.vue:414 | Boleh diisi setelah nomor tersambung. | ATURAN-PRODUK | Menjelaskan syarat waktu pengisian nomor. |
| resources/js/Pages/Settings/Whatsapp/Index.vue:415 | Isi 0 untuk tanpa batas. | ATURAN-PRODUK | Memuat konsekuensi nilai 0. |
| resources/js/Pages/Settings/Whatsapp/Hub.vue:538 | Placeholder: {nama}, {angsuran_ke}, {total}, {tanggal}, {pinjaman} | ATURAN-PRODUK | Memuat daftar token template yang wajib diketahui pengguna. |
| resources/js/Pages/Settings/Whatsapp/Hub.vue:539 | Placeholder: {nama}, {penyetor}, {angsuran_ke}, {total} | ATURAN-PRODUK | Memuat daftar token template yang wajib diketahui pengguna. |
| resources/js/Pages/Settings/Whatsapp/Hub.vue:559 | Boleh diisi setelah nomor tersambung. | ATURAN-PRODUK | Menjelaskan syarat waktu pengisian nomor. |
| resources/js/Pages/Settings/Whatsapp/Hub.vue:560 | Isi 0 untuk tanpa batas. | ATURAN-PRODUK | Memuat konsekuensi nilai 0. |
| resources/js/Pages/Settings/Index.vue:403 | Hanya satu pengguna per tenant yang dapat diizinkan. | ATURAN-PRODUK | Memuat batasan jumlah pengguna offline. |
| resources/js/Pages/Profile/Edit.vue:226 | 16 digit sesuai KTP | ATURAN-PRODUK | Memuat panjang format NIK. |
| resources/js/Pages/Profile/Edit.vue:243 | Contoh: AB, JDO | ATURAN-PRODUK | Memberi contoh format inisial yang tidak disimpulkan dari label. |
| resources/js/Pages/Profile/Edit.vue:330 | Minimal 8 karakter. Kosongkan jika tidak diganti. | ATURAN-PRODUK | Memuat batas minimal dan konsekuensi pengosongan. |
| resources/js/Pages/MasterData/Members/Index.vue:113 | Kolom minimal. jenis_kelamin: L/P. desa = nama desa aktif. NIK duplikat dilewati. | ATURAN-PRODUK | Memuat batas kolom, nilai valid, dan perilaku duplikat. |
| resources/js/Pages/MasterData/Members/Form.vue:146 | Memeriksa data anggota… | ATURAN-PRODUK | Status proses lookup yang hanya muncul secara dinamis. |
| resources/js/Pages/MasterData/Institutions/Index.vue:46 | nomor_identitas wajib & unik. status: aktif/nonaktif. Duplikat nomor identitas dilewati. | ATURAN-PRODUK | Memuat nilai valid dan perilaku duplikat impor. |
| resources/js/Pages/MasterData/Groups/Index.vue:44 | Import minimal: hanya shell kelompok. Anggota & pengurus dilengkapi lewat form edit. Duplikat nama+desa dilewati. | ATURAN-PRODUK | Memuat batas impor dan perilaku duplikat. |
| resources/js/Pages/Lending/Loans/Show.vue:1377 | Kosongkan untuk konfirmasi plafon penuh. | ATURAN-PRODUK | Memuat konsekuensi pengosongan nominal verifikasi. |
| resources/js/Pages/Lending/Loans/Index.vue:335 | Kosongkan untuk dari awal. | ATURAN-PRODUK | Memuat konsekuensi rentang tanggal kosong. |
| resources/js/Pages/Lending/Loans/Index.vue:336 | Kosongkan untuk sampai sekarang. | ATURAN-PRODUK | Memuat konsekuensi rentang tanggal kosong. |
| resources/js/Pages/Assets/Form.vue:75 | Opsional, unik | ATURAN-PRODUK | Memuat batasan keunikan kode aset. |
| resources/js/Pages/Assets/Form.vue:100 | 0 / kosong = tidak disusutkan | ATURAN-PRODUK | Memuat aturan penyusutan. |
| resources/js/Pages/Admin/Tenants/Roles/Form.vue:132 | Huruf kecil, angka, atau underscore. Tidak dapat diubah setelah dibuat. | ATURAN-PRODUK | Memuat format dan konsekuensi permanen kode. |
| resources/js/Pages/Admin/Tenants/Edit.vue:237 | Warisi default akan mengaktifkan AI untuk tenant mode training, dan menonaktifkan untuk non-training. | ATURAN-PRODUK | Memuat konsekuensi pemilihan mode warisan. |
| resources/js/Pages/Admin/Tenants/Create.vue:104 | Kode tenant dibuat otomatis dari nama. | ATURAN-PRODUK | Menjelaskan konsekuensi input nama terhadap kode tenant. |
| resources/js/Pages/Admin/PlatformWhatsapp/Index.vue:343 | Boleh diisi setelah nomor tersambung. | ATURAN-PRODUK | Menjelaskan syarat waktu pengisian nomor. |
| resources/js/Pages/Admin/Migration/Index.vue:413 | Nama kecamatan dicocokkan dengan district_code tenant Next. | ATURAN-PRODUK | Menjelaskan kunci pencocokan migrasi. |
| resources/js/Pages/Admin/Migration/Index.vue:507 | Akhiran tabel transaksi_* di database legacy (contoh: 1 untuk transaksi_1) | ATURAN-PRODUK | Memuat aturan penamaan tabel dan contohnya. |
| resources/js/Pages/Admin/Invoices/Create.vue:143 | Ringkas isi tagihan, mis. “Setup BUMDes X” atau “Pelatihan kasir batch 2”. | ULANG-LABEL | Menyatakan isi Deskripsi dan tidak memuat aturan produk. |
| resources/js/Pages/Admin/AiAssistant/Index.vue:838 | Instruksi tetap untuk seluruh pengguna di semua tenant. | ATURAN-PRODUK | Menjelaskan cakupan dan konsekuensi konfigurasi global. |
| resources/js/Pages/Accounting/JournalEntries/Edit.vue:256 | Tanah: 0 = tidak disusutkan | ATURAN-PRODUK | Memuat aturan penyusutan aset tanah. |
| resources/js/Pages/Accounting/JournalEntries/Edit.vue:272 | Wajib diisi sebagai alasan perubahan transaksi agar riwayat pembukuan tetap jelas. | ATURAN-PRODUK | Memuat syarat audit dan konsekuensinya. |
| resources/js/Pages/Accounting/JournalEntries/Create.vue:357 | Tanah: 0 = tidak disusutkan | ATURAN-PRODUK | Memuat aturan penyusutan aset tanah. |
