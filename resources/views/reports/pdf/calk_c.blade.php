@extends('reports.pdf.layout')

@section('content')
    <style>
        html { margin-left: 40px; margin-right: 40px; }
    </style>

    @php
        $saldo_aset = 0;
        $debit = 0;
        $kredit = 0;
    @endphp

    <table border="0" width="100%" cellspacing="0" cellpadding="0">
        <tr>
            <td colspan="3" align="center">
                <div style="font-size: 18px;">
                    <b>CATATAN ATAS LAPORAN KEUANGAN</b>
                </div>
                <div style="font-size: 18px; text-transform: uppercase;">
                    <b>{{ $identity['legal_name'] ?? '' }}</b>
                </div>
                <div style="font-size: 16px;">
                    <b>{{ strtoupper($sub_judul) }}</b>
                </div>
            </td>
        </tr>
        <tr>
            <td colspan="3" height="5"></td>
        </tr>
    </table>

    <table border="0" width="100%" cellspacing="0" cellpadding="0">
        @foreach ($sections as $lev1)
            @php
                $sum_akun1 = 0;
            @endphp
            <tr style="background: rgb(74, 74, 74); color: #fff;">
                <td height="20" colspan="3" align="center">
                    <b>{{ $lev1['code'] }}. {{ $lev1['name'] }}</b>
                </td>
            </tr>
            @foreach ($lev1['children'] as $lev2)
                <tr style="background: rgb(167, 167, 167); font-weight: bold;">
                    <td>{{ $lev2['code'] }}.</td>
                    <td colspan="2">{{ $lev2['name'] }}</td>
                </tr>

                @foreach ($lev2['children'] as $lev3)
                    @php
                        $sum_saldo = 0;
                        $akun_lev4 = [];
                    @endphp

                    @foreach (($lev3['children'] ?? []) as $rek)
                        @php
                            $saldo = (float) ($rek['balance'] ?? 0);

                            $sum_saldo += $saldo;

                            $akun_lev4[] = [
                                'kode_akun' => $rek['code'],
                                'nama_akun' => $rek['name'],
                                'saldo' => $saldo,
                            ];
                        @endphp
                    @endforeach

                    @php
                        if ($lev1['account_type'] === 'asset') {
                            $debit += $sum_saldo;
                        } else {
                            $kredit += $sum_saldo;
                        }

                        $sum_akun1 += $sum_saldo;
                    @endphp

                    <tr style="background: rgb(200,200,200);">
                        <td>{{ $lev3['code'] }}.</td>
                        <td>{{ $lev3['name'] }}</td>
                        @if ($sum_saldo < 0)
                            <td align="right">({{ number_format($sum_saldo * -1, 2) }})</td>
                        @else
                            <td align="right">{{ number_format($sum_saldo, 2) }}</td>
                        @endif
                    </tr>

                    @foreach ($akun_lev4 as $lev4)
                        <tr style="background: rgb(255,255,255);">
                            <td>{{ $lev4['kode_akun'] }}.</td>
                            <td>{{ $lev4['nama_akun'] }}</td>
                            @if ($lev4['saldo'] < 0)
                                <td align="right">({{ number_format($lev4['saldo'] * -1, 2) }})</td>
                            @else
                                <td align="right">{{ number_format($lev4['saldo'], 2) }}</td>
                            @endif
                        </tr>
                    @endforeach
                @endforeach
            @endforeach

            <tr style="background: rgb(167, 167, 167); font-weight: bold;">
                <td height="20" colspan="2" align="left">
                    <b>Jumlah {{ $lev1['name'] }}</b>
                </td>
                <td align="right">{{ number_format($sum_akun1, 2) }}</td>
            </tr>

            @php
                if ($lev1['account_type'] === 'asset') {
                    $saldo_aset = $sum_akun1;
                }
            @endphp
        @endforeach
        <tr style="background: rgb(167, 167, 167); font-weight: bold;">
            <td height="20" colspan="2" align="left">
                <b>Jumlah Liabilitas + Ekuitas </b>
            </td>
            <td align="right">{{ number_format($kredit, 2) }}</td>
        </tr>
    </table>

    @php
        $saldo_calk = round($saldo_aset - $kredit, 2);
        if ($saldo_calk < 0) {
            $saldo_calk *= -1;
        }
    @endphp

    @if ($saldo_calk != '0')
        <div style="color: #f44335">
            Ada selisih antara Jumlah Aset dan Jumlah Liabilitas + Ekuitas sebesar
            <b>Rp. {{ number_format($saldo_aset - $kredit, 2) }}</b>
        </div>
    @endif

    <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
        <tr>
            <td>
                <div style="margin-top: 16px;"></div>
                {!! $tanda_tangan ?? '' !!}
            </td>
        </tr>
    </table>
@endsection
