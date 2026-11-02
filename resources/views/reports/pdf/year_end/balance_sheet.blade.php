{{-- Paritas legacy pelaporan/view/tutup_buku/neraca.blade.php: NERACA AWAL TAHUN --}}
@extends('reports.pdf.layout', ['title' => 'Neraca Awal Tahun', 'identity' => $identity, 'period' => $period])

@section('content')
<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr>
        <td colspan="3" align="center">
            <div style="font-size: 18px;"><b>{{ $title }}</b></div>
            <div style="font-size: 16px;"><b>{{ $sub_title }}</b></div>
        </td>
    </tr>
    <tr><td colspan="3" height="3"></td></tr>
    <tr style="background: #000; color: #fff;">
        <td width="10%">Kode</td>
        <td width="70%">Nama Akun</td>
        <td align="right" width="20%">Saldo</td>
    </tr>
    <tr><td colspan="3" height="1"></td></tr>

    @foreach ($sections as $lev1)
        <tr style="background: rgb(74, 74, 74); color: #fff;">
            <td height="20" colspan="3" align="center"><b>{{ $lev1['code'] }}. {{ $lev1['name'] }}</b></td>
        </tr>
        @foreach ($lev1['children'] as $lev2)
            <tr style="background: rgb(167, 167, 167); font-weight: bold;">
                <td>{{ $lev2['code'] }}.</td>
                <td colspan="2">{{ $lev2['name'] }}</td>
            </tr>
            @foreach ($lev2['children'] as $idx => $lev3)
                <tr style="background: {{ $idx % 2 === 0 ? 'rgb(230, 230, 230)' : 'rgba(255, 255, 255)' }};">
                    <td>{{ $lev3['code'] }}.</td>
                    <td>{{ $lev3['name'] }}</td>
                    <td align="right">
                        @if ($lev3['balance'] < 0)
                            ({{ number_format(abs($lev3['balance']), 2) }})
                        @else
                            {{ number_format($lev3['balance'], 2) }}
                        @endif
                    </td>
                </tr>
            @endforeach
        @endforeach
        <tr style="background: rgb(167, 167, 167); font-weight: bold;">
            <td height="15" colspan="2" align="left"><b>Jumlah {{ $lev1['name'] }}</b></td>
            <td align="right">{{ number_format($lev1['balance'] ?? 0, 2) }}</td>
        </tr>
        <tr><td colspan="3" height="1"></td></tr>
    @endforeach

    <tr>
        <td colspan="3" style="padding: 0px !important;">
            <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
                <tr style="background: rgb(167, 167, 167); font-weight: bold;">
                    <td height="15" width="80%" align="left"><b>Jumlah Liabilitas + Ekuitas </b></td>
                    <td align="right" width="20%">{{ number_format($totals['liabilities_equity'], 2) }}</td>
                </tr>
            </table>

            <div style="margin-top: 16px;"></div>
            {!! $tanda_tangan ?? '' !!}
        </td>
    </tr>
</table>
@endsection
