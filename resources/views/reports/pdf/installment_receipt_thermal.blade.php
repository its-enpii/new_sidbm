@php
    use App\Support\IndonesianDate;

    $is80 = ($paper ?? '80') !== '58';
    $small = $is80 ? '8px' : '6px';
    $tiny = $is80 ? '6px' : '4px';
    $loanLabel = $loan !== null ? $loan['id'] . ' - ' . ($loan['product_name'] ?? '') : '';
    $kelompokLabel = ($loan['group_name'] ?? '') . ' - ' . ($loan['village_name'] ?? '');
    $alamatKelompok = $loan['village_name'] ?? ($loan['group_address'] ?? '');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Kuitansi</title>
    <style>
        * { font-family: Arial, Helvetica, sans-serif; }
        body { font-size: {{ $small }}; margin: 0; padding: 0; }
        table { border-collapse: collapse; width: 100%; }
        td, th { padding: 1px; }
        .bottom { border-bottom: thin ridge #000000; }
        .center { text-align: center; }
        .style2 { font-size: {{ $tiny }}; }
        .right { text-align: right; }
    </style>
</head>
<body>
    <table width="100%" cellpadding="1" cellspacing="0" class="style1">
        <tr>
            <td colspan="5" class="bottom" align="center">
                <b>{{ strtoupper(($identity['legal_name'] ?? '') . ' ' . ($identity['district_name'] ?? '')) }}</b>
                <br>
                <b>{{ $identity['address'] ?? '' }}</b>
                <br>
                {{ $identity['registration_number'] ?? '' }}
            </td>
        </tr>

        <tr>
            <td colspan="5" class="bottom" align="center">
                <b>K U I T A N S I</b>
            </td>
        </tr>

        <tr>
            <td width="24%">No</td>
            <td width="2%" align="center">:</td>
            <td width="24%">{{ $entry['journal_number'] ?: $entry['id'] }}</td>
            <td colspan="2" width="50%">
                <div align="right">
                    Angsuran ke: {{ $loan['installment_number'] ?? 0 }}
                    dari {{ $loan['term_months'] ?? 0 }}
                </div>
            </td>
        </tr>
        <tr>
            <td>Tanggal</td>
            <td align="center">:</td>
            <td>{{ IndonesianDate::latin((string) ($entry['transaction_date'] ?? '')) }}</td>
            <td colspan="2" width="50%">
                &nbsp;
            </td>
        </tr>
        <tr>
            <td>Loan ID</td>
            <td align="center">:</td>
            <td colspan="3">{{ $loanLabel }}</td>
        </tr>
        <tr>
            <td>Nama Kelompok</td>
            <td align="center">:</td>
            <td colspan="3">{{ $kelompokLabel }}</td>
        </tr>
        <tr>
            <td>Alamat</td>
            <td align="center">:</td>
            <td colspan="3">{{ $alamatKelompok }}</td>
        </tr>
        <tr>
            <td colspan="5">&nbsp;</td>
        </tr>
        <tr>
            <td>Pokok</td>
            <td align="center">:</td>
            <td>&nbsp;</td>
            <td colspan="2" width="10%">
                <div align="right">{{ number_format($amounts['principal'], 0, ',', '.') }}</div>
            </td>
        </tr>
        <tr>
            <td>Jasa</td>
            <td align="center">:</td>
            <td>&nbsp;</td>
            <td colspan="2">
                <div align="right">{{ number_format($amounts['interest'], 0, ',', '.') }}</div>
            </td>
        </tr>
        <tr>
            <td class="bottom">Denda</td>
            <td class="bottom" align="center">:</td>
            <td class="bottom">&nbsp;</td>
            <td colspan="2" class="bottom">
                <div align="right">{{ number_format($amounts['penalty'], 0, ',', '.') }}</div>
            </td>
        </tr>
        <tr>
            <th height="18">JUMLAH </th>
            <td align="center">:</td>
            <td>&nbsp;</td>
            <td colspan="2">
                <div align="right">
                    <b>
                        {{ number_format($amounts['total'], 0, ',', '.') }}
                    </b>
                </div>
            </td>
        </tr>

        <tr>
            <td colspan="5">Terbilang : </td>
        </tr>
        <tr>
            <th colspan="5" class="style2">
                {{ $amounts['in_words'] }} RUPIAH
            </th>
        </tr>

        <tr>
            <td colspan="5" height="10">&nbsp;</td>
        </tr>

        <tr>
            <td colspan="3" align="center">
                Dibayar Oleh
            </td>
            <td colspan="2" align="center">
                Diterima Oleh
            </td>
        </tr>

        <tr>
            <td colspan="5" height="30">&nbsp;</td>
        </tr>

        <tr>
            <td colspan="3" align="center">
                <b> {{ $payer['name'] ?? '' }} </b>
            </td>
            <td colspan="2" align="center">
                <b>( {{ $attendant['name'] ?? '' }} )</b>
            </td>
        </tr>
    </table>
</body>
</html>
