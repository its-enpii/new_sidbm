{{-- Paritas legacy pelaporan/view/tutup_buku/alokasi_laba.blade.php: ALOKASI PEMBAGIAN LABA USAHA --}}
@extends('reports.pdf.layout', ['title' => 'Alokasi Pembagian Laba Usaha', 'identity' => $identity, 'period' => $period])

@section('content')
<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr>
        <td align="center">
            <div style="font-size: 18px;"><b>{{ $title }}</b></div>
            <div style="font-size: 16px;"><b>{{ $sub_title }}</b></div>
        </td>
    </tr>
</table>

<table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
    <tr style="background: rgb(232, 232, 232); font-weight: bold; font-size: 12px;">
        <td height="20"><b>Laba/Rugi Tahun {{ $year }}</b></td>
        <td align="right"><b>Rp. {{ number_format($surplus, 2) }}</b></td>
    </tr>
    <tr style="background: rgb(74, 74, 74); color: #fff;">
        <td colspan="2" height="20"><b>Alokasi Laba Usaha</b></td>
    </tr>

    <tr style="background: rgb(167, 167, 167); font-weight: bold;">
        <td colspan="2">LABA BAGIAN MASYARAKAT</td>
    </tr>
    @forelse ($community as $line)
        <tr style="background: {{ $loop->iteration % 2 === 0 ? 'rgb(255, 255, 255)' : 'rgb(230, 230, 230)' }}">
            <td>{{ $line['label'] }}</td>
            <td align="right">Rp. {{ number_format($line['amount'], 2) }}</td>
        </tr>
    @empty
        <tr><td colspan="2">&nbsp;</td></tr>
    @endforelse

    <tr style="background: rgb(167, 167, 167); font-weight: bold;">
        <td colspan="2">LABA BAGIAN DESA</td>
    </tr>
    @forelse ($villages as $village)
        <tr style="background: {{ $loop->iteration % 2 === 0 ? 'rgb(255, 255, 255)' : 'rgb(230, 230, 230)' }}">
            <td>Bagian Desa {{ $village['name'] }}</td>
            <td align="right">Rp. {{ number_format($village['amount'], 2) }}</td>
        </tr>
    @empty
        <tr><td colspan="2">&nbsp;</td></tr>
    @endforelse

    <tr style="background: rgb(167, 167, 167); font-weight: bold;">
        <td colspan="2">Laba Bagian Penyerta Modal</td>
    </tr>
    <tr style="background: rgb(230, 230, 230);">
        <td>Laba Bagian Penyerta Modal</td>
        <td align="right">Rp. {{ number_format($investor, 2) }}</td>
    </tr>

    <tr style="background: rgb(150, 150, 150); font-weight: bold;">
        <td colspan="2">LABA DITAHAN</td>
    </tr>
    <tr style="background: rgb(230, 230, 230);">
        <td>Penambahan Modal DBM</td>
        <td align="right">Rp. {{ number_format($retained, 2) }}</td>
    </tr>

    <tr style="background: rgb(150, 150, 150); font-weight: bold;">
        <td height="15"><b>Jumlah</b></td>
        <td align="right"><b>Rp. {{ number_format($total, 2) }}</b></td>
    </tr>

    <tr>
        <td colspan="2" style="padding: 0px !important;">
            <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
                <tr style="background: rgb(74, 74, 74); color: #fff;">
                    <td align="center" height="20"><b>Total Alokasi Laba Usaha</b></td>
                    <td align="right"><b>Rp. {{ number_format($total, 2) }}</b></td>
                </tr>
            </table>

            <div style="margin-top: 16px;"></div>
            {!! $tanda_tangan ?? '' !!}
        </td>
    </tr>
</table>
@endsection
