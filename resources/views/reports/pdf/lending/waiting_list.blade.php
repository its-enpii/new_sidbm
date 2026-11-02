@extends('reports.pdf.layout')

@section('content')
    <style>
        html { margin-left: 40px; margin-right: 40px; }
        .num { text-align: right; white-space: nowrap; }
    </style>

    @foreach ($products as $idx => $prod)
        @if ($idx > 0)
            <div class="break"></div>
        @endif

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px;">
            <tr>
                <td colspan="3" align="center">
                    <div style="font-size: 18px;">
                        <b>DAFTAR TUNGGU {{ strtoupper($prod['product_name']) }}</b>
                    </div>
                    <div style="font-size: 16px;">
                        <b>{{ strtoupper($period_label) }}</b>
                    </div>
                </td>
            </tr>
            <tr><td colspan="3" height="5"></td></tr>
        </table>

        <table border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
            <thead>
                <tr style="background: rgb(230, 230, 230); font-weight: bold;">
                    <th class="t l b" height="20" width="5%">No</th>
                    <th class="t l b" width="20%">Nama Anggota</th>
                    <th class="t l b" width="25%">Alamat</th>
                    <th class="t l b" width="10%">Tanggal Tunggu</th>
                    <th class="t l b" width="10%">Pengajuan</th>
                    <th class="t l b" width="10%">Pinjaman Lalu</th>
                    <th class="t l b" width="10%">Verifikasi</th>
                    <th class="t l b r" width="10%">Verifikasi Lalu</th>
                </tr>
            </thead>

            <tbody>
                @php $nomor = 1; @endphp
                @foreach ($prod['villages'] as $village)
                    <tr style="font-weight: bold;">
                        <td class="t l b r" colspan="8" align="left" height="15">
                            {{ $village['village_code'] }}. {{ $village['village_name'] }}
                        </td>
                    </tr>
                    @foreach ($village['groups'] as $group)
                        <tr>
                            <td class="t l b" align="center">{{ $nomor++ }}</td>
                            <td class="t l b r" align="left" colspan="7">{{ $group['group_name'] }} - {{ $group['loan_id'] }}</td>
                        </tr>
                        @foreach ($group['members'] as $member)
                            <tr>
                                <td class="t l b" align="center">&nbsp;</td>
                                <td class="t l b" align="left">{{ $member['member_name'] }}</td>
                                <td class="t l b" align="left">{{ $member['address'] }}</td>
                                <td class="t l b" align="center">{{ $group['waiting_at'] ? date('d/m/y', strtotime($group['waiting_at'])) : '' }}</td>
                                <td class="t l b num">{{ number_format($member['pengajuan'], 2) }}</td>
                                <td class="t l b num">{{ number_format($member['pinjaman_lalu'], 2) }}</td>
                                <td class="t l b num">{{ number_format($member['verifikasi'], 2) }}</td>
                                <td class="t l b r num">{{ number_format($member['verifikasi_lalu'], 2) }}</td>
                            </tr>
                        @endforeach
                        <tr style="font-weight: bold;">
                            <td class="t l b">&nbsp;</td>
                            <td class="t l b" align="left" colspan="3" height="15">Jumlah {{ $group['group_name'] }} - {{ $group['loan_id'] }}</td>
                            <td class="t l b num">{{ number_format($group['subtotal']['pengajuan'], 2) }}</td>
                            <td class="t l b num">{{ number_format($group['subtotal']['pinjaman_lalu'], 2) }}</td>
                            <td class="t l b num">{{ number_format($group['subtotal']['verifikasi'], 2) }}</td>
                            <td class="t l b r num">{{ number_format($group['subtotal']['verifikasi_lalu'], 2) }}</td>
                        </tr>
                    @endforeach
                    <tr style="font-weight: bold;">
                        <td class="t l b" colspan="4" align="left" height="15">Jumlah {{ $village['village_name'] }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['pengajuan'], 2) }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['pinjaman_lalu'], 2) }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['verifikasi'], 2) }}</td>
                        <td class="t l b r num">{{ number_format($village['subtotal']['verifikasi_lalu'], 2) }}</td>
                    </tr>
                @endforeach

                <tr>
                    <td colspan="8" style="padding: 0px !important;">
                        <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
                            <tr style="background: rgb(74, 74, 74); font-weight: bold; color: #fff;">
                                <td class="t l b r" height="15" width="40%" align="center">J U M L A H</td>
                                <td class="t l b r" width="15%" align="right">{{ number_format($prod['totals']['pengajuan'], 2) }}</td>
                                <td class="t l b r" width="15%" align="right">{{ number_format($prod['totals']['pinjaman_lalu'], 2) }}</td>
                                <td class="t l b r" width="15%" align="right">{{ number_format($prod['totals']['verifikasi'], 2) }}</td>
                                <td class="t l b r" width="15%" align="right">{{ number_format($prod['totals']['verifikasi_lalu'], 2) }}</td>
                            </tr>
                        </table>
                        <div style="margin-top: 16px;"></div>
                        {!! $tanda_tangan ?? '' !!}
                    </td>
                </tr>
            </tbody>
        </table>
    @endforeach
@endsection
