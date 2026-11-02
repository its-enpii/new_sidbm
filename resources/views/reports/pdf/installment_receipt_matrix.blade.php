@php
    use App\Support\IndonesianDate;

    $loanLabel = $loan !== null ? $loan['id'] . ' - ' . ($loan['product_name'] ?? '') : '';
    $totalTagihan = $tunggakan_pokok + $pokok_bulan_depan + ($tunggakan_jasa + $jasa_bulan_depan);
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Struk Angsuran Kelompok {{ $loan['group_name'] ?? '' }} &mdash; {{ $loan['id'] ?? '' }}</title>
    <style>
        * { font-family: Arial, Helvetica, sans-serif; }
        body { font-size: 10px; margin: 0; padding: 0; }
        table tr th, table tr td { padding: 1px; }
        .style1 { letter-spacing: 5px; font-size: 10px; }
        .style2 { letter-spacing: 3px; font-size: 7px; }
        .top { border-top: 1px solid #000000; }
        .bottom { border-bottom: 1px solid #000000; }
        .style26 { font-family: Verdana, Arial, Helvetica, sans-serif; letter-spacing: 5px; }
        .center { text-align: center; }
        .right { text-align: right; }
    </style>
</head>
<body>
    <table width="100%" border="0" align="center" cellpadding="1" cellspacing="1.5" class="style1">
        <tr>
            <th colspan="4" class="bottom">
                <b>{{ strtoupper(($identity['legal_name'] ?? '') . ' ' . ($identity['district_name'] ?? '')) }}</b>
                <br>
                {{ $identity['address'] ?? '' }}
                <br>
                Telp. {{ $identity['phone'] ?? '' }}
            </th>
            <td width="4%" rowspan="17">&nbsp;</td>
            <td width="19%">
                Kode Transaksi
                <br>
                Tanggal Transasksi
            </td>
            <td width="15%">
                : {{ $entry['journal_number'] ?: $entry['id'] }}
                <br>
                : {{ IndonesianDate::latin((string) ($entry['transaction_date'] ?? '')) }}
            </td>
            <th width="14%" class="style26">BUKTI{{ $is_transfer ? ' TRANSFER ' : ' ' }}ANGSURAN</th>
        </tr>

        <tr>
            <td width="15%">Loan ID</td>
            <td width="11%"><strong>: {{ $loanLabel }}</strong></td>
            <td colspan="2">
                <div align="right">Angsuran ke: {{ $angsuran_ke }}
                    dari {{ $jum_angsuran }}</div>
            </td>
            <th class="bottom top">STATUS PINJAMAN</th>
            <th class="bottom top">POKOK</th>
            <th class="bottom top">JASA</th>
        </tr>
        <tr>
            <td>Nama Kelompok</td>
            <td colspan="3"><b>: {{ $loan['group_name'] ?? '' }}</b></td>
            <td>Alokasi Pinjaman</td>
            <td align="right">{{ number_format($loan['principal_amount'] ?? 0, 0, ',', '.') }}</td>
            <td align="right">{{ number_format(0, 0, ',', '.') }}</td>
        </tr>
        <tr>
            <td>Alamat</td>
            <td colspan="3">: {{ $loan['village_name'] ?? ($loan['group_address'] ?? '') }}</td>
            <td class="bottom">Target Pengembalian (x)</td>
            <td class="bottom" align="right">{{ number_format($loan['principal_amount'] ?? 0, 0, ',', '.') }}</td>
            <td class="bottom" align="right">{{ number_format(0, 0, ',', '.') }}</td>
        </tr>
        <tr>
            <td>Tanggal Cair </td>
            <td colspan="3">: {{ $loan['disbursed_at_label'] ?? '' }}</td>
            <th>Saldo Pinjaman</th>
            <th align="right">{{ number_format($saldo_pokok, 0, ',', '.') }}</th>
            <th align="right">{{ number_format(0, 0, ',', '.') }}</th>
        </tr>
        <tr>
            <td>Sistem Angsuran </td>
            <td colspan="3">:
                {{ $loan['term_months'] ?? 0 }} {{ '@' . ($loan['installment_method'] ?? '') }} = {{ $jum_angsuran }} x
            </td>

        </tr>
        <tr>
            <td>Pokok</td>
            <td>: </td>
            <td width="10%" align="right">{{ number_format($amounts['principal'], 0, ',', '.') }}</td>
            <td width="12%">&nbsp;</td>
            <th class="bottom top">TAGIHAN BULAN DEPAN</th>
            <th class="bottom top">POKOK</th>
            <th class="bottom top">JASA</th>
        </tr>
        <tr>
            <td>Jasa</td>
            <td>: </td>
            <td align="right">{{ number_format($amounts['interest'], 0, ',', '.') }}</td>
            <td>&nbsp;</td>
            <td>Tunggakan s.d. Bulan Ini</td>
            <td align="right">{{ number_format($tunggakan_pokok, 0, ',', '.') }}</td>
            <td align="right">{{ number_format($tunggakan_jasa, 0, ',', '.') }}</td>
        </tr>
        <tr>
            <td class="bottom">Denda</td>
            <td class="bottom">: </td>
            <td class="bottom" align="right">{{ number_format($amounts['penalty'], 0, ',', '.') }}</td>
            <td class="bottom">&nbsp;</td>
            <td class="bottom">Angsuran Bulan Depan</td>
            <td align="right" style="border-bottom:1px solid #000;">
                {{ number_format($pokok_bulan_depan, 0, ',', '.') }}
            </td>
            <td align="right" style="border-bottom:1px solid #000;">
                {{ number_format($jasa_bulan_depan, 0, ',', '.') }}
            </td>
        </tr>
        <tr>
            <th height="27">JUMLAH BAYAR </th>
            <td>:</td>
            <td align="right">
                <b>
                    {{ number_format($amounts['total'], 0, ',', '.') }}
                </b>
            </td>
            <td>&nbsp;</td>
            <th class="bottom">TOTAL TAGIHAN (M+1)</th>
            <th align="right" style="border-bottom:1px solid #000;">
                {{ number_format($totalTagihan, 0, ',', '.') }}
            </th>
            <th align="right" style="border-bottom:1px solid #000;">&nbsp;</th>

        </tr>

        <tr>
            <td colspan="4">Terbilang : </td>
            <td>
                <div align="center">Diterima Oleh </div>
            </td>
            <td rowspan="5">&nbsp;</td>
            <td>
                <div align="center">Penyetor,</div>
            </td>
        </tr>
        <tr>
            <th colspan="4" rowspan="3">
                {{ $amounts['in_words'] }} RUPIAH
            </th>
            <td>&nbsp;</td>
            <td>&nbsp;</td>
        </tr>
        <tr>
            <td>&nbsp;</td>
            <td>&nbsp;</td>
        </tr>
        <tr>
            <td>&nbsp;</td>
            <td>&nbsp;</td>
        </tr>
        <tr>
            <td colspan="4" rowspan="2" class="style2 top">
                - <br>
                - Dicetak pada {{ now()->timezone(config('app.timezone'))->format('Y-m-d h:i:s A') }}<br>
                - Lembar 1 untuk Kelompok, lembar 2 Arsip DBM<br>
                - Bawalah kartu angsuran dan slip ini pada saat mengangsur bulan depan<br>
                - Cek status pinjaman kelompok anda di {{ $identity['website'] ?? '' }} </td>
            <th valign="top">
                <div align="center" class="bottom">
                    {{ $attendant['name'] ?? '' }}
                </div>
            </th>
            <th valign="top">
                <div align="center" class="bottom">
                    {{ $payer['name'] ?? '' }}
                </div>
            </th>
        </tr>
        <tr>
            <th colspan="3" valign="middle">&nbsp;</th>
        </tr>
    </table>
</body>
</html>
