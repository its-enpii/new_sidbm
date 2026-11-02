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
                        <b>PENGHAPUSAN PINJAMAN ANGGOTA {{ strtoupper($prod['product_name']) }}</b>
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
                    <th class="t l b" height="20" width="3%">No</th>
                    <th class="t l b" width="20%">Anggota</th>
                    <th class="t l b" width="12%">NIK</th>
                    <th class="t l b" width="10%">Tgl Cair</th>
                    <th class="t l b" width="10%">Tgl Hapus</th>
                    <th class="t l b" width="15%">Alokasi</th>
                    <th class="t l b" width="15%">Jumlah Penghapusan</th>
                    <th class="t l b r" width="15%">Catatan</th>
                </tr>
            </thead>

            <tbody>
                @php $nomor = 1; @endphp
                @foreach ($prod['groups'] as $group)
                    <tr style="font-weight: bold;">
                        <td class="t l b r" colspan="8" align="left" height="15">
                            {{ $group['village_code'] }}. {{ $group['village_name'] }} - {{ $group['group_name'] }}
                        </td>
                    </tr>
                    @foreach ($group['members'] as $member)
                        <tr>
                            <td class="t l b" align="center">{{ $nomor++ }}</td>
                            <td class="t l b" align="left">{{ $member['member_name'] }}</td>
                            <td class="t l b" align="center">{{ $member['nik'] }}</td>
                            <td class="t l b" align="center">{{ $member['disbursed_at'] ? date('d/m/y', strtotime($member['disbursed_at'])) : '' }}</td>
                            <td class="t l b" align="center">{{ $member['written_off_at'] ? date('d/m/y', strtotime($member['written_off_at'])) : '' }}</td>
                            <td class="t l b num">{{ number_format($member['alokasi'], 2) }}</td>
                            <td class="t l b num">{{ number_format($member['penghapusan'], 2) }}</td>
                            <td class="t l b r">{{ $member['notes'] }}</td>
                        </tr>
                    @endforeach
                    <tr style="font-weight: bold;">
                        <td class="t l b" colspan="5" align="left" height="15">Jumlah {{ $group['group_name'] }}</td>
                        <td class="t l b num">{{ number_format($group['subtotal']['alokasi'], 2) }}</td>
                        <td class="t l b num">{{ number_format($group['subtotal']['penghapusan'], 2) }}</td>
                        <td class="t l b r"></td>
                    </tr>
                @endforeach

                <tr>
                    <td colspan="8" style="padding: 0px !important;">
                        <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
                            <tr style="background: rgb(74, 74, 74); font-weight: bold; color: #fff;">
                                <td class="t l b r" height="15" width="36%" align="center">J U M L A H</td>
                                <td class="t l b r" width="15%" align="right">{{ number_format($prod['totals']['alokasi'], 2) }}</td>
                                <td class="t l b r" width="15%" align="right">{{ number_format($prod['totals']['penghapusan'], 2) }}</td>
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
