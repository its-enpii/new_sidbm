# Kepadatan Dashboard

Pengukuran sumber `resources/js/Pages/Dashboard.vue` pada lane catv2pack2:

- Kartu KPI baris pertama: 4 (`legacy_cards`).
- Blok `AppCard` yang dirender: 8 (4 KPI + Angsuran Hari Ini + Pendapatan dan Beban + Pipeline Pinjaman + Jurnal Terbaru).
- Blok pipeline/status: 1.
- Blok daftar terbaru: 1.
- Batas `docs/design.md` §8: maksimal 8 blok dan maksimal 4 KPI.
- Hasil: sesuai batas; tidak ada blok yang perlu digabung atau dihapus.
