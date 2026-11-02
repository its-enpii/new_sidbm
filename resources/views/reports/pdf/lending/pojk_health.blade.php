@extends('reports.pdf.layout')

@section('content')
    @php $a = $analisis; @endphp
    <style>
        .num { text-align: right; white-space: nowrap; }
        .section-title { font-size: 11px; font-weight: bold; background: rgb(232,232,232); padding: 4px; margin-top: 10px; }
        @page landscape_page { size: 297mm 210mm; margin: 30mm 15mm 15mm 15mm; }
        .landscape-page { page: landscape_page; page-break-before: always; }
    </style>

    <table border="0" width="100%" cellspacing="0" cellpadding="2" style="font-size: 10px;">
        <tr>
            <td colspan="3" align="center" style="font-size: 14px;"><b>LAPORAN PENILAIAN TINGKAT KESEHATAN POJK</b></td>
        </tr>
        <tr>
            <td colspan="3" align="center" style="font-size: 12px;"><b>{{ strtoupper($identity['legal_name'] ?? '') }}</b></td>
        </tr>
        <tr>
            <td colspan="3" align="center" style="font-size: 11px;"><b>{{ strtoupper($sub_judul) }}</b></td>
        </tr>
        <tr>
            <td colspan="3" align="center" style="font-size: 11px;">(Berdasarkan Parameter POJK tentang Penilaian Tingkat Kesehatan Lembaga)</td>
        </tr>
    </table>
    <br>

    <table border="0" width="100%" cellspacing="0" cellpadding="2" style="font-size: 10px;">
        <tr>
            <td width="3%" valign="top">1.</td>
            <td width="35%" valign="top">Nama Lembaga</td>
            <td width="62%" valign="top">: <b>{{ $identity['legal_name'] ?? '-' }}</b></td>
        </tr>
        <tr>
            <td valign="top">2.</td>
            <td valign="top">Nomor Registrasi</td>
            <td valign="top">: {{ $identity['registration_number'] ?: '-' }}</td>
        </tr>
        <tr>
            <td valign="top">3.</td>
            <td valign="top">Alamat</td>
            <td valign="top">: {{ $identity['address'] ?: '-' }}{{ $identity['district_name'] ? ', Kec. '.$identity['district_name'] : '' }}{{ $identity['regency_name'] ? ', Kab. '.$identity['regency_name'] : '' }}</td>
        </tr>
        <tr>
            <td valign="top">4.</td>
            <td valign="top">Tanggal Cetak</td>
            <td valign="top">: {{ $sub_judul }}</td>
        </tr>
    </table>
    <br>

    <div class="section-title">A. PARAMETER KEUANGAN (otomatis dihitung dari database {{ $sub_judul }})</div>
    <table border="0" width="100%" cellspacing="0" cellpadding="3" style="font-size: 10px;">
        <thead>
            <tr style="background: rgb(245,245,245);">
                <th class="t l b r" width="5%" align="center">No</th>
                <th class="t l b r" width="55%" align="left">Parameter</th>
                <th class="t l b r" width="40%" align="right">Nilai (Rp)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ([
                'Total Aset' => $a['total_aset'],
                'Total Liabilitas' => $a['total_liabilitas'],
                'Kas & Setara Kas (Akun 1.1.01 & 1.1.02)' => $a['kas_setara_kas'],
                'Liabilitas Lancar (Akun 2.1.xx)' => $a['liabilitas_lancar'],
                'Modal Disetor (Akun 3.1.xx)' => $a['modal_disetor'],
                'Total Ekuitas (Akun 3.xx)' => $a['total_ekuitas'],
                'Total Outstanding Pinjaman' => $a['outstanding_pinjaman'],
                'Nilai Pinjaman Bermasalah (Kurang Lancar + Diragukan + Macet)' => $a['npl_neto'],
                'Cadangan PPAP yang Dibentuk (CKPN)' => $a['cadangan_ppap_terbentuk'],
                'PPAP Wajib Minimum' => $a['ppap_wajib_minimum'],
                'Pendapatan' => $a['pendapatan'],
                'Biaya' => $a['biaya'],
                'Laba Bersih' => $a['laba_bersih'],
            ] as $label => $value)
                <tr>
                    <td class="t l b r" align="center">{{ $loop->iteration }}</td>
                    <td class="t l b r">{{ $label }}</td>
                    <td class="t l b r num">{{ number_format((float) $value, 0, '.', ',') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <br>

    <div class="section-title">B. ANALISIS RASIO KUANTITATIF & SKORING (Bobot SEOJK No. 21/SEOJK.06/2015)</div>
    <table border="0" width="100%" cellspacing="0" cellpadding="3" style="font-size: 9px;">
        <thead>
            <tr style="background: rgb(245,245,245);">
                <th class="t l b r" width="4%" align="center">No</th>
                <th class="t l b r" width="15%" align="left">Aspek</th>
                <th class="t l b r" width="18%" align="left">Rasio</th>
                <th class="t l b r" width="10%" align="center">Bobot</th>
                <th class="t l b r" width="13%" align="right">Hasil</th>
                <th class="t l b r" width="13%" align="center">Batas POJK</th>
                <th class="t l b r" width="10%" align="center">Skor (0-100)</th>
                <th class="t l b r" width="17%" align="center">Status</th>
            </tr>
        </thead>
        <tbody>
            @php
                $statusSol = $a['rasio_solvabilitas'] >= 110 ? 'Memenuhi' : 'Tidak Memenuhi';
                $statusEk = $a['rasio_ekuitas'] >= 75 ? 'Memenuhi' : 'Tidak Memenuhi';
                $statusNpl = $a['rasio_npl_neto'] <= 5 ? 'Memenuhi' : 'Tidak Memenuhi';
                $statusLik = $a['rasio_likuiditas'] >= 4 ? 'Memenuhi' : 'Tidak Memenuhi';
                $statusPpap = $a['ppap_coverage'] >= 100 ? 'Memenuhi' : 'Tidak Memenuhi';
                $statusRoa = $a['roa'] >= 0.5 ? 'Baik' : 'Perlu Perhatian';
            @endphp
            <tr>
                <td class="t l b r" align="center" rowspan="2">1</td>
                <td class="t l b r" rowspan="2">Permodalan & Solvabilitas</td>
                <td class="t l b r">Rasio Solvabilitas (Aset / Liabilitas)</td>
                <td class="t l b r" align="center">12,5%</td>
                <td class="t l b r num"><b>{{ number_format($a['rasio_solvabilitas'], 2) }}%</b></td>
                <td class="t l b r" align="center">Min. 110%</td>
                <td class="t l b r" align="center" rowspan="2"><b>{{ number_format($a['skor_permodalan'], 1) }}</b></td>
                <td class="t l b r" align="center">{{ $statusSol }}</td>
            </tr>
            <tr>
                <td class="t l b r">Rasio Ekuitas (Ekuitas / Modal Disetor)</td>
                <td class="t l b r" align="center">12,5%</td>
                <td class="t l b r num"><b>{{ number_format($a['rasio_ekuitas'], 2) }}%</b></td>
                <td class="t l b r" align="center">Min. 75%</td>
                <td class="t l b r" align="center">{{ $statusEk }}</td>
            </tr>
            <tr>
                <td class="t l b r" align="center" rowspan="2">2</td>
                <td class="t l b r" rowspan="2">Kualitas Aset</td>
                <td class="t l b r">NPL/NPF Neto</td>
                <td class="t l b r" align="center">21%</td>
                <td class="t l b r num"><b>{{ number_format($a['rasio_npl_neto'], 2) }}%</b></td>
                <td class="t l b r" align="center">Maks. 5%</td>
                <td class="t l b r" align="center" rowspan="2"><b>{{ number_format($a['skor_kualitas_aset'], 1) }}</b></td>
                <td class="t l b r" align="center">{{ $statusNpl }}</td>
            </tr>
            <tr>
                <td class="t l b r">Coverage PPAP (Cadangan / PPAP Wajib)</td>
                <td class="t l b r" align="center">14%</td>
                <td class="t l b r num"><b>{{ number_format($a['ppap_coverage'], 2) }}%</b></td>
                <td class="t l b r" align="center">Min. 100%</td>
                <td class="t l b r" align="center">{{ $statusPpap }}</td>
            </tr>
            <tr>
                <td class="t l b r" align="center">3</td>
                <td class="t l b r">Manajemen</td>
                <td class="t l b r">Penilaian Kualitatif (Risiko, Tata Kelola, Kepatuhan)</td>
                <td class="t l b r" align="center">20%</td>
                <td class="t l b r num">Kualitatif</td>
                <td class="t l b r" align="center">Baik</td>
                <td class="t l b r" align="center">{{ number_format($a['skor_manajemen'], 1) }}</td>
                <td class="t l b r" align="center">Asumsi Normal</td>
            </tr>
            <tr>
                <td class="t l b r" align="center">4</td>
                <td class="t l b r">Rentabilitas</td>
                <td class="t l b r">ROA (Laba / Aset)</td>
                <td class="t l b r" align="center">10%</td>
                <td class="t l b r num"><b>{{ number_format($a['roa'], 2) }}%</b></td>
                <td class="t l b r" align="center">Positif</td>
                <td class="t l b r" align="center">{{ number_format($a['skor_rentabilitas'], 1) }}</td>
                <td class="t l b r" align="center">{{ $statusRoa }}</td>
            </tr>
            <tr>
                <td class="t l b r" align="center">5</td>
                <td class="t l b r">Likuiditas</td>
                <td class="t l b r">Kas & Setara Kas / Liabilitas Lancar</td>
                <td class="t l b r" align="center">10%</td>
                <td class="t l b r num"><b>{{ number_format($a['rasio_likuiditas'], 2) }}%</b></td>
                <td class="t l b r" align="center">Min. 4%</td>
                <td class="t l b r" align="center">{{ number_format($a['skor_likuiditas'], 1) }}</td>
                <td class="t l b r" align="center">{{ $statusLik }}</td>
            </tr>
            <tr style="background: rgb(232,232,232); font-weight: bold;">
                <td class="t l b r" colspan="6" align="right">SKOR KOMPOSIT</td>
                <td class="t l b r" align="center">{{ number_format($a['skor_komposit'], 2) }}</td>
                <td class="t l b r" align="center">PK {{ $a['pk'] }}</td>
            </tr>
        </tbody>
    </table>
    <br>

    <div class="section-title">C. RINGKASAN PERINGKAT KOMPOSIT (PK) & STATUS PENGAWASAN</div>
    <table border="0" width="100%" cellspacing="0" cellpadding="4" style="font-size: 10px;">
        <tr>
            <td class="t l b r" width="5%" align="center"><b>PK</b></td>
            <td class="t l b r" width="20%" align="left"><b>Label</b></td>
            <td class="t l b r" width="20%" align="center"><b>Rentang Skor</b></td>
            <td class="t l b r" width="55%" align="center"><b>Keterangan</b></td>
        </tr>
        @foreach ([
            ['PK 1', 'Sangat Sehat', '81 - 100', 'Lembaga dalam kondisi sangat sehat, seluruh rasio terpenuhi dengan margin kuat.'],
            ['PK 2', 'Sehat', '66 - < 81', 'Lembaga sehat, seluruh rasio utama terpenuhi.'],
            ['PK 3', 'Cukup Sehat', '51 - < 66', 'Lembaga cukup sehat, terdapat sebagian kecil rasio yang perlu perbaikan.'],
            ['PK 4', 'Kurang Sehat', '< 51 (kecuali trigger PK 5)', 'Lembaga kurang sehat, beberapa rasio tidak memenuhi batas.'],
            ['PK 5', 'Tidak Sehat', 'Trigger otomatis', 'NPL Neto >= 25% ATAU Rasio Ekuitas < 50% ATAU Coverage PPAP < 50%.'],
        ] as $row)
            <tr>
                <td class="t l b r" align="center">{{ $row[0] }}</td>
                <td class="t l b r">{{ $row[1] }}</td>
                <td class="t l b r" align="center">{{ $row[2] }}</td>
                <td class="t l b r">{{ $row[3] }}</td>
            </tr>
        @endforeach
        <tr style="background: rgb(255,247,224); font-weight: bold;">
            <td class="t l b r" align="center" style="background: {{ $a['status_pengawasan_warna'] }}; color: #fff; font-size: 12px;">PK {{ $a['pk'] }}</td>
            <td class="t l b r" colspan="3">Hasil Penilaian: <b>{{ $a['pk_label'] }}</b> (Skor Komposit = {{ number_format($a['skor_komposit'], 2) }}).</td>
        </tr>
    </table>
    <br>

    <div class="section-title">D. STATUS PENGAWASAN</div>
    <table border="0" width="100%" cellspacing="0" cellpadding="4" style="font-size: 10px;">
        <tr style="background: rgb(245,245,245); font-weight: bold;">
            <td class="t l b r" width="5%" align="center">No</td>
            <td class="t l b r" width="25%" align="left">Status</td>
            <td class="t l b r" width="70%" align="left">Threshold</td>
        </tr>
        <tr>
            <td class="t l b r" align="center">1</td>
            <td class="t l b r">Pengawasan Intensif</td>
            <td class="t l b r">PK 4 ATAU Rasio Ekuitas 50% s.d < 75% ATAU NPL Neto > 5% s.d < 25%.</td>
        </tr>
        <tr>
            <td class="t l b r" align="center">2</td>
            <td class="t l b r">Pengawasan Khusus</td>
            <td class="t l b r">PK 5 ATAU Rasio Ekuitas < 50% ATAU NPL Neto >= 25%.</td>
        </tr>
        <tr style="background: {{ $a['status_pengawasan_warna'] }}; color: #fff; font-weight: bold;">
            <td class="t l b r" align="center" colspan="2">Status Saat Ini: <b>{{ strtoupper($a['status_pengawasan_label']) }}</b></td>
            <td class="t l b r">{{ $a['status_pengawasan_alasan'] }}</td>
        </tr>
    </table>
    <br>

    <div class="section-title">E. RINGKASAN CADANGAN PPAP PER KOLEKTIBILITAS</div>
    <table border="0" width="100%" cellspacing="0" cellpadding="3" style="font-size: 9px;">
        <thead>
            <tr style="background: rgb(245,245,245);">
                <th class="t l b r" width="20%" align="left">Kolektibilitas</th>
                <th class="t l b r" width="15%" align="center">Sisa Pokok (Rp)</th>
                <th class="t l b r" width="15%" align="center">% PPAP Wajib</th>
                <th class="t l b r" width="18%" align="right">PPAP Wajib (Rp)</th>
                <th class="t l b r" width="18%" align="right">PPAP Terbentuk (Proporsi)</th>
                <th class="t l b r" width="14%" align="right">Selisih</th>
            </tr>
        </thead>
        <tbody>
            @php
                $totalSaldo = array_sum($a['sum_kolek_total']);
                $totalPpapWajib = 0.0;
            @endphp
            @foreach ($a['kolek_items'] as $i => $item)
                @php
                    $saldo = (float) ($a['sum_kolek_total'][$i] ?? 0);
                    $ppapWajibRow = $saldo * ((float) $item['prosentase'] / 100);
                    $totalPpapWajib += $ppapWajibRow;
                    $ppapTerbentuk = $totalPpapWajib > 0 && $a['cadangan_ppap_terbentuk'] > 0
                        ? ($a['cadangan_ppap_terbentuk'] * ($ppapWajibRow / max($a['ppap_wajib_minimum'], 0.01)))
                        : 0;
                @endphp
                <tr>
                    <td class="t l b r">{{ $i + 1 }}. {{ $item['name'] }}</td>
                    <td class="t l b r num">{{ number_format($saldo, 0, '.', ',') }}</td>
                    <td class="t l b r" align="center">{{ number_format($item['prosentase'], 0) }}%</td>
                    <td class="t l b r num">{{ number_format($ppapWajibRow, 0, '.', ',') }}</td>
                    <td class="t l b r num">{{ number_format($ppapTerbentuk, 0, '.', ',') }}</td>
                    <td class="t l b r num">{{ number_format($ppapTerbentuk - $ppapWajibRow, 0, '.', ',') }}</td>
                </tr>
            @endforeach
            <tr style="background: rgb(232,232,232); font-weight: bold;">
                <td class="t l b r">TOTAL</td>
                <td class="t l b r num">{{ number_format($totalSaldo, 0, '.', ',') }}</td>
                <td class="t l b r" align="center">&nbsp;</td>
                <td class="t l b r num">{{ number_format($totalPpapWajib, 0, '.', ',') }}</td>
                <td class="t l b r num">{{ number_format($a['cadangan_ppap_terbentuk'], 0, '.', ',') }}</td>
                <td class="t l b r num">{{ number_format($a['cadangan_ppap_terbentuk'] - $totalPpapWajib, 0, '.', ',') }}</td>
            </tr>
        </tbody>
    </table>
    <br>

    <div class="section-title">F. REKOMENDASI PERBAIKAN</div>
    <table border="0" width="100%" cellspacing="0" cellpadding="3" style="font-size: 9px;">
        <thead>
            <tr style="background: rgb(245,245,245);">
                <th class="t l b r" width="4%" align="center">No</th>
                <th class="t l b r" width="33%" align="left">Aspek & Temuan</th>
                <th class="t l b r" width="63%" align="left">Cara Perbaikan</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($a['rekomendasi'] as $idx => $rek)
                <tr>
                    <td class="t l b r" valign="top" align="center">{{ $idx + 1 }}</td>
                    <td class="t l b r" valign="top"><b>{{ $rek['aspek'] }}: {{ $rek['temuan'] }}</b></td>
                    <td class="t l b r" valign="top">{{ $rek['perbaikan'] }}</td>
                </tr>
            @empty
                <tr>
                    <td class="t l b r" align="center">1</td>
                    <td class="t l b r" colspan="2" align="center">Tidak ada rekomendasi tambahan.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
    <br>

    <div class="section-title">G. RINGKASAN KOLEKTIBILITAS POJK (lihat lampiran halaman landscape)</div>
    <table border="0" width="100%" cellspacing="0" cellpadding="3" style="font-size: 9px;">
        <thead>
            <tr style="background: rgb(245,245,245);">
                <th class="t l b r" width="4%" align="center">No</th>
                <th class="t l b r" width="20%" align="left">Kolektibilitas POJK</th>
                <th class="t l b r" width="10%" align="center">% PPAP</th>
                <th class="t l b r" width="18%" align="right">Saldo Pokok (Rp)</th>
                <th class="t l b r" width="18%" align="right">PPAP Wajib (Rp)</th>
                <th class="t l b r" width="14%" align="right">% thd Total</th>
                <th class="t l b r" width="16%" align="center">Klasik Tk. Kesehatan</th>
            </tr>
        </thead>
        <tbody>
            @php
                $labels = ['Lancar', 'Dalam Perhatian Khusus (DPK)', 'Kurang Lancar', 'Diragukan', 'Macet'];
                $klasik = ['Sehat', 'Perlu Perhatian', 'Kurang Sehat', 'Tidak Sehat', 'Tidak Sehat'];
            @endphp
            @foreach ($labels as $i => $label)
                @php $saldo = (float) ($a['sum_kolek_total'][$i] ?? 0); @endphp
                <tr>
                    <td class="t l b r" align="center">{{ $i + 1 }}</td>
                    <td class="t l b r">{{ $label }}</td>
                    <td class="t l b r" align="center">{{ number_format($a['kolek_items'][$i]['prosentase'], 0) }}%</td>
                    <td class="t l b r num">{{ number_format($saldo, 0, '.', ',') }}</td>
                    <td class="t l b r num">{{ number_format($saldo * ($a['kolek_items'][$i]['prosentase'] / 100), 0, '.', ',') }}</td>
                    <td class="t l b r num">{{ $totalSaldo > 0 ? number_format(($saldo / $totalSaldo) * 100, 2) : '0,00' }}</td>
                    <td class="t l b r" align="center">{{ $klasik[$i] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div style="margin-top: 16px;"></div>
    {!! $tanda_tangan ?? '' !!}

    {{-- ===== LAMPIRAN LANDSCAPE: KOLEKTIBILITAS DETAIL POJK ===== --}}
    <div class="landscape-page">
        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
            <tr>
                <td colspan="3" align="center">
                    <div style="font-size: 18px;"><b>LAMPIRAN KOLEKTIBILITAS POJK</b></div>
                    <div style="font-size: 14px;"><b>{{ strtoupper($identity['legal_name'] ?? '') }}</b></div>
                    <div style="font-size: 12px;"><b>{{ strtoupper($sub_judul) }}</b></div>
                </td>
            </tr>
            <tr><td colspan="3" height="5"></td></tr>
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 9px; table-layout: fixed;">
            <thead>
                <tr style="background: rgb(230, 230, 230); font-weight: bold;">
                    <th class="t l b r" width="3%" align="center">No</th>
                    <th class="t l b r" width="6%" align="center">Loan ID</th>
                    <th class="t l b r" width="7%" align="center">Tgl Cair</th>
                    <th class="t l b r" width="16%" align="left">Kelompok / Desa</th>
                    <th class="t l b r" width="7%" align="right">Alokasi</th>
                    <th class="t l b r" width="7%" align="right">Saldo Pokok</th>
                    <th class="t l b r" width="4%" align="center">%</th>
                    <th class="t l b r" width="7%" align="right">Tunggakan Pokok</th>
                    <th class="t l b r" width="5%" align="center">Bln Tunggak</th>
                    <th class="t l b r" width="6%" align="center">Lancar</th>
                    <th class="t l b r" width="6%" align="center">DPK</th>
                    <th class="t l b r" width="7%" align="center">Kurang Lancar</th>
                    <th class="t l b r" width="7%" align="center">Diragukan</th>
                    <th class="t l b r" width="6%" align="center">Macet</th>
                    <th class="t l b r" width="6%" align="center">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($a['kolek_detail'] as $idx => $row)
                    <tr>
                        <td class="t l b r" align="center">{{ $idx + 1 }}</td>
                        <td class="t l b r" align="center">{{ $row['loan_id'] }}</td>
                        <td class="t l b r" align="center">{{ $row['disbursed_at'] ? date('d/m/y', strtotime($row['disbursed_at'])) : '' }}</td>
                        <td class="t l b r">{{ $row['group_name'] }} / {{ $row['village_code'] }}. {{ $row['village_name'] }}</td>
                        <td class="t l b r num">{{ number_format($row['alokasi'], 0, '.', ',') }}</td>
                        <td class="t l b r num">{{ number_format($row['saldo_pokok'], 0, '.', ',') }}</td>
                        <td class="t l b r" align="center">{{ $row['percent'] }}</td>
                        <td class="t l b r num">{{ number_format($row['tunggakan_pokok'], 0, '.', ',') }}</td>
                        <td class="t l b r" align="center">{{ $row['months_late'] }}</td>
                        @for ($k = 1; $k <= 5; $k++)
                            <td class="t l b r num">{{ $row['kategori'] === $k ? number_format($row['saldo_pokok'], 0, '.', ',') : '' }}</td>
                        @endfor
                        <td class="t l b r" align="center">{{ $row['kategori_label'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td class="t l b r" colspan="15" align="center">Tidak ada pinjaman pada periode ini.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="3" style="font-size: 9px; margin-top: 12px;">
            <thead>
                <tr style="background: rgb(245,245,245);">
                    <th class="t l b r" width="4%" align="center">No</th>
                    <th class="t l b r" width="20%" align="left">Kolektibilitas POJK</th>
                    <th class="t l b r" width="10%" align="center">Kriteria Tunggakan</th>
                    <th class="t l b r" width="10%" align="center">% PPAP</th>
                    <th class="t l b r" width="14%" align="right">Saldo Pokok (Rp)</th>
                    <th class="t l b r" width="14%" align="right">PPAP Wajib (Rp)</th>
                    <th class="t l b r" width="14%" align="right">% thd Total</th>
                    <th class="t l b r" width="14%" align="center">Klasik Tingkat Kesehatan</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($a['kolek_items'] as $i => $item)
                    @php
                        $saldo = (float) ($a['sum_kolek_total'][$i] ?? 0);
                        $kriteria = ['0 - 3', '4 - 6', '7 - 9', '10 - 12', '> 12'][$i];
                    @endphp
                    <tr>
                        <td class="t l b r" align="center">{{ $i + 1 }}</td>
                        <td class="t l b r">{{ $item['name'] }}</td>
                        <td class="t l b r" align="center">{{ $kriteria }} bln</td>
                        <td class="t l b r" align="center">{{ number_format($item['prosentase'], 0) }}%</td>
                        <td class="t l b r num">{{ number_format($saldo, 0, '.', ',') }}</td>
                        <td class="t l b r num">{{ number_format($saldo * ($item['prosentase'] / 100), 0, '.', ',') }}</td>
                        <td class="t l b r num">{{ $totalSaldo > 0 ? number_format(($saldo / $totalSaldo) * 100, 2) : '0,00' }}</td>
                        <td class="t l b r" align="center">{{ $klasik[$i] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div style="margin-top: 8px; font-size: 9px;">
            <b>NPL Neto (Kurang Lancar + Diragukan + Macet):</b>
            Rp {{ number_format($a['npl_neto'], 0, ',', '.') }} ({{ number_format($a['rasio_npl_neto'], 2) }}%).
            <b>Coverage PPAP:</b> {{ number_format($a['ppap_coverage'], 2) }}%.
        </div>
    </div>
@endsection
