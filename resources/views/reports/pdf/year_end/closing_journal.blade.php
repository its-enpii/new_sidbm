{{-- Paritas legacy pelaporan/view/tutup_buku/jurnal.blade.php: JURNAL PENUTUP --}}
@extends('reports.pdf.layout', ['title' => 'Jurnal Penutup', 'identity' => $identity, 'period' => $period])

@section('content')
<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr>
        <td colspan="8" align="center">
            <div style="font-size: 18px;"><b>{{ $title }}</b></div>
            <div style="font-size: 16px;"><b>{{ $sub_title }}</b></div>
        </td>
    </tr>
</table>

<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr><td colspan="8" height="5"></td></tr>
    <tr style="background: rgb(74, 74, 74); font-weight: bold; color: #fff;">
        <td height="15" align="center" width="4%">No</td>
        <td align="center" width="10%">Tanggal</td>
        <td align="center" width="8%">Ref ID.</td>
        <td align="center" width="8%">Kd. Rek</td>
        <td align="center" width="35%">Keterangan</td>
        <td align="center" width="15%">Debit</td>
        <td align="center" width="15%">Kredit</td>
        <td align="center" width="5%">Ins</td>
    </tr>

    @forelse ($entries as $trx)
        <tr style="background: {{ $trx['number'] % 2 === 0 ? 'rgb(230, 230, 230)' : 'rgba(255, 255, 255)' }};">
            <td height="15" align="center">{{ $trx['number'] }}.</td>
            <td align="center">{{ \Carbon\CarbonImmutable::parse($trx['date'])->locale('id')->translatedFormat('j F Y') }}</td>
            <td align="left">{{ $trx['ref'] }}</td>
            <td align="center">{{ $trx['code'] }}</td>
            <td align="left">{{ $trx['description'] }}</td>
            <td align="right">{{ $trx['debit'] > 0 ? number_format($trx['debit'], 2) : '' }}</td>
            <td align="right">{{ $trx['credit'] > 0 ? number_format($trx['credit'], 2) : '' }}</td>
            <td align="center">&nbsp;</td>
        </tr>
    @empty
        <tr><td colspan="8" align="center" height="15">Belum ada saldo penutupan maupun jurnal alokasi laba.</td></tr>
    @endforelse

    <tr>
        <td colspan="8" style="padding: 0px !important;">
            <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
                <tr style="background: rgb(233, 233, 233); font-weight: bold; color: #000;">
                    <td height="15" align="center"><b>Total Transaksi</b></td>
                    <td align="right" width="15%">{{ number_format($totals['debit'], 2) }}</td>
                    <td align="right" width="15%">{{ number_format($totals['credit'], 2) }}</td>
                    <td align="center" width="5%">&nbsp;</td>
                </tr>
            </table>

            @if (! empty($note))
                <div style="margin-top: 8px; font-size: 9px; color: grey;"><i>{{ $note }}</i></div>
            @endif

            <div style="margin-top: 16px;"></div>
            {!! $tanda_tangan ?? '' !!}
        </td>
    </tr>
</table>
@endsection
