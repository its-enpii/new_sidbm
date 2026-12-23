# Kepadatan Dashboard

Pengukuran sumber `resources/js/Pages/Dashboard.vue` pada lane catv2pack2:

- Kartu KPI baris pertama: 4 (`legacy_cards`).
- Blok `AppCard` yang dirender: 7 (4 KPI + Angsuran Hari Ini + Pendapatan dan Beban + Jurnal Terbaru).
- Blok pipeline/status: 0; pipeline legacy sengaja tidak dipulihkan.
- Blok daftar terbaru: 1.
- Batas `docs/design.md` §8: maksimal 8 blok dan maksimal 4 KPI.
- Hasil: sesuai batas; KPI dan angsuran memiliki modal drill-down, sedangkan alert panduan
  memakai strip biasa agar tidak menambah hitungan kartu.
