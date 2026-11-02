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
                        <b>DAFTAR KELOMPOK PELUNASAN 3 BULAN KEDEPAN</b>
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
                <tr>
                    <th class="t l b" rowspan="2" width="4%">No</th>
                    <th class="t l b" rowspan="2" width="12%">Nama Kelompok</th>
                    <th class="t l b" rowspan="2" width="10%">Ketua</th>
                    <th class="t l b" rowspan="2" width="15%">Alamat</th>
                    <th class="t l b" rowspan="2" width="9%">Telpon</th>
                    <th class="t l b" rowspan="2" width="8%">Tgl Cair</th>
                    <th class="t l b" rowspan="2" width="5%">Jangka</th>
                    <th class="t l b" rowspan="2" width="8%">Jatuh Tempo</th>
                    <th class="t l b" rowspan="2" width="5%">Sisa Waktu</th>
                    <th class="t l b r" colspan="3">Sisa Angsuran</th>
                </tr>
                <tr>
                    <th class="t l b" width="8%">Pokok</th>
                    <th class="t l b" width="8%">Jasa</th>
                    <th class="t l b r" width="8%">Jumlah</th>
                </tr>
            </thead>

            <tbody>
                @php $nomor = 1; @endphp
                @foreach ($prod['villages'] as $village)
                    <tr style="font-weight: bold;">
                        <td class="t l b r" colspan="12" align="left" height="15">
                            {{ $village['village_code'] }}. {{ $village['village_name'] }}
                        </td>
                    </tr>
                    @foreach ($village['loans'] as $loan)
                        <tr>
                            <td class="t l b" align="center">{{ $nomor++ }}</td>
                            <td class="t l b" align="left">{{ $loan['group_name'] }} - {{ $loan['loan_id'] }}</td>
                            <td class="t l b" align="left">{{ $loan['ketua'] }}</td>
                            <td class="t l b" align="left">{{ $loan['address'] }}</td>
                            <td class="t l b" align="center">{{ $loan['phone'] }}</td>
                            <td class="t l b" align="center">{{ date('d/m/y', strtotime($loan['disbursed_at'])) }}</td>
                            <td class="t l b" align="center">{{ $loan['jangka'] }}</td>
                            <td class="t l b" align="center">{{ date('d/m/y', strtotime($loan['due_date'])) }}</td>
                            <td class="t l b" align="center">{{ $loan['sisa_waktu'] }}</td>
                            <td class="t l b num">{{ number_format($loan['sisa_pokok'], 2) }}</td>
                            <td class="t l b num">{{ number_format($loan['sisa_jasa'], 2) }}</td>
                            <td class="t l b r num">{{ number_format($loan['sisa_jumlah'], 2) }}</td>
                        </tr>
                    @endforeach
                    <tr style="font-weight: bold;">
                        <td class="t l b" colspan="9" align="left" height="15">Jumlah {{ $village['village_name'] }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['sisa_pokok'], 2) }}</td>
                        <td class="t l b num">{{ number_format($village['subtotal']['sisa_jasa'], 2) }}</td>
                        <td class="t l b r num">{{ number_format($village['subtotal']['sisa_jumlah'], 2) }}</td>
                    </tr>
                @endforeach

                <tr>
                    <td colspan="12" style="padding: 0px !important;">
                        <table class="p" border="0" width="100%" cellspacing="0" cellpadding="0" style="font-size: 11px; table-layout: fixed;">
                            <tr style="background: rgb(74, 74, 74); font-weight: bold; color: #fff;">
                                <td class="t l b r" height="15" width="40%" align="center">J U M L A H</td>
                                <td class="t l b r" width="20%" align="right">{{ number_format($prod['totals']['sisa_pokok'], 2) }}</td>
                                <td class="t l b r" width="20%" align="right">{{ number_format($prod['totals']['sisa_jasa'], 2) }}</td>
                                <td class="t l b r" width="20%" align="right">{{ number_format($prod['totals']['sisa_jumlah'], 2) }}</td>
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
