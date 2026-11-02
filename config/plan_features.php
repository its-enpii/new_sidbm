<?php

declare(strict_types=1);

/**
 * Registry katalog HAK PAKAI berkelompok (daftar token + klasifikasi).
 *
 * Sejak BRIEF-f17-w3 registry ini dipakai sebagai DAFTAR TOKEN dan
 * KLASIFIKASI saja: token grup `Add-on Berbayar` (`ai`, `whatsapp_gateway`)
 * digerbangi BUNDLE aktif; token lain (modul inti) digerbangi LISENSI valid.
 * Repo konsumen tidak lagi membaca `plans.features`; kunci `default`
 * dipertahankan apa adanya untuk kompatibilitas data sampai gelombang 4.
 *
 * Kunci level pertama = `applications.slug` (kontrol-plane). Sebuah plan
 * hanya boleh memuat token milik aplikasinya sendiri.
 *
 * Bentuk tiap token:
 *   - `label`       → nama manusiawi token (dipakai editor plan).
 *   - `kind`        → 'bool'   = saklar on/off (mis. `ai`).
 *                     'limit'  = angka kapasitas (0 = tanpa batas / unlimited).
 *                     'period' = periode kuota; hanya `daily|weekly|monthly`.
 *   - `default`     → nilai awal token (mixed, mengikuti `kind`).
 *   - `group`       → kelompok tampilan editor plan; salah satu dari urutan
 *                     tetap: 'Keuangan Inti', 'Pinjaman & Perguliran',
 *                     'Laporan & Analisis', 'Monitoring Daerah', 'Operasional',
 *                     'Add-on Berbayar', 'Lainnya'. Token asing / token tua
 *                     yang tak dikenal jatuh ke 'Lainnya'.
 *   - `sellable`    → true  = hak pakai yang layak ditagih (dijual terpisah
 *                     sebagai add-on); editor menampilkan kontrol edit.
 *                     false = bawaan lisensi (ikut paket, TIDAK dijual
 *                     terpisah); editor menampilkan baris statis + badge
 *                     `Bawaan` tanpa kontrol dan tanpa terikat `form.features`.
 *   - `description` → string|null; teks bantuan opsional di bawah label.
 *
 * Token tak dikenal yang sudah tersimpan pada `features` lama akan
 * DIPERTAHANKAN saat dibaca/ditulis — registri ini hanya menambah, tidak
 * pernah membuang.
 */
return [
    'sidbm' => [
        'journals' => [
            'label' => 'Jurnal & Buku Besar',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Keuangan Inti',
            'sellable' => false,
            'description' => null,
        ],
        'accounts' => [
            'label' => 'Bagan Akun (COA)',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Keuangan Inti',
            'sellable' => false,
            'description' => null,
        ],
        'reports_core' => [
            'label' => 'Laporan Keuangan Inti',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Keuangan Inti',
            'sellable' => false,
            'description' => null,
        ],
        'master_data' => [
            'label' => 'Master Desa, Anggota & Pengguna',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Keuangan Inti',
            'sellable' => false,
            'description' => null,
        ],
        'lending' => [
            'label' => 'Modul Pinjaman & Perguliran',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Pinjaman & Perguliran',
            'sellable' => true,
            'description' => 'Alur proposal→pencairan→angsuran, 37 dokumen, reschedule & write-off',
        ],
        'analysis_reports' => [
            'label' => 'Laporan Analisis (Piutang, CKPN, LPJ)',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Laporan & Analisis',
            'sellable' => true,
            'description' => 'Kolektibilitas, CKPN, analisa aset, LPJ, arus kas',
        ],
        'regional_monitoring' => [
            'label' => 'Monitoring Kabupaten & Provinsi',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Monitoring Daerah',
            'sellable' => true,
            'description' => 'Dashboard agregasi lintas desa, realisasi & analisis',
        ],
        'budgeting' => [
            'label' => 'E-Budgeting / RAPB',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Operasional',
            'sellable' => true,
            'description' => 'Penyusunan & realisasi anggaran desa',
        ],
        'assets' => [
            'label' => 'Inventaris & Aset Tetap',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Operasional',
            'sellable' => true,
            'description' => 'SIL, depresiasi, mutasi, disposal',
        ],
        'e_signature' => [
            'label' => 'Tanda Tangan Digital',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => 'Signature canvas & verifikasi dokumen',
        ],
        'whatsapp_gateway' => [
            'label' => 'Gateway WhatsApp',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => 'Instance gateway, kirim pesan & status',
        ],
        'ai' => [
            'label' => 'Asisten AI',
            'kind' => 'bool',
            'default' => false,
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => 'Bot RAG 24/7 (tri-state, lihat docs §7.1)',
        ],
        'whatsapp_quota_limit' => [
            'label' => 'Kuota Pesan WhatsApp',
            'kind' => 'limit',
            'default' => 100,
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => null,
        ],
        'whatsapp_quota_period' => [
            'label' => 'Periode Kuota Pesan',
            'kind' => 'period',
            'default' => 'daily',
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => null,
        ],
    ],
    'akubumdes' => [
        'journals' => [
            'label' => 'Jurnal & Buku Besar',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Keuangan Inti',
            'sellable' => false,
            'description' => null,
        ],
        'accounts' => [
            'label' => 'Bagan Akun (3 Jenis Usaha)',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Keuangan Inti',
            'sellable' => false,
            'description' => null,
        ],
        'reports_core' => [
            'label' => 'Laporan Keuangan Inti',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Keuangan Inti',
            'sellable' => false,
            'description' => null,
        ],
        'master_data' => [
            'label' => 'Master Desa, Anggota & Pengguna',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Keuangan Inti',
            'sellable' => false,
            'description' => null,
        ],
        'regional_monitoring' => [
            'label' => 'Monitoring Kabupaten & Provinsi',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Monitoring Daerah',
            'sellable' => true,
            'description' => 'Dashboard agregasi lintas desa, realisasi & analisis',
        ],
        'budgeting' => [
            'label' => 'E-Budgeting / RAPB',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Operasional',
            'sellable' => true,
            'description' => 'Penyusunan & realisasi anggaran desa',
        ],
        'assets' => [
            'label' => 'Inventaris & Aset Tetap',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Operasional',
            'sellable' => true,
            'description' => 'SIL, depresiasi, mutasi, disposal',
        ],
        'e_signature' => [
            'label' => 'Tanda Tangan Digital',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => 'Signature canvas & verifikasi dokumen',
        ],
        'whatsapp_gateway' => [
            'label' => 'Gateway WhatsApp',
            'kind' => 'bool',
            'default' => true,
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => 'Instance gateway, kirim pesan & status',
        ],
        'ai' => [
            'label' => 'Asisten AI',
            'kind' => 'bool',
            'default' => false,
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => 'Bot RAG 24/7 (tri-state, lihat docs §7.1)',
        ],
        'whatsapp_quota_limit' => [
            'label' => 'Kuota Pesan WhatsApp',
            'kind' => 'limit',
            'default' => 100,
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => null,
        ],
        'whatsapp_quota_period' => [
            'label' => 'Periode Kuota Pesan',
            'kind' => 'period',
            'default' => 'daily',
            'group' => 'Add-on Berbayar',
            'sellable' => true,
            'description' => null,
        ],
    ],
];
